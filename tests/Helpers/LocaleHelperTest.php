<?php

namespace Tests\Helpers;

use CodeIgniter\Config\Factories;
use CodeIgniter\Test\CIUnitTestCase;
use Config\OSPOS;
use DateTimeImmutable;

class LocaleHelperTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../app/Helpers/locale_helper.php';

        $config           = new OSPOS();
        $config->settings = ['dateformat' => 'Y-m-d'];
        Factories::injectMock('config', OSPOS::class, $config);
    }

    protected function tearDown(): void
    {
        Factories::reset();
        parent::tearDown();
    }

    public function testValidDateReturnsTrue(): void
    {
        $this->assertTrue(isValidDate('2024-06-10'));
    }

    public function testInvalidDateFormatReturnsFalse(): void
    {
        $this->assertFalse(isValidDate('10/06/2024'));
    }

    public function testImpossibleDateReturnsFalse(): void
    {
        $this->assertFalse(isValidDate('2024-13-01'));
    }

    public function testPhpDateOverflowReturnsFalse(): void
    {
        // PHP silently overflows Feb 30 → Mar 1; the format()===candidate check catches this
        $this->assertFalse(isValidDate('2024-02-30'));
    }

    public function testEmptyStringReturnsFalse(): void
    {
        $this->assertFalse(isValidDate(''));
    }

    public function testLeapDayValidReturnsTrue(): void
    {
        $this->assertTrue(isValidDate('2024-02-29'));
    }

    public function testLeapDayInvalidYearReturnsFalse(): void
    {
        $this->assertFalse(isValidDate('2023-02-29'));
    }

    public function testPartialDateReturnsFalse(): void
    {
        $this->assertFalse(isValidDate('2024-06'));
    }

    public function testActiveSeasonalTheme_RejectsMissingSetting(): void
    {
        $this->assertSame('', activeSeasonalTheme([], new DateTimeImmutable('2026-12-25')));
    }

    public function testActiveSeasonalTheme_RejectsOffSetting(): void
    {
        $this->assertSame('', activeSeasonalTheme(['seasonal_theme' => 'off'], new DateTimeImmutable('2026-12-25')));
    }

    public function testActiveSeasonalTheme_AcceptsChosenStartDate(): void
    {
        $this->assertSame('christmas', activeSeasonalTheme($this->seasonalDates('2026-12-10', '2027-01-02'), new DateTimeImmutable('2026-12-10')));
    }

    public function testActiveSeasonalTheme_AcceptsChosenEndDate(): void
    {
        $this->assertSame('christmas', activeSeasonalTheme($this->seasonalDates('2026-12-10', '2027-01-02'), new DateTimeImmutable('2027-01-02')));
    }

    public function testActiveSeasonalTheme_RejectsDayBeforeStartDate(): void
    {
        $this->assertSame('', activeSeasonalTheme($this->seasonalDates('2026-12-10', '2027-01-02'), new DateTimeImmutable('2026-12-09')));
    }

    public function testActiveSeasonalTheme_RejectsDayAfterEndDate(): void
    {
        $this->assertSame('', activeSeasonalTheme($this->seasonalDates('2026-12-10', '2027-01-02'), new DateTimeImmutable('2027-01-03')));
    }

    public function testActiveSeasonalTheme_RequiresDatesWhenPeriodIsDates(): void
    {
        $this->assertSame('', activeSeasonalTheme(['seasonal_theme' => 'christmas', 'seasonal_period' => 'dates'], new DateTimeImmutable('2026-12-25')));
    }

    public function testActiveSeasonalTheme_RejectsMalformedDates(): void
    {
        $this->assertSame('', activeSeasonalTheme($this->seasonalDates('2026-02-30', '2027-13-01'), new DateTimeImmutable('2026-12-25')));
    }

    public function testActiveSeasonalTheme_AcceptsAnyDateWhenAlways(): void
    {
        $this->assertSame('christmas', activeSeasonalTheme(['seasonal_theme' => 'christmas', 'seasonal_period' => 'always'], new DateTimeImmutable('2026-07-15')));
    }

    private function seasonalDates(string $start, string $end): array
    {
        return ['seasonal_theme' => 'christmas', 'seasonal_period' => 'dates', 'seasonal_start' => $start, 'seasonal_end' => $end];
    }
}
