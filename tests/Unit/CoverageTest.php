<?php

declare(strict_types=1);

namespace AirQuality\Tests\Unit;

use AirQuality\Tests\TestCase;

final class CoverageTest extends TestCase
{
    private const FROM = '2026-08-01T00:00:00';
    private const TO = '2026-08-02T00:00:00';

    public function testCoveredHoursCountsDistinctHoursAcrossStations(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::FROM, 10, 10.0);
        $this->seed('Sofia', 'BG/SOFIA-2', '2026-08-01T05:00:00', 10, 10.0);

        $cityId = $this->database()->cityId('Sofia');

        self::assertSame(15, $this->database()->coveredHours($cityId, self::FROM, self::TO));
    }

    public function testCoveredHoursCanBeLimitedToSources(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::FROM, 6, 10.0);
        $this->seed('Sofia', 'openaq:1', self::FROM, 20, 10.0, 'openaq', 'low_cost');

        $db = $this->database();
        $cityId = $db->cityId('Sofia');

        self::assertSame(6, $db->coveredHours($cityId, self::FROM, self::TO, ['eea']));
        self::assertSame(20, $db->coveredHours($cityId, self::FROM, self::TO, ['eea', 'openaq']));
        self::assertSame(0, $db->coveredHours($cityId, self::FROM, self::TO, []));
    }

    public function testExcludedSamplesDoNotCountAsCovered(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::FROM, 10, 10.0);
        $this->database()->pdo()->exec("UPDATE measurements SET excluded = 1 WHERE observed_at < '2026-08-01T04:00:00'");

        self::assertSame(6, $this->database()->coveredHours($this->database()->cityId('Sofia'), self::FROM, self::TO));
    }

    public function testLongestGapIncludesTheStartAndEndOfTheWindow(): void
    {
        $db = $this->database();
        $cityId = $db->cityId('Sofia');

        // Data at 03:00–05:00 and 15:00–16:00: gaps are 3 h at the start, 9 h in the middle, 7 h at the end.
        $this->seed('Sofia', 'BG/SOFIA-1', '2026-08-01T03:00:00', 3, 10.0);
        $this->seed('Sofia', 'BG/SOFIA-1', '2026-08-01T15:00:00', 2, 10.0);

        self::assertSame(9, $db->longestGapHours($cityId, self::FROM, self::TO));
    }

    public function testLongestGapOfACityWithoutDataIsTheWholeWindow(): void
    {
        $db = $this->database();

        self::assertSame(24, $db->longestGapHours($db->cityId('Ruse'), self::FROM, self::TO));
    }
}
