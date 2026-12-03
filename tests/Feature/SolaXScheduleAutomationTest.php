<?php
	namespace Tests\Feature;

	use App\Mail\SolaXScheduleFailed;
	use App\Models\ActivityLog;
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
			'afternoonStart' => '13:10',
			'afternoonEnd'   => '16:05',
			'earlyStart'     => '04:15',
			'earlyEnd'       => '07:10',
		];

		protected function setUp() : void
		{
			parent::setUp();
			$this->prepareControlPanelDatabase();
			(require database_path('migrations/2026_12_02_100000_create_solax_schedule_runs_table.php'))->up();
			config()->set('app.key', str_repeat('t', 32));
			config()->set('solax.inverterSerial', 'H1E01234567890');
			config()->set('app.admin_email', 'owner@example.test');
			Mail::fake();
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
			$this->at('2026-07-01 09:00 UTC');
			$this->postJson('/api/solax-schedule/claim', [], $headers)->assertNoContent();
			$this->put('/settings/solax-schedule', ['_token' => self::TOKEN, 'solax' => array_replace(self::SETTINGS, ['earlyEnd' => '24:00'])])
				->assertSessionHasErrors('solax.earlyEnd');
			$this->put('/settings/solax-schedule', ['_token' => self::TOKEN, 'solax' => self::SETTINGS])->assertRedirect('/settings#solax-schedule')->assertSessionHasNoErrors();
			$this->get('/settings')->assertOk()->assertSee('value="04:15" required', false);
			$this->at('2026-07-01 08:59 UTC');
			$this->postJson('/api/solax-schedule/claim', [], $headers)->assertNoContent();

			foreach (['09:00' => ['13:10', '16:05'], '16:00' => ['04:15', '07:10']] as $utc => [$start, $end])
			{
				$this->at('2026-07-01 '.$utc.' UTC');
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
				$this->at(sprintf('2026-12-02 10:%02d UTC', $minute));
				$run = $automation->claim();
				$this->assertSame($attempt, $run['attempt']);
				$this->assertSame(CarbonImmutable::now()->timestamp + 300, $run['deadline']);
				$automation->recordResult($run['id'], $attempt - 1, ['startTime' => '13:10', 'endTime' => '16:05']);
				$automation->recordResult($run['id'], $attempt, ['startTime' => '13:10', 'error' => 'End time was not confirmed.']);
				$this->at(sprintf('2026-12-02 10:%02d UTC', $minute + 4));
				$this->assertNull($automation->claim());
				$automation->tick();
				if ($attempt < 5)
				{
					Mail::assertNothingSent();
				}
			}

			$this->at('2026-12-02 10:30 UTC');
			$automation->tick();
			$this->assertNull($automation->claim());
			Mail::assertSentCount(1);
			Mail::assertSent(SolaXScheduleFailed::class, fn($mail) => $mail->hasTo('owner@example.test') && $mail->reason === 'End time was not confirmed.');
			$logs = ActivityLog::where('controller', SolaXScheduleAutomation::class)->orderBy('id')->get();
			$this->assertSame(['info', 'warning', 'info', 'warning', 'info', 'warning', 'info', 'warning', 'info', 'error', 'info'], $logs->pluck('level')->all());
			$this->assertStringContainsString('End time was not confirmed. Next attempt due at 10:05 GMT.', $logs[1]->message);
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
			$this->at('2026-12-02 10:00 UTC');
			$first = $automation->claim();
			$automation->recordResult($first['id'], 1, ['startTime' => '13:10', 'endTime' => '07:10']);
			$this->at('2026-12-02 10:05 UTC');
			$retry = $automation->claim();
			$this->assertSame($first['id'], $retry['id']);
			$automation->recordResult($retry['id'], 2, ['startTime' => '13:10', 'endTime' => '16:05']);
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

		private function at(string $datetime) : void
		{
			CarbonImmutable::setTestNow(CarbonImmutable::parse($datetime));
		}
	}
