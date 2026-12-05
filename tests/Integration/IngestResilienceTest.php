<?php

declare(strict_types=1);

namespace AirQuality\Tests\Integration;

use AirQuality\Config;
use AirQuality\Eea\Client;
use AirQuality\Ingest\Ingestor;
use AirQuality\Ingest\ParquetReader;
use AirQuality\Ranking\RankingService;
use AirQuality\Tests\Support\FakeSource;
use AirQuality\Tests\Support\Parquet;
use AirQuality\Tests\Support\PhpServer;
use AirQuality\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The ingest must never lose stored data or stop the app when a source is down or returns junk.
 * EEA is replaced by a local fake server; fallback sources by FakeSource.
 */
final class IngestResilienceTest extends TestCase
{
    private ?PhpServer $fakeEea = null;
    private string $yesterday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->yesterday = (new \DateTimeImmutable('yesterday', new \DateTimeZone('UTC')))->format('Y-m-d');
        $this->seed('Sofia', 'BG/SOFIA-1', $this->yesterday . 'T00:00:00', 24, 11.0);
    }

    protected function tearDown(): void
    {
        $this->fakeEea?->stop();
        parent::tearDown();
    }

    private function eeaBase(string $mode, array $env = []): string
    {
        if ($mode === 'unreachable') {
            return 'http://127.0.0.1:9'; // discard port, nothing listens
        }
        $this->fakeEea = new PhpServer(__DIR__, dirname(__DIR__) . '/Support/fake_eea.php', ['FAKE_EEA_MODE' => $mode] + $env);

        return $this->fakeEea->baseUrl;
    }

    /** @param list<FakeSource> $fallbacks */
    private function ingest(string $eeaBase, array $fallbacks = []): array
    {
        $config = $this->config($eeaBase);

        return (new Ingestor($config, $this->database(), new Client($config), new ParquetReader($config), $fallbacks))->run();
    }

    private function storedRows(string $source = 'eea'): int
    {
        $stmt = $this->database()->pdo()->prepare('SELECT COUNT(*) FROM measurements WHERE source = ?');
        $stmt->execute([$source]);

        return (int) $stmt->fetchColumn();
    }

    /** @return iterable<string, array{string, string}> */
    public static function eeaFailures(): iterable
    {
        yield 'server error' => ['error', 'EEA returned HTTP 500'];
        yield 'not a zip' => ['garbage', 'EEA did not return a parquet zip'];
        yield 'unreachable' => ['unreachable', 'EEA request failed'];
    }

    #[DataProvider('eeaFailures')]
    public function testEeaFailureKeepsStoredDataAndTheAppServing(string $mode, string $note): void
    {
        $summary = $this->ingest($this->eeaBase($mode));

        foreach (Config::CITIES as $city) {
            self::assertStringContainsString($note, $summary['cities'][$city]['eea']['note']);
            self::assertStringContainsString($note, $summary['cities'][$city]['eea_pm10']['note']);
        }
        self::assertSame(24, $this->storedRows());

        // The run counts as failed: the error is recorded and the last success time is kept.
        self::assertStringContainsString('EEA download failed for every city', $summary['error']);
        self::assertStringContainsString($note, (string) $this->database()->meta('last_ingest_error'));
        self::assertSame('2026-08-03T00:00:00+00:00', $this->database()->meta('last_ingest_at'));

        $result = (new RankingService($this->database()))->rank($this->yesterday, $this->yesterday);
        self::assertSame('Sofia', $result['cleanest']['city']);
        self::assertSame(11.0, $result['cleanest']['average_pm25']);
    }

    public function testFallbackFillsACityAndOneFailingSensorDoesNotStopTheOthers(): void
    {
        $rows = [];
        for ($h = 0; $h < 24; $h++) {
            $rows[] = ['observed_at' => sprintf('%sT%02d:00:00', $this->yesterday, $h), 'pm25' => 7.0];
        }
        $openAq = new FakeSource('openaq', ['Plovdiv' => [
            'good' => $rows,
            'broken' => new \RuntimeException('OpenAQ timed out'),
        ]]);

        $summary = $this->ingest($this->eeaBase('error'), [$openAq]);

        $plovdiv = $summary['cities']['Plovdiv']['openaq'];
        self::assertTrue($plovdiv['used']);
        self::assertSame(24, $plovdiv['samples']);
        $notes = array_column($plovdiv['sensors'], 'note', 'sensor');
        self::assertSame('OpenAQ timed out', $notes['broken']);
        self::assertSame(24, $this->storedRows('openaq'));

        $result = (new RankingService($this->database()))->rank($this->yesterday, $this->yesterday);
        $confidence = array_column($result['ranking'], 'confidence', 'city');
        self::assertSame(['Sofia' => 'high', 'Plovdiv' => 'low'], $confidence);
    }

    public function testFallbackThatCannotListSensorsIsSkipped(): void
    {
        $sensorCommunity = new FakeSource('sensor_community', [], new \RuntimeException('DNS failure'));

        $summary = $this->ingest($this->eeaBase('error'), [$sensorCommunity]);

        self::assertFalse($summary['cities']['Burgas']['sensor_community']['used']);
        self::assertSame('DNS failure', $summary['cities']['Burgas']['sensor_community']['note']);
        self::assertSame(24, $this->storedRows());
    }

    public function testFallbackIsNotUsedForACityWhoseEeaCoverageIsComplete(): void
    {
        // Six months of hourly EEA data for Sofia, so its coverage is far above 75%.
        $from = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . Config::HISTORY_MONTHS . ' months')->setTime(0, 0);
        $hours = intdiv(time() - $from->getTimestamp(), 3600);
        $this->seed('Sofia', 'BG/SOFIA-1', $from->format('Y-m-d\TH:i:s'), $hours, 11.0);
        $openAq = new FakeSource('openaq');

        $summary = $this->ingest($this->eeaBase('error'), [$openAq]);

        self::assertFalse($summary['cities']['Sofia']['openaq']['used']);
        self::assertNotContains('Sofia', $openAq->searchedCities);
        self::assertContains('Plovdiv', $openAq->searchedCities);
    }

    public function testSuccessfulEeaDownloadIsStoredForPm25AndPm10(): void
    {
        if (!Parquet::duckDbAvailable()) {
            self::markTestSkipped('DuckDB CLI is not installed');
        }
        mkdir($this->dataDir . '/fixture', 0775, true);
        $parquet = $this->dataDir . '/fixture/data.parquet';
        Parquet::write($parquet, [
            ['BG/SP-NEW', $this->yesterday . ' 00:00:00', 9.0, 1, 'hour'],
            ['BG/SP-NEW', $this->yesterday . ' 01:00:00', 13.0, 1, 'hour'],
            ['BG/SP-NEW', $this->yesterday . ' 02:00:00', 500.0, -1, 'hour'],
        ]);
        $zip = new \ZipArchive();
        $zip->open($this->dataDir . '/fixture/data.zip', \ZipArchive::CREATE);
        $zip->addFile($parquet, 'E2a/data.parquet');
        $zip->close();

        // The fake answers every city and pollutant with the same file, so the station ends up assigned
        // to the last city processed (Ruse).
        $this->database()->setMeta('last_ingest_error', 'an earlier failure');
        $summary = $this->ingest($this->eeaBase('zip', ['FAKE_EEA_ZIP' => $this->dataDir . '/fixture/data.zip']));

        self::assertSame(['stations' => 1, 'samples' => 2], array_intersect_key(
            $summary['cities']['Ruse']['eea'],
            ['stations' => 0, 'samples' => 0]
        ));
        self::assertSame(2, $summary['cities']['Ruse']['eea_pm10']['samples']);

        $result = (new RankingService($this->database()))->rank($this->yesterday, $this->yesterday);
        self::assertSame(11.0, $result['pm10']['cleanest']['average_pm10']);

        // A successful run clears an earlier error and records its time.
        self::assertArrayNotHasKey('error', $summary);
        self::assertSame('', $this->database()->meta('last_ingest_error'));
        self::assertNotSame('2026-08-03T00:00:00+00:00', $this->database()->meta('last_ingest_at'));
    }

    public function testConcurrentIngestIsRefused(): void
    {
        $config = $this->config();
        $lock = fopen($config->dataDir . '/ingest.lock', 'c');
        flock($lock, LOCK_EX);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Ingest is already running');
            $this->ingest('http://127.0.0.1:9');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
