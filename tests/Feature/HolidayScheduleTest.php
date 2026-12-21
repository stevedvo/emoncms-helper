<?php
	namespace Tests\Feature;

	use App\Models\HolidaySchedule;
	use App\Models\User;
	use Carbon\CarbonImmutable;
	use PHPUnit\Framework\Attributes\DataProvider;
	use Tests\Support\ControlPanelDatabase;
	use Tests\TestCase;

	class HolidayScheduleTest extends TestCase
	{
		use ControlPanelDatabase;

		protected function setUp() : void
		{
			parent::setUp();
			$this->prepareControlPanelDatabase();
		}

		public function test_holiday_schedules_require_sign_in() : void
		{
			$this->get(route('settings.holidays'))->assertRedirect(route('login'));
			$this->post(route('settings.holidays.store'), self::schedule())->assertRedirect(route('login'));
			$this->assertDatabaseCount('holiday_schedules', 0);
		}

		public function test_schedules_can_be_added_edited_and_removed_independently() : void
		{
			$this->actingAs(User::factory()->create());
			$this->get(route('settings'))->assertOk()->assertSee('Holiday Mode');
			$this->get(route('settings.holidays'))->assertOk()->assertSee('No holiday schedules yet.');

			$this->post(route('settings.holidays.store'), self::schedule())->assertRedirect(route('settings.holidays'));
			$early = HolidaySchedule::firstOrFail();
			$this->assertDatabaseHas('holiday_schedules',
			[
				'id'            => $early->id,
				'starts_at'     => '2026-07-06 08:00:00',
				'ends_at'       => '2026-07-09 23:00:00',
				'rad_reduction' => 3,
				'ufh_reduction' => 2,
			]);

			$this->post(route('settings.holidays.store'), self::schedule(
			[
				'starts_at'     => '2026-07-10T00:00',
				'ends_at'       => '2026-07-13T00:00',
				'ufh_reduction' => '',
			]))->assertRedirect(route('settings.holidays'));
			$late = HolidaySchedule::latest('id')->firstOrFail();
			$switch = CarbonImmutable::parse('2026-07-10 00:00', 'Europe/London');
			$this->assertSame(['rad' => 3, 'ufh' => 2], HolidaySchedule::reductionsAt($switch->subSecond()));
			$this->assertSame(['rad' => 3, 'ufh' => null], HolidaySchedule::reductionsAt($switch));
			$this->assertSame(['rad' => null, 'ufh' => null], HolidaySchedule::reductionsAt($switch->addDays(3)));

			$edit = route('settings.holidays.edit', $late);
			$this->get($edit)->assertOk()->assertSee('Edit schedule')->assertSee('value="2026-07-10T00:00"', false);
			$this->put(route('settings.holidays.update', $late), self::schedule(
			[
				'starts_at'     => '2026-07-09T12:00',
				'ends_at'       => '2026-07-13T00:00',
				'rad_reduction' => 5,
				'ufh_reduction' => '',
			]))->assertRedirect(route('settings.holidays'));
			$this->assertSame(['rad' => 5, 'ufh' => 2], HolidaySchedule::reductionsAt($switch->subHour()));
			$this->assertSame(['rad' => 5, 'ufh' => null], HolidaySchedule::reductionsAt($switch));

			$this->delete(route('settings.holidays.destroy', $late))->assertRedirect(route('settings.holidays'));
			$this->get($edit)->assertNotFound();
			$this->assertDatabaseCount('holiday_schedules', 1);
			$this->assertSame($early->id, HolidaySchedule::firstOrFail()->id);
		}

		#[DataProvider('invalidSchedules')]
		public function test_invalid_schedules_are_not_saved(array $overrides, string $field) : void
		{
			$this->actingAs(User::factory()->create());
			$this->post(route('settings.holidays.store'), self::schedule($overrides))->assertSessionHasErrors($field);
			$this->assertDatabaseCount('holiday_schedules', 0);
		}

		public static function invalidSchedules() : array
		{
			return
			[
				'no zones'       => [['rad_reduction' => '', 'ufh_reduction' => ''], 'zones'],
				'negative'       => [['rad_reduction' => -1], 'rad_reduction'],
				'fraction'       => [['ufh_reduction' => 1.5], 'ufh_reduction'],
				'reversed dates' => [['ends_at' => '2026-07-05T09:00'], 'ends_at'],
				'equal dates'    => [['ends_at' => '2026-07-06T09:00'], 'ends_at'],
				'malformed date' => [['starts_at' => 'next week'], 'starts_at'],
				'clocks forward' => [['starts_at' => '2026-03-29T01:30'], 'starts_at'],
			];
		}

		private static function schedule(array $overrides = []) : array
		{
			return $overrides +
			[
				'starts_at'     => '2026-07-06T09:00',
				'ends_at'       => '2026-07-10T00:00',
				'rad_reduction' => '3',
				'ufh_reduction' => '2',
			];
		}
	}
