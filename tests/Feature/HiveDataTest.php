<?php
	namespace Tests\Feature;

	use App\APIs\HomeAssistantAPI;
	use App\Http\Controllers\HiveDataController;
	use App\Models\ActivityLog;
	use App\Models\Setting;
	use App\Models\User;
	use Carbon\CarbonImmutable;
	use Illuminate\Support\Facades\Http;
	use Mockery;
	use PHPUnit\Framework\Attributes\DataProvider;
	use Tests\Support\ControlPanelDatabase;
	use Tests\TestCase;

	class HiveDataTest extends TestCase
	{
		use ControlPanelDatabase;

		protected function setUp() : void
		{
			parent::setUp();
			$this->prepareControlPanelDatabase();
			config()->set('homeAssistant.hiveDataToken', 'private-test-token');
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 12:00:00 UTC'));
			Http::preventStrayRequests();
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldNotReceive('adjustHiveThermostat');
			$this->app->instance(HomeAssistantAPI::class, $api);
		}

		protected function tearDown() : void
		{
			CarbonImmutable::setTestNow();
			parent::tearDown();
		}

		public function test_unconfigured_receiver_does_not_accept_data() : void
		{
			config()->set('homeAssistant.hiveDataToken', null);
			$this->postJson('/api/hive_data', ['message' => 'hello'])->assertStatus(503);
			$this->assertSame(0, Setting::count());
		}

		public function test_receiver_requires_the_header_secret_even_for_signed_in_users() : void
		{
			$this->actingAs(User::factory()->create());
			$this->postJson('/api/hive_data', ['message' => 'hello'])->assertUnauthorized();
			$this->postJson('/api/hive_data?token=private-test-token', ['message' => 'hello'])->assertUnauthorized();
			$this->withToken('incorrect')->postJson('/api/hive_data', ['message' => 'hello'])->assertUnauthorized();
			$this->assertSame(0, Setting::count());
		}

		public function test_hello_payload_is_received_without_changing_heating_state_or_creating_logs() : void
		{
			Setting::create(['key' => 'htgMode', 'value' => 'boost']);
			Setting::create(['key' => 'radiatorHeatDemand', 'value' => 'leave-this-alone']);
			$this->withToken('private-test-token')->postJson('/api/hive_data', ['message' => 'Hello from Home Assistant'])
				->assertOk()->assertJsonPath('message', 'Hive data received.')->assertJsonPath('receivedAt', '2026-11-22T12:00:00+00:00')->assertHeader('Cache-Control', 'no-store, private');
			$snapshot = json_decode(Setting::firstWhere('key', HiveDataController::SETTING_KEY)->value, true);
			$this->assertSame(['message' => 'Hello from Home Assistant'], $snapshot['payload']);
			$this->assertSame('2026-11-22T12:00:00+00:00', $snapshot['receivedAt']);
			$this->assertStringNotContainsString('private-test-token', json_encode($snapshot));
			$this->assertSame('boost', Setting::firstWhere('key', 'htgMode')->value);
			$this->assertSame('leave-this-alone', Setting::firstWhere('key', 'radiatorHeatDemand')->value);
			$this->assertSame(3, Setting::count());
			$this->assertSame(0, ActivityLog::count());
		}

		public function test_original_json_values_and_ha_timestamps_are_preserved() : void
		{
			$body = '{"reading":null,"blank":"","padded":"  unchanged  ","empty":{},"values":[],"whole":20.0,"last_updated":"2026-11-20T10:00:00+00:00"}';
			$this->sendBody($body)->assertOk();
			$snapshot = json_decode(Setting::firstWhere('key', HiveDataController::SETTING_KEY)->value);
			$this->assertNull($snapshot->payload->reading);
			$this->assertSame('', $snapshot->payload->blank);
			$this->assertSame('  unchanged  ', $snapshot->payload->padded);
			$this->assertInstanceOf(\stdClass::class, $snapshot->payload->empty);
			$this->assertSame([], $snapshot->payload->values);
			$this->assertSame(20.0, $snapshot->payload->whole);
			$this->assertSame('2026-11-20T10:00:00+00:00', $snapshot->payload->last_updated);
			$this->assertSame('2026-11-22T12:00:00+00:00', $snapshot->receivedAt);
		}

		public function test_lists_and_empty_objects_can_be_inspected_before_the_schema_is_known() : void
		{
			foreach (['[]', '{}', '[{"temperature":19.5}]'] as $body)
			{
				$this->sendBody($body)->assertOk();
				$snapshot = json_decode(Setting::firstWhere('key', HiveDataController::SETTING_KEY)->value);
				$this->assertEquals(json_decode($body), $snapshot->payload);
			}
			$this->assertSame(1, Setting::where('key', HiveDataController::SETTING_KEY)->count());
		}

		public function test_updates_replace_the_snapshot_and_refresh_receipt_time_without_log_spam() : void
		{
			$this->sendBody('{"temperature":19.5}')->assertOk();
			CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
			$this->sendBody('{"temperature":19.5}')->assertOk();
			$snapshot = json_decode(Setting::firstWhere('key', HiveDataController::SETTING_KEY)->value, true);
			$this->assertSame('2026-11-22T12:01:00+00:00', $snapshot['receivedAt']);
			$this->sendBody('{"temperature":20,"unknown_field":"kept"}')->assertOk();
			$snapshot = json_decode(Setting::firstWhere('key', HiveDataController::SETTING_KEY)->value, true);
			$this->assertSame(['temperature' => 20, 'unknown_field' => 'kept'], $snapshot['payload']);
			$this->assertSame(1, Setting::where('key', HiveDataController::SETTING_KEY)->count());
			$this->assertSame(0, ActivityLog::count());
		}

		#[DataProvider('invalidBodies')]
		public function test_invalid_updates_leave_the_previous_snapshot_untouched(string $body, string $contentType, int $status) : void
		{
			Setting::create(['key' => HiveDataController::SETTING_KEY, 'value' => 'previous snapshot']);
			$this->sendBody($body, $contentType)->assertStatus($status);
			$this->assertSame('previous snapshot', Setting::firstWhere('key', HiveDataController::SETTING_KEY)->value);
			$this->assertSame(0, ActivityLog::count());
		}

		public static function invalidBodies() : array
		{
			return
			[
				'wrong content type' => ['{}', 'text/plain', 415],
				'empty body'         => ['', 'application/json', 422],
				'malformed JSON'     => ['{"reading":', 'application/json', 422],
				'excessive nesting'  => ['{"nested":'.str_repeat('[', 64).'1'.str_repeat(']', 64).'}', 'application/json', 422],
				'null'               => ['null', 'application/json', 422],
				'number'             => ['20', 'application/json', 422],
				'string'             => ['"hello"', 'application/json', 422],
				'boolean'            => ['true', 'application/json', 422],
				'oversized body'     => [json_encode(['text' => str_repeat('x', HiveDataController::MAX_PAYLOAD_BYTES)]), 'application/json', 413],
			];
		}

		public function test_inspection_requires_sign_in_and_handles_the_waiting_state() : void
		{
			$this->get('/settings/hive')->assertRedirect(route('login'));
			$this->actingAs(User::factory()->create());
			$this->get('/settings/hive')->assertOk()->assertSee('No readable Hive update')->assertSee('Hive feedback is active.')->assertDontSee('private-test-token');
			$this->assertSame(0, Setting::count());
		}

		public function test_inspection_escapes_the_payload_and_does_not_expose_the_header_secret() : void
		{
			$this->withToken('private-test-token')->postJson('/api/hive_data', ['message' => '<script>unsafe()</script>'])->assertOk();
			$this->actingAs(User::factory()->create());
			$this->get('/settings/hive')->assertOk()->assertSee('22 Nov 2026 12:00:00 GMT')
				->assertSee('&lt;script&gt;unsafe()&lt;/script&gt;', false)->assertDontSee('<script>unsafe()</script>', false)->assertDontSee('private-test-token');
		}

		public function test_inspection_handles_an_unconfigured_receiver_and_unreadable_saved_data() : void
		{
			$this->actingAs(User::factory()->create());
			config()->set('homeAssistant.hiveDataToken', '');
			Setting::create(['key' => HiveDataController::SETTING_KEY, 'value' => 'broken JSON']);
			$this->get('/settings/hive')->assertOk()->assertSee('The receiver needs its shared secret.')->assertSee('The saved snapshot could not be read.');
		}

		private function sendBody(string $body, string $contentType = 'application/json')
		{
			return $this->call('POST', '/api/hive_data', [], [], [],
			[
				'CONTENT_TYPE'       => $contentType,
				'HTTP_ACCEPT'        => 'application/json',
				'HTTP_AUTHORIZATION' => 'Bearer private-test-token',
			], $body);
		}
	}
