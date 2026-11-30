<?php

declare(strict_types=1);

namespace AirQuality\Tests\Unit;

use AirQuality\Ranking\RankingException;
use AirQuality\Ranking\RankingService;
use AirQuality\Storage\Database;
use AirQuality\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DateValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Local history: 2026-08-01 00:00 to 2026-08-03 23:00.
        $this->seed('Sofia', 'BG/SOFIA-1', '2026-08-01T00:00:00', 72, 10.0);
    }

    /** @return iterable<string, array{?string, ?string, string}> */
    public static function invalidRequests(): iterable
    {
        yield 'missing from' => [null, '2026-08-02', 'Missing required query parameter: from'];
        yield 'missing to' => ['2026-08-01', '', 'Missing required query parameter: to'];
        yield 'wrong format' => ['01.08.2026', '2026-08-02', 'Invalid from date. Use YYYY-MM-DD.'];
        yield 'time included' => ['2026-08-01T00:00', '2026-08-02', 'Invalid from date. Use YYYY-MM-DD.'];
        yield 'impossible day' => ['2026-02-30', '2026-08-02', 'Use a real calendar date'];
        yield 'impossible month' => ['2026-08-01', '2026-13-01', 'Use a real calendar date'];
        yield 'reversed period' => ['2026-08-03', '2026-08-01', 'The start date must be on or before the end date.'];
        yield 'before stored history' => ['2026-01-01', '2026-01-31', 'No stored data for that period. Available local history is 2026-08-01 to 2026-08-03.'];
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRejectedWithAClearMessage(?string $from, ?string $to, string $message): void
    {
        $this->expectException(RankingException::class);
        $this->expectExceptionMessage($message);

        (new RankingService($this->database()))->rank($from, $to);
    }

    public function testFutureDatesAreRejected(): void
    {
        $tomorrow = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('UTC')))->format('Y-m-d');

        $this->expectException(RankingException::class);
        $this->expectExceptionMessage('Dates cannot be in the future.');

        (new RankingService($this->database()))->rank('2026-08-01', $tomorrow);
    }

    public function testEmptyDatabaseExplainsThatDataIsStillDownloading(): void
    {
        $this->dataDir .= '-empty';
        $emptyDatabase = new Database($this->config());

        try {
            $this->expectException(RankingException::class);
            $this->expectExceptionMessage('No local air-quality data yet');

            (new RankingService($emptyDatabase))->rank('2026-08-01', '2026-08-02');
        } finally {
            self::removeDir($this->dataDir);
            $this->dataDir = substr($this->dataDir, 0, -strlen('-empty'));
        }
    }

    public function testPeriodPartlyOutsideHistoryIsAccepted(): void
    {
        $result = (new RankingService($this->database()))->rank('2026-07-25', '2026-08-02');

        self::assertSame('Sofia', $result['cleanest']['city']);
    }

    public function testSurroundingWhitespaceIsIgnored(): void
    {
        $result = (new RankingService($this->database()))->rank(' 2026-08-01 ', '2026-08-01 ');

        self::assertSame('2026-08-01', $result['from']);
        self::assertSame('2026-08-01', $result['to']);
    }
}
