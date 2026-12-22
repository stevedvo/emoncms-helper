# Heat pump control

[Project overview](../README.md) · [Integrations](integrations-and-data.md) · [Configuration](configuration-and-operation.md) · [Implementation notes](implementation-notes.md)

This guide describes the active code in [NibeController.php](../app/Http/Controllers/NibeController.php). All defaults are the checked-in values, not a claim about the live installation. Operating values are now read through `ControlSettings::get()` from the database and can be edited on the authenticated [Settings page](control-panel.md).

## Installation context

The owner clarified the following installation details on **20 October 2026**:

- The UFH wall thermostat is set to **23°C**, so at the usual room temperatures it is effectively always calling for heat and holding the UFH zone valve open. It has no Internet connection and locally controls only whether that valve is open or closed. It can still close the valve when its own setpoint is satisfied. The helper's UFH thresholds and preheat target govern the requested ASHP heating mode; they do not adjust this thermostat or directly operate its valve. The helper does not receive the valve's position.
- The NIBE has an owner-configured compressor curve. The experimental description was refined on **5 November 2026**: higher stages are requested near **-320 DM** and **-420 DM**, with reductions on recovery near **-320** and **-220 DM**. Stored requests show **25 → 55 → 85 Hz**, but historical March cycles also show **35 → 60 → 85 Hz** and **45 → 65 → 85 Hz**. The stages therefore do not consistently mean +30 Hz or a fixed 55 Hz first higher request. See the [compressor staging observations](compressor-staging-observations.md) for the dated evidence, a provisional midpoint interpretation and the limits of manufacturer corroboration. This supersedes the earlier approximate -300 DM first-stage estimate; it is not a universal NIBE specification.

These compressor stages explain the intent of the checked-in DM targets: normal `on` targets **-180**, `boost` targets **-360** to encourage the first higher stage, and `extraBoost` targets **-480** to encourage the next. The helper steers DM through flow-temperature settings rather than writing DM or frequency directly, and NIBE retains control of the actual compressor response. A UFH shortfall requesting `boost` therefore participates in the same deliberate compressor-staging strategy as radiator demand.

## Manual UFH-only operation

**Settings → Heating → Heat Rad Zone** defaults to on. Turn it off when the main building is being heated by the log burner and the ASHP should supply the UFH circuit. The mode calculation evaluates and logs the normal radiator, forecast and scheduled boost rules, then resets the mode to an `intermittent` baseline before applying UFH demand. The override log includes the mode calculated before this reset. UFH temperature thresholds, cheap-window preheating and the shortfall rules can then raise the mode to `on`, `boost` or `extraBoost`, independently of whether a usable radiator reading is available. The later defrost cap and outdoor-temperature cooling rule still apply. Final radiator demand is saved once as false and any radiator boost hold is cleared.

On every Hive control run, once a minute, the app checks the configured radiator off target (default **16°C**) against recent HA feedback. It sends the target unless that feedback confirms it. Missing, stale, invalid or unconfirmed feedback retains repeated requests to cover failures between Home Assistant and Hive. Turning Heat Rad Zone back on resumes normal target selection. The switch is read live and defaults to on for existing installations.

The heating offset and DM target follow the resulting mode. At the `intermittent` baseline, the offset still uses the existing DM calculation and dynamic limits, so it can move above or below zero; a UFH request for `on`, `boost` or `extraBoost` selects that mode's controls instead. A usable UFH reading above its allow-heating threshold, including any active preheat margin, selects `off` even while priority is 30 and outside peak periods. This lets DM recover towards the off target; it does not immediately stop the compressor. Missing UFH data retains the conservative `intermittent` baseline. Hot-water scheduling predicts UFH demand, including upcoming preheat targets, while ignoring radiator temperatures; missing UFH data conservatively reserves time for space heating.

## The control loop

`nibe:getData` calls `getNibeData()` every minute. It obtains all myUplink device points, stores recognised readings, and sends new or previously unsuccessful readings to Emoncms. When the current minute is divisible by five, it also runs these operations, in order:

1. `dmOverride()` if `nibe.dmOverride !== false`.
2. Weather forecast publication if `weather.useForecast !== false`.
3. UFH room-temperature forecast publication if `nibe.loadCompensationOn !== false`.
4. The hot-water requirement check, unconditionally.

Each of these functions catches and logs its own errors. An earlier error in the outer polling function can still prevent the five-minute work from being reached. There is no catch-up mechanism for a missed five-minute slot.

The override requires all eleven of these points in the current API response, even if some are only relevant to cooling:

| Parameter | Meaning in the code | Use |
| --- | --- | --- |
| `40004` | Outdoor temperature | Boost selection. |
| `40067` | Average outdoor temperature | Boost selection and final cooling decision. |
| `40071` | External flow temperature | Degree-minute steering calculation. |
| `40940` | Degree minutes | Current value to steer. |
| `43009` | Calculated heating flow temperature | Heating steering calculation. |
| `47007` | Heating curve | Required and read, but not subsequently used or changed. |
| `47011` | Heating offset | Primary heating adjustment. |
| `47015` | Minimum flow-line temperature | Additional adjustment when heating offset reaches its maximum. |
| `49994` | Priority | Current activity: `20` hot water, `30` heating, `60` cooling; `10` is treated as off in comments. |
| `44270` | Calculated cooling flow temperature | Cooling steering calculation. |
| `48739` | Cooling offset | Primary cooling adjustment. |

Missing any required point aborts the override and records an error. The current response is used directly for control; there is no source-timestamp freshness check here.

## Modes and degree-minute targets

**Settings → Heating → Heating Mode Override** can replace the result of `calculateHeatingMode()` with `off`, `intermittent`, `on`, `boost` or `extraBoost`. Its default is **No Override**. The normal calculation, radiator-demand recording and logs still run first; `dmOverride()` then logs the calculated and replacement modes and uses the replacement for the saved `htgMode`, DM target and subsequent flow adjustments. This replaces temporary hard-coded mode assignments. It applies after defrost and cooling mode selection, persists until cleared, and requires automatic heating control to be enabled. Hive demand and hot-water scheduling retain their separate logic.

The working model behind the calculation is accumulated temperature shortfall: when external flow is below the calculated requirement, degree minutes become more negative; when it is above the requirement, they recover. The helper changes the calculated requirement to influence that balance. The source formula and comments express this model; the exact compressor response remains NIBE's responsibility.

The ordered heating ladder is:

```text
off < intermittent < on < boost < extraBoost
```

The nudge helpers move one step, stopping at the ends. The `atLeast...` helpers impose a lower bound, while `htgModeAtMostOn()` lowers `boost` and `extraBoost` to `on`. Cooling is chosen separately at the end.

| Mode | Target formula | Default target | Practical distinction |
| --- | --- | ---: | --- |
| `off` | `dmTargetOff` | +30 | Steer toward the off target. While NIBE priority is hot water (`20`), subtract 60, giving -30. |
| `intermittent` | `dmTarget` | -180 | Maintain demand subject to a restricted offset; permit cycling when that limit is reached. |
| `on` | `dmTarget` | -180 | Same target, with normal offset range and minimum-flow escalation available. |
| `boost` | `dmTargetBoost` | -360 | Request a larger heat deficit. |
| `extraBoost` | `dmTarget + dmTargetBoost + 60` | -480 | Request a still larger heat deficit; the +60 is hard-coded. |
| `cooling` | `dmTargetCooling` | +75 | Use calculated cooling flow temperature and cooling offset. |

An unrecognised mode returns target 0 and logs a warning. The `outdoorTemp` argument to `calculateTargetDm()` does not currently affect its result.

The modes influence NIBE through temperature settings. There is no exact compressor-frequency mapping and no guarantee that selecting `off` immediately stops heating. The stored `htgMode` is the helper's chosen mode, not a measurement of NIBE's actual priority.

## How the heating mode is chosen

`calculateHeatingMode()` starts fresh at `intermittent` on each calculation. It does not resume from the previously stored mode. The following is the active execution order; the numbered “adjustment check” comments in the source are historical and are not execution order.

### 1. Read forecast summaries and allow for a warm day

If forecasts are enabled, obtain the average of the highest six and lowest six available temperatures in the next 24 hours, plus the weighted future average. These are explained in [the weather reference](integrations-and-data.md#weather).

A **warm forecast** means the high-six average is strictly greater than `runLevel1Temp` (default 12°C). This nudges the initial `intermittent` down to `off`.

The **22 October 2026 trial** disables only the separate -1°C radiator room-band adjustment described below. This initial mode nudge is still active, and later room demand or other rules can raise the mode again.

### 2. Determine the boost window and peak window

`isBoostActive()` evaluates the stored `agile_schedule`. With forecasts enabled, all currently active outdoor-temperature branches choose `cosy`, including when the high-six forecast average exceeds `runLevel1Temp`. A warm forecast no longer vetoes the stored Cosy windows. Without forecasts, outdoor temperatures choose between the stored cheapest-three-hour, cheapest-six-hour, or continuous boost cases. See [boost schedule selection](#boost-schedule-selection).

`isPeakImport()` uses **16:00 through 18:35 inclusive, Europe/London** by default. The former 80-minute early start has been removed, so the -2°C radiator peak adjustment no longer applies from 14:40. The 25-minute early finish is preserved.

Both boundaries are editable under **Settings → Weather and boosts**: **Peak window: start offset** (`nibe.peakImportStartOffsetMinutes`, default 0) is added to the daily peak start (default 16:00), and **Peak window: end offset** (`nibe.peakImportEndOffsetMinutes`, default -25) is added to the daily peak finish (default 19:00). Negative values move a boundary earlier; positive values move it later. Whole-minute offsets from -180 to +180 are allowed, provided the resulting window has positive duration. Input times are converted to London time without changing the caller's time object, so the window follows British summer/winter time.

The peak offsets are read at each evaluation, so saved changes apply at the next control calculation without a restart or schedule regeneration. The same peak flag controls the radiator -2°C adjustment, suppression of UFH preheating, and satisfied-zone wind-down. The cold-forecast peak minimum applies only when both zones are not confirmed satisfied. The underlying daily tariff times are editable separately under **Tariff periods**. Dated saving sessions use the same peak-control offsets; dated cheap offers use the boost offsets, overriding the daily heating peak and enabling boost eligibility during their adjusted interval. Dated peak controls take priority if the adjusted windows overlap. Radiator boost-hold cancellation and hot-water admission use actual tariff times rather than the heating offsets. See [tariff periods](tariff-periods.md). The Octopus boost-window offsets also determine stored daily Cosy windows; changing peak offsets does not extend those stored boost windows.

### 3. Apply radiator-zone load compensation

Read both `Rad_temperature` and `UFH_temperature` from local Emoncms, searching back `roomTemperatureLookbackMinutes` (default 180 minutes) and taking the last non-null value, rounded to one decimal place. If radiator emonTH is unavailable, a usable HA/Hive temperature is the next radiator input before falling back to UFH. Hive uses that same history setting for both app receipt and HA report age; entity ID, availability and Celsius unit must also be valid. Hive readings use the radiator bands, adjustments, hysteresis and hold rules. The Overview zone panel and source-transition logs identify emonTH, Hive or unavailable. Each usable finite numeric reading is saved under its own `RoomTemperature[...]` key for reference. Saved values are not reused when a recent lookup is unavailable. Missing readings are cached as missing for the calculation, avoiding repeated failed lookups.

As of **22 November 2026**, `allowLoadCompensation` is updated once per mode calculation to the string `true` when **either zone** has a usable recent reading, or `false` when neither does. The owner's `nibe.loadCompensationOn` switch must still be enabled. Current radiator data selects the usual radiator bands, with UFH able to raise the mode independently. If only UFH data is available, start the room decision at `off` and apply the existing UFH thresholds, preheat margin and boost/extraBoost shortfalls; radiator cold-forecast and peak temperature adjustments are not applied to the UFH reading. If both readings are missing, retain the non-load-compensated forecast/scheduled-promotion path.

When radiator data is missing, its demand remains unknown, existing radiator boost holds are cleared and Hive retains its priority-based fallback: 30°C during space heating and 16°C during idle or hot water, using the configured targets. The fallback UFH reading controls heat-pump intensity without inventing a radiator temperature decision. Turning **Heat Rad Zone** off still selects its separate manual UFH baseline and Hive off target.

Every band boundary is shifted by the same adjustment `A`:

| Condition | Addition to A |
| --- | ---: |
| In the peak window | `radPeakTempAdjust` (default -2°C) |
| Warm forecast | 0°C during the 22 October trial; the previous -1°C assignment is commented out. |
| Boost window active, including during a warm forecast | `radBoostTempAdjust` (default +1°C) |
| Low-six forecast average < `dmTargetBoostTemp` (default 3°C), including with a warm high forecast during the current trial | `radColdForecastTempAdjust` (default +2°C) |
| Otherwise low-six forecast average < `radCoolForecastTemp` (default 3°C), including with a warm high forecast during the current trial | `radCoolForecastTempAdjust` (default +1°C) |

All five `nibe.rad...` parameters are editable under **Settings → Room temperatures** and read live by `HeatingDemand::radiatorAdjustments()`. The same calculation is used for heating mode selection and hot-water heating-demand prediction. Forecast thresholds use strict `<` comparisons. The colder branch is checked first; the cold and cool adjustments are alternatives, while boost and peak additions accumulate independently. A missing low forecast contributes zero forecast adjustment.

With the defaults, the +1°C cool-forecast branch cannot be reached: both forecast comparisons use 3°C, so the +2°C branch wins below 3°C. Raise `radCoolForecastTemp` above the existing cold threshold, or lower `dmTargetBoostTemp`, to create a separate cool band. No new ordering restriction is imposed on existing settings. Boost and forecast additions accept 0–5°C; the peak adjustment accepts -5–0°C; the new cool forecast threshold accepts -30–20°C. Fractional values are supported, and zero disables an individual addition without changing window selection or other mode rules.

The boost-window adjustment is based on `boostActive` even if `allowBoosts` is false. That flag controls fallback scheduled mode promotion when room compensation is inactive; active room compensation selects intensity from the adjusted room targets without a second scheduled promotion. During the current trial, a warm forecast contributes zero to the room-band adjustment, so the configured boost adjustment still applies. With the default +1°C addition and a base radiator off threshold of 21.5°C, with no peak or cold-forecast adjustment, the adjusted centre is therefore 22.5°C inside a boost window and 21.5°C outside it, before hysteresis is applied.

The warm room-band adjustment remains zero during the current trial. A cold low-six average can therefore apply its configured addition even if the high-six average exceeds `runLevel1Temp`.

Changing `nibe.runLevel1Temp` alone does not restore the disabled warm room-band reduction. The setting still affects the initial mode nudge and forecast-disabled boost selection; the new radiator settings do not re-enable that reduction.

The radiator temperature is tested against these bands in descending order:

| Radiator temperature T | Result at this stage, with default thresholds |
| --- | --- |
| T > 21.5 + A | Set `off`. |
| 21 + A < T <= 21.5 + A | Ensure at least `intermittent`. |
| 20 + A < T <= 21 + A | Ensure at least `on`. |
| 19 + A < T <= 20 + A | Ensure at least `boost`. |
| T <= 19 + A | Set `extraBoost`. |

Equality falls into the colder, more demanding band. A positive adjustment requests warmer rooms; a negative adjustment permits cooler rooms. The intensity bands have no separate deadband or mode-persistence timer. Before applying these bands, the radiator demand on/off decision uses the adjusted threshold directly unless NIBE is currently space heating (priority `30`).

Let `C = loadCompTempOff + A` and `H = hive.radiatorHysteresis` (default **0.5°C each side**). When priority is anything other than `30`, demand is simply `T <= C`, regardless of the previous decision. This allows an idle heat pump to request at least `intermittent` at the adjusted threshold, without waiting for an additional temperature drop. For example, at a 20.5°C threshold, a previously off radiator requests heat at 20.5°C while NIBE is idle, rather than waiting for 20.0°C.

While priority is `30`, a fresh previous radiator-demand decision is read from the settings table and hysteresis protects the valve from frequent switching during a heating cycle:

| Previous radiator demand | New decision |
| --- | --- |
| Off | Switch on at `T <= C - H`; otherwise remain off. |
| On | Switch off at `T >= C + H`; otherwise remain on. |
| Missing, unknown, invalid, stale or future-dated | Initialise using the original comparison `T <= C`. |

During space heating, for an adjusted threshold of **19.5°C**, an established off decision remains off until **19.0°C**, and an established on decision remains on until **20.0°C**. Between these boundaries, keep the previous decision. This is a 1°C total band. Zero margin restores the original `T <= C` comparison, including equality. Fractional switching boundaries are rounded to six decimal places. The current peak, boost and forecast adjustments move the centre of the band on each calculation. Once an idle threshold decision starts heating, that true decision becomes the previous state for subsequent priority-30 hysteresis calculations.

If this retained radiator decision is false, the radiator stage selects `off`. If true, the existing intermittent/on/boost/extraBoost intensity comparisons apply, with at least intermittent even above `C` while demand is retained. A radiator whose valve is held off cannot alone start a heating cycle. Cycle preservation, UFH demand, and peak minimum-mode rules can raise the overall heat-pump mode without changing the temperature decision. If the room bands cannot be evaluated, radiator demand is null (unknown).

The decision and calculation time are saved at the end of each calculation, so hysteresis persists between scheduler invocations while heating. The existing decision-age limit applies to the previous state (default ten minutes, inclusive); after a longer gap the next valid temperature initialises a new decision. Activity logs show the temperature, adjusted centre, applied margin, switching boundaries, priority, previous state and result. At non-heating priorities, the applied margin is logged as zero and both boundaries equal the adjusted threshold. The configured margin is editable under **Settings → Hive** and applies at the next control calculation without a scheduler restart.

An independent **radiator boost hold** keeps Hive's radiator circuit open once the temperature decision is true during an active scheduled boost and NIBE priority is heating (`30`). It lasts until that occurrence's actual cheap-period end, or its adjusted boost end if that is later. With the default morning period and -100-minute end offset, boost adjustments finish at **05:20**, but an armed radiator hold lasts until **07:00**. UFH-only heat cannot arm the hold. Radiators can join later in the boost if their own temperature decision becomes true.

The stored temperature decision continues to follow the adjusted targets and hysteresis during this hold. It can become false and select `off`. The cycle-preservation rule below determines whether to keep the heat pump at `intermittent` or let it wind down. The valve hold itself never promotes the mode or starts an idle pump. Hive still uses its off target during hot water or idle operation, and its existing cooling target during cooling.

The hold expires at the exact end timestamp, checked by Hive's minute task, without waiting for another mode calculation. Actual tariff peaks and dated saving sessions cancel it; their heating-control offsets do not. For example, a -45-minute peak start offset can select `off` at 15:15 while an existing hold keeps the radiators open during priority-30 wind-down until the actual 16:00 boundary. Idle or hot-water priority still uses Hive's off target immediately. An actual dated cheap offer can retain its valve hold through its full cheap interval inside the normal daily peak; actual dated peaks take precedence. Unknown temperature demand, disabled compensation/DM override, cooling, or an expired decision clears the hold at the next calculation. Normal freshness safeguards apply throughout. The expiry is captured when the hold is armed; repeated raw false decisions do not extend it. Continuous forecast-disabled boost branches have no finite window and do not arm a timed hold.

### 4. Promote the mode during an allowed boost

This step is a fallback for inactive room compensation. The controller calculates one `$loadCompensationActive` flag from the enabled `nibe.loadCompensationOn` setting and the availability of a recent reading from either zone. With usable radiator data, apply radiator bands and any independent UFH minimum; with only UFH data, use its own thresholds to select the mode.

With active room compensation, this step is skipped: the adjusted radiator targets, UFH preheat thresholds and UFH shortfall select the required mode, so a room-derived boost is not promoted a second time. A boost window alone does not start an idle pump when both rooms are satisfied. Strong radiator demand can still select `extraBoost`, and a UFH shortfall can select `boost` or `extraBoost`.

When room compensation is disabled or neither room has usable data, `allowBoosts !== false` and an active boost window permit the existing promotion:

| Mode before promotion | Mode after promotion |
| --- | --- |
| `off` | `intermittent` |
| `intermittent` | `boost` |
| `on` | `boost` |
| `boost` | `extraBoost` |
| `extraBoost` | `extraBoost` |

This retains the pre-room-compensation behaviour when room control cannot be used. Merely enabling load compensation is not enough to suppress fallback promotion: the Rad lookup must also allow it. The fallback still respects the promotion setting and active-window check, and records the `Boost is active` log message when it runs.

### 5. Protect a cool UFH zone and preheat during boost windows

When radiator-based load compensation is allowed, read `UFH_temperature` using the configured room-sensor history (default 180 minutes). The normal UFH thresholds remain minimum comfort protection, including during expensive periods. With the default editable UFH thresholds:

- Below **19°C** (more than 1°C below the normal 20°C target), ensure at least `boost`.
- Otherwise, at or below **19.5°C**, ensure at least `on`.
- Otherwise, at or below **20°C**, ensure at least `intermittent`.
- Above 20°C, leave the mode alone.

When `boostActive` is true and `peakImport` is false, add `nibe.ufhBoostTempAdjust` (default **1°C**) to both thresholds. This requests heat earlier during the existing boost windows so the annexe can store heat ahead of less favourable periods:

| Period | Select `extraBoost` | Otherwise ensure at least `boost` | Otherwise ensure at least `on` | Otherwise ensure at least `intermittent` |
| --- | --- | --- | --- | --- |
| Normal or peak, with defaults | UFH <= 18.5°C | UFH <= 19°C | UFH <= 19.5°C | UFH <= 20°C |
| Boost outside peak, with a 1°C preheat margin | UFH <= 19.5°C | UFH <= 20°C | UFH <= 20.5°C | UFH <= 21°C |

The UFH target for the shortfall calculation is `nibe.ufhTempIntermittent` (the **allow heating at** setting, default 20°C), plus any active preheat margin. First, when `target - measured temperature >= nibe.ufhExtraBoostTempShortfall` (default **1.5°C**), select `extraBoost`. Otherwise, when the shortfall is at least `nibe.ufhBoostTempShortfall` (default **1°C**), ensure at least `boost` before testing the existing on/intermittent bands. Both comparisons include equality: exactly 1.5°C shortfall requests extraBoost, and exactly 1°C requests boost with the default settings. The calculated shortfall is rounded to six decimal places to avoid floating-point noise at exact boundaries. With default thresholds, extraBoost requires UFH at or below **18.5°C** normally or at or below **19.5°C** during preheating. Both shortfall rules apply within and outside boost windows, including during peak periods; only the preheat margin is suppressed during peak periods. They also apply when UFH is the sole usable room input or Heat Rad Zone is off. Higher demand is preserved and the later defrost cap and cooling override still take precedence.

All five parameters are editable under **Room temperatures** in Settings and are read on every calculation. The preheat margin accepts 0–3°C; setting it to zero removes the extra preheat allowance in every window. **UFH: boost shortfall** and **UFH: extraBoost shortfall** accept 0.1–5°C. Like radiator room-band demand, UFH preheating and shortfall-based boost/extraBoost operate even when `allowBoosts` is false. That flag governs step 4's fallback scheduled promotion, which only runs when room compensation is inactive.

UFH does **not** copy the radiator's negative peak adjustment or its cold-forecast temperature additions. The former warm-forecast radiator reduction is disabled during the current trial. Neither a peak period nor a warm forecast lowers the UFH early-start protection. A peak period always suppresses the extra UFH preheat margin, even if a boost window overlaps it. This does not veto a higher mode requested by another rule, such as radiator demand, cycle preservation or the cold-forecast peak minimum.

Preheating uses the existing boost-window decision, including its weather/schedule handling. With forecasts enabled, a warm forecast retains Cosy eligibility, so UFH can still receive its preheat margin inside a valid stored Cosy window outside peak import. A usable weighted forecast and stored schedule are still required. These windows are the app's existing timing signals, not a new live-price comparison. The aim is to reduce the likelihood of needing peak-period heating; the normal comfort thresholds can still request heating outside boost windows, and no room-temperature outcome is guaranteed by the software alone.

Both room readings are obtained before selecting the source of load compensation; their combined availability updates `allowLoadCompensation` once. Missing UFH data skips this step. With usable radiator data, UFH raises the overall mode to at least `intermittent`, `on`, `boost` or `extraBoost`, preserving higher radiator demand and its independent valve decision. Without radiator data, these same UFH thresholds govern the primary room decision, including leaving an idle pump `off` when UFH is warm enough. Log messages identify the UFH fallback and report measured temperature, effective threshold and preheat margin; shortfall-based boost also records the target, shortfall and configured X. Later defrost/cooling rules retain their existing precedence.

When a valid UFH temperature is above the effective allow-heating threshold, an information-level message containing `no independent demand` records the temperature, preheat margin and mode at this stage. The later cycle-preservation, peak, defrost and cooling checks can still change the mode.

### 6. Preserve or wind down a running heating cycle

After the radiator and UFH checks, an `off` decision while priority is `30` normally becomes `intermittent` to let the current cycle continue. During the offset-adjusted peak-control window, keep `off` when both zones have usable readings and neither requests heat. When radiator data is unavailable and UFH is the primary room input, a satisfied UFH reading also permits this wind-down. **Peak window: start offset** supplies the complete wind-down lead; there is no additional hard-coded 30 minutes. Defaults remain 0/-25 minutes, giving a **16:00–18:35** window. Setting the start offset to **-45** starts peak temperature adjustments, UFH preheat suppression and satisfied-zone wind-down at **15:15**; -50 or -55 starts them at 15:10 or 15:05. Dated saving sessions use the same offsets, and dated cheap overrides retain their existing precedence.

When `off` is the final mode, the flow-temperature controller steers towards `dmTargetOff` (default **+30 DM**) so the heat pump can wind down sooner. An existing radiator hold remains available during early wind-down until its expiry or the actual tariff peak; it never promotes the mode. When priority changes to idle, Hive immediately uses its off target and the adjusted room thresholds continue to govern restarting. Either zone can still request heating at its current threshold. If neither room is usable, or UFH is missing while radiator data is available, retain the usual conservative cycle-preservation behaviour. The cold-forecast peak minimum cannot restore `intermittent` while both zones are confirmed satisfied or a sole usable UFH reading is satisfied, including when priority is already idle. The lead provides time for DM recovery rather than guaranteeing a compressor stop by the tariff boundary. In manual UFH-only operation, a satisfied UFH zone can remain `off` at any time, bypassing cycle preservation and the cold-forecast peak minimum; missing UFH data retains its intermittent baseline.

### 7. Apply the remaining peak-period rule

During the peak-control window, if the low-six forecast average is below `dmTargetBoostTemp`, ensure at least `intermittent` unless both zones are confirmed satisfied or UFH is the sole usable room input and is satisfied. Confirmed satisfaction takes precedence so a cold forecast alone cannot prevent wind-down or restart an idle pump. If neither room is usable, or UFH is missing while radiator data is available, retain this forecast minimum. The other peak branches only log: their downward mode nudges are commented out. The active peak reduction mainly comes from the -2°C room-band adjustment in step 3.

### 8. Cap demand when reducing defrosts

`isReducingDefrosts()` finds the minimum numeric evaporator reading (`44363`) among database rows **created in the last 60 minutes**. It returns true if either:

- The minimum is below `defrostEvaporatorMax - 5` (default: below -20°C), regardless of dew point; or
- Dew point is strictly between `defrostDewpointMin` and `defrostDewpointMax` (defaults -3°C and 5°C), and the minimum is below `defrostEvaporatorMax` (default -15°C).

True caps `boost` or `extraBoost` at `on`; lower modes stay unchanged. Missing evaporator readings, unavailable dew point for the second condition, or an exception return false. This is a heuristic based on temperatures, not a defrost event counter.

### 9. Override everything with cooling when warm enough

If NIBE's average outdoor temperature is strictly above `coolingStartTemp` (default 24°C), return `cooling`. This final rule overrides all heating decisions, including the defrost cap. Forecast-based pre-emptive cooling is commented out.

At the end of a successful mode calculation, `RadiatorHeatDemand::record()` stores the separate radiator temperature decision, calculation timestamp and any boost-hold expiry in `settings.radiatorHeatDemand`. This happens on every calculation, including unchanged or unknown decisions, before the offset calculation or any possible early return in that later work. Hive uses a fresh decision together with the unexpired hold to gate heating of the radiator zone; see [Home Assistant / Hive](integrations-and-data.md#home-assistant--hive).

The overall result is logged and saved as `settings.htgMode` before calculating and sending temperature changes. A later write failure can leave that setting describing a mode whose requested settings were not applied.

## Boost schedule selection

With forecasts enabled:

1. Read and decode `settings.agile_schedule`.
2. Require a non-null weighted forecast temperature; otherwise log an error and return false.
3. Choose `cosy` in every active outdoor-temperature branch.
4. Retain `cosy` when the high-six forecast average exceeds `runLevel1Temp`; this no longer causes an early false return.
5. Return true only strictly inside one of the stored Cosy start/end pairs.

The dormant `constant` schedule branch is unreachable from the current forecast-enabled assignments. Exact schedule start and end instants are excluded. Persisted schedule dates matter; these are timestamped windows, not a daily repeating clock rule. Warm-day eligibility enables the radiator +1°C room-band adjustment and, outside peak import, the UFH preheat margin. Direct scheduled mode promotion requires inactive room compensation as well as `allowBoosts`; with active room compensation the adjusted room targets determine demand.

With forecasts disabled, the following defaults describe the active branches. “3h” and “6h” mean membership in the corresponding stored schedule, whose actual control windows are shortened by offsets. The code performs comparisons in the order shown; changing threshold order can change the table's interpretation.

| NIBE average outdoor temperature | Current outdoor temperature | Boost active? |
| --- | --- | --- |
| >= 12°C | >= `dmTargetOffTemp` (12°C) | No. |
| >= 12°C | Otherwise | 3h schedule. |
| >= 9°C and < 12°C | >= `dmTargetOffTemp` | No. |
| >= 9°C and < 12°C | Otherwise >= `runLevel1Temp` (12°C) | 3h schedule; unreachable with default off threshold 12°C. |
| >= 9°C and < 12°C | Otherwise | 6h schedule. |
| >= 6°C and < 9°C | >= `dmTargetOffTemp` | No. |
| >= 6°C and < 9°C | Otherwise >= `runLevel1Temp` | 3h schedule; unreachable with defaults. |
| >= 6°C and < 9°C | Otherwise >= `runLevel2Temp` (9°C) | 6h schedule. |
| >= 6°C and < 9°C | Otherwise | Yes, continuously. |
| < 6°C | Any | Yes, continuously. |

`boostMaxCost` is not consulted. Exceptions in this function log an error and return false. Generation of the schedules is documented under [Octopus and schedules](integrations-and-data.md#octopus-and-schedules).

## Converting the target into temperature changes

`dmOverride()` uses the external flow temperature, current degree minutes, and current calculated flow temperature to estimate a new offset:

```text
required DM change per minute = (target DM - current DM) / minutesToDm
desired calculated flow      = external flow - required DM change per minute
offset change                = round((desired calculated flow - current calculated flow) / offsetFactor)
```

The defaults are a 30-minute horizon and 2°C per offset step. The code uses PHP `round()`, not floor, despite an older comment saying “round down”. A negative change lowers calculated heating flow temperature and encourages degree minutes to recover; a positive change raises it and encourages a larger deficit.

For example, with external flow 32°C, calculated flow 30°C, current DM -120, and target -180:

```text
desired calculated flow = 32 - ((-180 - -120) / 30) = 34°C
offset change           = round((34 - 30) / 2) = +2
```

This is an estimate recalculated every five minutes, not a promise that the target will be reached in exactly 30 minutes.

**Settings → Heating → Use DM ranges during space heating** defaults to off. With it enabled at NIBE priority `30`, `intermittent` uses −480 to +30 DM, `on` uses −480 to −180 DM, and `boost` uses −480 to −360 DM. The controller estimates the flow target at zero offset and prefers zero when the projected DM stays inside the band until the next five-minute check. When the projection would cross an edge, it steers towards that edge. Once DM is outside an edge, recovery uses the configured degree-minute steering horizon. Offset and minimum-flow limits still apply, so these ranges guide the calculation and cannot guarantee an exact floor. `off`, `extraBoost` and other priorities, including hot water, continue using the configured fixed targets.

While defrost reduction is active, the offset calculation uses the fixed target for the selected mode. For `on` or `intermittent` this is normally −180 DM. This lets the controller lower the flow temperature target so DM can recover and the compressor can slow down. The Activity Log records when defrost reduction suspends the range.

### Heating limits and minimum flow temperature

Normal heating offset limits default to -10 and +10. Each candidate offset is clamped to the applicable range.

For `intermittent`, or **any** mode while `cheapMode !== false`, the upper limit is dynamic:

1. Calculate an offset change toward `dmTargetOff`, using the same formula.
2. Add that change to the current heating offset and clamp to the normal range.
3. Take the larger of this candidate and the special mode limit: `offsetMaxInt` (default 0), or `cheapModeOffsetMax` (default -4) when cheap mode is enabled.

This preserves scope to steer very high degree minutes back down while otherwise limiting sustained demand. Cheap mode changes adjustment limits; it does not directly choose a heating mode or test a price.

For non-cooling modes:

- **Zero offset change:** clamp the heating offset to the applicable range if necessary.
- **Positive change in intermittent/cheap mode:** adjust the heating offset up to the dynamic maximum, without raising minimum flow temperature. The older early return in this branch is commented out.
- **Positive change in other modes:** increase heating offset. If this first reaches its maximum, also set minimum flow temperature to the rounded current calculated flow temperature. If the offset was already at its maximum, increase minimum flow temperature by `offsetChange * offsetFactor`, capped at 60°C.
- **Negative change:** if minimum flow temperature is above the 10°C baseline and is determining calculated flow, lower it first, down to 10°C. If it is above baseline but below calculated flow, reset it to 10°C and lower the heating offset. Otherwise lower the heating offset directly.

Intermittent/cheap operation does not automatically reset an already raised minimum flow temperature to 10°C. Reductions follow the negative-change branch. The initial “prepare minimum flow” write uses rounded calculated flow without an explicit 10–60°C clamp; the 60°C cap applies to the later escalation branch.

In a heating mode, the cooling offset moves one step toward zero only when average outdoor temperature is below `coolingStartTemp - 1` (default 23°C). Some unchanged-minimum-flow branches return early, so this reset is not guaranteed on every pass.

### Cooling adjustment

Cooling uses the same offset-change formula with calculated cooling flow temperature, initially clamping `coolingOffsetCurrent + offsetChange` to the normal offset limits.

It then checks approximate dew point:

- If calculated flow is already below dew point, request current cooling offset +1.
- Otherwise, if `calculatedFlow + 2 * offsetChange` would be below dew point, hold the current offset.

After the dew-point adjustment, the final cooling offset is clamped again to the effective minimum and maximum offsets before deciding whether to PATCH it. At the maximum, the +1 request therefore holds the offset at that limit rather than sending an invalid value such as 11.

The projection uses hard-coded 2 rather than configurable `offsetFactor`. The dew-point branch uses a loose null comparison, so zero dew point is skipped. This is an approximate check, not a complete condensation-control model.

While cooling, the heating offset moves one step toward zero only above `coolingStartTemp + 1` (default 25°C). Minimum heating flow temperature is not changed by the cooling branch.

Only accumulated changes are PATCHed to myUplink: heating offset `47011`, minimum flow temperature `47015`, and/or cooling offset `48739`. An empty change set returns without a write. The heating curve and degree-minute value are never written by this loop.

## Worked mode examples

These use defaults, valid room data, no previous radiator-demand decision, no cold-forecast addition or defrost cap unless stated, and average outdoor temperature below the cooling threshold. Warm-forecast examples reflect the 22 October trial.

| Situation | Decision sequence | Final mode |
| --- | --- | --- |
| Rad 20.5°C, no weather/boost/peak adjustment | Start intermittent; room band raises to at least on. | `on` |
| Rad exactly 20°C, no adjustments | Equality enters the band above 19°C. | `boost` |
| Rad 21.7°C, idle, UFH above 20°C, no adjustments | Room band sets off; no later rule raises it. | `off` |
| Same 21.7°C, but already heating | Room band sets off; cycle preservation raises it. | `intermittent` |
| Rad 20.5°C, inside boost window, no cold/warm forecast | A = +1; room band requests boost; active room compensation skips scheduled promotion. | `boost` |
| Same boost example, but defrost reduction true | Boost is capped after the comfort/boost rules. | `on` |
| Peak window, Rad 20.5°C, UFH 20.3°C, no cold forecast or boost | A = -2; off threshold becomes 19.5°C; idle pump stays off. | `off` |
| Same peak example, UFH 19.4°C | UFH floor overrides the off decision. | `on` |
| Boost window outside peak, Rad 24°C, UFH 20.4°C, default 1°C UFH margin | Radiators remain off; UFH preheat threshold of 20.5°C raises the mode to on. Hive retains its radiator-off target. | `on` |
| Same preheat example, UFH 19.9°C, default X = 1°C | The UFH target is 21°C; a 1.1°C shortfall requests boost, without radiator demand. | `boost` |
| Warm forecast, outside boost and peak windows, Rad 20.8°C, UFH above 20°C, idle | Start nudged off; warm room adjustment is disabled; A = 0; radiator room band raises the mode to on. | `on` |
| Warm forecast, inside a Cosy window outside peak, Rad 20.8°C, UFH above 21°C | Warm room adjustment is disabled; A = +1; radiator room band requests boost; no second scheduled promotion. UFH has no independent demand. | `boost` |
| Boost window, Rad 26°C, UFH 21.2°C, idle pump | Both adjusted room targets are satisfied; active compensation skips scheduled promotion. | `off` |
| Boost window, room compensation disabled or Rad data unavailable, allowed boosts, no warm forecast | Initial intermittent mode is promoted by the fallback scheduled boost. | `boost` |
| Any heating decision, average outdoor temperature 24.1°C | Last rule selects cooling. | `cooling` |

The examples demonstrate code paths rather than results from a physical heat-pump test. `RadiatorHeatDemandTest` exercises the production mode calculation with controlled sensor/window inputs and verifies the resulting persisted radiator demand and Hive targets, including UFH-only demand and threshold adjustments.
