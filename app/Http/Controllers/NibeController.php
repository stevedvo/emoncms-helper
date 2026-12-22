<?php
	namespace App\Http\Controllers;

	use Exception;
	use Throwable;
	use App\Services\ControlSettings;
	use App\APIs\EmonAPI;
	use App\APIs\NibeAPI;
	use App\Http\Controllers\EmonController;
	use App\Http\Controllers\WeatherController;
	use App\Mail\NibeOffline;
	use App\Models\ActivityLog;
	use App\Models\HolidaySchedule;
	use App\Models\NibeFeedItem;
	use App\Models\NibeParameter;
	use App\Models\Setting;
	use App\Services\RadiatorHeatDemand;
	use App\Services\RoomTemperature;
	use App\Services\HeatingDemand;
	use App\Services\HeatingBoostSchedule;
	use App\Services\HotWaterControl;
	use App\Services\TariffPeriods;
	use Carbon\CarbonImmutable;
	use Carbon\CarbonInterface;
	use Illuminate\Database\Eloquent\Collection;
	use Illuminate\Support\Facades\DB;
	use Illuminate\Support\Facades\Log;
	use Illuminate\Support\Facades\Mail;

	class NibeController extends Controller
	{
		// populate collection with values for outdoor temp, avg outdoor temp, external flow temp, degree-minutes, calculated flow temp, heating curve, heating offset, min. flow line temp., priority, calculated flow temp cooling, cooling offset
		protected const DM_OVERRIDE_PARAMETER_IDS = [40004, 40067, 40071, 40940, 43009, 47007, 47011, 47015, 49994, 44270, 48739];

		protected static $defrostDewpointMin;
		protected static $defrostDewpointMax;
		protected static $defrostEvaporatorMax;
		protected static $loadCompensationOn;
		protected static $loadCompTempOff;
		protected static $loadCompTempOn;
		protected static $loadCompTempIntermittent;
		protected static $loadCompTempLevel1;
		protected static $hotWaterSchedules;
		protected static $hotWaterComfortModes;
		protected static $minRadZoneTemp;
		protected static $roomTemperature;
		protected static $roomTemperatureForecast;

		protected static function initConfig() : void
		{
			static::$defrostDewpointMin       = ControlSettings::get('nibe.defrostDewpointMin');
			static::$defrostDewpointMax       = ControlSettings::get('nibe.defrostDewpointMax');
			static::$defrostEvaporatorMax     = ControlSettings::get('nibe.defrostEvaporatorMax');
			static::$loadCompensationOn       = ControlSettings::get('nibe.loadCompensationOn');
			static::$loadCompTempOff          = ControlSettings::get('nibe.loadCompTempOff');
			static::$loadCompTempIntermittent = ControlSettings::get('nibe.loadCompTempIntermittent');
			static::$loadCompTempOn           = ControlSettings::get('nibe.loadCompTempOn');
			static::$loadCompTempLevel1       = ControlSettings::get('nibe.loadCompTempLevel1');
			static::$minRadZoneTemp           = ControlSettings::get('nibe.minRadZoneTemp');

			static::$hotWaterSchedules        ??=
			[
				'schedule1' =>
				[
					'mon' => [ 'comfortMode' => "47693" ],
					'tue' => [ 'comfortMode' => "47692" ],
					'wed' => [ 'comfortMode' => "47691" ],
					'thu' => [ 'comfortMode' => "47690" ],
					'fri' => [ 'comfortMode' => "47689" ],
					'sat' => [ 'comfortMode' => "47688" ],
					'sun' => [ 'comfortMode' => "47687" ],
				],
				'schedule2' =>
				[
					'mon' => [ 'comfortMode' => "47659" ],
					'tue' => [ 'comfortMode' => "47658" ],
					'wed' => [ 'comfortMode' => "47657" ],
					'thu' => [ 'comfortMode' => "47656" ],
					'fri' => [ 'comfortMode' => "47655" ],
					'sat' => [ 'comfortMode' => "47654" ],
					'sun' => [ 'comfortMode' => "47653" ],
				],
			];

			static::$hotWaterComfortModes     ??=
			[
				'off'     => "-1",
				'economy' => "0",
				'normal'  => "1",
				'luxury'  => "2",
			];
		}

		protected static function getRoomTemperature(string $feedName, bool $updateSettings = true) : ?float
		{
			if (is_null(static::$roomTemperature) || !array_key_exists($feedName, static::$roomTemperature))
			{
				$reading = RoomTemperature::read($feedName);
				static::$roomTemperature[$feedName] = $reading['temperature'] ?? null;

				if ($updateSettings && $feedName === 'Rad_temperature')
				{
					RoomTemperature::recordRadiatorSource($reading);
				}
			}

			if ($updateSettings && !is_null(static::$roomTemperature[$feedName]))
			{
				Setting::updateOrCreate(["key" => "RoomTemperature[".$feedName."]"], ["value" => static::$roomTemperature[$feedName]]);
			}

			return static::$roomTemperature[$feedName];
		}

		protected static function getRoomTemperatureForecast() : ?array
		{
			if (is_null(static::$roomTemperatureForecast))
			{
				static::$roomTemperatureForecast = EmonController::getForecastRoomTemperatureData();
			}

			return static::$roomTemperatureForecast;
		}

		public static function getNibeData() : void
		{
			static::$roomTemperature = null;
			static::$roomTemperatureForecast = null;

			try
			{
				static::initConfig();
				$now = CarbonImmutable::now();
				$nibe = new NibeAPI();

				// $nibe->setParameterData([static::$hotWaterSchedules['schedule2']['tue']['comfortMode'] => static::$hotWaterComfortModes['economy']]);exit;

				$parameterData = collect($nibe->getParameterData())->unique(function(array $item)
				{
					return $item['parameterId'].$item['timestamp'].$item['value'];
				});

				$polledAt = CarbonImmutable::now();

				// Log::info($parameterData);

				$nibeParameters = NibeParameter::all()->keyBy("parameterId");

				$emonPostCollection = new Collection();
				$dmOverrideCollection = new Collection();

				$parameterData->each(function(array $datum, int $key) use ($nibeParameters, $emonPostCollection, $dmOverrideCollection)
				{
					if ($nibeParameters->has($datum['parameterId']))
					{
						try
						{
							$nibeFeedItem = NibeFeedItem::firstOrCreate(
							[
								'parameterId'  => $datum['parameterId'],
								'timestamp'    => CarbonImmutable::parse($datum['timestamp'])->setTimezone("UTC")->format("U"),
							],
							[
								'rawValue'     => $datum['value'],
								'syncAttempts' => 0,
								'syncStatus'   => "pending",
							]);

							if ($nibeFeedItem->wasRecentlyCreated || $nibeFeedItem->syncStatus != "success")
							{
								// exclude "priority" since we are sending this in static::priorityHeartbeat()
								if ($nibeParameters->get($nibeFeedItem->parameterId)->title != "priority")
								{
									$emonPostCollection->put($nibeParameters->get($nibeFeedItem->parameterId)->title, $nibeFeedItem);
								}
							}
						}
						catch (Throwable $e)
						{
							ActivityLog::create(
							[
								'controller' => __CLASS__,
								'method'     => __FUNCTION__,
								'level'      => "error",
								'message'    => $e->getMessage(),
							]);
						}
					}

					if (in_array($datum['parameterId'], static::DM_OVERRIDE_PARAMETER_IDS))
					{
						$dmOverrideCollection->put($datum['parameterId'], $datum['value']);
					}
				});

				if ($emonPostCollection->isEmpty())
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => "No new NIBE data found",
					]);

					static::monitorEmptyNibeCollection();
				}
				else
				{
					Setting::updateOrCreate(['key' => 'nibeEmptyDataCount'], ['value' => 0]);

					static::syncNibeData("local", $emonPostCollection->all());

					// Log::info('$emonPostCollection: '.$emonPostCollection);

					// $emonRemotePostCollection = $emonPostCollection->only(['calculated flow temp.']);
					$emonRemotePostCollection = new Collection();

					if ($emonPostCollection->has('calculated flow temp.'))
					{
						$emonRemotePostCollection->put('calculated flow temp.', $emonPostCollection->get('calculated flow temp.'));
					}

					// Log::info('$emonRemotePostCollection: '.$emonRemotePostCollection);

					if (!$emonRemotePostCollection->isEmpty())
					{
						static::syncNibeData("remote", $emonRemotePostCollection->all());
					}
				}

				// do this when the minute number is a multiple of 5
				// if (true)
				if ($now->format("i") % 5 == 0)
				{
					$receivedParameterIds = $parameterData->pluck('parameterId')->unique()->sort(SORT_NUMERIC)->values();
					$missingDmParameterIds = collect(static::DM_OVERRIDE_PARAMETER_IDS)->diff($dmOverrideCollection->keys())->sort(SORT_NUMERIC)->values();

					if (!$missingDmParameterIds->isEmpty())
					{
						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => 'info',
							'message'    => 'NIBE poll received '.$parameterData->count().' points; parameter IDs ('.$receivedParameterIds->count().'): ['.$receivedParameterIds->implode(', ').']',
						]);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => 'warning',
							'message'    => 'Missing DM override parameter IDs: ['.$missingDmParameterIds->implode(', ').'].',
						]);
					}

					if (ControlSettings::get('nibe.dmOverride') !== false)
					{
						static::dmOverride($dmOverrideCollection);
					}

					if (ControlSettings::get('weather.useForecast') !== false)
					{
						WeatherController::syncForecastWithEmon();
					}

					if (static::$loadCompensationOn !== false)
					{
						static::syncRoomTemperatureForecastWithEmon();
					}

					if (HotWaterControl::handlesControl())
					{
						(new HotWaterControl($nibe))->run($parameterData->all(), fn(CarbonImmutable $time, ?array $window = null) => static::hotWaterHeatingRequired($parameterData->all(), $time, $window), null, $polledAt);
					}
					else
					{
						static::checkHotWaterRequirement($parameterData->firstWhere('parameterId', 40014));
					}
				}
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);
			}
		}

		public static function syncNibeData(string $environment, array $emonPostArray) : void
		{
			$syncSuccess = false;

			foreach ($emonPostArray as $title => $nibeFeedItem)
			{
				try
				{
					if ($title != "priority")
					{
						$syncSuccess = EmonAPI::postInputData($environment, $nibeFeedItem->timestamp, "nibe", json_encode([$title => $nibeFeedItem->rawValue]));
					}
					else
					{
						$priorities =
						[
							'hot water' => 0,
							'heating'   => 0,
							'cooling'   => 0,
						];

						switch ($nibeFeedItem->rawValue)
						{
							case 20:
							{
								$priorities['hot water'] = 1;
							}
							break;

							case 30:
							{
								$priorities['heating'] = 1;
							}
							break;

							case 60:
							{
								$priorities['cooling'] = 1;
							}
							break;

							default:
							break;
						}

						foreach ($priorities as $priority => $value)
						{
							$syncSuccess = EmonAPI::postInputData($environment, $nibeFeedItem->timestamp, "nibe", json_encode([$priority => $value]));
						}
					}
				}
				catch (Throwable $e)
				{
					$syncSuccess = false;

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "error",
						'message'    => $e->getMessage(),
					]);
				}

				if ($nibeFeedItem->isDirty())
				{
					// the only time the NibeFeedItem will be dirty is if it is a 'priority' update and we have adjusted the timestamp
					// but we need to retain the original timestamp because we use it to help determine whether or not the data from MyUplink is new
					$nibeFeedItem->discardChanges();
				}

				if ($environment == "local")
				{
					$nibeFeedItem->syncAttempts++;
					$nibeFeedItem->syncStatus = $syncSuccess ? "success" : "failed";
					$nibeFeedItem->save();
				}
			}
		}

		public static function dmOverride(Collection $dmOverrideCollection) : void
		{
			try
			{
				if (!$dmOverrideCollection->has("40004"))
				{
					throw new Exception("No data for 'outdoor temp.'");
				}

				if (!$dmOverrideCollection->has("40067"))
				{
					throw new Exception("No data for 'avg. outdoor temp.'");
				}

				if (!$dmOverrideCollection->has("40071"))
				{
					throw new Exception("No data for 'external flow temp.'");
				}

				if (!$dmOverrideCollection->has("40940"))
				{
					throw new Exception("No data for 'degree minutes'");
				}

				if (!$dmOverrideCollection->has("43009"))
				{
					throw new Exception("No data for 'calculated flow temp.'");
				}

				if (!$dmOverrideCollection->has("47007"))
				{
					throw new Exception("No data for 'heating curve'");
				}

				if (!$dmOverrideCollection->has("47011"))
				{
					throw new Exception("No data for 'heating offset'");
				}

				if (!$dmOverrideCollection->has("47015"))
				{
					throw new Exception("No data for 'min. flow line temp.'");
				}

				if (!$dmOverrideCollection->has("49994"))
				{
					throw new Exception("No data for 'priority'");
				}

				if (!$dmOverrideCollection->has("44270"))
				{
					throw new Exception("No data for 'calculated flow temp. cooling'");
				}

				if (!$dmOverrideCollection->has("48739"))
				{
					throw new Exception("No data for 'cooling offset'");
				}

				$outdoorTemp            = $dmOverrideCollection->get("40004");
				$avgOutdoorTemp         = $dmOverrideCollection->get("40067");
				$externalFlowTemp       = $dmOverrideCollection->get("40071");
				$degreeMinutes          = $dmOverrideCollection->get("40940");
				$calculatedFlowTempHtg  = $dmOverrideCollection->get("43009");
				$heatingCurveCurrent    = $dmOverrideCollection->get("47007");
				$heatingOffsetCurrent   = $dmOverrideCollection->get("47011");
				$minFlowLineTempCurrent = $dmOverrideCollection->get("47015");
				$priority               = $dmOverrideCollection->get("49994");
				$calculatedFlowTempCool = $dmOverrideCollection->get("44270");
				$coolingOffsetCurrent   = $dmOverrideCollection->get("48739");

				$htgMode = static::calculateHeatingMode($priority, $outdoorTemp, $avgOutdoorTemp);
				$heatingModeOverride = ControlSettings::get('nibe.heatingModeOverride');

				if ($heatingModeOverride !== 'none')
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => 'info',
						'message'    => 'Heating Mode Override active: calculated mode "'.$htgMode.'" replaced with "'.$heatingModeOverride.'".',
					]);

					$htgMode = $heatingModeOverride;
				}
				else
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => '$htgMode: '.$htgMode,
					]);
				}

				$setting = Setting::updateOrCreate(["key" => "htgMode"], ["value" => $htgMode]);

				$calculatedFlowTemp = $htgMode == "cooling" ? $calculatedFlowTempCool : $calculatedFlowTempHtg;
				$minutesToDm = ControlSettings::get('nibe.minutesToDm');
				$offsetFactor = ControlSettings::get('nibe.offsetFactor');
				$useDmRange = (int)$priority === 30 && in_array($htgMode, ['intermittent', 'on', 'boost'], true) && ControlSettings::get('nibe.useSpaceHeatingDmRanges');

				if ($useDmRange && static::isReducingDefrosts())
				{
					$useDmRange = false;

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => 'info',
						'message'    => 'Using a fixed DM target while reducing defrosts.',
					]);
				}

				if ($useDmRange)
				{
					$offsetChange = static::calculateDmRangeOffsetChange($htgMode, $degreeMinutes, $externalFlowTemp, $calculatedFlowTemp, $heatingOffsetCurrent, $minFlowLineTempCurrent, $minutesToDm, $offsetFactor);
				}
				else
				{
					$dmTarget = static::calculateTargetDm($priority, $htgMode, $outdoorTemp);
					$offsetChange = round(($externalFlowTemp - (($dmTarget - $degreeMinutes) / $minutesToDm) - $calculatedFlowTemp) / $offsetFactor);

					if ($offsetChange != 0)
					{
						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => '$offsetChange = round(('.$externalFlowTemp.' - (('.$dmTarget.' - '.$degreeMinutes.') / '.$minutesToDm.') - '.$calculatedFlowTemp.') / '.$offsetFactor.') = round('.($externalFlowTemp - (($dmTarget - $degreeMinutes) / $minutesToDm) - $calculatedFlowTemp) / $offsetFactor.') = '.$offsetChange,
						]);
					}
				}

				// if it's warm enough at the daytime peak for $htgMode to be "off" then set $minOffset to -3
				// night-time temperatures may be low enough to need a little heat so that indoor temps don't drop too far
				// ...however if we're in hot water mode then allow lower $minOffset otherwise DegreeMinutes may drop too much
				// $minOffset = ($htgMode == "off" && $priority <> 20) ? (ControlSettings::get('nibe.cheapMode') !== false ? ControlSettings::get('nibe.offsetMinimum') : -3) : ControlSettings::get('nibe.offsetMinimum');
				// now that we have room-influence control we can just keep this more simple
				$minOffset = ControlSettings::get('nibe.offsetMinimum');
				$maxOffset = ControlSettings::get('nibe.offsetMaximum');

				// set minOffset just for testing
				if (!static::isPeakImport(CarbonImmutable::now()->setTimezone("Europe/London")))
				{
					// $minOffset = 0;
				}

				if ($htgMode == "intermittent" || ControlSettings::get('nibe.cheapMode') !== false)
				{
					// what offset do we need to get the DM to the 'off' value?
					$offsetChangeToOff = round(($externalFlowTemp - ((ControlSettings::get('nibe.dmTargetOff') - $degreeMinutes) / ControlSettings::get('nibe.minutesToDm')) - $calculatedFlowTemp) / ControlSettings::get('nibe.offsetFactor'));
					// Log::info('$offsetChangeToOff: '.$offsetChangeToOff);
					$heatingOffsetNewToOff = min(max($heatingOffsetCurrent + $offsetChangeToOff, $minOffset), $maxOffset);
					// Log::info('$heatingOffsetNewToOff: '.$heatingOffsetNewToOff);

					// what is the maxOffset for current mode?
					$maxOffsetToOff = ControlSettings::get('nibe.cheapMode') !== false ? ControlSettings::get('nibe.cheapModeOffsetMax') : ControlSettings::get('nibe.offsetMaxInt');
					// Log::info('$maxOffsetToOff: '.$maxOffsetToOff);

					if ($heatingOffsetNewToOff > $maxOffsetToOff)
					{
						// to get to 'off' we need a higher maxOffset than the mode value e.g. DM is too high
						// so let's allow a higher maxOffset to reign the DM back in
						$maxOffset = $heatingOffsetNewToOff;
					}
					else
					{
						// otherwise the mode maxOffset is high enough that we could reach the 'off' DM
						// i.e. the upper bound of the offset range is high enough that the compressor will stop but can still come on if need be
						$maxOffset = $maxOffsetToOff;
					}

					// Log::info('$maxOffset: '.$maxOffset);
				}

				$minFlowLineTempMin = 10;

				// if we're on 'intermittent' or 'cheap' mode then set to 10 so that this does not get changed, otherwise 60
				$minFlowLineTempMax = ($htgMode == "intermittent" || ControlSettings::get('nibe.cheapMode') !== false) ? 10 : 60;
				$minFlowLineTempNew = $minFlowLineTempCurrent;

				$parameterData = [];

				if ($htgMode != "cooling")
				{
					if ($offsetChange === null || $offsetChange == 0)
					{
						$preferredOffset = $offsetChange === null ? 0 : $heatingOffsetCurrent;
						$heatingOffsetNew = min(max($preferredOffset, $minOffset), $maxOffset);

						if ($heatingOffsetNew != $heatingOffsetCurrent)
						{
							$parameterData['47011'] = $heatingOffsetNew;
						}
					}
					elseif ($offsetChange > 0)
					{
						if ($htgMode == "intermittent" || ControlSettings::get('nibe.cheapMode') !== false)
						{
							// if we're already at/above the $maxOffset we don't want to keep the compressor running
							// we also don't want to adjust the min flow line temp
							// on intermittent we're happy for the offset to go down but not for it to go back up if it's already high enough
							if ($heatingOffsetCurrent >= $maxOffset)
							{
								// Log::info("not returning here");
								// return;
							}

							$heatingOffsetNew = min(max($heatingOffsetCurrent + $offsetChange, $minOffset), $maxOffset);

							ActivityLog::create(
							[
								'controller' => __CLASS__,
								'method'     => __FUNCTION__,
								'level'      => "info",
								'message'    => '$heatingOffsetNew = min(max('.$heatingOffsetCurrent.' + '.$offsetChange.', '.$minOffset.'), '.$maxOffset.') = min('.max($heatingOffsetCurrent + $offsetChange, $minOffset).', '.$maxOffset.') = '.min(max($heatingOffsetCurrent + $offsetChange, $minOffset), $maxOffset),
							]);

							if ($heatingOffsetNew != $heatingOffsetCurrent)
							{
								$parameterData['47011'] = $heatingOffsetNew;
							}
						}
						else
						{
							if ($heatingOffsetCurrent != $maxOffset)
							{
								$heatingOffsetNew = min(max($heatingOffsetCurrent + $offsetChange, $minOffset), $maxOffset);
								$parameterData['47011'] = $heatingOffsetNew;

								// if this puts the heating offset up to max then prep the min. flow line temp. to be equal to the current calculated flow temperature
								if ($heatingOffsetNew == $maxOffset)
								{
									$parameterData['47015'] = round($calculatedFlowTemp);
								}
							}
							else
							{
								// heating offset is maxed out so let's increase the min. flow line temp. instead if we need to
								$minFlowLineTempNew = min($minFlowLineTempCurrent + ($offsetChange * ControlSettings::get('nibe.offsetFactor')), $minFlowLineTempMax);

								if ($minFlowLineTempNew == $minFlowLineTempCurrent)
								{
									return;
								}

								$parameterData['47015'] = round($minFlowLineTempNew);
							}
						}
					}
					elseif ($offsetChange < 0)
					{
						// we need to decrease the calculated temp, first check if we have set min. flow line temp. above the minimum level
						if ($minFlowLineTempCurrent != $minFlowLineTempMin)
						{
							if ($minFlowLineTempCurrent >= $calculatedFlowTemp)
							{
								// calculated flow temp is being determined by min. flow line temp. so let's drop it a bit
								$minFlowLineTempNew = max($minFlowLineTempCurrent + ($offsetChange * ControlSettings::get('nibe.offsetFactor')), $minFlowLineTempMin);

								if ($minFlowLineTempNew == $minFlowLineTempCurrent)
								{
									return;
								}

								$parameterData['47015'] = round($minFlowLineTempNew);
							}
							else
							{
								// dropping a bit won't make a difference since the calculated flow temperature is being determined by the heating offset
								// so change min. flow line temp. back down to minimum level and adjust the heating offset down
								$minFlowLineTempNew = $minFlowLineTempMin;
								$parameterData['47015'] = round($minFlowLineTempNew);

								$heatingOffsetNew = min(max($heatingOffsetCurrent + $offsetChange, $minOffset), $maxOffset);
								$parameterData['47011'] = $heatingOffsetNew;
							}
						}
						else
						{
							$heatingOffsetNew = min(max($heatingOffsetCurrent + $offsetChange, $minOffset), $maxOffset);

							if ($heatingOffsetNew != $heatingOffsetCurrent)
							{
								$parameterData['47011'] = $heatingOffsetNew;
							}
						}
					}

					// we're in heating mode so let's get the cooling offset back to 0
					$coolingOffsetNew = $coolingOffsetCurrent;

					// nibe cooling mode continues until avg outdoor temp is 1degC below the temperature setpoint
					// so whilst $htgMode is not cooling let's not adjust the cooling offset the avg temp has dropped
					// in case the ashp is still actually running in cooling mode
					if ($avgOutdoorTemp < ControlSettings::get('nibe.coolingStartTemp') - 1)
					{
						if ($coolingOffsetCurrent > 0)
						{
							$coolingOffsetNew = $coolingOffsetCurrent - 1;
						}
						elseif ($coolingOffsetCurrent < 0)
						{
							$coolingOffsetNew = $coolingOffsetCurrent + 1;
						}
					}

					if ($coolingOffsetNew != $coolingOffsetCurrent)
					{
						$parameterData['48739'] = $coolingOffsetNew;
					}
				}
				else
				{
					// $htgMode == "cooling"
					$coolingOffsetNew = min(max($coolingOffsetCurrent + $offsetChange, $minOffset), $maxOffset);

					$currentDewpoint = WeatherController::getCurrentDewpoint();

					if ($currentDewpoint != null)
					{
						if ($calculatedFlowTemp < $currentDewpoint)
						{
							$coolingOffsetNew = $coolingOffsetCurrent + 1;
						}
						elseif ($calculatedFlowTemp + 2 * $offsetChange < $currentDewpoint)
						{
							$coolingOffsetNew = $coolingOffsetCurrent;
						}
					}

					// Dewpoint adjustments must respect the same limits as the DM calculation.
					$coolingOffsetNew = min(max($coolingOffsetNew, $minOffset), $maxOffset);

					if ($coolingOffsetNew != $coolingOffsetCurrent)
					{
						$parameterData['48739'] = $coolingOffsetNew;
					}

					// we're in cooling mode so let's get the heating offset back to 0
					$heatingOffsetNew = $heatingOffsetCurrent;

					// similar to !cooling above, hold off winding the heating offset down until we're 1degC away from the temperature setpoint
					// probably don't need this but nice for the symmetry
					if ($avgOutdoorTemp > ControlSettings::get('nibe.coolingStartTemp') + 1)
					{
						if ($heatingOffsetCurrent > 0)
						{
							$heatingOffsetNew = $heatingOffsetCurrent - 1;
						}
						elseif ($heatingOffsetCurrent < 0)
						{
							$heatingOffsetNew = $heatingOffsetCurrent + 1;
						}
					}

					if ($heatingOffsetNew != $heatingOffsetCurrent)
					{
						$parameterData['47011'] = $heatingOffsetNew;
					}
				}

				if (count($parameterData) == 0)
				{
					return;
				}

				$nibe = new NibeAPI();
				$nibe->setParameterData($parameterData);
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);
			}
		}

		public static function priorityHeartbeat() : void
		{
			$now = CarbonImmutable::now();
			$emonPostCollection = new Collection();
			$latestPriorityNibeFeedItem = NibeFeedItem::where('parameterId', "49994")->orderBy('id', "desc")->first();

			if ($latestPriorityNibeFeedItem instanceof NibeFeedItem)
			{
				// if emon already updated with the 'off' status we don't need to keep updating it
				// it's only the heating & dhw values that we want to keep refreshing
				if ($latestPriorityNibeFeedItem->rawValue == 10 && $latestPriorityNibeFeedItem->syncStatus == "success")
				{
					// return;
				}

				// update timestamp for the emon feed
				$latestPriorityNibeFeedItem->timestamp = $now->setTimezone("UTC")->format("U");
				$emonPostCollection->put('priority', $latestPriorityNibeFeedItem);

				try
				{
					static::syncNibeData("local", $emonPostCollection->all());
				}
				catch (Throwable $e)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "error",
						'message'    => $e->getMessage(),
					]);
				}

				// update timestamp for the emon feed again since syncNibeData will reset it
				$latestPriorityNibeFeedItem->timestamp = $now->setTimezone("UTC")->format("U");

				try
				{
					static::syncNibeData("remote", $emonPostCollection->all());
				}
				catch (Throwable $e)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "error",
						'message'    => $e->getMessage(),
					]);
				}
			}
			else
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => "NibeFeedItem not found",
				]);
			}
		}

		public static function calculateHeatingMode(int $priority, float $outdoorTemp, float $avgOutdoorTemp) : string
		{
			static::initConfig();

			$radiatorHeatRequired = null;
			$ufhSatisfied = false;

			// default starting point
			$htgMode = "intermittent";

			// set $htgMode initially based on outside temperature...
			// if ($outdoorTemp < ControlSettings::get('nibe.tempFreqMin'))
			// {
			// 	$htgMode = "on";
			// 	// $htgMode = "intermittent";
			// }
			// elseif ($avgOutdoorTemp < ControlSettings::get('nibe.dmTargetOffTemp'))
			// {
			// 	$htgMode = "intermittent";
			// }
			// else
			// {
			// 	$htgMode = "intermittent";
			// }

			$nextDayHighTemperatureAverage = null;
			$nextDayLowTemperatureAverage = null;
			$forecastTemperature = null;

			if (ControlSettings::get('weather.useForecast') !== false)
			{
				$nextDayHighTemperatureAverage = WeatherController::getNextDayHighTemperatures();
				$nextDayLowTemperatureAverage = WeatherController::getNextDayLowTemperatures();
				$forecastTemperature = WeatherController::getForecastAverageTemperature();
			}

			$highTemperatureForecast = !is_null($nextDayHighTemperatureAverage) && $nextDayHighTemperatureAverage > ControlSettings::get('nibe.runLevel1Temp');

			// adjustment check 1: nudge $htgMode down a notch if warmer temps expected later
			if (true)
			{
				if ($highTemperatureForecast)
				{
					$htgMode = static::nudgeHeatingModeDown($htgMode);

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => '$nextDayHighTemperatureAverage '.$nextDayHighTemperatureAverage.' > '.ControlSettings::get('nibe.runLevel1Temp').': $htgMode = '.$htgMode,
					]);
				}
			}

			// adjustment check 1.5: just run in intermittent mode for testing the heating curve
			if (false)
			{
				$htgMode = "intermittent";

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => 'testing heating curve: $htgMode = '.$htgMode,
				]);
			}

			// adjustment check 4: ensure htgMode is at least "on" if Rad Zone temperature is below a certain threshold
			if (false)
			{
				try
				{
					if (!is_null(static::getRoomTemperature("Rad_temperature")) && static::getRoomTemperature("Rad_temperature") < static::$minRadZoneTemp)
					{
						$htgMode = static::htgModeAtLeastOn($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => '$Rad_temperature '.static::$roomTemperature["Rad_temperature"].' < '.static::$minRadZoneTemp.': $htgMode = '.$htgMode,
						]);
					}
				}
				catch (Throwable $e)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "warning",
						'message'    => $e->getMessage(),
					]);
				}
			}

			// adjustment check 5: nudge $htgMode up a notch if forecast outside temperature is below a certain threshold
			if (false)
			{
				if (!is_null($forecastTemperature) && $forecastTemperature < ControlSettings::get('nibe.dmTargetBoostTemp'))
				{
					$htgMode = static::nudgeHeatingModeUp($htgMode);

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => '$forecastTemperature '.$forecastTemperature.' < '.ControlSettings::get('nibe.dmTargetBoostTemp').': $htgMode = '.$htgMode,
					]);
				}
			}

			$boostActive = static::isBoostActive($outdoorTemp, $avgOutdoorTemp);
			$now = CarbonImmutable::now(TariffPeriods::ZONE);
			$peakImport = static::isPeakImport($now);
			$holidayReductions = HolidaySchedule::reductionsAt($now);
			$radReduction = $holidayReductions['rad'] ?? 0;
			$ufhReduction = $holidayReductions['ufh'] ?? 0;

			$radTemperature = static::getRoomTemperature("Rad_temperature");
			$ufhTemperature = static::getRoomTemperature("UFH_temperature");
			$allowLoadCompensation = $radTemperature !== null || $ufhTemperature !== null;
			$allowLoadCompensationSetting = Setting::updateOrCreate(['key' => 'allowLoadCompensation'], ['value' => $allowLoadCompensation ? 'true' : 'false']);

			if ($allowLoadCompensationSetting->wasChanged('value'))
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => "allowLoadCompensation Setting changed to '".($allowLoadCompensation ? 'true' : 'false')."'",
				]);
			}

			$loadCompensationActive = static::$loadCompensationOn !== false && $allowLoadCompensation;

			if ($loadCompensationActive)
			{
				if (!is_null($radTemperature))
				{
					$roomAdjustments = HeatingDemand::radiatorAdjustments($nextDayLowTemperatureAverage, $boostActive, $peakImport);
					$defrostRoomTempAdjust = $roomAdjustments['cold'];
					$boostRoomTempAdjust = $roomAdjustments['boost'];
					$peakRoomTempAdjust = $roomAdjustments['peak'];
					$highForecastRoomTempAdjust = 0;

					$sumAdjustments = $defrostRoomTempAdjust + $boostRoomTempAdjust + $peakRoomTempAdjust + $highForecastRoomTempAdjust - $radReduction;
					$adjustmentsString = '('.$defrostRoomTempAdjust.')+('.$boostRoomTempAdjust.')+('.$peakRoomTempAdjust.')+('.$highForecastRoomTempAdjust.')';

					if ($radReduction > 0)
					{
						$adjustmentsString.= '-('.$radReduction.' holiday)';
					}

					// Use hysteresis while space heating; otherwise allow a new request at the adjusted threshold.
					$radiatorThreshold = static::$loadCompTempOff + $sumAdjustments;
					$radiatorHeatRequired = RadiatorHeatDemand::calculate($radTemperature, $radiatorThreshold, $priority);

					if (!$radiatorHeatRequired)
					{
						$htgMode = "off";

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'Rad zone '.$radTemperature.'; no radiator demand after hysteresis around '.static::$loadCompTempOff.'+'.$adjustmentsString.': $htgMode = '.$htgMode,
						]);
					}
					elseif ($radTemperature > static::$loadCompTempIntermittent + $sumAdjustments)
					{
						$htgMode = static::htgModeAtLeastIntermittent($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'Rad zone '.$radTemperature.' > '.static::$loadCompTempIntermittent.'+'.$adjustmentsString.': $htgMode = '.$htgMode,
						]);
					}
					elseif ($radTemperature > static::$loadCompTempOn + $sumAdjustments)
					{
						$htgMode = static::htgModeAtLeastOn($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'Rad zone '.$radTemperature.' > '.static::$loadCompTempOn.'+'.$adjustmentsString.': $htgMode = '.$htgMode,
						]);
					}
					elseif ($radTemperature > static::$loadCompTempLevel1 + $sumAdjustments)
					{
						$htgMode = static::htgModeAtLeastBoost($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'Rad zone '.$radTemperature.' > '.static::$loadCompTempLevel1.'+'.$adjustmentsString.': $htgMode = '.$htgMode,
						]);
					}
					else
					{
						$htgMode = "extraBoost";

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'Rad zone '.$radTemperature.' is <= '.static::$loadCompTempLevel1.'+'.$adjustmentsString.': $htgMode = '.$htgMode,
						]);
					}
				}
				else
				{
					// UFH is the primary room input, so its thresholds must also be able to leave heating off.
					$htgMode = "off";

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => 'Radiator temperature unavailable; using UFH_temperature '.$ufhTemperature.' for load compensation.',
					]);
				}
			}

			// adjustment check 3: ensure htgMode is at least "on" if cold outside now or in forecast
			if (false)
			{
				if (!is_null($nextDayLowTemperatureAverage))
				{
					if ($nextDayLowTemperatureAverage < ControlSettings::get('nibe.dmTargetBoostTemp'))
					{
						$htgMode = "extraBoost";

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'nextDayLowTempAvg '.$nextDayLowTemperatureAverage.' < '.ControlSettings::get('nibe.dmTargetBoostTemp').': $htgMode = '.$htgMode,
						]);
					}
					elseif ($nextDayLowTemperatureAverage < 3)
					{
						$htgMode = static::htgModeAtLeastOn($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'nextDayLowTempAvg '.$nextDayLowTemperatureAverage.' < 3: $htgMode = '.$htgMode,
						]);
					}
				}
				elseif ($outdoorTemp < ControlSettings::get('nibe.dmTargetBoostTemp') || (!is_null($forecastTemperature) && $forecastTemperature < ControlSettings::get('nibe.dmTargetBoostTemp')))
				{
					$htgMode = static::htgModeAtLeastOn($htgMode);

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => '$outdoorTemp '.$outdoorTemp.' or $forecastTemperature '.$forecastTemperature.' < '.ControlSettings::get('nibe.dmTargetBoostTemp').': $htgMode = '.$htgMode,
					]);
				}
			}

			// adjustment check 2: use scheduled mode promotion only when room compensation is inactive.
			if (!$loadCompensationActive && ControlSettings::get('nibe.allowBoosts') !== false && $boostActive)
			{
				// if already running at a low level then -> 'boost'
				if ($htgMode == "on" || $htgMode == "intermittent")
				{
					$htgMode = "boost";
				}
				// else 'off' -> 'intermittent', 'boost' -> 'extraBoost'
				else
				{
					$htgMode = static::nudgeHeatingModeUp($htgMode);
				}

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => 'Boost is active: $htgMode = '.$htgMode,
				]);
			}

			$heatRadZone = ControlSettings::get('nibe.heatRadZone');

			if (!$heatRadZone)
			{
				$radiatorHeatRequired = false;

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => 'info',
					'message'    => 'Heat Rad Zone is off. Calculated mode "'.$htgMode.'" overridden with "intermittent" for UFH heating.',
				]);

				$htgMode = "intermittent";
			}

			if (true)
			{
				// Keep the UFH comfort thresholds as minimums; preheat during boost windows outside peak import.
				// Manual UFH-only operation must not depend on a usable radiator reading.
				if ($loadCompensationActive || !$heatRadZone)
				{
					if (!is_null($ufhTemperature))
					{
						$ufhThresholds = HeatingDemand::ufhThresholds($boostActive, $peakImport, $ufhReduction);
						$ufhPreheatAdjust = $ufhThresholds['adjustment'];
						$ufhAdjustments = 'preheat +'.$ufhPreheatAdjust.($ufhReduction > 0 ? ', holiday -'.$ufhReduction : '');
						$ufhTempOn = $ufhThresholds['on'];
						$ufhTempIntermittent = $ufhThresholds['intermittent'];
						$ufhBoostTempShortfall = ControlSettings::get('nibe.ufhBoostTempShortfall');
						$ufhExtraBoostTempShortfall = ControlSettings::get('nibe.ufhExtraBoostTempShortfall');
						// Compare rounded shortfalls so floating-point noise does not change equality decisions.
						$ufhTemperatureShortfall = round($ufhTempIntermittent - $ufhTemperature, 6);

						if ($ufhTemperatureShortfall >= $ufhExtraBoostTempShortfall)
						{
							$htgMode = "extraBoost";

							ActivityLog::create(
							[
								'controller' => __CLASS__,
								'method'     => __FUNCTION__,
								'level'      => "info",
								'message'    => 'UFH_temperature extraBoost shortfall '.$ufhTemperatureShortfall.' >= '.$ufhExtraBoostTempShortfall.' (target '.$ufhTempIntermittent.', temperature '.$ufhTemperature.', '.$ufhAdjustments.'): $htgMode = '.$htgMode,
							]);
						}
						elseif ($ufhTemperatureShortfall >= $ufhBoostTempShortfall)
						{
							$htgMode = static::htgModeAtLeastBoost($htgMode);

							ActivityLog::create(
							[
								'controller' => __CLASS__,
								'method'     => __FUNCTION__,
								'level'      => "info",
								'message'    => 'UFH_temperature shortfall '.$ufhTemperatureShortfall.' >= '.$ufhBoostTempShortfall.' (target '.$ufhTempIntermittent.', temperature '.$ufhTemperature.', '.$ufhAdjustments.'): $htgMode = '.$htgMode,
							]);
						}
						elseif ($ufhTemperature <= $ufhTempOn)
						{
							$htgMode = static::htgModeAtLeastOn($htgMode);

							ActivityLog::create(
							[
								'controller' => __CLASS__,
								'method'     => __FUNCTION__,
								'level'      => "info",
								'message'    => 'UFH_temperature <= '.$ufhTempOn.' (temperature '.$ufhTemperature.', '.$ufhAdjustments.'): $htgMode = '.$htgMode,
							]);
						}
						elseif ($ufhTemperature <= $ufhTempIntermittent)
						{
							$htgMode = static::htgModeAtLeastIntermittent($htgMode);

							ActivityLog::create(
							[
								'controller' => __CLASS__,
								'method'     => __FUNCTION__,
								'level'      => "info",
								'message'    => 'UFH_temperature <= '.$ufhTempIntermittent.' (temperature '.$ufhTemperature.', '.$ufhAdjustments.'): $htgMode = '.$htgMode,
							]);
						}
						else
						{
							$ufhSatisfied = is_finite($ufhTemperature);

							if (!$heatRadZone && $ufhSatisfied)
							{
								$htgMode = "off";
							}

							ActivityLog::create(
							[
								'controller' => __CLASS__,
								'method'     => __FUNCTION__,
								'level'      => "info",
								'message'    => 'UFH_temperature '.$ufhTemperature.', '.$ufhAdjustments.', no independent demand: $htgMode = '.$htgMode,
							]);
						}
					}
				}
			}

			// The peak start offset supplies the wind-down lead; do not add a second early window.
			$ufhOnlySatisfied = !$heatRadZone && $ufhSatisfied;
			$windDown = $ufhOnlySatisfied || ($peakImport && $ufhSatisfied && ($radiatorHeatRequired === false || ($loadCompensationActive && $radTemperature === null)));

			// Preserve a running cycle unless peak wind-down applies or manual UFH-only demand is satisfied.
			if ($htgMode === "off" && $priority === 30)
			{
				if (!$windDown)
				{
					$htgMode = "intermittent";
				}

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => $ufhOnlySatisfied ? 'Heat Rad Zone is off and UFH is satisfied. Allowing the heating cycle to wind down in off mode.' : ($windDown ? 'Available room temperatures are satisfied during peak controls. Allowing the heating cycle to wind down in off mode.' : '$htgMode was "off" but currently heating so changed to "intermittent"'),
				]);
			}

			// adjustment check 6: nudge $htgMode down if we're in the peak [expensive] window
			if (true)
			{
				if ($peakImport && !$windDown)
				{
					if (!is_null($nextDayLowTemperatureAverage) && $nextDayLowTemperatureAverage < ControlSettings::get('nibe.dmTargetBoostTemp'))
					{
						$htgMode = static::htgModeAtLeastIntermittent($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'isPeakImport and nextDayLowTempAvg '.$nextDayLowTemperatureAverage.' < '.ControlSettings::get('nibe.dmTargetBoostTemp').': $htgMode = '.$htgMode,
						]);
					}
					elseif (!is_null($nextDayLowTemperatureAverage) && $nextDayLowTemperatureAverage < 3)
					{
						// $htgMode = static::nudgeHeatingModeDown($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'isPeakImport and nextDayLowTempAvg '.$nextDayLowTemperatureAverage.' < 3: $htgMode = '.$htgMode,
						]);
					}
					else
					{
						// $htgMode = static::nudgeHeatingModeDown($htgMode);
						// $htgMode = static::nudgeHeatingModeDown($htgMode);

						ActivityLog::create(
						[
							'controller' => __CLASS__,
							'method'     => __FUNCTION__,
							'level'      => "info",
							'message'    => 'isPeakImport : $htgMode = '.$htgMode,
						]);
					}
				}
			}

			// adjustment check 7: to hopefully reduce defrosting like crazy, set $htgMode to at most "on"
			if (true)
			{
				if (static::isReducingDefrosts())
				{
					$htgMode = static::htgModeAtMostOn($htgMode);

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => 'isReducingDefrosts is true: $htgMode = '.$htgMode,
					]);
				}
			}

			if (true)
			{
				// recent past average temperature is above threshold, or forecast high temperature is a few degrees above threshold [pre-emptive cooling]
				// actually this won't work since the ASHP won't switch to cooling until the first condition is met anyway
				// if ($avgOutdoorTemp > ControlSettings::get('nibe.coolingStartTemp') || (!is_null($nextDayHighTemperatureAverage) && $nextDayHighTemperatureAverage > (ControlSettings::get('nibe.coolingStartTemp') + 3)))
				if ($avgOutdoorTemp > ControlSettings::get('nibe.coolingStartTemp'))
				{
					$htgMode = "cooling";
				}
			}

			$cancelRadiatorBoostHold = !$heatRadZone || !$loadCompensationActive || $radTemperature === null || RadiatorHeatDemand::peakBlocksHold(CarbonImmutable::now()) || $htgMode === 'cooling' || ControlSettings::get('nibe.dmOverride') === false;
			$cancelRadiatorBoostHold = $cancelRadiatorBoostHold || ($radReduction > 0 && $radiatorHeatRequired === false);
			$radiatorBoostHoldUntil = null;

			if (!$cancelRadiatorBoostHold && $radiatorHeatRequired === true && $boostActive && $priority === 30)
			{
				$schedules = json_decode(Setting::firstWhere('key', 'agile_schedule')?->value ?? 'null', true);
				$radiatorBoostHoldUntil = HeatingBoostSchedule::radiatorHoldUntilAt(is_array($schedules) ? $schedules : [], $outdoorTemp, $avgOutdoorTemp, CarbonImmutable::now());
			}

			// Keep the temperature decision separate: the valve hold must not promote the heating mode.
			RadiatorHeatDemand::record($radiatorHeatRequired, $radiatorBoostHoldUntil, $cancelRadiatorBoostHold);

			return $htgMode;
		}

		public static function nudgeHeatingModeUp(string $htgMode) : string
		{
			if ($htgMode == "off")
			{
				$htgMode = "intermittent";
			}
			elseif ($htgMode == "intermittent")
			{
				$htgMode = "on";
			}
			elseif ($htgMode == "on")
			{
				$htgMode = "boost";
			}
			elseif ($htgMode == "boost")
			{
				$htgMode = "extraBoost";
			}

			return $htgMode;
		}

		public static function nudgeHeatingModeDown(string $htgMode) : string
		{
			if ($htgMode == "extraBoost")
			{
				$htgMode = "boost";
			}
			elseif ($htgMode == "boost")
			{
				$htgMode = "on";
			}
			elseif ($htgMode == "on")
			{
				$htgMode = "intermittent";
			}
			elseif ($htgMode == "intermittent")
			{
				$htgMode = "off";
			}

			return $htgMode;
		}

		public static function htgModeAtLeastIntermittent(string $htgMode) : string
		{
			if ($htgMode == "off")
			{
				$htgMode = static::nudgeHeatingModeUp($htgMode);
			}

			return $htgMode;
		}

		public static function htgModeAtLeastOn(string $htgMode) : string
		{
			if ($htgMode == "off")
			{
				$htgMode = static::nudgeHeatingModeUp($htgMode);
			}

			if ($htgMode == "intermittent")
			{
				$htgMode = static::nudgeHeatingModeUp($htgMode);
			}

			return $htgMode;
		}

		public static function htgModeAtLeastBoost(string $htgMode) : string
		{
			if ($htgMode == "off")
			{
				$htgMode = static::nudgeHeatingModeUp($htgMode);
			}

			if ($htgMode == "intermittent")
			{
				$htgMode = static::nudgeHeatingModeUp($htgMode);
			}

			if ($htgMode == "on")
			{
				$htgMode = static::nudgeHeatingModeUp($htgMode);
			}

			return $htgMode;
		}

		public static function htgModeAtMostOn(string $htgMode) : string
		{
			if ($htgMode == "extraBoost")
			{
				$htgMode = static::nudgeHeatingModeDown($htgMode);
			}

			if ($htgMode == "boost")
			{
				$htgMode = static::nudgeHeatingModeDown($htgMode);
			}

			return $htgMode;
		}

		public static function isBoostActive(float $outdoorTemp, float $avgOutdoorTemp) : bool
		{
			try
			{
				$extra = TariffPeriods::extraHeatingTypeAt(CarbonImmutable::now());

				if ($extra !== null)
				{
					return $extra === 'cheap';
				}

				if (ControlSettings::get('weather.useForecast') && WeatherController::getForecastAverageTemperature() === null)
				{
					throw new Exception('$forecastTemperature is null');
				}

				$schedules = json_decode(Setting::firstWhere('key', 'agile_schedule')?->value ?? 'null', true, 512, JSON_THROW_ON_ERROR);

				if (!is_array($schedules))
				{
					throw new Exception('Heating boost schedule is unavailable.');
				}

				return HeatingBoostSchedule::activeAt($schedules, $outdoorTemp, $avgOutdoorTemp, CarbonImmutable::now());
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => 'error',
					'message'    => $e->getMessage(),
				]);
			}

			return false;
		}

		protected static function hotWaterHeatingRequired(array $points, CarbonImmutable $now, ?array $window = null) : ?bool
		{
			$heatRadZone = ControlSettings::get('nibe.heatRadZone');
			$ufhOnlyTemperature = !$heatRadZone ? static::hotWaterRoomTemperature('UFH_temperature') : null;

			if (!$heatRadZone && $ufhOnlyTemperature === null)
			{
				return true;
			}

			$points = collect($points)->keyBy('parameterId');
			$priority = HotWaterControl::reading($points->get(49994), $now);

			if (($priority['value'] ?? null) === 30.0 && ($window === null || ($now->greaterThanOrEqualTo($window[0]) && $now->isBefore($window[1]))))
			{
				return true;
			}

			$outdoor = HotWaterControl::reading($points->get(40004), $now);
			$average = HotWaterControl::reading($points->get(40067), $now);

			if ($outdoor === null || $average === null)
			{
				return null;
			}

			if ($average['value'] > ControlSettings::get('nibe.coolingStartTemp'))
			{
				return false;
			}

			$useForecast = ControlSettings::get('weather.useForecast');
			$low = $useForecast ? WeatherController::getNextDayLowTemperatures() : null;
			$high = $useForecast ? WeatherController::getNextDayHighTemperatures() : null;
			$rad = $heatRadZone && ControlSettings::get('nibe.loadCompensationOn') ? static::hotWaterRoomTemperature('Rad_temperature') : null;
			$ufh = !$heatRadZone ? $ufhOnlyTemperature : (ControlSettings::get('nibe.loadCompensationOn') ? static::hotWaterRoomTemperature('UFH_temperature') : null);
			$loadCompensation = !$heatRadZone || (ControlSettings::get('nibe.loadCompensationOn') && ($rad !== null || $ufh !== null));
			$previous = RadiatorHeatDemand::previous();
			$schedules = json_decode(Setting::firstWhere('key', 'agile_schedule')?->value ?? 'null', true);

			if ($useForecast && ($low === null || $high === null || WeatherController::getForecastAverageTemperature() === null))
			{
				return null;
			}

			if ($window !== null)
			{
				// Assess this tariff window using current readings, starting just inside its boundary.
				[$start, $end] = $window;
				$times = [];
				for ($time = $now->max($start->addSecond()); $time->isBefore($end); $time = $time->addMinutes(5))
				{
					$times[] = $time;
				}
			}
			else
			{
				// Check current demand and each part of the relevant cheap periods using today's room readings.
				$times = [$now];
				$timings = TariffPeriods::settings();
				$local = $now->setTimezone(TariffPeriods::ZONE);
				[$overnightStart, $overnightEnd] = TariffPeriods::window($local, $timings['hot_water']['overnight']);
				$morningEnd = TariffPeriods::clock($local, $timings['hot_water']['overnight']['end']);
				$until = $local->greaterThanOrEqualTo($overnightStart) ? $overnightEnd : ($local->isBefore($morningEnd) ? $morningEnd : $overnightStart);

				foreach (TariffPeriods::cheapWindows($local, $until) as [$start, $end])
				{
					for ($time = ($start->isBefore($local) ? $local : $start)->addMinute(); $time->isBefore($end) && $time->isBefore($until); $time = $time->addMinutes(5))
					{
						if ($time->greaterThanOrEqualTo($local))
						{
							$times[] = $time;
						}
					}
				}
			}

			$holidays = $loadCompensation && $times !== [] ? HolidaySchedule::activeBetween(min($times), max($times))->get() : null;
			$unknown = false;

			foreach ($times as $time)
			{
				try
				{
					$boost = is_array($schedules) ? HeatingBoostSchedule::activeAt($schedules, $outdoor['value'], $average['value'], $time) : false;
				}
				catch (Throwable)
				{
					return null;
				}

				$peak = static::isPeakImport($time);

				if ($loadCompensation)
				{
					$reductions = HolidaySchedule::reductionsAt($time, $holidays);
					$required = HeatingDemand::required($rad, $ufh, $low, $boost, $peak, $previous, (int)($priority['value'] ?? 10), $reductions['rad'] ?? 0, $reductions['ufh'] ?? 0);
				}
				else
				{
					// The uncompensated calculation starts at intermittent, or off with a warm high forecast.
					$required = $high === null || $high <= ControlSettings::get('nibe.runLevel1Temp') || (ControlSettings::get('nibe.allowBoosts') && $boost) || ($peak && $low !== null && $low < ControlSettings::get('nibe.dmTargetBoostTemp'));
				}

				if ($required === true)
				{
					return true;
				}

				$unknown = $unknown || $required === null;
			}

			return $unknown || !is_array($schedules) ? null : false;
		}

		protected static function hotWaterRoomTemperature(string $feed) : ?float
		{
			return RoomTemperature::read($feed)['temperature'] ?? null;
		}

		// Null requests zero offset, subject to the existing offset limits.
		private static function calculateDmRangeOffsetChange(string $htgMode, float $degreeMinutes, float $externalFlowTemp, float $calculatedFlowTemp, int $heatingOffset, float $minFlowLineTemp, int $minutesToDm, float $offsetFactor) : ?float
		{
			$lowerDm = -480;

			$upperDm = match ($htgMode)
			{
				'boost' => -360,
				'on'    => -180,
				default => 30,
			};

			$zeroOffsetFlow = max($minFlowLineTemp, $calculatedFlowTemp - $heatingOffset * $offsetFactor);
			// Guard each edge through the next five-minute check. Use the usual steering horizon to recover once outside it.
			$lowerHorizon = $degreeMinutes < $lowerDm ? $minutesToDm : 5;
			$upperHorizon = $degreeMinutes > $upperDm ? $minutesToDm : 5;
			$maximumTargetFlow = $externalFlowTemp - ($lowerDm - $degreeMinutes) / $lowerHorizon;
			$minimumTargetFlow = $externalFlowTemp - ($upperDm - $degreeMinutes) / $upperHorizon;

			$offsetChange = null;
			$decision = 'aim for zero offset';

			if ($zeroOffsetFlow > $maximumTargetFlow)
			{
				$offsetChange = floor(($maximumTargetFlow - $calculatedFlowTemp) / $offsetFactor);
				$decision = 'steer toward '.$lowerDm.' with offset change '.$offsetChange;
			}
			elseif ($zeroOffsetFlow < $minimumTargetFlow)
			{
				$offsetChange = ceil(($minimumTargetFlow - $calculatedFlowTemp) / $offsetFactor);
				$decision = 'steer toward '.$upperDm.' with offset change '.$offsetChange;
			}

			$projectedDm = round($degreeMinutes + 5 * ($externalFlowTemp - $zeroOffsetFlow), 1);

			ActivityLog::create(
			[
				'controller' => __CLASS__,
				'method'     => __FUNCTION__,
				'level'      => 'info',
				'message'    => 'Space-heating DM range '.$htgMode.' ['.$lowerDm.', '.$upperDm.']. Current DM '.$degreeMinutes.'. Five-minute projection at zero offset '.$projectedDm.'. Decision: '.$decision.'.',
			]);

			return $offsetChange;
		}

		public static function calculateTargetDm(int $priority, string $htgMode, float $outdoorTemp) : int
		{
			if ($htgMode == "off")
			{
				$dmTarget = ControlSettings::get('nibe.dmTargetOff');

				if ($priority == 20)
				{
					$dmTarget = $dmTarget - 60;
				}

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => '$htgMode is "'.$htgMode.'" and $priority is "'.$priority.'": $dmTarget = '.$dmTarget,
				]);

				return $dmTarget;
			}

			if ($htgMode == "intermittent")
			{
				$dmTarget = ControlSettings::get('nibe.dmTarget');

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => '$htgMode is "'.$htgMode.'": $dmTarget = '.$dmTarget,
				]);

				return $dmTarget;
			}

			if ($htgMode == "on")
			{
				$dmTarget = ControlSettings::get('nibe.dmTarget');

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => '$htgMode is "'.$htgMode.'": $dmTarget = '.$dmTarget,
				]);

				return $dmTarget;
			}

			if ($htgMode == "boost")
			{
				$dmTarget = ControlSettings::get('nibe.dmTargetBoost');

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => '$htgMode is "'.$htgMode.'": $dmTarget = '.$dmTarget,
				]);

				return $dmTarget;
			}

			if ($htgMode == "extraBoost")
			{
				$dmTarget = ControlSettings::get('nibe.dmTarget') + ControlSettings::get('nibe.dmTargetBoost') + 60;

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => '$htgMode is "'.$htgMode.'": $dmTarget = '.$dmTarget,
				]);

				return $dmTarget;
			}

			if ($htgMode == "cooling")
			{
				$dmTarget = ControlSettings::get('nibe.dmTargetCooling');

				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "info",
					'message'    => '$htgMode is "'.$htgMode.'": $dmTarget = '.$dmTarget,
				]);

				return $dmTarget;
			}

			ActivityLog::create(
			[
				'controller' => __CLASS__,
				'method'     => __FUNCTION__,
				'level'      => "warning",
				'message'    => '$htgMode is "'.$htgMode.'": $dmTarget = 0',
			]);

			return 0;
		}

		public static function isPeakImport(CarbonInterface $time, int $leadMinutes = 0) : bool
		{
			try
			{
				return TariffPeriods::peakAt($time, $leadMinutes);
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);

				return false;
			}
		}

		public static function isReducingDefrosts() : bool
		{
			try
			{
				// get last 60 minutes of data for the evaporator temperature
				$evaporatorNibeFeedItems = static::getLatestNibeFeedItems("44363", 60);

				$evaporatorMin = $evaporatorNibeFeedItems->filter(fn($i) => is_numeric($i->rawValue))->min(fn($i) => (float)$i->rawValue); // null if filtered collection is empty

				if ($evaporatorMin === null)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "warning",
						'message'    => '$evaporatorMin is null',
					]);

					return false;
				}

				if ($evaporatorMin < static::$defrostEvaporatorMax - 5)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => '$evaporatorMin is '.$evaporatorMin,
					]);

					return true;
				}

				$dewpoint = WeatherController::getCurrentDewpoint();

				if ($dewpoint === null)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "warning",
						'message'    => '$dewpoint is null',
					]);

					return false;
				}

				if ($dewpoint > static::$defrostDewpointMin && $dewpoint < static::$defrostDewpointMax && $evaporatorMin < static::$defrostEvaporatorMax)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => static::$defrostDewpointMin.' < $dewpoint['.$dewpoint.'] < '.static::$defrostDewpointMax.'; $evaporatorMin is '.$evaporatorMin,
					]);

					return true;
				}

				/* ChatGPT suggested alternative, looking at the minimum evaporator temperature
				*  $dewpoint = ...;               // e.g. 3°C
				*  $avgEvap  = ...;               // e.g. 1°C
				*  $minEvap  = ...;               // e.g. -2°C
				*
				*  $icingRisk = $dewpoint - $minEvap; // 5°C gap = high risk
				*
				*  if ($icingRisk < 1.0)
				*  {
				*      // coil too warm to freeze quickly → safe to reduce effort
				*  }
				*/

				return false;
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);

				return false;
			}
		}

		public static function syncRoomTemperatureForecastWithEmon() : void
		{
			try
			{
				if (static::getRoomTemperatureForecast() === null)
				{
					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => "info",
						'message'    => 'static::getRoomTemperatureForecast() is null',
					]);

					return;
				}

				$syncSuccess = EmonAPI::postInputData("local", static::getRoomTemperatureForecast()['tempCurrentTimestamp'], "emonth2_23", json_encode(["temperature forecast" => static::getRoomTemperatureForecast()['tempForecast']]));

				if (!$syncSuccess)
				{
					throw new Exception("Unable to sync room temperature forecast with emon");
				}
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);
			}
		}

		public static function getLatestNibeFeedItems(string $parameterId, int $minutes) : Collection
		{
			try
			{
				if ($parameterId === '')
				{
					throw new Exception('$parameterId missing');
				}

				if ($minutes < 1)
				{
					throw new Exception("Invalid minutes value [$minutes]");
				}

				$to   = CarbonImmutable::now();
				$from = $to->subMinutes($minutes);

				return NibeFeedItem::where('parameterId', $parameterId)->whereBetween('created_at', [$from, $to])->get();
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);

				return collect();
			}
		}

		public static function checkHotWaterRequirement(?array $hotWaterCharging) : void
		{
			try
			{
				if ($hotWaterCharging === null)
				{
					throw new Exception('$hotWaterCharging is null');
				}

				if (!array_key_exists('value', $hotWaterCharging))
				{
					throw new Exception('$hotWaterCharging value is not set');
				}

				$hotWaterChargingValue = (float)$hotWaterCharging['value'];

				$now = CarbonImmutable::now('Europe/London');
				$day = strtolower($now->format('D')); // mon..sun

				// Don't touch Sunday settings
				if ($day === 'sun')
				{
					return;
				}

				$hotWaterSet = Setting::firstWhere('key', 'hotWaterSet')?->value === 'true';

				$comfortModeParamId = static::$hotWaterSchedules['schedule2'][$day]['comfortMode']; // always defined for mon..sun

				// --- Midday boost condition ---
				if ($hotWaterChargingValue < 33.0 && $now->format('H:i') >= '09:30' && $now->format('H:i') <= '14:00' && $hotWaterSet === false && !HolidaySchedule::suspendsHotWaterAt($now))
				{
					$nibe = new NibeAPI();

					// Set comfort mode to "normal"
					if (!$nibe->setParameterData([$comfortModeParamId => static::$hotWaterComfortModes['normal']]))
					{
						return;
					}

					// Mark as set so we don't keep re-applying it today
					Setting::updateOrCreate(['key' => 'hotWaterSet'], ['value' => 'true']);

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => 'info',
						'message'    => "HW schedule set to 'normal' (schedule2/$day). value={$hotWaterChargingValue}, time=".$now->format('H:i'),
					]);
				}

				// --- Reset condition at end of day ---
				if ($now->format('H:i') > '18:00' && $hotWaterSet === true)
				{
					$nibe = new NibeAPI();

					// Set comfort mode back to "economy"
					if (!$nibe->setParameterData([$comfortModeParamId => static::$hotWaterComfortModes['economy']]))
					{
						return;
					}

					// Clear flag ready for the next day
					Setting::updateOrCreate(['key' => 'hotWaterSet'], ['value' => 'false']);

					ActivityLog::create(
					[
						'controller' => __CLASS__,
						'method'     => __FUNCTION__,
						'level'      => 'info',
						'message'    => "HW schedule reset to 'economy' (schedule2/$day). time=".$now->format('H:i'),
					]);
				}
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);
			}
		}

		public static function monitorEmptyNibeCollection() : void
		{
			try
			{
				$threshold = 15;

				DB::transaction(function() use ($threshold)
				{
					// Ensure the counter exists.
					$setting = Setting::firstOrCreate(['key' => 'nibeEmptyDataCount'], ['value' => 0]);

					// Atomically increment the counter.
					Setting::where('key', 'nibeEmptyDataCount')->increment('value');

					// Re-read the current value (inside the same transaction).
					$currentCount = (int)Setting::where('key', 'nibeEmptyDataCount')->value('value');

					// Fire exactly once when hitting the threshold.
					if ($currentCount === $threshold)
					{
						$nibeOffline = new NibeOffline($currentCount);

						Mail::to(config("app.admin_email"))->send($nibeOffline);
					}
				});
			}
			catch (Throwable $e)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => "error",
					'message'    => $e->getMessage(),
				]);
			}
		}
	}
