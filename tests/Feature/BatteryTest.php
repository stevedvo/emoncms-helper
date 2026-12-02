<?php
	namespace Tests\Feature;

	use App\Models\User;
	use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
	use Illuminate\Http\Client\Request;
	use Illuminate\Support\Facades\Http;
	use Tests\TestCase;

	class BatteryTest extends TestCase
	{
		private const HOST = 'https://openapi-eu.solaxcloud.com';
		private const TOKEN_URL = self::HOST.'/openapi/auth/oauth/token';
		private const READINGS_URL = self::HOST.'/openapi/v2/device/realtime_data';

		protected function setUp() : void
		{
			parent::setUp();
			config()->set('cache.default', 'array');
			config()->set('solax',
			[
				'clientId'       => 'test-client',
				'clientSecret'   => 'test-secret',
				'inverterSerial' => 'TEST-INVERTER',
				'batterySerial'  => '',
			]);
			Http::preventStrayRequests();
		}

		public function test_guest_and_unconfigured_views_do_not_call_solax() : void
		{
			Http::fake();
			$this->get('/battery')->assertRedirect(route('login'));

			config()->set('solax.clientSecret', null);
			$this->actingAs(new User(['name' => 'Home owner']));
			$this->get('/battery')->assertOk()->assertSee('Connect SolaX Cloud');
			Http::assertNothingSent();
		}

		public function test_certificate_failure_is_shown_without_exposing_transport_details() : void
		{
			Http::fake([
				self::TOKEN_URL => function(Request $request)
				{
					throw new GuzzleRequestException('cURL error 60: private transport details', $request->toPsrRequest(), null, null, ['errno' => 60]);
				},
			]);
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->get('/battery')->assertOk()
				->assertSee('Could not verify the SolaX Cloud certificate')
				->assertDontSee('private transport details')
				->assertDontSee('test-secret');
		}

		public function test_battery_view_keeps_zeroes_and_uses_the_report_time_and_cached_token() : void
		{
			Http::fake([
				self::TOKEN_URL => Http::response(['code' => 0, 'result' => ['access_token' => 'test-token', 'expires_in' => 3600]]),
				self::READINGS_URL.'*' => function(Request $request)
				{
					parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
					$this->assertSame(['snList' => 'TEST-INVERTER', 'deviceType' => $query['deviceType'], 'businessType' => '1', 'requestSnType' => '1'], $query);
					$this->assertSame('GET', $request->method());
					$this->assertTrue($request->hasHeader('Authorization', 'bearer test-token'));
					$row = $query['deviceType'] === '2'
						? ['batterySOC' => 0, 'chargeDischargePower' => '550', 'batteryTemperature' => 12.5, 'batteryVoltage' => null]
						: ['totalActivePower' => 600, 'gridPower' => -1140, 'deviceStatus' => 102];
					$row['dataTime'] = '2026-07-09T12:02:45.000+00:00';

					return Http::response(['code' => 10000, 'result' => [$row]]);
				},
			]);
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->get('/battery')->assertOk()
				->assertSee('0<small>%</small>', false)
				->assertSee('550<small>W</small>', false)
				->assertSee('12.5<small>°C</small>', false)
				->assertSee('Charging')
				->assertSee('Importing')
				->assertSee('Unavailable')
				->assertSee('9 Jul 2026, 13:02:45 BST')
				->assertSee('data-inverter-serial="TEST-INVERTER"', false)
				->assertSee('SolaX Cloud charging windows')
				->assertSee('data-read-charge-windows disabled', false)
				->assertDontSee('test-secret')
				->assertDontSee('test-token');
			Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN_URL
				&& $request->method() === 'POST'
				&& $request['client_id'] === 'test-client'
				&& $request['client_secret'] === 'test-secret'
				&& $request['grant_type'] === 'client_credentials');
			$this->get('/battery')->assertOk();
			Http::assertSentCount(3);

			$this->travel(61)->seconds();
			$this->get('/battery')->assertOk();
			Http::assertSentCount(5);
		}

		public function test_rejected_token_is_refreshed_and_a_battery_error_keeps_inverter_readings_visible() : void
		{
			config()->set('solax.batterySerial', 'TEST-BATTERY');
			Http::fake([
				self::TOKEN_URL => Http::sequence()
					->push(['code' => 0, 'result' => ['access_token' => 'old-token', 'expires_in' => 3600]])
					->push(['code' => 0, 'result' => ['access_token' => 'new-token', 'expires_in' => 3600]]),
				self::READINGS_URL.'?snList=TEST-BATTERY*' => Http::sequence()
					->push(['code' => 10402])
					->push(['code' => 10500, 'message' => 'private upstream details']),
				self::READINGS_URL.'?snList=TEST-INVERTER*' => Http::response(['code' => 10000, 'result' => [['deviceStatus' => 102]]]),
			]);
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->get('/battery')->assertOk()
				->assertSee('SolaX code 10500')
				->assertSee('102<small></small>', false)
				->assertSee('Report time unavailable')
				->assertDontSee('private upstream details');
			Http::assertSentCount(5);
			Http::assertSent(fn (Request $request) => str_contains($request->url(), 'snList=TEST-BATTERY')
				&& $request->hasHeader('Authorization', 'bearer new-token'));
			Http::assertSent(fn (Request $request) => str_contains($request->url(), 'snList=TEST-INVERTER')
				&& $request->hasHeader('Authorization', 'bearer new-token'));
		}
	}
