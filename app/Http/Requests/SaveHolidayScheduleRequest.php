<?php
	namespace App\Http\Requests;

	use App\Models\HolidaySchedule;
	use App\Services\TariffPeriods;
	use Carbon\CarbonImmutable;
	use Illuminate\Foundation\Http\FormRequest;
	use Illuminate\Validation\Validator;

	class SaveHolidayScheduleRequest extends FormRequest
	{
		public const DATE_FORMAT = 'Y-m-d\TH:i';

		public function authorize() : bool
		{
			return $this->user() !== null;
		}

		public function rules() : array
		{
			$reduction = ['nullable', 'integer', 'min:0', 'max:'.HolidaySchedule::MAX_REDUCTION];

			return
			[
				'starts_at'     => ['required', 'date_format:'.self::DATE_FORMAT],
				'ends_at'       => ['required', 'date_format:'.self::DATE_FORMAT],
				'rad_reduction' => $reduction,
				'ufh_reduction' => $reduction,
			];
		}

		public function attributes() : array
		{
			return
			[
				'starts_at'     => 'from time',
				'ends_at'       => 'to time',
				'rad_reduction' => 'Rad reduction',
				'ufh_reduction' => 'UFH reduction',
			];
		}

		public function withValidator(Validator $validator) : void
		{
			$validator->after(function(Validator $validator)
			{
				if ($validator->errors()->isNotEmpty())
				{
					return;
				}

				foreach (['starts_at', 'ends_at'] as $field)
				{
					if ($this->localTime($field)->format(self::DATE_FORMAT) !== $this->input($field))
					{
						$validator->errors()->add($field, 'This time is skipped when the clocks change. Choose a valid UK time.');
					}
				}

				if ($validator->errors()->isEmpty() && $this->localTime('ends_at') <= $this->localTime('starts_at'))
				{
					$validator->errors()->add('ends_at', 'The to time must be later than the from time.');
				}

				if ($this->input('rad_reduction') === null && $this->input('ufh_reduction') === null)
				{
					$validator->errors()->add('zones', 'Select a reduction for at least one zone.');
				}
			});
		}

		public function schedule() : array
		{
			return
			[
				'starts_at'     => $this->localTime('starts_at')->utc(),
				'ends_at'       => $this->localTime('ends_at')->utc(),
				'rad_reduction' => $this->validated('rad_reduction'),
				'ufh_reduction' => $this->validated('ufh_reduction'),
			];
		}

		private function localTime(string $field) : CarbonImmutable
		{
			return CarbonImmutable::parse($this->input($field), TariffPeriods::ZONE);
		}
	}
