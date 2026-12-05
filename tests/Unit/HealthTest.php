<?php

declare(strict_types=1);

namespace AirQuality\Tests\Unit;

use AirQuality\Ingest\IngestStatus;
use AirQuality\Tests\TestCase;

final class HealthTest extends TestCase
{
    private const NOW = '2026-08-10T12:00:00+00:00';

    private function health(): array
    {
        return (new IngestStatus($this->config(), $this->database()))->health(new \DateTimeImmutable(self::NOW));
    }

    private function lastSuccess(?string $at): void
    {
        $this->database()->pdo()->exec("DELETE FROM meta WHERE key = 'last_ingest_at'");
        if ($at !== null) {
            $this->database()->setMeta('last_ingest_at', $at);
        }
    }

    public function testOkWhenTheLastDownloadIsRecentAndSucceeded(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', '2026-08-01T00:00:00', 24, 10.0);
        $this->lastSuccess('2026-08-10T08:00:00+00:00');

        $health = $this->health();

        self::assertSame(200, $health['http_status']);
        self::assertSame('ok', $health['body']['status']);
        self::assertSame(4.0, $health['body']['checks']['hours_since_last_successful_ingest']);
    }

    public function testStartingWhileTheInitialDownloadRuns(): void
    {
        $lock = fopen($this->config()->ingestLockPath(), 'c');
        flock($lock, LOCK_EX);

        try {
            $health = $this->health();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        self::assertSame(503, $health['http_status']);
        self::assertSame('starting', $health['body']['status']);
        self::assertTrue($health['body']['checks']['ingest_running']);
    }

    public function testFailingWhenNoDownloadHasCompletedAndNoneIsRunning(): void
    {
        $this->database()->setMeta('last_ingest_error', 'EEA returned HTTP 500');

        $health = $this->health();

        self::assertSame(503, $health['http_status']);
        self::assertSame('failing', $health['body']['status']);
        self::assertStringContainsString('EEA returned HTTP 500', $health['body']['message']);
    }

    public function testStaleWhenTwoScheduledRefreshesHaveBeenMissed(): void
    {
        $this->lastSuccess('2026-08-09T22:00:00+00:00'); // 14 h ago; limit is 2 × 6 + 1 = 13 h

        $health = $this->health();

        self::assertSame(503, $health['http_status']);
        self::assertSame('stale', $health['body']['status']);
    }

    public function testDegradedButServingWhenTheLastRefreshFailedButDataIsRecent(): void
    {
        $this->lastSuccess('2026-08-10T06:00:00+00:00');
        $this->database()->setMeta('last_ingest_error', 'EEA download failed for every city');

        $health = $this->health();

        self::assertSame(200, $health['http_status']);
        self::assertSame('degraded', $health['body']['status']);
    }
}
