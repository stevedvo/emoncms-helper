<?php
	namespace Tests\Feature;

	use App\APIs\SolaXModbus;
	use App\Models\User;
	use App\Services\SolaXAfternoonCharging;
	use Mockery\MockInterface;
	use PHPUnit\Framework\Attributes\DataProvider;
	use RuntimeException;
	use Tests\TestCase;

	class SolaXChargeScheduleTest extends TestCase
	{
		private const SERIAL = 'H1E01234567890';
		private const TIMES = [4, 0, 7, 0, 0, 0, 0, 0, 13, 0, 16, 0];

		protected function setUp() : void
		{
			parent::setUp();
			config()->set('cache.default', 'array');
			config()->set('session.driver', 'array');
			$this->withSession(['_token' => 'charging-window-test']);
			config()->set('solax',
			[
				'clientId'       => null,
				'clientSecret'   => null,
				'inverterSerial' => self::SERIAL,
				'modbusHost'     => 'inverter.test',
			]);
		}

		public function test_battery_page_loads_both_windows_from_the_device() : void
		{
			$modbus = $this->inverter();
			$this->expectRead($modbus);
			$modbus->shouldNotReceive('writeRegister');
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->get('/battery')->assertOk()
				->assertSee('Save window 1')
				->assertSee('Save window 2')
				->assertSee('name="startTime" value="04:00"', false)
				->assertSee('name="endTime" value="16:00"', false)
				->assertSee('name="maxCapacity" value="80"', false)
				->assertSee('name="maxCapacity" value="95"', false);
		}

		#[DataProvider('windows')]
		public function test_save_writes_only_the_selected_window_and_verifies_it(int $window, int $start, int $end, int $capacity) : void
		{
			$afternoon = $this->mock(SolaXAfternoonCharging::class);
			$afternoon->shouldReceive('markManualOverride')->times($window === 1 ? 1 : 0);
			$modbus = $this->inverter();
			$this->expectRead($modbus);
			$modbus->shouldReceive('writeRegister')->once()->with($start, 0x1E16)->ordered();
			$modbus->shouldReceive('writeRegister')->once()->with($end, 0x0F01)->ordered();
			$modbus->shouldReceive('writeRegister')->once()->with($capacity, 89)->ordered();

			$times = array_replace(self::TIMES, $window === 1 ? [0 => 22, 1 => 30, 2 => 1, 3 => 15] : [8 => 22, 9 => 30, 10 => 1, 11 => 15]);
			$capacities = $window === 1 ? [89, 95] : [80, 89];
			$this->expectRead($modbus, $times, $capacities);
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->put('/battery/charging-windows/'.$window, $this->payload($window))
				->assertRedirect(route('battery').'#charging-windows')
				->assertSessionHas('status', 'Charging window '.$window.' saved and verified on the inverter.');
		}

		public static function windows() : array
		{
			return [[1, 0x26, 0x27, 0xA4], [2, 0x2A, 0x2B, 0xA5]];
		}

		public function test_guest_and_invalid_values_cannot_reach_the_inverter() : void
		{
			$modbus = $this->mock(SolaXModbus::class);
			$modbus->shouldNotReceive('connect');
			$this->put('/battery/charging-windows/1', $this->payload(1))->assertRedirect(route('login'));
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->put('/battery/charging-windows/1', array_replace($this->payload(1), ['startTime' => '24:00', 'maxCapacity' => 101]))
				->assertSessionHasErrorsIn('chargingWindow1', ['startTime', 'maxCapacity']);
			$this->put('/battery/charging-windows/3', $this->payload(1))->assertNotFound();
		}

		public function test_a_stale_window_is_rejected_before_any_write() : void
		{
			$modbus = $this->inverter();
			$this->expectRead($modbus, self::TIMES, [80, 99]);
			$modbus->shouldNotReceive('writeRegister');
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->put('/battery/charging-windows/2', $this->payload(2))
				->assertSessionHasErrorsIn('chargingWindow2', ['save' => 'This charging window changed since you opened the page. Review the current values before saving again.']);
		}

		public function test_the_configured_serial_must_match_before_any_write() : void
		{
			$modbus = $this->inverter('H1E09876543210');
			$modbus->shouldNotReceive('writeRegister');
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->put('/battery/charging-windows/1', $this->payload(1))
				->assertSessionHasErrorsIn('chargingWindow1', ['save' => 'The local inverter serial number does not match SOLAX_INVERTER_SERIAL. Check the Modbus address.']);
		}

		public function test_a_partial_update_surfaces_the_failure_without_claiming_success() : void
		{
			$modbus = $this->inverter();
			$this->expectRead($modbus);
			$modbus->shouldReceive('writeRegister')->once()->with(0x2A, 0x1E16)->ordered();
			$modbus->shouldReceive('writeRegister')->once()->with(0x2B, 0x0F01)->ordered()->andThrow(new RuntimeException('The inverter rejected the write.'));
			$this->actingAs(new User(['name' => 'Home owner']));

			$this->put('/battery/charging-windows/2', $this->payload(2))
				->assertSessionMissing('status')
				->assertSessionHasErrorsIn('chargingWindow2', ['save' => 'Could not confirm the complete update. Review the current inverter settings before trying again. The inverter rejected the write.']);
		}

		private function inverter(string $serial = self::SERIAL) : MockInterface
		{
			$modbus = $this->mock(SolaXModbus::class);
			$modbus->shouldReceive('connect')->once()->ordered();
			$modbus->shouldReceive('readHolding')->once()->with(0, 7)->ordered()->andReturn(array_values(unpack('n*', $serial)));
			$modbus->shouldReceive('close')->once();

			return $modbus;
		}

		private function expectRead(MockInterface $modbus, array $times = self::TIMES, array $capacities = [80, 95]) : void
		{
			$modbus->shouldReceive('readHolding')->once()->with(0x92, 12)->ordered()->andReturn($times);
			$modbus->shouldReceive('readHolding')->once()->with(0x10F, 2)->ordered()->andReturn($capacities);
		}

		private function payload(int $window) : array
		{
			$current = $window === 1 ? '04:00|07:00|80' : '13:00|16:00|95';

			return ['_token' => 'charging-window-test', 'startTime' => '22:30', 'endTime' => '01:15', 'maxCapacity' => '89', 'revision' => hash('sha256', self::SERIAL.'|'.$window.'|'.$current)];
		}
	}
