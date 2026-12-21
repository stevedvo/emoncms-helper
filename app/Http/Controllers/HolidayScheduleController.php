<?php
	namespace App\Http\Controllers;

	use App\Http\Requests\SaveHolidayScheduleRequest;
	use App\Models\HolidaySchedule;
	use App\Services\TariffPeriods;
	use Carbon\CarbonImmutable;
	use Illuminate\Contracts\View\View;
	use Illuminate\Http\RedirectResponse;

	class HolidayScheduleController extends Controller
	{
		public function index(?HolidaySchedule $holiday = null) : View
		{
			return view('settings.holidays',
			[
				'holiday'   => $holiday?->exists ? $holiday : null,
				'schedules' => HolidaySchedule::orderByDesc('starts_at')->orderByDesc('id')->get(),
				'now'       => CarbonImmutable::now(TariffPeriods::ZONE),
				'timezone'  => TariffPeriods::ZONE,
			]);
		}

		public function store(SaveHolidayScheduleRequest $request) : RedirectResponse
		{
			HolidaySchedule::create($request->schedule());

			return redirect()->route('settings.holidays')->with('status', 'Holiday schedule added.');
		}

		public function update(SaveHolidayScheduleRequest $request, HolidaySchedule $holiday) : RedirectResponse
		{
			$holiday->update($request->schedule());

			return redirect()->route('settings.holidays')->with('status', 'Holiday schedule updated.');
		}

		public function destroy(HolidaySchedule $holiday) : RedirectResponse
		{
			$holiday->delete();

			return redirect()->route('settings.holidays')->with('status', 'Holiday schedule removed.');
		}
	}
