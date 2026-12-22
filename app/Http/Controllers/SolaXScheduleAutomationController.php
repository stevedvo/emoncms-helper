<?php
	namespace App\Http\Controllers;

	use App\Services\SolaXAfternoonCharging;
	use App\Services\SolaXScheduleAutomation;
	use Carbon\CarbonImmutable;
	use Illuminate\Http\JsonResponse;
	use Illuminate\Http\Request;
	use Illuminate\Http\Response;

	class SolaXScheduleAutomationController extends Controller
	{
		public function pair(SolaXScheduleAutomation $automation) : JsonResponse
		{
			$token = $automation->pairingToken();
			abort_if($token === null, 409, 'Set the SolaX inverter serial before connecting this Chrome profile.');

			return response()->json(['token' => $token])->header('Cache-Control', 'no-store');
		}

		public function claim(Request $request, SolaXScheduleAutomation $automation) : JsonResponse|Response
		{
			$this->authorizeHelper($request, $automation);
			$task = $automation->claim();

			return $task === null ? response()->noContent() : response()->json($task)->header('Cache-Control', 'no-store');
		}

		public function result(Request $request, SolaXScheduleAutomation $automation) : Response
		{
			$this->authorizeHelper($request, $automation);

			$result = $request->validate(
			[
				'id'        => ['required', 'integer', 'min:1'],
				'attempt'   => ['required', 'integer', 'between:1,5'],
				'startTime' => ['nullable', 'date_format:H:i'],
				'endTime'   => ['nullable', 'date_format:H:i'],
				'error'     => ['nullable', 'string', 'max:500'],
			]);

			$automation->recordResult($result['id'], $result['attempt'], $result);

			return response()->noContent();
		}

		public function manualChange(SolaXAfternoonCharging $afternoon) : Response
		{
			$afternoon->markManualOverride(CarbonImmutable::now('Europe/London'));
			return response()->noContent();
		}

		private function authorizeHelper(Request $request, SolaXScheduleAutomation $automation) : void
		{
			$token = $automation->pairingToken();
			abort_unless($token !== null && hash_equals($token, (string)$request->bearerToken()), 401);
		}
	}
