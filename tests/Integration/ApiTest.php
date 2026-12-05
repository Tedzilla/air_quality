<?php

declare(strict_types=1);

namespace AirQuality\Tests\Integration;

use AirQuality\Tests\Support\PhpServer;
use AirQuality\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Runs the real app (public/index.php) in PHP's built-in server against a seeded database.
 */
final class ApiTest extends TestCase
{
    private PhpServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed('Sofia', 'BG/SOFIA-1', '2026-08-01T00:00:00', 48, 12.0);
        $this->seed('Varna', 'BG/VARNA-1', '2026-08-01T00:00:00', 48, 8.0);
        $this->seed('Burgas', 'sensor_community:1', '2026-08-01T00:00:00', 48, 3.0, 'sensor_community', 'low_cost');
        $this->seedPm10('Burgas', 'BG/BURGAS-PM10', '2026-08-01T00:00:00', 48, 18.0);

        $root = dirname(__DIR__, 2);
        $this->server = new PhpServer($root . '/public', $root . '/public/router.php', [
            'DATA_DIR' => $this->dataDir,
            'OPENAQ_API_KEY' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function json(array $response): array
    {
        self::assertStringStartsWith('application/json', $response['content_type']);

        return json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
    }

    public function testRankingReturnsTheCleanestCityAndTheFullRanking(): void
    {
        $response = $this->server->get('/api/ranking?from=2026-08-01&to=2026-08-02');
        $data = $this->json($response);

        self::assertSame(200, $response['status']);
        self::assertSame('Varna', $data['cleanest']['city']);
        self::assertEquals(8.0, $data['cleanest']['average_pm25']); // JSON encodes 8.0 as 8
        self::assertSame(['Varna', 'Sofia', 'Burgas'], array_column($data['ranking'], 'city'));
        self::assertSame('PM2.5', $data['pollutant']);
        self::assertSame('Burgas', $data['pm10']['cleanest']['city']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function badRequests(): iterable
    {
        yield 'missing dates' => ['/api/ranking', 'Missing required query parameter: from'];
        yield 'bad format' => ['/api/ranking?from=yesterday&to=2026-08-02', 'Invalid from date'];
        yield 'impossible date' => ['/api/ranking?from=2026-02-30&to=2026-08-02', 'real calendar date'];
        yield 'reversed' => ['/api/ranking?from=2026-08-02&to=2026-08-01', 'start date must be on or before'];
        yield 'future' => ['/api/ranking?from=2026-08-01&to=2999-01-01', 'cannot be in the future'];
        yield 'outside history' => ['/api/ranking?from=2026-01-01&to=2026-01-31', 'Available local history is 2026-08-01 to 2026-08-02'];
    }

    #[DataProvider('badRequests')]
    public function testInvalidRequestsGet400WithAnErrorMessage(string $path, string $message): void
    {
        $response = $this->server->get($path);
        $data = $this->json($response);

        self::assertSame(400, $response['status']);
        self::assertStringContainsString($message, $data['error']);
    }

    public function testRankingGets503WithRetryAfterUntilADownloadHasCompleted(): void
    {
        $this->database()->pdo()->exec("DELETE FROM meta WHERE key = 'last_ingest_at'");

        $response = $this->server->get('/api/ranking?from=2026-08-01&to=2026-08-02');
        $data = $this->json($response);

        self::assertSame(503, $response['status']);
        self::assertSame('60', $response['headers']['retry-after'] ?? null);
        self::assertStringContainsString('No data download has completed yet', $data['error']);
    }

    public function testHealthReportsTheIngestState(): void
    {
        // The seeded "last download" is months old, so the data counts as stale.
        $response = $this->server->get('/health');
        $data = $this->json($response);

        self::assertSame(503, $response['status']);
        self::assertSame('stale', $data['status']);
        self::assertFalse($data['checks']['ingest_running']);

        $this->database()->setMeta('last_ingest_at', gmdate(DATE_ATOM));
        $response = $this->server->get('/health');

        self::assertSame(200, $response['status']);
        self::assertSame('ok', $this->json($response)['status']);
    }

    public function testUnknownEndpointGets404(): void
    {
        $response = $this->server->get('/api/nope');
        $data = $this->json($response);

        self::assertSame(404, $response['status']);
        self::assertStringContainsString('/api/ranking', $data['error']);
    }

    public function testStatusReportsTheStoredWindow(): void
    {
        $response = $this->server->get('/api/status');
        $data = $this->json($response);

        self::assertSame(200, $response['status']);
        self::assertSame(['from' => '2026-08-01', 'to' => '2026-08-02', 'samples' => 144], $data['data_window']);
        self::assertSame(['Sofia', 'Plovdiv', 'Varna', 'Burgas', 'Ruse'], $data['cities']);
    }

    public function testHomePageRendersWithTheDatePickerLimitedToStoredHistory(): void
    {
        $response = $this->server->get('/');

        self::assertSame(200, $response['status']);
        self::assertStringStartsWith('text/html', $response['content_type']);
        self::assertStringContainsString('min="2026-08-01"', $response['body']);
        self::assertStringContainsString('max="2026-08-02"', $response['body']);
    }
}
