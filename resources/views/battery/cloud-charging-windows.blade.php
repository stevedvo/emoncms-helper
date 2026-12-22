<section class="battery-schedule" id="cloud-charging-windows" data-inverter-serial="{{ $cloudInverterSerial }}" aria-labelledby="cloud-charging-windows-heading">
	<div class="section-heading cloud-schedule-heading">
		<div>
			<h2 id="cloud-charging-windows-heading">SolaX Cloud charging windows</h2>
			<p class="battery-report">Open your inverter’s Manage → Remote Settings → Work Mode in Chrome. Times use the inverter’s clock.</p>
		</div>
		<button class="button secondary" type="button" data-read-charge-windows disabled>Read windows</button>
	</div>
	<p class="battery-report" role="status">Load the SolaX Charging Windows Chrome extension, then reload this page.</p>
	<form class="panel cloud-schedule-pair" method="post" action="{{ route('battery.schedule.pair') }}" data-solax-schedule-pair data-manual-change-url="{{ route('battery.schedule.manual-change', [], false) }}">
		@csrf
		<p class="battery-report" role="status">Connect this Chrome profile to run the <a href="{{ route('settings') }}#solax-schedule">automatic charging schedule</a>.</p>
		<button class="button secondary" type="submit" disabled>Connect Chrome for automation</button>
	</form>
	<div class="charge-window-grid">
		@foreach([1, 2] as $number)
			<form class="panel charge-window" data-charge-window="{{ $number }}" aria-labelledby="cloud-charge-window-{{ $number }}">
				<h3 id="cloud-charge-window-{{ $number }}">Window {{ $number }}</h3>
				<fieldset class="cloud-charge-fields" disabled>
					<div class="charge-window-fields">
						<div class="setting-field">
							<label for="cloud-charge-start-{{ $number }}">Start charge time</label>
							<div class="input-unit">
								<input type="time" id="cloud-charge-start-{{ $number }}" name="startTime" required>
							</div>
						</div>
						<div class="setting-field">
							<label for="cloud-charge-end-{{ $number }}">End charge time</label>
							<div class="input-unit">
								<input type="time" id="cloud-charge-end-{{ $number }}" name="endTime" required>
							</div>
						</div>
						<div class="setting-field">
							<label for="cloud-charge-capacity-{{ $number }}">Charge max capacity</label>
							<div class="input-unit">
								<input type="number" id="cloud-charge-capacity-{{ $number }}" name="maxCapacity" min="5" max="100" step="1" required>
								<span>%</span>
							</div>
						</div>
					</div>
					<button class="button primary" type="submit">Save window {{ $number }}</button>
				</fieldset>
			</form>
		@endforeach
	</div>
</section>
