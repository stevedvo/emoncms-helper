<?php
	namespace App\Http\Controllers;

	use App\Http\Requests\UpdateControlSettingsRequest;
	use App\Http\Requests\UpdateTariffPeriodsRequest;
	use App\Services\ControlSettings;
	use App\Services\SolaXScheduleAutomation;
	use App\Services\TariffPeriods;
	use Carbon\CarbonImmutable;
	use Illuminate\Http\RedirectResponse;
	use Illuminate\Http\Request;

	class SettingsController extends Controller
	{
		public function index(SolaXScheduleAutomation $automation)
		{
			ControlSettings::initialize();
			$values = ControlSettings::values();
			$tariff = TariffPeriods::settings();

			return view('settings',
			[
				'groups'              => collect(ControlSettings::definitions())->groupBy('group', true),
				'values'              => $values,
				'revision'            => ControlSettings::revision($values),
				'tariff'              => $tariff,
				'tariffRevision'      => TariffPeriods::revision($tariff),
				'solaxSchedule'       => $automation->settings(),
				'hotWaterLatestStart' => TariffPeriods::hotWaterLatestDaytimeStart(CarbonImmutable::now())->format('H:i'),
			]);
		}

		public function update(UpdateControlSettingsRequest $request)
		{
			$count = ControlSettings::save($request->parameters(), $request->validated('revision'), $request->user()->id);

			return redirect()->route('settings')->with('status', $count ? $count.' setting'.($count === 1 ? '' : 's').' saved. The controls will use the new values on their next run.' : 'No settings were changed.');
		}

		public function updateTariff(UpdateTariffPeriodsRequest $request)
		{
			TariffPeriods::save($request->periods(), $request->validated('tariff_revision'), $request->user()->id);

			return redirect()->to(route('settings').'#tariff-periods')->with('status', 'Tariff periods saved. The next control calculation will use them.');
		}

		public function updateSolaXSchedule(Request $request, SolaXScheduleAutomation $automation) : RedirectResponse
		{
			$settings = $request->validate(
			[
				'solax.enabled'        => ['required', 'boolean'],
				'solax.afternoonStart' => ['required', 'date_format:H:i'],
				'solax.afternoonEnd'   => ['required', 'date_format:H:i'],
				'solax.earlyStart'     => ['required', 'date_format:H:i'],
				'solax.earlyEnd'       => ['required', 'date_format:H:i'],
			]);

			$settings = $settings['solax'];
			$settings['enabled'] = $request->boolean('solax.enabled');
			$automation->saveSettings($settings);

			return redirect()->to(route('settings').'#solax-schedule')->with('status', 'SolaX charging schedule settings saved.');
		}
	}
