<section class="panel settings-section tariff-settings" id="solax-schedule" aria-labelledby="solax-schedule-heading">
	<div class="section-heading">
		<h2 id="solax-schedule-heading">SolaX charging schedule</h2>
		<span class="pill neutral">UK local time</span>
	</div>
	<p class="panel-note">Connect the Chrome extension on the <a href="{{ route('battery') }}#cloud-charging-windows">Battery page</a> and keep the signed-in SolaX Work Mode window open. Set Window 2 to 22:00–00:00 in Work Mode.</p>
	<form method="post" action="{{ route('settings.solax-schedule.update') }}">
		@csrf
		@method('PUT')
		<div class="toggle-heading solax-schedule-toggle">
			<label for="solax-schedule-enabled">Automatically switch Window 1</label>
			<div class="switch">
				<input type="hidden" name="solax[enabled]" value="0">
				<input type="checkbox" id="solax-schedule-enabled" name="solax[enabled]" value="1" @checked(old('solax.enabled', $solaxSchedule['enabled']))>
				<span class="switch-track" aria-hidden="true"></span>
			</div>
		</div>
		<div class="tariff-time-grid tariff-subsection">
			@foreach(['afternoon' => 'Daily at 10:00', 'early' => 'Daily at 17:00'] as $period => $heading)
				<div class="tariff-time-window">
					<h3>{{ $heading }}</h3>
					@foreach(['Start' => 'Start charge time', 'End' => 'End charge time'] as $boundary => $label)
						@php($field = $period.$boundary)
						<div>
							<label for="solax-{{ $field }}">{{ $label }}</label>
							<input type="time" id="solax-{{ $field }}" name="solax[{{ $field }}]" value="{{ old('solax.'.$field, $solaxSchedule[$field]) }}" required>
						</div>
					@endforeach
				</div>
			@endforeach
		</div>
		<div class="save-bar">
			<p>Four retries are scheduled five minutes apart. If the update still fails, the app emails the administrator.</p>
			<button class="button primary" type="submit">Save SolaX schedule</button>
		</div>
	</form>
</section>
