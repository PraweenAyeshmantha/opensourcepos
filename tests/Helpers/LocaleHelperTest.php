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

    public function testActiveSeasonalTheme_AcceptsAnyThemeWhenAlways(): void
    {
        $this->assertSame('vesak', activeSeasonalTheme(['seasonal_theme' => 'vesak', 'seasonal_period' => 'always'], new DateTimeImmutable('2026-12-25')));
    }

    public function testActiveSeasonalTheme_RejectsOffPeriod(): void
    {
        $settings = $this->schedule(['christmas' => [true, '12-01', '12-30']]) + ['seasonal_theme' => 'christmas'];
        $settings['seasonal_period'] = 'off';

        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2026-12-25')));
    }

    public function testActiveSeasonalTheme_AcceptsYearlyRangeWithinYear(): void
    {
        $settings = $this->schedule(['avurudu' => [true, '04-10', '04-17']]);

        $this->assertSame('avurudu', activeSeasonalTheme($settings, new DateTimeImmutable('2027-04-10')));
        $this->assertSame('avurudu', activeSeasonalTheme($settings, new DateTimeImmutable('2030-04-17')));
    }

    public function testActiveSeasonalTheme_RejectsDayOutsideYearlyRange(): void
    {
        $settings = $this->schedule(['avurudu' => [true, '04-10', '04-17']]);

        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2027-04-09')));
        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2027-04-18')));
    }

    public function testActiveSeasonalTheme_AcceptsYearlyRangeWrappingIntoJanuary(): void
    {
        $settings = $this->schedule(['newyear' => [true, '12-31', '01-07']]);

        $this->assertSame('newyear', activeSeasonalTheme($settings, new DateTimeImmutable('2026-12-31')));
        $this->assertSame('newyear', activeSeasonalTheme($settings, new DateTimeImmutable('2027-01-07')));
        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2027-01-08')));
        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2026-12-30')));
    }

    public function testActiveSeasonalTheme_RejectsDisabledScheduleEntry(): void
    {
        $settings = $this->schedule(['christmas' => [false, '12-01', '12-30']]);

        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2026-12-25')));
    }

    public function testActiveSeasonalTheme_AcceptsMovingDatesInRange(): void
    {
        $settings = $this->schedule(['vesak' => [true, '2027-05-19', '2027-05-23']]);

        $this->assertSame('vesak', activeSeasonalTheme($settings, new DateTimeImmutable('2027-05-21')));
    }

    public function testActiveSeasonalTheme_RejectsMovingDatesFromAnotherYear(): void
    {
        $settings = $this->schedule(['vesak' => [true, '2026-05-01', '2026-05-05']]);

        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2027-05-03')));
    }

    public function testActiveSeasonalTheme_RejectsLegacyDatesOnceScheduleIsSaved(): void
    {
        $settings = $this->schedule([]) + $this->seasonalDates('2026-12-01', '2027-01-06');

        $this->assertSame('', activeSeasonalTheme($settings, new DateTimeImmutable('2026-12-25')));
    }

    public function testSeasonalSchedule_AcceptsLegacyDatesAsYearlyRange(): void
    {
        $schedule = seasonalSchedule($this->seasonalDates('2026-12-10', '2027-01-02'));

        $this->assertSame(['enabled' => true, 'start' => '12-10', 'end' => '01-02'], $schedule['christmas']);
        $this->assertSame(['enabled' => false, 'start' => '12-31', 'end' => '01-07'], $schedule['newyear']);
        $this->assertSame(['enabled' => false, 'start' => '', 'end' => ''], $schedule['vesak']);
    }

    public function testSeasonalScheduleOverlap_AcceptsDefaultSeasons(): void
    {
        $schedule = seasonalSchedule($this->schedule([
            'christmas' => [true, '12-01', '12-30'],
            'newyear'   => [true, '12-31', '01-07'],
            'avurudu'   => [true, '04-10', '04-17'],
            'vesak'     => [true, '2027-05-19', '2027-05-23'],
            'poson'     => [true, '2027-06-17', '2027-06-20'],
            'perahera'  => [true, '2027-07-28', '2027-08-12']
        ]));

        $this->assertNull(seasonalScheduleOverlap($schedule));
    }

    public function testSeasonalScheduleOverlap_RejectsOverlappingYearlyRanges(): void
    {
        $schedule = seasonalSchedule($this->schedule([
            'christmas' => [true, '12-01', '01-06'],
            'newyear'   => [true, '12-31', '01-07']
        ]));

        $this->assertSame(['christmas', 'newyear'], seasonalScheduleOverlap($schedule));
    }

    public function testSeasonalScheduleOverlap_RejectsMovingDatesInsideYearlyRange(): void
    {
        $schedule = seasonalSchedule($this->schedule([
            'avurudu' => [true, '04-10', '04-17'],
            'vesak'   => [true, '2027-04-16', '2027-04-20']
        ]));

        $this->assertSame(['avurudu', 'vesak'], seasonalScheduleOverlap($schedule));
    }

    public function testSeasonalScheduleOverlap_RejectsMovingDatesInsideWrappedRange(): void
    {
        $schedule = seasonalSchedule($this->schedule([
            'newyear' => [true, '12-31', '01-07'],
            'poson'   => [true, '2027-01-05', '2027-01-06']
        ]));

        $this->assertSame(['newyear', 'poson'], seasonalScheduleOverlap($schedule));
    }

    public function testSeasonalScheduleOverlap_AcceptsOverlapWithDisabledTheme(): void
    {
        $schedule = seasonalSchedule($this->schedule([
            'christmas' => [true, '12-01', '01-06'],
            'newyear'   => [false, '12-31', '01-07']
        ]));

        $this->assertNull(seasonalScheduleOverlap($schedule));
    }

    public function testSeasonalDatesMissing_RequiresFutureDatesForEnabledMovingThemes(): void
    {
        $schedule = seasonalSchedule($this->schedule([
            'vesak'    => [true, '', ''],
            'poson'    => [true, '2026-06-10', '2026-06-12'],
            'perahera' => [true, '2027-07-28', '2027-08-12']
        ]));

        $this->assertSame(['vesak', 'poson'], seasonalDatesMissing($schedule, new DateTimeImmutable('2026-12-08')));
    }

    public function testSeasonalDatesMissing_AcceptsDisabledMovingThemes(): void
    {
        $schedule = seasonalSchedule($this->schedule(['vesak' => [false, '', '']]));

        $this->assertSame([], seasonalDatesMissing($schedule, new DateTimeImmutable('2026-12-08')));
    }

    public function testSeasonalGreetingYear_AcceptsYearBeingWelcomed(): void
    {
        $this->assertSame('2027', seasonalGreetingYear(new DateTimeImmutable('2026-12-31')));
        $this->assertSame('2027', seasonalGreetingYear(new DateTimeImmutable('2027-01-07')));
    }

    public function testParseSeasonalMonthDay_RejectsLeapDayAndMalformedValues(): void
    {
        $this->assertSame('12-31', parseSeasonalMonthDay('12-31'));
        $this->assertNull(parseSeasonalMonthDay('02-29'));
        $this->assertNull(parseSeasonalMonthDay('13-01'));
        $this->assertNull(parseSeasonalMonthDay('1-1'));
    }

    private function seasonalDates(string $start, string $end): array
    {
        return ['seasonal_theme' => 'christmas', 'seasonal_period' => 'dates', 'seasonal_start' => $start, 'seasonal_end' => $end];
    }

    /**
     * Builds saved settings for the schedule; themes not listed are saved as switched off with no dates.
     */
    private function schedule(array $entries): array
    {
        $settings = ['seasonal_period' => 'dates'];
        foreach (SEASONAL_THEMES as $theme) {
            [$enabled, $start, $end] = $entries[$theme] ?? [false, '', ''];
            $settings["seasonal_{$theme}_enabled"] = $enabled;
            $settings["seasonal_{$theme}_start"] = $start;
            $settings["seasonal_{$theme}_end"] = $end;
        }

        return $settings;
    }
}
