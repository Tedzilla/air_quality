<?php

declare(strict_types=1);

namespace AirQuality\Tests\Unit;

use AirQuality\Ingest\IngestStatus;
use AirQuality\Ranking\DataNotReadyException;
use AirQuality\Ranking\RankingService;
use AirQuality\Tests\TestCase;

/**
 * Until one ingest has completed, the database may hold only some cities. The ranking must refuse
 * to answer instead of naming the wrong city as cleanest.
 */
final class DataNotReadyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Partly filled database: Sofia downloaded, the other cities not yet, no completed ingest.
        $this->seed('Sofia', 'BG/SOFIA-1', '2026-08-01T00:00:00', 24, 10.0);
        $this->database()->pdo()->exec("DELETE FROM meta WHERE key = 'last_ingest_at'");
    }

    private function service(): RankingService
    {
        return new RankingService($this->database(), ['eea'], new IngestStatus($this->config(), $this->database()));
    }

    public function testRankingIsRefusedWhileTheInitialDownloadRuns(): void
    {
        $lock = fopen($this->config()->ingestLockPath(), 'c');
        flock($lock, LOCK_EX);

        try {
            $this->expectException(DataNotReadyException::class);
            $this->expectExceptionMessage('The initial data download is still running');
            $this->service()->rank('2026-08-01', '2026-08-01');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testRankingIsRefusedWithTheErrorWhenTheInitialDownloadFailed(): void
    {
        $this->database()->setMeta('last_ingest_error', 'EEA download failed for every city: EEA returned HTTP 500');

        $this->expectException(DataNotReadyException::class);
        $this->expectExceptionMessage('No data download has completed yet. Last error: EEA download failed');
        $this->service()->rank('2026-08-01', '2026-08-01');
    }

    public function testEmptyDatabaseIsNotReady(): void
    {
        $this->database()->pdo()->exec('DELETE FROM measurements');

        $this->expectException(DataNotReadyException::class);
        $this->service()->rank('2026-08-01', '2026-08-01');
    }

    public function testRankingWorksOnceADownloadHasCompleted(): void
    {
        $this->database()->setMeta('last_ingest_at', '2026-08-02T00:00:00+00:00');

        self::assertSame('Sofia', $this->service()->rank('2026-08-01', '2026-08-01')['cleanest']['city']);
    }

    public function testStatusTellsTheUiWhetherTheInitialDownloadIsDone(): void
    {
        $status = $this->service()->status();

        self::assertFalse($status['initial_ingest_complete']);
        self::assertFalse($status['ingest_running']);
    }
}
