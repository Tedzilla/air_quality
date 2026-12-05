<?php

declare(strict_types=1);

namespace AirQuality\Tests;

use AirQuality\Config;
use AirQuality\Storage\Database;

/**
 * Each test gets its own empty data directory and SQLite database, removed afterwards.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected string $dataDir;
    private ?Database $database = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dataDir = sys_get_temp_dir() . '/aq-test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->database = null;
        self::removeDir($this->dataDir);
        parent::tearDown();
    }

    protected function config(string $eeaApiBase = 'http://127.0.0.1:9'): Config
    {
        return new Config(
            dataDir: $this->dataDir,
            duckdbBin: getenv('DUCKDB_BIN') ?: 'duckdb',
            eeaApiBase: $eeaApiBase,
            refreshHours: 6,
            sensorCommunityEnabled: false,
        );
    }

    protected function database(): Database
    {
        return $this->database ??= new Database($this->config());
    }

    /**
     * Stored data always comes from a completed ingest, so seeding marks one as done. Tests of the
     * "no download completed yet" state delete this meta key.
     */
    private function markIngested(): void
    {
        if ($this->database()->meta('last_ingest_at') === null) {
            $this->database()->setMeta('last_ingest_at', '2026-08-03T00:00:00+00:00');
        }
    }

    /**
     * Stores $hours consecutive hourly samples for one station, starting at $from (UTC).
     * $value is a constant or a function of the hour index.
     */
    protected function seed(
        string $city,
        string $samplingPoint,
        string $from,
        int $hours,
        float|\Closure $value,
        string $source = 'eea',
        string $grade = 'reference',
    ): void {
        $db = $this->database();
        $cityId = $db->cityId($city);
        $db->replaceStation($samplingPoint, $cityId, $source, null, $grade);

        $start = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
        $rows = [];
        for ($i = 0; $i < $hours; $i++) {
            $rows[] = [
                'sampling_point' => $samplingPoint,
                'observed_at' => $start->modify("+{$i} hours")->format('Y-m-d\TH:i:s'),
                'pm25' => $value instanceof \Closure ? $value($i) : $value,
            ];
        }
        $db->upsertMeasurements($cityId, $rows, $source);
        $this->markIngested();
    }

    protected function seedPm10(string $city, string $samplingPoint, string $from, int $hours, float $value): void
    {
        $db = $this->database();
        $start = new \DateTimeImmutable($from, new \DateTimeZone('UTC'));
        $rows = [];
        for ($i = 0; $i < $hours; $i++) {
            $rows[] = [
                'sampling_point' => $samplingPoint,
                'observed_at' => $start->modify("+{$i} hours")->format('Y-m-d\TH:i:s'),
                'pm10' => $value,
            ];
        }
        $db->upsertPm10($db->cityId($city), $rows);
        $this->markIngested();
    }

    protected static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
