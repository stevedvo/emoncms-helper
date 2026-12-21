<?php

namespace Tests\Feature;

use App\APIs\HomeAssistantAPI;
use App\Http\Controllers\HomeAssistantController;
use App\Http\Controllers\NibeController;
use App\Models\ActivityLog;
use App\Models\HolidaySchedule;
use App\Models\NibeFeedItem;
use App\Models\Setting;
use App\Services\RadiatorHeatDemand;
use App\Services\HeatingBoostSchedule;
use App\Services\TariffPeriods;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RadiatorHeatDemandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Use an isolated database; never migrate or query the installation's database.
        config()->set('database.default', 'radiator_control_testing');
        config()->set('database.connections.radiator_control_testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        config()->set('nibe.dmOverride', true);
        config()->set('nibe.loadCompensationOn', true);
        config()->set('nibe.allowBoosts', true);
        config()->set('nibe.loadCompTempOff', 21.5);
        config()->set('nibe.loadCompTempIntermittent', 21);
        config()->set('nibe.loadCompTempOn', 20);
        config()->set('nibe.loadCompTempLevel1', 19);
        config()->set('nibe.dmTargetBoostTemp', 3);
        config()->set('nibe.runLevel1Temp', 12);
        config()->set('nibe.coolingStartTemp', 24);
        config()->set('weather.useForecast', false);
        config()->set('hive.targetOnTemp', 30);
        config()->set('hive.targetOffTemp', 16);
        config()->set('hive.radiatorHysteresis', 0.5);
        config()->set('hive.radiatorDemandMaxAgeMinutes', 10);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-18 02:00:00 UTC'));

        (require database_path('migrations/2026_12_20_000000_create_holiday_schedules_table.php'))->up();
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->string('key');
            $table->text('value');
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->string('controller');
            $table->string('method');
            $table->string('level');
            $table->text('message');
        });
        Schema::create('nibe_feed_items', function (Blueprint $table) {
            $table->id();
            $table->timestamps();
            $table->integer('parameterId');
            $table->bigInteger('timestamp');
            $table->decimal('rawValue');
            $table->integer('syncAttempts');
            $table->string('syncStatus');
        });
        Schema::create('emon_feed_maps', function (Blueprint $table) {
            $table->integer('localFeedId');
            $table->string('localName');
        });
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_holiday_reductions_follow_each_zones_schedule_in_live_heating(): void
    {
        $now = CarbonImmutable::now();
        HolidaySchedule::create(
        [
            'starts_at'     => $now->addMinutes(5),
            'ends_at'       => $now->addMinutes(15),
            'rad_reduction' => 3,
        ]);
        HolidaySchedule::create(
        [
            'starts_at'     => $now->addMinutes(10),
            'ends_at'       => $now->addMinutes(20),
            'ufh_reduction' => 2,
        ]);

        ControlledNibeController::prepare(21.4, 19.5);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertTrue(RadiatorHeatDemand::current());

        CarbonImmutable::setTestNow($now->addMinutes(5));
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());

        CarbonImmutable::setTestNow($now->addMinutes(10));
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        ControlledNibeController::prepare(21.4, 17.5);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(10, 10, 10));

        CarbonImmutable::setTestNow($now->addMinutes(15));
        ControlledNibeController::prepare(21.4, 19.5);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertTrue(RadiatorHeatDemand::current());
    }

    #[DataProvider('zoneScenarios')]
    public function test_room_demand_controls_hive_independently_of_overall_mode(
        float $rad, float $ufh, int $priority, bool $boost, bool $peak,
        ?float $forecast, string $expectedMode, bool $expectedDemand, int $expectedTarget
    ): void {
        if ($forecast !== null) {
            $this->setForecast($forecast);
        }
        ControlledNibeController::prepare($rad, $ufh, $boost, $peak);

        $this->assertSame($expectedMode, ControlledNibeController::calculateHeatingMode($priority, 10, 10));
        $this->assertSame($expectedDemand, RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, $expectedTarget);
        $this->assertSame(0, ActivityLog::where('level', 'error')->count());
    }

    public static function zoneScenarios(): array
    {
        return [
            'UFH only, intermittent' => [22, 19.8, 10, false, false, null, 'intermittent', false, 16],
            'UFH only, on' => [22, 19.4, 10, false, false, null, 'on', false, 16],
            'UFH exactly 20' => [22, 20, 10, false, false, null, 'intermittent', false, 16],
            'UFH exactly 19.5' => [22, 19.5, 10, false, false, null, 'on', false, 16],
            'already heating must not create Rad demand' => [22, 19.8, 30, false, false, null, 'intermittent', false, 16],
            'both zones' => [20.5, 19.8, 10, false, false, null, 'on', true, 30],
            'Rad only' => [20.5, 20.5, 10, false, false, null, 'on', true, 30],
            'Rad exactly off threshold' => [21.5, 20.5, 10, false, false, null, 'intermittent', true, 30],
            'Rad above off threshold' => [21.6, 20.5, 10, false, false, null, 'off', false, 16],
            'UFH boost must not create Rad demand' => [24, 19.8, 10, true, false, null, 'boost', false, 16],
            'boost adjusted Rad threshold with UFH preheat' => [22.4, 20.5, 10, true, false, null, 'on', true, 30],
            'peak adjusted Rad threshold' => [20, 19.8, 10, false, true, null, 'intermittent', false, 16],
            'peak threshold equality' => [19.5, 20.5, 10, false, true, null, 'intermittent', true, 30],
            'warm forecast keeps radiator demand' => [21, 19.8, 10, false, false, 14, 'on', true, 30],
            'warm forecast keeps base threshold equality' => [21.5, 20.5, 10, false, false, 14, 'intermittent', true, 30],
            'cold forecast threshold equality' => [23.5, 20.5, 10, false, false, 2, 'intermittent', true, 30],
            'cold forecast must not restart satisfied zones in peak' => [22, 20.5, 10, false, true, 2, 'off', false, 16],
            'cold forecast must not prevent peak wind-down'           => [22, 20.5, 30, false, true, 2, 'off', false, 16],
        ];
    }

    public function test_defrost_cap_and_cooling_do_not_change_the_radiator_demand_decision(): void
    {
        ControlledNibeController::prepare(18, 19.4, false, false, true);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertTrue(RadiatorHeatDemand::current());

        ControlledNibeController::prepare(25, 20.5);
        $this->assertSame('cooling', ControlledNibeController::calculateHeatingMode(60, 25, 25));
        $this->assertFalse(RadiatorHeatDemand::current());
        $this->assertHiveTarget(60, 30);
    }

    public function test_radiators_can_join_and_leave_a_running_ufh_heating_cycle(): void
    {
        foreach ([[22, 16, 'intermittent'], [21.5, 16, 'intermittent'], [21, 30, 'on'], [21.6, 30, 'intermittent'], [22, 16, 'intermittent']] as [$rad, $target, $mode]) {
            ControlledNibeController::prepare($rad, 19.8);
            $this->assertSame($mode, ControlledNibeController::calculateHeatingMode(30, 10, 10));
            $this->assertHiveTarget(30, $target);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        }
    }

    public function test_radiator_boost_hold_survives_the_0520_cutoff_without_promoting_the_mode() : void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 04:00:00', TariffPeriods::ZONE));
        $this->setForecast(10);
        Setting::create(['key' => 'agile_schedule', 'value' => json_encode(['cosy' => TariffPeriods::nextCosyWindows(CarbonImmutable::now(), true)])]);
        ScheduledBoostNibeController::prepare(22.2, 21.2);
        $this->assertSame('intermittent', ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertHiveTarget(30, 30);

        // Run through the early boost finish at 05:20 with the normal five-minute cadence.
        for ($minute = 5; $minute <= 175; $minute += 5)
        {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 04:00:00', TariffPeriods::ZONE)->addMinutes($minute));
            ScheduledBoostNibeController::prepare(24, 21.2);
            $this->assertSame('intermittent', ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10));
            $this->assertFalse(RadiatorHeatDemand::previous());
            $this->assertTrue(RadiatorHeatDemand::current());
            $this->assertHiveTarget(30, 30);
        }

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 06:59:59', TariffPeriods::ZONE));
        $this->assertHiveTarget(30, 30);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 07:00:00', TariffPeriods::ZONE));
        $this->assertHiveTarget(30, 16);
        $this->assertSame(1, ActivityLog::where('message', 'like', 'Radiator boost hold active until%')->count());
    }

    public function test_ufh_only_boost_does_not_latch_radiators_but_they_can_join_later() : void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 04:00:00', TariffPeriods::ZONE));
        $this->setForecast(10);
        Setting::create(['key' => 'agile_schedule', 'value' => json_encode(['cosy' => TariffPeriods::nextCosyWindows(CarbonImmutable::now(), true)])]);
        ScheduledBoostNibeController::prepare(26, 19.8);
        $this->assertSame('boost', ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertHiveTarget(30, 16);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        ScheduledBoostNibeController::prepare(21.5, 19.8);
        ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10);
        $this->assertHiveTarget(30, 30);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        ScheduledBoostNibeController::prepare(26, 21.2);
        $this->assertSame('intermittent', ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertHiveTarget(30, 30);
        $this->assertFalse(RadiatorHeatDemand::previous());
        $this->assertHiveTarget(20, 16);
        $this->assertHiveTarget(10, 16);
        $this->assertHiveTarget(30, 30);
    }

    public function test_radiator_boost_hold_requires_actual_space_heating_and_is_cancelled_by_peak_or_cooling() : void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 04:00:00', TariffPeriods::ZONE));
        $this->setForecast(10);
        Setting::create(['key' => 'agile_schedule', 'value' => json_encode(['cosy' => TariffPeriods::nextCosyWindows(CarbonImmutable::now(), true)])]);
        ScheduledBoostNibeController::prepare(21.5, 21.2);
        ScheduledBoostNibeController::calculateHeatingMode(10, 10, 10);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        ScheduledBoostNibeController::prepare(26, 21.2);
        ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10);
        $this->assertHiveTarget(30, 16);

        foreach ([false, true] as $cooling)
        {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 04:10:00', TariffPeriods::ZONE));
            ScheduledBoostNibeController::prepare(21.5, 21.2);
            ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10);
            $this->assertTrue(RadiatorHeatDemand::current());
            if (!$cooling)
            {
                CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 16:00:00', TariffPeriods::ZONE));
                RadiatorHeatDemand::record(true, CarbonImmutable::now()->addHour());
            }
            ControlledNibeController::prepare(26, 21.2, false, !$cooling);
            ControlledNibeController::calculateHeatingMode($cooling ? 60 : 30, $cooling ? 25 : 10, $cooling ? 25 : 10);
            $this->assertFalse(RadiatorHeatDemand::current());
            $this->assertNull(json_decode(Setting::firstWhere('key', RadiatorHeatDemand::SETTING_KEY)->value, true)['boostHoldUntil']);
        }
    }

    public function test_hold_deadlines_follow_dated_offers_and_cross_midnight() : void
    {
        $time = CarbonImmutable::parse('2026-10-31 23:00:00', TariffPeriods::ZONE);
        CarbonImmutable::setTestNow($time);
        $settings = TariffPeriods::settings();
        $settings['extra'] =
        [
            ['type' => 'cheap', 'start' => '2026-10-31T23:00', 'end' => '2026-11-01T02:00'],
        ];
        Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($settings)]);
        $deadline = HeatingBoostSchedule::radiatorHoldUntilAt([], 10, 10, $time);
        $this->assertSame('2026-11-01 02:00', $deadline->setTimezone(TariffPeriods::ZONE)->format('Y-m-d H:i'));
        RadiatorHeatDemand::record(true, $deadline);
        CarbonImmutable::setTestNow($time->addMinutes(5));
        RadiatorHeatDemand::record(false);
        $this->assertTrue(RadiatorHeatDemand::current());
        $this->assertFalse(RadiatorHeatDemand::previous());

        $settings['extra'][] = ['type' => 'peak', 'start' => '2026-10-31T23:05', 'end' => '2026-11-01T00:00'];
        Setting::where('key', TariffPeriods::KEY)->update(['value' => json_encode($settings)]);
        $this->assertFalse(RadiatorHeatDemand::current());
        $this->assertNull(HeatingBoostSchedule::radiatorHoldUntilAt([], 10, 10, CarbonImmutable::now()));
    }

    public function test_stale_unknown_and_cancelled_decisions_do_not_reuse_a_boost_hold() : void
    {
        RadiatorHeatDemand::record(true, CarbonImmutable::now()->addHour());
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
        RadiatorHeatDemand::record(false);
        $this->assertFalse(RadiatorHeatDemand::current());

        foreach ([null, false] as $required)
        {
            RadiatorHeatDemand::record(true, CarbonImmutable::now()->addHour());
            RadiatorHeatDemand::record($required, null, true);
            $this->assertNull(json_decode(Setting::firstWhere('key', RadiatorHeatDemand::SETTING_KEY)->value, true)['boostHoldUntil']);
        }

        RadiatorHeatDemand::record(true, CarbonImmutable::now()->addHour());
        RadiatorHeatDemand::record(null);
        $this->assertNull(json_decode(Setting::firstWhere('key', RadiatorHeatDemand::SETTING_KEY)->value, true)['boostHoldUntil']);
    }

    public function test_a_dated_offer_holds_through_its_early_finish_inside_the_daily_peak() : void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 16:30:00', TariffPeriods::ZONE));
        $settings = TariffPeriods::settings();
        $settings['extra'] = [['type' => 'cheap', 'start' => '2026-10-31T16:30', 'end' => '2026-10-31T18:30']];
        Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($settings)]);
        ScheduledBoostNibeController::prepare(21.5, 21.2);
        ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10);
        $this->assertHiveTarget(30, 30);

        for ($minute = 5; $minute <= 120; $minute += 5)
        {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 16:30:00', TariffPeriods::ZONE)->addMinutes($minute));
            ScheduledBoostNibeController::prepare(26, 21.2);
            ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10);
            $this->assertHiveTarget(30, $minute < 120 ? 30 : 16);
        }
    }

    public function test_hold_deadlines_support_legacy_schedules_and_preserve_saved_actual_ends_after_offset_edits() : void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 04:30:00', TariffPeriods::ZONE));
        config()->set('weather.useForecast', true);
        $schedule = ['cosy' => [['start' => CarbonImmutable::now()->subHour()->timestamp, 'end' => CarbonImmutable::now()->addMinutes(50)->timestamp]]];
        $this->assertSame('07:00', HeatingBoostSchedule::radiatorHoldUntilAt($schedule, 10, 10, CarbonImmutable::now())->setTimezone(TariffPeriods::ZONE)->format('H:i'));
        $schedule['cosy'][0]['tariff_end'] = CarbonImmutable::parse('2026-10-31 07:00:00', TariffPeriods::ZONE)->timestamp;
        config()->set('octopus.offsetToOff', 0);
        $this->assertSame('07:00', HeatingBoostSchedule::radiatorHoldUntilAt($schedule, 10, 10, CarbonImmutable::now())->setTimezone(TariffPeriods::ZONE)->format('H:i'));
    }

    public function test_peak_adjusted_radiator_demand_holds_its_state_between_both_boundaries() : void
    {
        foreach ([[19.6, false], [19.5, false], [19.1, false], [19, true], [19.5, true], [19.6, true], [19.9, true], [20, false], [19.6, false]] as [$rad, $required])
        {
            ControlledNibeController::prepare($rad, 19.8, false, true);
            ControlledNibeController::calculateHeatingMode(30, 10, 10);
            $this->assertSame($required, RadiatorHeatDemand::current(), 'Radiator temperature '.$rad);
            $this->assertHiveTarget(30, $required ? 30 : 16);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        }

        $message = ActivityLog::where('controller', RadiatorHeatDemand::class)->where('method', 'calculate')->latest('id')->first()->message;
        $this->assertStringContainsString('adjusted threshold 19.5; hysteresis +/-0.5; on at 19; off at 20', $message);
        $this->assertStringContainsString('previous false; required false', $message);
    }

    public function test_hysteresis_follows_changes_to_the_adjusted_radiator_threshold() : void
    {
        ControlledNibeController::prepare(21.2, 19.8);
        ControlledNibeController::calculateHeatingMode(30, 10, 10);
        $this->assertTrue(RadiatorHeatDemand::current());

        ControlledNibeController::prepare(21.2, 19.8, false, true);
        ControlledNibeController::calculateHeatingMode(30, 10, 10);
        $this->assertFalse(RadiatorHeatDemand::current());

        ControlledNibeController::prepare(21.2, 19.8, true);
        ControlledNibeController::calculateHeatingMode(30, 10, 10);
        $this->assertTrue(RadiatorHeatDemand::current());
    }

    public function test_real_peak_window_keeps_the_radiator_target_until_1600() : void
    {
        config()->set('nibe.loadCompTempOff', 21);
        config()->set('nibe.loadCompTempIntermittent', 20);
        $start = CarbonImmutable::parse('2026-10-22 14:35:00 Europe/London');
        CarbonImmutable::setTestNow($start);
        RadiatorHeatDemand::record(true);

        // Reproduce a warm radiator retaining demand until the actual peak begins.
        foreach (range(0, 85, 5) as $minutes)
        {
            CarbonImmutable::setTestNow($start->addMinutes($minutes));
            ScheduledPeakNibeController::prepare(21.2, 20.5);
            $required = $minutes < 85;
            $this->assertSame($required ? 'intermittent' : 'off', ScheduledPeakNibeController::calculateHeatingMode(30, 10, 10));
            $this->assertSame($required, RadiatorHeatDemand::current());
            $this->assertHiveTarget(30, $required ? 30 : 16);
        }
    }

    public function test_real_peak_window_allows_ufh_preheating_before_1600() : void
    {
        config()->set('nibe.allowBoosts', false);

        foreach ([['14:40:00', 'intermittent'], ['15:59:59', 'intermittent'], ['16:00:00', 'off']] as [$time, $mode])
        {
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-22 '.$time.' Europe/London'));
            ScheduledPeakNibeController::prepare(26, 20.8, true);
            $this->assertSame($mode, ScheduledPeakNibeController::calculateHeatingMode(10, 10, 10));
            $this->assertFalse(RadiatorHeatDemand::current());
            $this->assertHiveTarget(30, 16);
        }
    }

    #[DataProvider('peakWindDownOffsets')]
    public function test_satisfied_zones_wind_down_at_the_adjusted_peak_without_an_extra_lead(int $offset) : void
    {
        config()->set('nibe.peakImportStartOffsetMinutes', $offset);
        config()->set('nibe.dmTargetOff', 30);
        $start = CarbonImmutable::parse('2026-10-22 16:00:00 Europe/London')->addMinutes($offset);

        foreach ([[$start->subMinute(), 'intermittent'], [$start->subSecond(), 'intermittent'], [$start, 'off'], [$start->addMinutes(5), 'off']] as [$time, $expected])
        {
            CarbonImmutable::setTestNow($time);
            ScheduledPeakNibeController::prepare(23, 21.8);
            $mode = ScheduledPeakNibeController::calculateHeatingMode(30, 10, 10);
            $this->assertSame($expected, $mode);
            $this->assertFalse(RadiatorHeatDemand::current());
            if ($mode === 'off')
            {
                $this->assertSame(30, NibeController::calculateTargetDm(30, $mode, 10));
            }
        }

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-22 18:35:01 Europe/London'));
        ScheduledPeakNibeController::prepare(23, 21.8);
        $this->assertSame('intermittent', ScheduledPeakNibeController::calculateHeatingMode(30, 10, 10));
    }

    public static function peakWindDownOffsets() : array
    {
        return [
            'no early adjustment' => [0],
            '45-minute lead'      => [-45],
            '50-minute lead'      => [-50],
            '55-minute lead'      => [-55],
            'later peak controls' => [20],
        ];
    }

    public function test_early_peak_wind_down_keeps_an_active_radiator_hold_until_the_actual_peak() : void
    {
        config()->set('nibe.peakImportStartOffsetMinutes', -45);
        $start = CarbonImmutable::parse('2026-10-31 13:00:00', TariffPeriods::ZONE);
        CarbonImmutable::setTestNow($start);
        $this->setForecast(2);
        Setting::create(['key' => 'agile_schedule', 'value' => json_encode(['cosy' => TariffPeriods::nextCosyWindows($start, true)])]);
        ScheduledBoostNibeController::prepare(21.5, 21.2);
        ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10);
        $this->assertHiveTarget(30, 30);

        // Keep the stored decision fresh at the normal five-minute cadence through the early boost finish.
        for ($minutes = 5; $minutes < 180; $minutes += 5)
        {
            CarbonImmutable::setTestNow($start->addMinutes($minutes));
            ScheduledBoostNibeController::prepare(25, 21.2);
            $mode = ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10);
            $this->assertSame($minutes < 135 ? 'intermittent' : 'off', $mode);
            $this->assertFalse(RadiatorHeatDemand::previous());
            $this->assertHiveTarget(30, 30);
        }

        CarbonImmutable::setTestNow($start->addHours(3));
        $this->assertHiveTarget(30, 16);
        ScheduledBoostNibeController::prepare(25, 21.2);
        $this->assertSame('off', ScheduledBoostNibeController::calculateHeatingMode(30, 10, 10));
        $decision = json_decode(Setting::where('key', RadiatorHeatDemand::SETTING_KEY)->value('value'), true);
        $this->assertNull($decision['boostHoldUntil']);
    }

    public function test_idle_during_early_peak_controls_closes_hive_without_restarting_satisfied_zones() : void
    {
        config()->set('nibe.peakImportStartOffsetMinutes', -45);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-31 15:20:00', TariffPeriods::ZONE));
        $this->setForecast(2);
        RadiatorHeatDemand::record(true, CarbonImmutable::now()->addMinutes(40));
        ScheduledPeakNibeController::prepare(22.5, 21.2);

        $this->assertSame('off', ScheduledPeakNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertHiveTarget(30, 30);
        $this->assertSame('off', ScheduledPeakNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertHiveTarget(10, 16);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        ScheduledPeakNibeController::prepare(22.5, 21.2);
        $this->assertSame('off', ScheduledPeakNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertHiveTarget(10, 16);
    }

    #[DataProvider('demandNearPeak')]
    public function test_peak_wind_down_requires_both_zones_to_be_satisfied(float $rad, ?float $ufh, bool $boost, string $mode) : void
    {
        config()->set('nibe.peakImportStartOffsetMinutes', -45);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-22 15:30:00 Europe/London'));
        ScheduledPeakNibeController::prepare($rad, $ufh, $boost);
        $this->assertSame($mode, ScheduledPeakNibeController::calculateHeatingMode(30, 10, 10));
    }

    public static function demandNearPeak() : array
    {
        return [
            'both zones satisfied'       => [24, 22, false, 'off'],
            'radiator calling'           => [18.5, 22, false, 'on'],
            'UFH calling'                => [24, 20, false, 'intermittent'],
            'UFH needs more heat'        => [24, 19, false, 'boost'],
            'UFH preheat suppressed'     => [24, 20.8, true, 'off'],
            'UFH reading missing'        => [24, null, false, 'intermittent'],
        ];
    }

    public function test_idle_radiator_mode_and_valve_demand_use_the_adjusted_threshold_without_hysteresis() : void
    {
        RadiatorHeatDemand::record(false);
        foreach ([[21.6, 'off', false], [21.5, 'intermittent', true], [21, 'on', true], [21.6, 'off', false], [22, 'off', false]] as [$rad, $mode, $required])
        {
            ControlledNibeController::prepare($rad, 20.5);
            $this->assertSame($mode, ControlledNibeController::calculateHeatingMode(10, 10, 10));
            $this->assertSame($required, RadiatorHeatDemand::current());
        }
    }

    #[DataProvider('priorityHysteresisScenarios')]
    public function test_hysteresis_only_applies_while_priority_is_space_heating(int $priority, bool $previous, float $temperature, string $mode, bool $required) : void
    {
        config()->set('nibe.loadCompTempOff', 20.5);
        config()->set('nibe.loadCompTempIntermittent', 20);
        RadiatorHeatDemand::record($previous);
        ControlledNibeController::prepare($temperature, 22);
        $this->assertSame($mode, ControlledNibeController::calculateHeatingMode($priority, 10, 10));
        $this->assertSame($required, RadiatorHeatDemand::previous());
        $this->assertHiveTarget(30, $required ? 30 : 16);
        $message = ActivityLog::where('controller', RadiatorHeatDemand::class)->where('method', 'calculate')->latest('id')->first()->message;
        $this->assertStringContainsString('; priority '.$priority.';', $message);
        $this->assertStringContainsString('hysteresis +/-'.($priority === 30 ? '0.5' : '0').';', $message);
    }

    public static function priorityHysteresisScenarios() : array
    {
        return
        [
            'idle at threshold starts demand'           => [10, false, 20.5, 'intermittent', true],
            'hot water at threshold starts demand'      => [20, false, 20.5, 'intermittent', true],
            'cooling priority at threshold uses target' => [60, false, 20.5, 'intermittent', true],
            'idle below threshold starts demand'        => [10, false, 20.4, 'intermittent', true],
            'idle above threshold drops old demand'     => [10, true, 20.6, 'off', false],
            'heating retains off at centre'             => [30, false, 20.5, 'intermittent', false],
            'heating retains on above centre'           => [30, true, 20.6, 'intermittent', true],
            'heating closes at upper boundary'          => [30, true, 21.0, 'intermittent', false],
        ];
    }

    public function test_an_idle_threshold_start_then_retains_the_radiator_valve_during_heating() : void
    {
        config()->set('nibe.loadCompTempOff', 20.5);
        config()->set('nibe.loadCompTempIntermittent', 20);
        RadiatorHeatDemand::record(false);

        foreach ([[10, 20.6, 'off', false], [10, 20.5, 'intermittent', true], [30, 20.6, 'intermittent', true], [30, 20.5, 'intermittent', true], [30, 21.0, 'intermittent', false], [10, 20.6, 'off', false], [10, 20.5, 'intermittent', true]] as [$priority, $temperature, $mode, $required])
        {
            ControlledNibeController::prepare($temperature, 22);
            $this->assertSame($mode, ControlledNibeController::calculateHeatingMode($priority, 10, 10));
            $this->assertSame($required, RadiatorHeatDemand::previous());
            $this->assertHiveTarget($priority, $priority === 30 && $required ? 30 : 16);
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        }
    }

    #[DataProvider('editableRadiatorAdjustments')]
    public function test_live_radiator_adjustments_change_the_heating_mode_and_hive_demand(string $key, float $before, float $after, ?float $forecast, float $temperature, bool $boost, bool $peak) : void
    {
        config()->set('nibe.dmTargetBoostTemp', 0);

        if ($forecast !== null)
        {
            $this->setForecast($forecast);
        }

        $setting = Setting::create(['key' => 'control.'.$key, 'value' => json_encode($before)]);
        ControlledNibeController::prepare($temperature, 26, $boost, $peak);
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());
        $setting->update(['value' => json_encode($after)]);
        ControlledNibeController::prepare($temperature, 26, $boost, $peak);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertTrue(RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, 30);
    }

    public static function editableRadiatorAdjustments() : array
    {
        return
        [
            'boost amount'    => ['nibe.radBoostTempAdjust', 0, 1, null, 22.2, true, false],
            'peak amount'     => ['nibe.radPeakTempAdjust', -2, -0.5, null, 21.0, false, true],
            'cold amount'     => ['nibe.radColdForecastTempAdjust', 0, 1, -1, 22.2, false, false],
            'cool amount'     => ['nibe.radCoolForecastTempAdjust', 0, 1, 2, 22.2, false, false],
            'cool threshold'  => ['nibe.radCoolForecastTemp', 3, 5, 4, 22.2, false, false],
        ];
    }

    public function test_hysteresis_margin_is_live_and_zero_restores_the_original_comparison() : void
    {
        RadiatorHeatDemand::record(false);
        $this->assertFalse(RadiatorHeatDemand::calculate(19.2, 19.5, 30));
        $margin = Setting::create(['key' => 'control.hive.radiatorHysteresis', 'value' => '0.2']);
        $this->assertTrue(RadiatorHeatDemand::calculate(19.2, 19.5, 30));
        RadiatorHeatDemand::record(true);
        $this->assertTrue(RadiatorHeatDemand::calculate(19.6, 19.5, 30));

        $margin->update(['value' => '0']);
        $this->assertFalse(RadiatorHeatDemand::calculate(19.6, 19.5, 30));
        $this->assertTrue(RadiatorHeatDemand::calculate(19.5, 19.5, 30));
        RadiatorHeatDemand::record(false);
        $this->assertTrue(RadiatorHeatDemand::calculate(19.5, 19.5, 30));
    }

    public function test_fractional_hysteresis_boundaries_are_inclusive() : void
    {
        Setting::create(['key' => 'control.hive.radiatorHysteresis', 'value' => '0.1']);
        RadiatorHeatDemand::record(false);
        $this->assertTrue(RadiatorHeatDemand::calculate(19.2, 19.3, 30));
        RadiatorHeatDemand::record(true);
        $this->assertFalse(RadiatorHeatDemand::calculate(19.4, 19.3, 30));
    }

    #[DataProvider('invalidDecisions')]
    public function test_hysteresis_initialises_at_the_original_threshold_without_a_valid_decision(?string $stored) : void
    {
        if ($stored !== null)
        {
            Setting::create(['key' => RadiatorHeatDemand::SETTING_KEY, 'value' => $stored]);
        }

        $this->assertTrue(RadiatorHeatDemand::calculate(19.5, 19.5, 30));
        $this->assertFalse(RadiatorHeatDemand::calculate(19.6, 19.5, 30));
        $this->assertSame(0, ActivityLog::where('level', 'warning')->count());
    }

    public function test_hysteresis_discards_stale_and_future_decisions() : void
    {
        RadiatorHeatDemand::record(false);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(10));
        $this->assertFalse(RadiatorHeatDemand::calculate(19.5, 19.5, 30));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
        $this->assertTrue(RadiatorHeatDemand::calculate(19.5, 19.5, 30));

        RadiatorHeatDemand::record(true);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->subSecond());
        $this->assertFalse(RadiatorHeatDemand::calculate(19.6, 19.5, 30));
    }

    #[DataProvider('roomBoostScenarios')]
    public function test_active_room_compensation_uses_adjusted_targets_without_an_extra_mode_promotion(float $rad, ?float $ufh, string $mode, bool $radiatorDemand) : void
    {
        foreach ([true, false] as $allowBoosts)
        {
            config()->set('nibe.allowBoosts', $allowBoosts);
            ControlledNibeController::prepare($rad, $ufh, true);
            $this->assertSame($mode, ControlledNibeController::calculateHeatingMode(10, 10, 10));
            $this->assertSame($radiatorDemand, RadiatorHeatDemand::current());
            $this->assertHiveTarget(30, $radiatorDemand ? 30 : 16);
        }

        $this->assertSame(0, ActivityLog::where('message', 'like', 'Boost is active:%')->count());
    }

    public static function roomBoostScenarios() : array
    {
        return [
            'radiator intermittent is retained' => [22.4, 21.2, 'intermittent', true],
            'radiator on is retained' => [21.5, 21.2, 'on', true],
            'radiator boost is not promoted to extraBoost' => [20.5, 21.2, 'boost', true],
            'strong radiator demand can still request extraBoost' => [19.5, 21.2, 'extraBoost', true],
            'UFH preheat can request intermittent' => [26, 20.8, 'intermittent', false],
            'UFH preheat can request on' => [26, 20.4, 'on', false],
            'UFH shortfall can still request boost' => [26, 19.9, 'boost', false],
            'warm rooms do not start an idle pump just because it is a boost window' => [26, 21.2, 'off', false],
            'missing UFH alone does not disable radiator compensation' => [26, null, 'off', false],
        ];
    }

    #[DataProvider('fallbackBoostScenarios')]
    public function test_scheduled_promotion_remains_a_fallback_when_room_compensation_is_inactive(bool $enabled, ?float $rad, bool $allowed, bool $boost, ?float $forecast, string $mode, bool $promoted) : void
    {
        config()->set('nibe.loadCompensationOn', $enabled);
        config()->set('nibe.allowBoosts', $allowed);

        if ($forecast !== null)
        {
            $this->setForecast($forecast);
        }

        ControlledNibeController::prepare($rad, $rad === null ? null : 19.8, $boost);
        $this->assertSame($mode, ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $decision = json_decode(Setting::firstWhere('key', RadiatorHeatDemand::SETTING_KEY)->value, true);
        $this->assertNull($decision['required']);
        $this->assertSame($promoted ? 1 : 0, ActivityLog::where('message', 'like', 'Boost is active:%')->count());
        $this->assertHiveTarget(30, 30);
    }

    public static function fallbackBoostScenarios() : array
    {
        return [
            'disabled compensation promotes when allowed'        => [false, 20.5, true, true, null, 'boost', true],
            'both room readings missing promotes when allowed'   => [true, null, true, true, null, 'boost', true],
            'both disabled and missing can promote'              => [false, null, true, true, null, 'boost', true],
            'disabled compensation still needs permission'       => [false, 20.5, false, true, null, 'intermittent', false],
            'missing room readings still need permission'        => [true, null, false, true, null, 'intermittent', false],
            'disabled compensation still needs an active window' => [false, 20.5, true, false, null, 'intermittent', false],
            'missing room readings still need an active window'  => [true, null, true, false, null, 'intermittent', false],
            'warm forecast off can be promoted to intermittent'  => [true, null, true, true, 14, 'intermittent', true],
            'warm forecast off remains off without permission'   => [false, 20.5, false, true, 14, 'off', false],
        ];
    }

    public function test_disallowed_boost_promotion_preserves_existing_room_band_adjustments(): void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(22.4, 21.5, true);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertTrue(RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, 30);
    }

    public function test_room_parameters_change_on_the_next_calculation_without_restarting(): void
    {
        ControlledNibeController::prepare(22, 20.5);
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        Setting::create(['key' => 'control.nibe.loadCompTempOff', 'value' => '22.5']);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertTrue(RadiatorHeatDemand::current());

        ControlledNibeController::prepare(24, 20.5);
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        Setting::create(['key' => 'control.nibe.ufhTempIntermittent', 'value' => '21']);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());
    }

    #[DataProvider('ufhPreheatScenarios')]
    public function test_ufh_preheats_only_outside_peak_and_keeps_its_normal_protection(float $ufh, bool $boost, bool $peak, string $expectedMode) : void
    {
        // Isolate the UFH thresholds from the separate, optional boost mode promotion.
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(26, $ufh, $boost, $peak);
        $this->assertSame($expectedMode, ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, 16);
    }

    public static function ufhPreheatScenarios() : array
    {
        return [
            'normal above protection' => [20.1, false, false, 'off'],
            'normal intermittent boundary' => [20, false, false, 'intermittent'],
            'normal on boundary' => [19.5, false, false, 'on'],
            'preheat above normal threshold' => [20.1, true, false, 'on'],
            'preheat on boundary' => [20.5, true, false, 'on'],
            'preheat intermittent band' => [20.6, true, false, 'intermittent'],
            'preheat intermittent boundary' => [21, true, false, 'intermittent'],
            'preheat sufficiently warm' => [21.1, true, false, 'off'],
            'peak does not preheat' => [20.1, true, true, 'off'],
            'peak keeps early start' => [20, true, true, 'intermittent'],
            'peak keeps continuous protection' => [19.5, true, true, 'on'],
            'peak without boost keeps early start' => [19.8, false, true, 'intermittent'],
        ];
    }

    public function test_ufh_preheat_margin_is_live_and_can_be_disabled() : void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(26, 20.8, true);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $margin = Setting::create(['key' => 'control.nibe.ufhBoostTempAdjust', 'value' => '0']);
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $margin->update(['value' => '2']);
        $this->assertSame('boost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());
    }

    #[DataProvider('ufhBoostScenarios')]
    public function test_ufh_shortfall_requests_at_least_boost_without_creating_radiator_demand(float $ufh, bool $preheat, bool $peak, string $expectedMode) : void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(26, $ufh, $preheat, $peak);
        $this->assertSame($expectedMode, ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, 16);
    }

    public static function ufhBoostScenarios() : array
    {
        return [
            'normal below boost shortfall'                     => [19.1, false, false, 'on'],
            'normal exact shortfall requests boost'            => [19, false, false, 'boost'],
            'normal over boost shortfall'                      => [18.9, false, false, 'boost'],
            'preheat below boost shortfall'                    => [20.1, true, false, 'on'],
            'preheat exact shortfall requests boost'           => [20, true, false, 'boost'],
            'preheat over boost shortfall'                     => [19.9, true, false, 'boost'],
            'peak suppresses the preheat boost threshold'      => [19.9, true, true, 'intermittent'],
            'peak exact normal shortfall'                      => [19, true, true, 'boost'],
            'peak retains boost for a large comfort shortfall' => [18.9, true, true, 'boost'],
            'normal exact extraBoost shortfall'                => [18.5, false, false, 'extraBoost'],
            'normal over extraBoost shortfall'                 => [18.4, false, false, 'extraBoost'],
            'preheat exact extraBoost shortfall'               => [19.5, true, false, 'extraBoost'],
            'preheat over extraBoost shortfall'                => [19.4, true, false, 'extraBoost'],
            'peak keeps extraBoost for severe shortfall'       => [18.4, true, true, 'extraBoost'],
            'large UFH shortfall requests extraBoost'          => [16, false, false, 'extraBoost'],
        ];
    }

    public function test_ufh_boost_shortfall_setting_is_live_and_logged() : void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(26, 19.3);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $shortfall = Setting::create(['key' => 'control.nibe.ufhBoostTempShortfall', 'value' => '0.5']);
        $this->assertSame('boost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $message = ActivityLog::where('message', 'like', 'UFH_temperature shortfall%')->latest('id')->first()->message;
        $this->assertStringContainsString('shortfall 0.7 >= 0.5', $message);
        $this->assertStringContainsString('target 20, temperature 19.3, preheat +0', $message);
        $shortfall->update(['value' => '2']);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(10, 10, 10));
    }

    public function test_fractional_ufh_boost_boundary_uses_the_configured_target_and_margin() : void
    {
        config()->set('nibe.allowBoosts', false);
        Setting::create(['key' => 'control.nibe.ufhTempIntermittent', 'value' => '20.2']);
        Setting::create(['key' => 'control.nibe.ufhBoostTempAdjust', 'value' => '0.3']);
        Setting::create(['key' => 'control.nibe.ufhBoostTempShortfall', 'value' => '1.1']);
        ControlledNibeController::prepare(26, 19.4, true);
        $this->assertSame('boost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        ControlledNibeController::prepare(26, 19.3, true);
        $this->assertSame('boost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
    }

    public function test_ufh_extra_boost_setting_is_live_with_a_missing_radiator_reading() : void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(null, 18.4);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertNull(RadiatorHeatDemand::current());
        $message = ActivityLog::where('message', 'like', 'UFH_temperature extraBoost shortfall%')->latest('id')->first()->message;
        $this->assertStringContainsString('shortfall 1.6 >= 1.5', $message);
        $this->assertStringContainsString('target 20, temperature 18.4, preheat +0', $message);

        $threshold = Setting::create(['key' => 'control.nibe.ufhExtraBoostTempShortfall', 'value' => '1.7']);
        $this->assertSame('boost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $threshold->update(['value' => '1.6']);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertSame(0, ActivityLog::where('message', 'like', 'Boost is active:%')->count());
    }

    public function test_fractional_ufh_extra_boost_boundary_and_later_caps() : void
    {
        Setting::create(['key' => 'control.nibe.ufhTempIntermittent', 'value' => '20.2']);
        Setting::create(['key' => 'control.nibe.ufhBoostTempAdjust', 'value' => '0.3']);
        ControlledNibeController::prepare(null, 19, true);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        ControlledNibeController::prepare(null, 18.9, true);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        ControlledNibeController::prepare(null, 18.9, true, false, true);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(30, 10, 10));
        ControlledNibeController::prepare(null, 18.9, true);
        $this->assertSame('cooling', ControlledNibeController::calculateHeatingMode(60, 25, 25));
    }

    public function test_ufh_boost_preserves_higher_demand_and_obeys_the_defrost_cap() : void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(18, 18.9);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        ControlledNibeController::prepare(26, 18.9, false, false, true);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, 16);
    }

    public function test_ufh_preheat_uses_configured_base_thresholds_and_logs_the_adjustment() : void
    {
        config()->set('nibe.allowBoosts', false);
        Setting::create(['key' => 'control.nibe.ufhTempOn', 'value' => '20']);
        Setting::create(['key' => 'control.nibe.ufhTempIntermittent', 'value' => '20.5']);
        Setting::create(['key' => 'control.nibe.ufhBoostTempAdjust', 'value' => '0.5']);
        ControlledNibeController::prepare(26, 20.7, true);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $message = ActivityLog::where('message', 'like', 'UFH_temperature%')->latest('id')->first()->message;
        $this->assertStringContainsString('UFH_temperature <= 21', $message);
        $this->assertStringContainsString('temperature 20.7, preheat +0.5', $message);
    }

    public function test_forecasts_do_not_shift_the_ufh_thresholds_outside_boost_windows() : void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(26, 19.8, false, true);
        $this->setForecast(14);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());

        Setting::where('key', 'weather_data')->delete();
        $this->setForecast(2);
        ControlledNibeController::prepare(26, 20.1);
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(10, 10, 10));
    }

    public function test_missing_ufh_or_disabled_compensation_skips_preheating() : void
    {
        config()->set('nibe.allowBoosts', false);
        ControlledNibeController::prepare(26, null, true);
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertSame(0, ActivityLog::where('message', 'like', 'UFH_temperature%')->count());

        config()->set('nibe.loadCompensationOn', false);
        ControlledNibeController::prepare(26, 20.1, true);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertSame(0, ActivityLog::where('message', 'like', 'UFH_temperature%')->count());
    }

    public function test_cooling_still_overrides_ufh_preheating() : void
    {
        ControlledNibeController::prepare(26, 19.8, true);
        $this->assertSame('cooling', ControlledNibeController::calculateHeatingMode(60, 25, 25));
        $this->assertFalse(RadiatorHeatDemand::current());
        $this->assertHiveTarget(60, 30);
    }

    public function test_missing_room_data_replaces_a_previous_off_decision_with_unknown(): void
    {
        RadiatorHeatDemand::record(false);
        ControlledNibeController::prepare(null, 19.8);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertNull(RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, 30);
    }

    public function test_disabled_load_compensation_does_not_reuse_an_off_decision(): void
    {
        RadiatorHeatDemand::record(false);
        config()->set('nibe.loadCompensationOn', false);
        ControlledNibeController::prepare(22, 19.8);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertNull(json_decode(Setting::firstWhere('key', RadiatorHeatDemand::SETTING_KEY)->value, true)['required']);
        $this->assertHiveTarget(30, 30);
    }

    public function test_disabling_dm_override_ignores_a_previously_saved_decision(): void
    {
        RadiatorHeatDemand::record(false);
        config()->set('nibe.dmOverride', false);
        $this->assertHiveTarget(30, 30);
    }

    public function test_a_repeated_decision_refreshes_its_calculation_time(): void
    {
        ControlledNibeController::prepare(22, 19.8);
        ControlledNibeController::calculateHeatingMode(30, 10, 10);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
        ControlledNibeController::calculateHeatingMode(30, 10, 10);
        $decision = json_decode(Setting::firstWhere('key', RadiatorHeatDemand::SETTING_KEY)->value, true);
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), $decision['calculatedAt']);
        $this->assertFalse($decision['required']);
    }

    #[DataProvider('invalidDecisions')]
    public function test_invalid_or_missing_decisions_fall_back_and_log_the_reason(?string $stored): void
    {
        if ($stored !== null) {
            Setting::create(['key' => RadiatorHeatDemand::SETTING_KEY, 'value' => $stored]);
        }
        $this->assertHiveTarget(30, 30);
        $this->assertStringContainsString('using priority-based Hive control', ActivityLog::where('level', 'warning')->first()->message);
    }

    public static function invalidDecisions(): array
    {
        return [
            'missing' => [null],
            'invalid JSON' => ['{'],
            'non-object' => ['false'],
            'missing timestamp' => ['{"required":false}'],
            'string timestamp' => ['{"required":false,"calculatedAt":"1792288800"}'],
            'string boolean' => ['{"required":"false","calculatedAt":1792288800}'],
            'unknown demand' => ['{"required":null,"calculatedAt":1792288800}'],
        ];
    }

    public function test_stale_and_future_decisions_fall_back_while_the_age_boundary_is_valid(): void
    {
        RadiatorHeatDemand::record(false);
        $recordedAt = CarbonImmutable::now();
        CarbonImmutable::setTestNow($recordedAt->addMinutes(10));
        $this->assertHiveTarget(30, 16);
        CarbonImmutable::setTestNow($recordedAt->addMinutes(10)->addSecond());
        $this->assertHiveTarget(30, 30);
        CarbonImmutable::setTestNow($recordedAt->subSecond());
        $this->assertHiveTarget(30, 30);
    }

    public function test_the_freshness_limit_and_hive_targets_are_configurable(): void
    {
        config()->set('hive.radiatorDemandMaxAgeMinutes', 15);
        config()->set('hive.targetOffTemp', 15);
        config()->set('hive.targetOnTemp', 28);
        RadiatorHeatDemand::record(false);
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
        $this->assertHiveTarget(30, 15);
        RadiatorHeatDemand::record(true);
        $this->assertHiveTarget(30, 28);
    }

    public function test_hot_water_idle_and_cooling_retain_their_targets_without_a_decision(): void
    {
        $this->assertHiveTarget(20, 16);
        $this->assertHiveTarget(10, 16);
        $this->assertHiveTarget(60, 30);
        $this->assertSame(0, ActivityLog::where('level', 'warning')->count());
    }

    public function test_heat_rad_zone_off_resets_the_baseline_and_clears_a_boost_hold() : void
    {
        RadiatorHeatDemand::record(true, CarbonImmutable::now()->addHour());
        $setting = Setting::create(['key' => 'control.nibe.heatRadZone', 'value' => 'false']);
        ControlledNibeController::prepare(17, 18, true, true);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(30, -5, -5));
        $this->assertFalse(RadiatorHeatDemand::current());
        $decision = json_decode(Setting::where('key', RadiatorHeatDemand::SETTING_KEY)->value('value'), true);
        $this->assertNull($decision['boostHoldUntil']);
        $this->assertSame(1, ActivityLog::where('message', 'like', 'Radiator boost hold active until%')->count());
        $this->assertStringContainsString('Calculated mode "extraBoost" overridden with "intermittent"', ActivityLog::where('message', 'like', 'Heat Rad Zone is off.%')->latest('id')->first()->message);

        ControlledNibeController::prepare(null, null, true, false);
        $this->assertSame('intermittent', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertSame('cooling', ControlledNibeController::calculateHeatingMode(60, 25, 25));

        $setting->update(['value' => 'true']);
        ControlledNibeController::prepare(17, 18);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(30, -5, -5));
        $this->assertTrue(RadiatorHeatDemand::current());
    }

    #[DataProvider('ufhOnlyScenarios')]
    public function test_heat_rad_zone_off_uses_ufh_demand_independently_of_radiator_data(
        ?float $rad, ?float $ufh, bool $boost, bool $peak, bool $defrost, string $expectedMode
    ) : void
    {
        config()->set('nibe.heatRadZone', false);
        config()->set('nibe.ufhTempIntermittent', 20);
        config()->set('nibe.ufhTempOn', 19.5);
        config()->set('nibe.ufhBoostTempAdjust', 1);
        config()->set('nibe.ufhBoostTempShortfall', 1);
        ControlledNibeController::prepare($rad, $ufh, $boost, $peak, $defrost);

        $this->assertSame($expectedMode, ControlledNibeController::calculateHeatingMode(30, 10, 10));
        $this->assertFalse(RadiatorHeatDemand::current());
        $this->assertHiveTarget(30, 16);
    }

    public static function ufhOnlyScenarios() : array
    {
        return [
            'warm UFH switches off despite cold radiators'     => [17, 22, false, false, false, 'off'],
            'exact allow-heating threshold'                    => [17, 20, false, false, false, 'intermittent'],
            'UFH on threshold'                                 => [17, 19.5, false, false, false, 'on'],
            'exact boost shortfall requests boost'             => [17, 19, false, false, false, 'boost'],
            'larger shortfall requests boost'                  => [17, 18.9, false, false, false, 'boost'],
            'cheap window preheats UFH'                        => [17, 20.5, true, false, false, 'on'],
            'peak suppresses preheat'                          => [17, 20.5, true, true, false, 'off'],
            'satisfied preheat target switches off'            => [17, 21.1, true, false, false, 'off'],
            'defrost limit still applies'                      => [17, 18.9, false, false, true, 'on'],
            'missing radiator reading still permits UFH on'    => [null, 19.5, false, false, false, 'on'],
            'missing radiator reading still permits UFH boost' => [null, 18.9, false, false, false, 'boost'],
            'manual UFH can request extraBoost'                => [null, 18.4, false, false, false, 'extraBoost'],
            'exact extraBoost shortfall'                       => [17, 18.5, false, false, false, 'extraBoost'],
            'missing room readings keep baseline'              => [null, null, true, false, false, 'intermittent'],
        ];
    }

    public function test_satisfied_manual_ufh_stays_off_at_idle_or_heating_priority_even_with_a_cold_forecast() : void
    {
        config()->set('nibe.heatRadZone', false);
        config()->set('nibe.loadCompensationOn', false);
        $this->setForecast(-5);

        foreach ([false, true] as $peak)
        {
            foreach ([10, 30] as $priority)
            {
                ControlledNibeController::prepare(17, 22, true, $peak);
                $this->assertSame('off', ControlledNibeController::calculateHeatingMode($priority, -5, -5));
                $this->assertFalse(RadiatorHeatDemand::current());
            }
        }
    }

    public function test_heat_rad_zone_off_repeats_the_off_target_and_resumes_after_reenabling() : void
    {
        config()->set('nibe.heatRadZone', false);
        Setting::create(['key' => 'hiveRadiatorOffTarget', 'value' => '16']);
        $api = Mockery::mock(HomeAssistantAPI::class);
        $api->shouldReceive('adjustHiveThermostat')->twice()->with(16);
        $this->app->instance(HomeAssistantAPI::class, $api);
        HomeAssistantController::adjustHiveThermostat();
        HomeAssistantController::adjustHiveThermostat();

        config()->set('nibe.heatRadZone', true);
        RadiatorHeatDemand::record(true);
        $this->assertHiveTarget(30, 30);
        $this->assertSame(0, ActivityLog::where('level', 'error')->count());
    }

    public function test_heat_rad_zone_off_continues_sending_after_a_failed_off_command() : void
    {
        config()->set('nibe.heatRadZone', false);
        $attempts = 0;
        $api = Mockery::mock(HomeAssistantAPI::class);
        $api->shouldReceive('adjustHiveThermostat')->times(3)->with(16)->andReturnUsing(function() use (&$attempts)
        {
            $attempts++;
            if ($attempts === 1)
            {
                throw new \RuntimeException('Simulated Hive failure.');
            }
        });
        $this->app->instance(HomeAssistantAPI::class, $api);
        HomeAssistantController::adjustHiveThermostat();
        $this->assertNull(Setting::where('key', 'hiveRadiatorOffTarget')->value('value'));
        HomeAssistantController::adjustHiveThermostat();
        HomeAssistantController::adjustHiveThermostat();
        $this->assertSame(3, $attempts);
        $this->assertNull(Setting::where('key', 'hiveRadiatorOffTarget')->value('value'));
    }

    #[DataProvider('ufhFallbackScenarios')]
    public function test_recent_ufh_data_drives_compensation_when_radiator_data_is_missing(float $ufh, bool $boost, bool $peak, int $priority, string $expectedMode) : void
    {
        ControlledNibeController::prepare(null, $ufh, $boost, $peak);
        $this->assertSame($expectedMode, ControlledNibeController::calculateHeatingMode($priority, 10, 10));
        $this->assertSame('true', Setting::firstWhere('key', 'allowLoadCompensation')->value);
        $this->assertNull(RadiatorHeatDemand::current());
        $this->assertSame(0, ActivityLog::where('message', 'like', 'Boost is active:%')->count());
        $this->assertSame(1, ActivityLog::where('message', 'like', 'Radiator temperature unavailable;%')->count());
        $this->assertHiveTarget($priority, $priority === 30 ? 30 : 16);
    }

    public static function ufhFallbackScenarios() : array
    {
        return [
            'warm UFH leaves idle pump off'        => [21.2, false, false, 10, 'off'],
            'allow-heating threshold'              => [20, false, false, 10, 'intermittent'],
            'continuous threshold'                 => [19.5, false, false, 10, 'on'],
            'large shortfall requests boost'       => [18.9, false, false, 10, 'boost'],
            'severe shortfall requests extraBoost' => [18.4, false, false, 10, 'extraBoost'],
            'cheap-window preheat'                 => [20.4, true, false, 10, 'on'],
            'cheap-window shortfall boost'         => [19.9, true, false, 10, 'boost'],
            'cheap-window extraBoost'              => [19.4, true, false, 10, 'extraBoost'],
            'warm UFH cannot start a cheap boost'  => [21.2, true, false, 10, 'off'],
            'peak suppresses preheat'              => [20.8, true, true, 10, 'off'],
            'ordinary cycle preservation remains'  => [21.2, false, false, 30, 'intermittent'],
            'warm UFH permits peak wind-down'      => [21.2, false, true, 30, 'off'],
            'UFH comfort demand survives peak'     => [19.4, false, true, 30, 'on'],
        ];
    }

    public function test_room_availability_recovers_and_expires_without_retaining_a_radiator_hold() : void
    {
        ControlledNibeController::prepare(20.5, 22);
        $this->assertSame('on', ControlledNibeController::calculateHeatingMode(30, 10, 10));
        RadiatorHeatDemand::record(true, CarbonImmutable::now()->addHour());

        ControlledNibeController::prepare(null, 22, false, true);
        $this->setForecast(2);
        $this->assertSame('off', ControlledNibeController::calculateHeatingMode(30, 10, 10));
        $decision = json_decode(Setting::where('key', RadiatorHeatDemand::SETTING_KEY)->value('value'), true);
        $this->assertNull($decision['boostHoldUntil']);
        $this->assertSame('true', Setting::firstWhere('key', 'allowLoadCompensation')->value);

        ControlledNibeController::prepare(null, null);
        ControlledNibeController::calculateHeatingMode(10, 10, 10);
        $this->assertSame('false', Setting::firstWhere('key', 'allowLoadCompensation')->value);

        ControlledNibeController::prepare(20.5, null);
        $this->assertSame('extraBoost', ControlledNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertSame('true', Setting::firstWhere('key', 'allowLoadCompensation')->value);
        $this->assertTrue(RadiatorHeatDemand::current());
    }

    public function test_live_room_lookups_use_the_configured_window_and_ignore_stale_saved_values() : void
    {
        (require database_path('migrations/2023_10_12_122805_create_api_logs_table.php'))->up();
        config()->set('emon.emonHpLocalEndpoint', 'https://emon.example.test');
        config()->set('emon.emonHpLocalReadKey', 'test-key');
        config()->set('nibe.roomTemperatureLookbackMinutes', 30);
        DB::table('emon_feed_maps')->insert([
            ['localFeedId' => 1, 'localName' => 'Rad_temperature'],
            ['localFeedId' => 2, 'localName' => 'UFH_temperature'],
        ]);
        Setting::create(['key' => 'RoomTemperature[Rad_temperature]', 'value' => '18']);
        $responses = new MockHandler([
            new Response(200, [], '[]'),
            new Response(200, [], json_encode([[CarbonImmutable::now()->subMinutes(5)->getTimestamp() * 1000, 19.4]])),
        ]);
        $requests = [];
        $stack = HandlerStack::create($responses);
        $stack->push(Middleware::history($requests));
        $this->app->bind(Client::class, function($app, array $parameters) use ($stack)
        {
            return new Client($parameters['config'] + ['handler' => $stack]);
        });
        LiveRoomNibeController::prepareLiveRooms();

        $this->assertSame('on', LiveRoomNibeController::calculateHeatingMode(10, 10, 10));
        $this->assertSame('true', Setting::firstWhere('key', 'allowLoadCompensation')->value);
        $this->assertNull(RadiatorHeatDemand::current());
        $this->assertSame('18', Setting::firstWhere('key', 'RoomTemperature[Rad_temperature]')->value);
        $this->assertSame('19.4', Setting::firstWhere('key', 'RoomTemperature[UFH_temperature]')->value);
        $this->assertCount(2, $requests);
        foreach ($requests as $request)
        {
            parse_str($request['request']->getUri()->getQuery(), $query);
            $this->assertSame(CarbonImmutable::now()->startOfMinute()->subMinutes(30)->format('Uv'), $query['start']);
            $this->assertSame(CarbonImmutable::now()->startOfMinute()->format('Uv'), $query['end']);
        }
    }

    public function test_a_missing_room_reading_does_not_reuse_a_saved_temperature() : void
    {
        Setting::create(['key' => 'RoomTemperature[Rad_temperature]', 'value' => '18']);
        $this->assertNull(RoomTemperatureProbe::read());
    }

    private function setForecast(float $temperature): void
    {
        config()->set('weather.useForecast', true);
        $rows = [];
        for ($hour = 0; $hour <= 30; $hour++) {
            $rows[] = [
                'datetime' => CarbonImmutable::now()->addHours($hour)->format('c'),
                'temperature' => $temperature,
                'humidity' => 70,
            ];
        }
        Setting::create(['key' => 'weather_data', 'value' => json_encode($rows)]);
    }

    private function assertHiveTarget(int $priority, int $expectedTarget): void
    {
        NibeFeedItem::create([
            'parameterId' => 49994, 'timestamp' => CarbonImmutable::now()->getTimestamp(),
            'rawValue' => $priority, 'syncAttempts' => 0, 'syncStatus' => 'success',
        ]);
        $api = Mockery::mock(HomeAssistantAPI::class);
        $api->shouldReceive('adjustHiveThermostat')->once()->with($expectedTarget);
        $this->app->instance(HomeAssistantAPI::class, $api);
        HomeAssistantController::adjustHiveThermostat();
    }
}

/** Supply sensor/window inputs while exercising the production decision order and persistence. */
class ControlledNibeController extends NibeController
{
    private static bool $boost;
    private static bool $peak;
    private static bool $defrost;

    public static function prepare(?float $rad, ?float $ufh, bool $boost = false, bool $peak = false, bool $defrost = false): void
    {
        foreach (['loadCompensationOn', 'loadCompTempOff', 'loadCompTempIntermittent', 'loadCompTempOn', 'loadCompTempLevel1'] as $property) {
            static::${$property} = null;
        }
        static::initConfig();
        static::$roomTemperature = ['Rad_temperature' => $rad, 'UFH_temperature' => $ufh];
        self::$boost = $boost;
        self::$peak = $peak;
        self::$defrost = $defrost;
    }

    protected static function getRoomTemperature(string $feedName, bool $updateSettings = true): ?float
    {
        return static::$roomTemperature[$feedName];
    }

    public static function isBoostActive(float $outdoorTemp, float $avgOutdoorTemp): bool
    {
        return self::$boost;
    }

    public static function isPeakImport(CarbonInterface $time, int $leadMinutes = 0) : bool
    {
        return self::$peak;
    }

    public static function isReducingDefrosts(): bool
    {
        return self::$defrost;
    }
}

class ScheduledPeakNibeController extends ControlledNibeController
{
    public static function isPeakImport(CarbonInterface $time, int $leadMinutes = 0) : bool
    {
        return NibeController::isPeakImport($time, $leadMinutes);
    }
}

class LiveRoomNibeController extends ControlledNibeController
{
    public static function prepareLiveRooms() : void
    {
        parent::prepare(null, null);
        static::$roomTemperature = null;
    }

    protected static function getRoomTemperature(string $feedName, bool $updateSettings = true) : ?float
    {
        return NibeController::getRoomTemperature($feedName, $updateSettings);
    }
}

class ScheduledBoostNibeController extends ScheduledPeakNibeController
{
    public static function isBoostActive(float $outdoorTemp, float $avgOutdoorTemp) : bool
    {
        return NibeController::isBoostActive($outdoorTemp, $avgOutdoorTemp);
    }
}

class RoomTemperatureProbe extends NibeController
{
    public static function read(): ?float
    {
        static::$roomTemperature = null;
        return parent::getRoomTemperature('Rad_temperature');
    }
}
