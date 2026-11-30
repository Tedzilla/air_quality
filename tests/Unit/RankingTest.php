<?php

declare(strict_types=1);

namespace AirQuality\Tests\Unit;

use AirQuality\Ranking\RankingService;
use AirQuality\Tests\TestCase;

final class RankingTest extends TestCase
{
    private const DAY = '2026-08-01T00:00:00';

    private function rankDay(): array
    {
        return (new RankingService($this->database()))->rank('2026-08-01', '2026-08-01');
    }

    public function testCitiesAreRankedByAveragePm25AndTheLowestWins(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 24, 12.0);
        $this->seed('Varna', 'BG/VARNA-1', self::DAY, 24, 8.0);
        $this->seed('Ruse', 'BG/RUSE-1', self::DAY, 24, 15.0);

        $result = $this->rankDay();

        self::assertSame('Varna', $result['cleanest']['city']);
        self::assertSame(['Varna', 'Sofia', 'Ruse'], array_column($result['ranking'], 'city'));
        self::assertSame([8.0, 12.0, 15.0], array_column($result['ranking'], 'average_pm25'));
    }

    public function testCityAverageUsesEveryHourlySampleOfAllItsStations(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 24, 10.0);
        $this->seed('Sofia', 'BG/SOFIA-2', self::DAY, 24, static fn (int $h): float => $h < 12 ? 20.0 : 30.0);

        $sofia = $this->rankDay()['ranking'][0];

        self::assertSame(17.5, $sofia['average_pm25']); // (24×10 + 12×20 + 12×30) / 48
        self::assertSame(48, $sofia['sample_count']);
        self::assertSame(2, $sofia['station_count']);
    }

    public function testHigherPrioritySourceWinsEachHourAndFallbackOnlyFillsGaps(): void
    {
        // EEA covers the first 10 hours; OpenAQ reports all 20, partly the same hours.
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 10, 10.0);
        $this->seed('Sofia', 'openaq:1', self::DAY, 20, 30.0, 'openaq', 'reference');

        $sofia = $this->rankDay()['ranking'][0];

        // Hours 0–9 from EEA (10), hours 10–19 from OpenAQ (30). OpenAQ hours 0–9 are not double counted.
        self::assertSame(20.0, $sofia['average_pm25']);
        self::assertSame(20, $sofia['sample_count']);
        self::assertSame(['eea' => 10, 'openaq' => 10], $sofia['coverage']['hours_by_source']);
        self::assertSame(['eea', 'openaq'], $sofia['sources']);
    }

    public function testLowCostOnlyCityCannotBeNamedCleanestWhenReferenceDataExists(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 24, 12.0);
        $this->seed('Burgas', 'sensor_community:1', self::DAY, 24, 3.0, 'sensor_community', 'low_cost');

        $result = $this->rankDay();

        self::assertSame('Sofia', $result['cleanest']['city']);
        self::assertSame(['Sofia', 'Burgas'], array_column($result['ranking'], 'city'));
        self::assertSame(['high', 'low'], array_column($result['ranking'], 'confidence'));
        self::assertStringContainsString('reference monitors', $result['cleanest_basis']);
    }

    public function testLowCostCityIsChosenWithAWarningWhenNoCityHasReferenceData(): void
    {
        $this->seed('Burgas', 'sensor_community:1', self::DAY, 24, 3.0, 'sensor_community', 'low_cost');
        $this->seed('Plovdiv', 'openaq:7', self::DAY, 24, 6.0, 'openaq', 'low_cost');

        $result = $this->rankDay();

        self::assertSame('Burgas', $result['cleanest']['city']);
        self::assertSame('low', $result['cleanest']['confidence']);
        self::assertStringContainsString('lower confidence', $result['cleanest_basis']);
    }

    public function testConfidenceIsHighOnlyWhenAtLeast75PercentOfHoursAreFromReferenceMonitors(): void
    {
        // Sofia: 18 of 24 hours reference (75%). Varna: 17 of 24 (≈71%).
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 18, 10.0);
        $this->seed('Sofia', 'openaq:1', '2026-08-01T18:00:00', 6, 10.0, 'openaq', 'low_cost');
        $this->seed('Varna', 'BG/VARNA-1', self::DAY, 17, 10.0);
        $this->seed('Varna', 'openaq:2', '2026-08-01T17:00:00', 7, 10.0, 'openaq', 'low_cost');

        $confidence = array_column($this->rankDay()['ranking'], 'confidence', 'city');

        self::assertSame(['Sofia' => 'high', 'Varna' => 'low'], $confidence);
    }

    public function testExcludedSamplesAreIgnored(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 24, 10.0);
        $this->database()->pdo()->exec(
            "UPDATE measurements SET pm25 = 900, excluded = 1 WHERE observed_at = '2026-08-01T05:00:00'"
        );

        $sofia = $this->rankDay()['ranking'][0];

        self::assertSame(10.0, $sofia['average_pm25']);
        self::assertSame(23, $sofia['sample_count']);
    }

    public function testCoverageIsReportedAndIncompleteCitiesAreFlagged(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 24, 10.0);
        $this->seed('Varna', 'BG/VARNA-1', self::DAY, 12, 10.0);

        $coverage = array_column($this->rankDay()['ranking'], 'coverage', 'city');

        self::assertSame(100.0, $coverage['Sofia']['percent']);
        self::assertTrue($coverage['Sofia']['complete']);
        self::assertSame(24, $coverage['Varna']['hours_expected']);
        self::assertSame(12, $coverage['Varna']['hours_covered']);
        self::assertSame(50.0, $coverage['Varna']['percent']);
        self::assertFalse($coverage['Varna']['complete']);
    }

    public function testCitiesWithoutDataAreListedAsUnavailable(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 24, 10.0);

        $unavailable = array_column($this->rankDay()['unavailable'], 'city');

        self::assertSame(['Plovdiv', 'Varna', 'Burgas', 'Ruse'], $unavailable);
    }

    public function testOnlySamplesInsideThePeriodCount(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', '2026-07-31T00:00:00', 72, static fn (int $h): float => $h < 24 || $h >= 48 ? 100.0 : 10.0);

        $sofia = $this->rankDay()['ranking'][0];

        self::assertSame(10.0, $sofia['average_pm25']);
        self::assertSame(24, $sofia['sample_count']);
    }

    public function testPm10RanksAllCitiesWithOfficialDataSeparately(): void
    {
        $this->seed('Sofia', 'BG/SOFIA-1', self::DAY, 24, 12.0);
        $this->seedPm10('Sofia', 'BG/SOFIA-PM10', self::DAY, 24, 25.0);
        $this->seedPm10('Burgas', 'BG/BURGAS-PM10', self::DAY, 24, 18.0);
        $this->seedPm10('Plovdiv', 'BG/PLOVDIV-PM10', self::DAY, 12, 30.0);

        $pm10 = $this->rankDay()['pm10'];

        self::assertSame('Burgas', $pm10['cleanest']['city']);
        self::assertSame(['Burgas', 'Sofia', 'Plovdiv'], array_column($pm10['ranking'], 'city'));
        self::assertSame([18.0, 25.0, 30.0], array_column($pm10['ranking'], 'average_pm10'));
        self::assertFalse($pm10['ranking'][2]['coverage']['complete']);
        self::assertSame(['Varna', 'Ruse'], $pm10['unavailable']);
    }
}
