<?php

declare(strict_types=1);

namespace AirQuality\Ranking;

/**
 * The service cannot answer yet because no data download has completed. Mapped to HTTP 503,
 * unlike RankingException, which means the request itself was invalid (HTTP 400).
 */
final class DataNotReadyException extends \RuntimeException
{
}
