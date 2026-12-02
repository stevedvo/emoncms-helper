<section class="battery-schedule" id="charging-windows" aria-labelledby="charging-windows-heading">
	<h2 id="charging-windows-heading">Charging windows</h2>
	@foreach([1, 2] as $number)
		@if($errors->getBag('chargingWindow'.$number)->any())
			<div class="notice error" role="alert">
				<div>
					<strong>Window {{ $number }}</strong>
					<ul>
						@foreach($errors->getBag('chargingWindow'.$number)->all() as $message)
							<li>{{ $message }}</li>
						@endforeach
					</ul>
				</div>
			</div>
		@endif
	@endforeach

	@if(!$scheduleConfigured)
		<div class="notice information">
			<div>Set <code>SOLAX_MODBUS_HOST</code> to the inverter’s local IP address or hostname to edit its charging windows.</div>
		</div>
	@elseif($scheduleError)
		<div class="notice error" role="alert">{{ $scheduleError }}</div>
	@else
		<p class="battery-report">These settings apply in Force Time Use mode. Times use the inverter’s clock.</p>
		<div class="charge-window-grid">
			@foreach($windows as $number => $window)
				<form class="panel charge-window" method="post" action="{{ route('battery.charging-windows.update', ['window' => $number]) }}" aria-labelledby="charge-window-{{ $number }}">
					@csrf
					@method('PUT')
					<input type="hidden" name="revision" value="{{ $window['revision'] }}">
					<h3 id="charge-window-{{ $number }}">Window {{ $number }}</h3>
					<div class="charge-window-fields">
						<div class="setting-field">
							<label for="charge-start-{{ $number }}">Start charge time</label>
							<div class="input-unit">
								<input type="time" id="charge-start-{{ $number }}" name="startTime" value="{{ $window['values']['startTime'] }}" required>
							</div>
						</div>
						<div class="setting-field">
							<label for="charge-end-{{ $number }}">End charge time</label>
							<div class="input-unit">
								<input type="time" id="charge-end-{{ $number }}" name="endTime" value="{{ $window['values']['endTime'] }}" required>
							</div>
						</div>
						<div class="setting-field">
							<label for="charge-capacity-{{ $number }}">Charge max capacity</label>
							<div class="input-unit">
								<input type="number" id="charge-capacity-{{ $number }}" name="maxCapacity" value="{{ $window['values']['maxCapacity'] }}" min="{{ \App\Services\SolaXChargeSchedule::MIN_CAPACITY }}" max="{{ \App\Services\SolaXChargeSchedule::MAX_CAPACITY }}" step="1" required>
								<span>%</span>
							</div>
						</div>
					</div>
					<button class="button primary" type="submit">Save window {{ $number }}</button>
				</form>
			@endforeach
		</div>
	@endif
</section>
