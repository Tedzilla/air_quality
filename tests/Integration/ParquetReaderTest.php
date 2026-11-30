<?php

declare(strict_types=1);

namespace AirQuality\Tests\Integration;

use AirQuality\Ingest\ParquetReader;
use AirQuality\Tests\Support\Parquet;
use AirQuality\Tests\TestCase;

final class ParquetReaderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!Parquet::duckDbAvailable()) {
            self::markTestSkipped('DuckDB CLI is not installed');
        }
        mkdir($this->dataDir . '/parquet', 0775, true);
    }

    public function testOnlyValidNonNegativeHourlyValuesAreKept(): void
    {
        Parquet::write($this->dataDir . '/parquet/a.parquet', [
            ['BG/SP-1', '2026-08-01 00:00:00', 10.5, 1, 'hour'],   // valid
            ['BG/SP-1', '2026-08-01 01:00:00', 0.0, 2, 'hour'],    // valid, zero is a real reading
            ['BG/SP-2', '2026-08-01 02:00:00', 12.25, 3, 'hour'],  // valid
            ['BG/SP-1', '2026-08-01 03:00:00', 11.0, -1, 'hour'],  // invalid flag
            ['BG/SP-1', '2026-08-01 04:00:00', 11.0, -99, 'hour'], // maintenance flag
            ['BG/SP-1', '2026-08-01 05:00:00', null, 1, 'hour'],   // missing value
            ['BG/SP-1', '2026-08-01 06:00:00', -3.0, 1, 'hour'],   // negative
            ['BG/SP-1', '2026-08-01 00:00:00', 9.0, 1, 'day'],     // daily aggregate
        ]);

        $rows = (new ParquetReader($this->config()))->extractHourly($this->dataDir . '/parquet', $this->dataDir . '/out.csv');
        usort($rows, static fn (array $a, array $b): int => $a['observed_at'] <=> $b['observed_at']);

        self::assertSame([
            ['sampling_point' => 'BG/SP-1', 'observed_at' => '2026-08-01T00:00:00', 'value' => 10.5],
            ['sampling_point' => 'BG/SP-1', 'observed_at' => '2026-08-01T01:00:00', 'value' => 0.0],
            ['sampling_point' => 'BG/SP-2', 'observed_at' => '2026-08-01T02:00:00', 'value' => 12.25],
        ], $rows);
    }

    public function testFilesInSubdirectoriesAreRead(): void
    {
        mkdir($this->dataDir . '/parquet/E2a', 0775, true);
        Parquet::write($this->dataDir . '/parquet/E2a/a.parquet', [['BG/SP-1', '2026-08-01 00:00:00', 5.0, 1, 'hour']]);
        Parquet::write($this->dataDir . '/parquet/b.parquet', [['BG/SP-2', '2026-08-01 00:00:00', 6.0, 1, 'hour']]);

        $rows = (new ParquetReader($this->config()))->extractHourly($this->dataDir . '/parquet', $this->dataDir . '/out.csv');

        self::assertCount(2, $rows);
    }

    public function testEmptyDirectoryGivesNoRows(): void
    {
        $rows = (new ParquetReader($this->config()))->extractHourly($this->dataDir . '/parquet', $this->dataDir . '/out.csv');

        self::assertSame([], $rows);
    }
}
