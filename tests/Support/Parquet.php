<?php

declare(strict_types=1);

namespace AirQuality\Tests\Support;

/**
 * Writes small EEA-shaped parquet files with the DuckDB CLI, so tests don't need binary fixtures.
 */
final class Parquet
{
    /**
     * @param list<array{0: string, 1: string, 2: ?float, 3: int, 4: string}> $rows
     *     [Samplingpoint, Start (Y-m-d H:i:s), Value, Validity, AggType]
     */
    public static function write(string $path, array $rows): void
    {
        $values = implode(', ', array_map(
            static fn (array $r): string => sprintf(
                "('%s', TIMESTAMP '%s', %s, %d, '%s')",
                $r[0],
                $r[1],
                $r[2] === null ? 'NULL' : number_format($r[2], 3, '.', ''),
                $r[3],
                $r[4]
            ),
            $rows
        ));
        $sql = "COPY (SELECT * FROM (VALUES {$values}) AS t(Samplingpoint, Start, Value, Validity, AggType))"
            . " TO '" . str_replace("'", "''", $path) . "' (FORMAT parquet);";

        $process = proc_open(
            [getenv('DUCKDB_BIN') ?: 'duckdb', '-c', $sql],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start DuckDB');
        }
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException('DuckDB failed: ' . $error);
        }
    }

    public static function duckDbAvailable(): bool
    {
        $bin = getenv('DUCKDB_BIN') ?: 'duckdb';

        return is_executable($bin) || trim((string) shell_exec('command -v ' . escapeshellarg($bin))) !== '';
    }
}
