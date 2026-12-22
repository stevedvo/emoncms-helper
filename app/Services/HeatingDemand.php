<?php
	namespace App\Services;

	class HeatingDemand
	{
		public static function radiatorAdjustments(?float $lowForecast, bool $boost, bool $peak) : array
		{
			$cold = 0;

			if ($lowForecast !== null)
			{
				if ($lowForecast < ControlSettings::get('nibe.dmTargetBoostTemp'))
				{
					$cold = ControlSettings::get('nibe.radColdForecastTempAdjust');
				}
				elseif ($lowForecast < ControlSettings::get('nibe.radCoolForecastTemp'))
				{
					$cold = ControlSettings::get('nibe.radCoolForecastTempAdjust');
				}
			}

			return
			[
				'cold'  => $cold,
				'boost' => $boost ? ControlSettings::get('nibe.radBoostTempAdjust') : 0,
				'peak'  => $peak ? ControlSettings::get('nibe.radPeakTempAdjust') : 0,
			];
		}

		public static function ufhThresholds(bool $boost, bool $peak, int $holidayReduction = 0) : array
		{
			$adjustment = $boost && !$peak ? ControlSettings::get('nibe.ufhBoostTempAdjust') : 0;

			return
			[
				'adjustment'   => $adjustment,
				'on'           => ControlSettings::get('nibe.ufhTempOn') + $adjustment - $holidayReduction,
				'intermittent' => ControlSettings::get('nibe.ufhTempIntermittent') + $adjustment - $holidayReduction,
			];
		}

		// Predict using the live target rules without recording a new radiator decision.
		public static function required(?float $rad, ?float $ufh, ?float $lowForecast, bool $boost, bool $peak, ?bool $previousRadiatorDemand, int $priority, int $radReduction = 0, int $ufhReduction = 0) : ?bool
		{
			$threshold = ControlSettings::get('nibe.loadCompTempOff') + array_sum(self::radiatorAdjustments($lowForecast, $boost, $peak)) - $radReduction;
			$radiators = $rad === null ? null : RadiatorHeatDemand::evaluate($rad, $threshold, $previousRadiatorDemand, $priority);
			$underfloor = $ufh === null ? null : $ufh <= self::ufhThresholds($boost, $peak, $ufhReduction)['intermittent'];

			if ($rad === null && $ufh !== null)
			{
				return $underfloor;
			}

			if ($radiators === true || $underfloor === true)
			{
				return true;
			}

			return $radiators === null || $underfloor === null ? null : false;
		}
	}
