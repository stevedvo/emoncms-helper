<?php
	namespace Tests\Feature;

	use App\APIs\SolaXAPI;
	use App\Mail\SolaXAfternoonReview;
	use App\Mail\SolaXScheduleFailed;
	use App\Models\ActivityLog;
	use App\Models\SolaXChargeSession;
	use App\Models\SolaXScheduleRun;
	use App\Models\User;
	use App\Services\SolaXScheduleAutomation;
	use Carbon\CarbonImmutable;
	use Illuminate\Support\Facades\Mail;
	use Tests\Support\ControlPanelDatabase;
	use Tests\TestCase;

	class SolaXScheduleAutomationTest extends TestCase
	{
		use ControlPanelDatabase;

		private const TOKEN = 'solax-test-csrf';
		private const SETTINGS =
		[
			'enabled'        => true,
			'earlyStart'     => '04:15',
			'earlyEnd'       => '07:10',
		];
		private array $battery = ['batteryTemperature' => 14.5, 'batterySOC' => 10, 'chargeDischargePower' => 0];
		private ?string $reportTime = null;

		protected function setUp() : void
		{
			parent::setUp();
			$this->prepareControlPanelDatabase();
			(require database_path('migrations/2026_12_02_100000_create_solax_schedule_runs_table.php'))->up();
			(require database_path('migrations/2026_12_03_080000_create_solax_afternoon_charging_tables.php'))->up();
			config()->set('app.key', str_repeat('t', 32));
			config()->set('solax.inverterSerial', 'H1E01234567890');
			config()->set('app.admin_email', 'owner@example.test');
			Mail::fake();
			$api = $this->mock(SolaXAPI::class);
			$api->shouldReceive('configured')->andReturn(true);
			$api->shouldReceive('latestBattery')->andReturnUsing(fn () => ['rows' => [$this->battery + ['dataTime' => $this->reportTime ?? CarbonImmutable::now('UTC')->toIso8601String()]]]);
		}

		protected function tearDown() : void
		{
			CarbonImmutable::setTestNow();
			parent::tearDown();
		}

		public function test_saved_settings_apply_at_both_uk_local_switch_times() : void
		{
			$this->withSession(['_token' => self::TOKEN])->postJson('/battery/schedule/pair', ['_token' => self::TOKEN])->assertUnauthorized();
			$this->postJson('/api/solax-schedule/claim')->assertUnauthorized();
			$this->actingAs(User::factory()->create())->withSession(['_token' => self::TOKEN]);
			$token = $this->postJson('/battery/schedule/pair', ['_token' => self::TOKEN])->assertOk()->json('token');
			$headers = ['Authorization' => 'Bearer '.$token];
			$this->at('2026-07-01 07:00 UTC');
			$this->postJson('/api/solax-schedule/claim', [], $headers)->assertNoContent();
			$this->put('/settings/solax-schedule', ['_token' => self::TOKEN, 'solax' => array_replace(self::SETTINGS, ['earlyEnd' => '24:00'])])
				->assertSessionHasErrors('solax.earlyEnd');
			$this->put('/settings/solax-schedule', ['_token' => self::TOKEN, 'solax' => self::SETTINGS])->assertRedirect('/settings#solax-schedule')->assertSessionHasNoErrors();
			$this->get('/settings')->assertOk()->assertSee('value="04:15" required', false);
			$this->at('2026-07-01 06:59 UTC');
			$this->postJson('/api/solax-schedule/claim', [], $headers)->assertNoContent();

			foreach (['07:00' => ['11:45', '16:00'], '16:00' => ['04:15', '07:10']] as $utc => [$start, $end])
			{
				$this->at('2026-07-01 '.$utc.' UTC');
				app(SolaXScheduleAutomation::class)->tick();
				$run = $this->postJson('/api/solax-schedule/claim', [], $headers)->assertOk()
					->assertJson(['startTime' => $start, 'endTime' => $end, 'attempt' => 1, 'serial' => 'H1E01234567890'])->json();
				$this->postJson('/api/solax-schedule/claim', [], $headers)->assertNoContent();
				$result = ['id' => $run['id'], 'attempt' => 1, 'startTime' => $start, 'endTime' => $end];
				$this->postJson('/api/solax-schedule/result', $result, $headers)->assertNoContent();
				$this->postJson('/api/solax-schedule/result', $result, $headers)->assertNoContent();
				$this->assertDatabaseHas('solax_schedule_runs', ['id' => $run['id'], 'status' => 'succeeded']);
			}

			$this->artisan('solax:schedule-tick')->assertSuccessful();
			Mail::assertNothingSent();
			$logs = ActivityLog::where('controller', SolaXScheduleAutomation::class)->orderBy('id')->get();
			$this->assertSame(['claim', 'recordResult', 'claim', 'recordResult'], $logs->pluck('method')->all());
			$this->assertSame(['info', 'info', 'info', 'info'], $logs->pluck('level')->all());
			$this->assertSame('SolaX Window 1 switch scheduled for 1 Jul 2026 17:00 BST (04:15–07:10). Attempt 1 of 5 verified both charge times in SolaX Cloud.', $logs->last()->message);
		}

		public function test_five_attempts_use_five_minute_slots_and_email_once() : void
		{
			$automation = app(SolaXScheduleAutomation::class);
			$automation->saveSettings(self::SETTINGS);
			for ($attempt = 1; $attempt <= 5; $attempt++)
			{
				$minute = ($attempt - 1) * 5;
				$this->at(sprintf('2026-12-02 08:%02d UTC', $minute));
				$automation->tick();
				$run = $automation->claim();
				$this->assertSame($attempt, $run['attempt']);
				$this->assertSame(CarbonImmutable::now()->timestamp + 300, $run['deadline']);
				$automation->recordResult($run['id'], $attempt - 1, ['startTime' => '11:45', 'endTime' => '16:00']);
				$automation->recordResult($run['id'], $attempt, ['startTime' => '11:45', 'error' => 'End time was not confirmed.']);
				$this->at(sprintf('2026-12-02 08:%02d UTC', $minute + 4));
				$this->assertNull($automation->claim());
				$automation->tick();
				if ($attempt < 5)
				{
					Mail::assertNothingSent();
				}
			}

			$this->at('2026-12-02 08:30 UTC');
			$automation->tick();
			$this->assertNull($automation->claim());
			Mail::assertSentCount(1);
			Mail::assertSent(SolaXScheduleFailed::class, fn($mail) => $mail->hasTo('owner@example.test') && $mail->reason === 'End time was not confirmed.' && str_contains($mail->build()->subject, 'start 11:45'));
			$logs = ActivityLog::where('controller', SolaXScheduleAutomation::class)->orderBy('id')->get();
			$this->assertSame(['info', 'warning', 'info', 'warning', 'info', 'warning', 'info', 'warning', 'info', 'error', 'info'], $logs->pluck('level')->all());
			$this->assertStringContainsString('End time was not confirmed. Next attempt due at 08:05 GMT.', $logs[1]->message);
			$this->assertStringContainsString('Final attempt 5 of 5 failed. End time was not confirmed.', $logs[9]->message);
			$this->assertStringContainsString('Failure email sent to the administrator.', $logs[10]->message);
		}

		public function test_missing_chrome_still_triggers_an_alert_and_never_replays_stale_work() : void
		{
			$automation = app(SolaXScheduleAutomation::class);
			$automation->saveSettings(self::SETTINGS);
			$this->at('2026-12-02 17:00 UTC');
			$automation->tick();
			$this->at('2026-12-02 17:24 UTC');
			$automation->tick();
			Mail::assertNothingSent();
			$this->at('2026-12-02 17:25 UTC');
			$automation->tick();
			$this->assertNull($automation->claim());
			$this->assertSame('failed', SolaXScheduleRun::sole()->status);
			Mail::assertSent(SolaXScheduleFailed::class, fn($mail) => $mail->startTime === '04:15' && str_contains($mail->reason, 'Chrome'));
			$automation->tick();
			$log = ActivityLog::where('controller', SolaXScheduleAutomation::class)->where('level', 'error')->sole();
			$this->assertStringContainsString('Retry window ended without verifying both charge times. Chrome did not claim any attempts.', $log->message);
		}

		public function test_unreported_attempts_are_logged_when_retried_or_expired() : void
		{
			$automation = app(SolaXScheduleAutomation::class);
			$automation->saveSettings(self::SETTINGS);
			$this->at('2026-12-02 17:00 UTC');
			$automation->claim();
			$this->at('2026-12-02 17:05 UTC');
			$automation->claim();
			$this->at('2026-12-02 17:25 UTC');
			$automation->tick();
			$logs = ActivityLog::where('controller', SolaXScheduleAutomation::class)->orderBy('id')->get();
			$this->assertSame(['info', 'warning', 'info', 'error', 'info'], $logs->pluck('level')->all());
			$this->assertStringContainsString('Attempt 1 of 5 returned no result from Chrome.', $logs[1]->message);
			$this->assertStringContainsString('Chrome did not return a result for attempt 2 of 5.', $logs[3]->message);
		}

		public function test_retry_can_finish_a_partially_applied_update_and_disabling_cancels_pending_work() : void
		{
			$automation = app(SolaXScheduleAutomation::class);
			$automation->saveSettings(self::SETTINGS);
			$this->at('2026-12-02 08:00 UTC');
			$automation->tick();
			$first = $automation->claim();
			$automation->recordResult($first['id'], 1, ['startTime' => '11:45', 'endTime' => '07:10']);
			$this->at('2026-12-02 08:05 UTC');
			$retry = $automation->claim();
			$this->assertSame($first['id'], $retry['id']);
			$automation->recordResult($retry['id'], 2, ['startTime' => '11:45', 'endTime' => '16:00']);
			$this->assertSame('succeeded', SolaXScheduleRun::find($retry['id'])->status);

			$this->at('2026-12-02 17:00 UTC');
			$pending = $automation->claim();
			$automation->saveSettings(array_replace(self::SETTINGS, ['enabled' => false]));
			$automation->recordResult($pending['id'], 1, ['error' => 'Failed']);
			$this->at('2026-12-02 17:26 UTC');
			$automation->tick();
			$this->assertSame('cancelled', SolaXScheduleRun::find($pending['id'])->status);
			Mail::assertNothingSent();
		}

		public function test_out_of_range_temperature_alerts_once_without_requesting_a_write() : void
		{
			$automation = app(SolaXScheduleAutomation::class);
			$automation->saveSettings(self::SETTINGS);
			$this->battery['batteryTemperature'] = 9.99;
			$this->at('2026-12-02 08:00 UTC');
			$automation->tick();
			$automation->tick();

			$this->assertNull($automation->claim());
			$this->assertNull(SolaXChargeSession::sole()->scheduled_start_at);
			Mail::assertSentCount(1);
			Mail::assertSent(SolaXAfternoonReview::class, fn($mail) => str_contains($mail->reason, '9.99°C'));
		}

		public function test_missing_invalid_or_stale_temperature_uses_fallback_and_requests_review() : void
		{
			$automation = app(SolaXScheduleAutomation::class);
			$automation->saveSettings(self::SETTINGS);
			foreach ([null, 'invalid', 10] as $index => $value)
			{
				$day = '2026-12-0'.($index + 2);
				$this->at($day.' 08:00 UTC');
				$this->battery['batteryTemperature'] = $value;
				$this->reportTime = $index === 2 ? $day.'T07:44:00Z' : null;
				$automation->tick();
				$task = $automation->claim();
				$this->assertSame('13:00', $task['startTime']);
				$this->assertSame('16:00', $task['endTime']);
				$this->assertNull(SolaXChargeSession::firstWhere('charge_date', $day)->decision_temperature);
				Mail::assertSent(SolaXAfternoonReview::class, fn($mail) => $mail->chargeDate === $day && str_contains($mail->reason, 'fallback'));
			}
		}

		public function test_an_observed_shortfall_changes_the_next_days_schedule() : void
		{
			$automation = app(SolaXScheduleAutomation::class);
			$automation->saveSettings(self::SETTINGS);
			$this->battery = ['batteryTemperature' => 15.8, 'batterySOC' => 63, 'chargeDischargePower' => -250];
			$this->at('2026-12-02 08:00 UTC');
			$automation->tick();
			$task = $automation->claim();
			$this->assertSame('12:30', $task['startTime']);
			$automation->recordResult($task['id'], 1, ['startTime' => '12:30', 'endTime' => '16:00']);
			$this->at('2026-12-02 12:24 UTC');
			$this->battery['batterySOC'] = 8;
			$automation->tick();

			for ($minutes = 0; $minutes <= 210; $minutes += 6)
			{
				$at = CarbonImmutable::parse('2026-12-02 12:30 UTC')->addMinutes($minutes);
				$this->at($at->toIso8601String());
				$this->battery = ['batteryTemperature' => 16.2, 'batterySOC' => 8 + $minutes * 77 / 210, 'chargeDischargePower' => 900];
				$automation->tick();
			}

			$this->at('2026-12-02 16:12 UTC');
			$automation->tick();
			$session = SolaXChargeSession::sole();
			$this->assertTrue($session->schedule_applied);
			$this->assertTrue($session->learning_valid);
			$this->assertFalse($session->interrupted);
			$this->assertSame(15.8, $session->decision_temperature);
			$this->assertSame(63.0, $session->decision_soc);
			$this->assertSame(16.2, $session->actual_start_temperature);
			$this->assertSame(8.0, $session->actual_start_soc);
			$this->assertSame(85.0, $session->end_soc);
			$this->assertNull($session->target_reached_at);
			$this->assertDatabaseHas('solax_charge_recommendations', ['temperature' => 15, 'minutes' => 285, 'valid_observations' => 1]);

			$this->at('2026-12-03 08:00 UTC');
			$this->battery['batteryTemperature'] = 15.9;
			$automation->tick();
			$this->assertSame('11:15', $automation->claim()['startTime']);

			$this->at('2027-02-01 08:00 UTC');
			$automation->tick();
			$this->assertSame('12:30', $automation->claim()['startTime']);
		}

		private function at(string $datetime) : void
		{
			CarbonImmutable::setTestNow(CarbonImmutable::parse($datetime));
		}
	}
