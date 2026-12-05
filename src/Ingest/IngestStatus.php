<?php

declare(strict_types=1);

namespace AirQuality\Ingest;

use AirQuality\Config;
use AirQuality\Storage\Database;

/**
 * Read-only view of the ingest state, for the web side: is a download running, has one ever
 * completed, is the data fresh. Used by /health, /api/ranking and the UI.
 */
final class IngestStatus
{
    public function __construct(
        private readonly Config $config,
        private readonly Database $database,
    ) {
    }

    /**
     * True while an ingest process holds the lock. The OS releases the lock when that process exits,
     * even if it crashes, so this cannot get stuck on "running".
     */
    public function isRunning(): bool
    {
        $handle = @fopen($this->config->ingestLockPath(), 'r');
        if ($handle === false) {
            return false; // no lock file: no ingest has ever started
        }
        try {
            if (flock($handle, LOCK_SH | LOCK_NB)) {
                flock($handle, LOCK_UN);
                return false;
            }
            return true;
        } finally {
            fclose($handle);
        }
    }

    /** Time of the last ingest that completed successfully, or null if none has. */
    public function lastSuccessAt(): ?\DateTimeImmutable
    {
        $value = $this->database->meta('last_ingest_at');

        return $value === null || $value === '' ? null : new \DateTimeImmutable($value);
    }

    public function lastError(): ?string
    {
        return $this->database->meta('last_ingest_error') ?: null;
    }

    /** Data counts as stale when two scheduled refreshes in a row have not succeeded. */
    public function staleAfterHours(): int
    {
        return $this->config->refreshHours * 2 + 1;
    }

    /**
     * @return array{http_status: int, body: array<string, mixed>}
     */
    public function health(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        try {
            $lastSuccess = $this->lastSuccessAt();
            $window = $this->database->dataWindow();
            $lastError = $this->lastError();
        } catch (\Throwable $e) {
            return ['http_status' => 503, 'body' => [
                'status' => 'unhealthy',
                'message' => 'Database is not readable: ' . $e->getMessage(),
            ]];
        }

        $running = $this->isRunning();
        $ageHours = $lastSuccess === null ? null : round(($now->getTimestamp() - $lastSuccess->getTimestamp()) / 3600, 1);

        if ($lastSuccess === null) {
            [$status, $http, $message] = $running
                ? ['starting', 503, 'The initial data download is still running.']
                : ['failing', 503, 'No data download has completed yet.' . ($lastError ? ' Last error: ' . $lastError : '')];
        } elseif ($ageHours > $this->staleAfterHours()) {
            [$status, $http, $message] = ['stale', 503, sprintf('The last successful download was %.1f hours ago.', $ageHours)];
        } elseif ($lastError !== null) {
            // The last refresh failed, but the stored data is recent enough to keep serving.
            [$status, $http, $message] = ['degraded', 200, 'The last download failed; serving recent stored data. Error: ' . $lastError];
        } else {
            [$status, $http, $message] = ['ok', 200, 'Serving fresh data.'];
        }

        return ['http_status' => $http, 'body' => [
            'status' => $status,
            'message' => $message,
            'checks' => [
                'ingest_running' => $running,
                'last_successful_ingest' => $lastSuccess?->format(DATE_ATOM),
                'hours_since_last_successful_ingest' => $ageHours,
                'stale_after_hours' => $this->staleAfterHours(),
                'last_ingest_error' => $lastError,
                'last_ingest_attempt' => $this->database->meta('last_ingest_attempt_at'),
                'data_window' => $window,
            ],
        ]];
    }
}
