@extends('layouts.control-panel')
@section('title', 'Hive feedback')
@section('content')
	<div class="page-heading">
		<div>
			<div class="eyebrow">HOME ASSISTANT</div>
			<h1>Hive feedback</h1>
			<p class="intro">Inspect the latest update received from Home Assistant.</p>
		</div>
		<a class="button secondary" href="{{ route('settings.hive') }}">Refresh</a>
	</div>
	<div class="notice information">
		<div>
			<strong>Hive feedback is active.</strong> A usable Hive temperature backs up radiator emonTH readings. Confirmed target temperatures avoid repeated Hive commands. The shared room sensor history limit is {{ $maxAge }} minutes.
		</div>
	</div>
	<div class="notice {{ $feedback ? 'information' : 'error' }}">
		<div>
			@if($feedback)
				<strong>Recent report from an available thermostat.</strong> HA last reported at {{ $feedback['reportedAt']->setTimezone('Europe/London')->format('d M Y H:i:s T') }}. The reported room temperature is {{ $feedback['temperature'] ?? 'unavailable' }}°C and target is {{ $feedback['targetTemperature'] ?? 'unavailable' }}°C.
			@else
				<strong>Feedback is not currently usable for controls.</strong> Check the entity ID, availability, Celsius unit and report/receipt timestamps. The existing temperature and command fallbacks remain available.
			@endif
		</div>
	</div>
	@if(!$configured)
		<div class="notice error" role="alert">
			<div>
				<strong>The receiver needs its shared secret.</strong> Set HA_HIVE_DATA_TOKEN in the app’s .env file before sending updates.
			</div>
		</div>
	@endif
	@if($invalid)
		<div class="notice error" role="alert">
			<div>The saved snapshot could not be read. The next valid update will replace it.</div>
		</div>
	@endif
	<section class="panel" aria-labelledby="hive-payload-heading">
		<div class="section-heading">
			<div>
				<div class="eyebrow">LATEST UPDATE</div>
				<h2 id="hive-payload-heading">Received payload</h2>
			</div>
			@if($receivedAt)
				<time class="pill neutral" datetime="{{ $receivedAt->toIso8601String() }}">{{ $receivedAt->format('d M Y H:i:s T') }}</time>
			@endif
		</div>
		@if($payload !== null)
			<div class="hive-data-body">
				<p class="field-help">Time shown is when this app received the update. Any Home Assistant report timestamps remain visible in the payload below.</p>
				<pre class="hive-data-payload">{{ $payload }}</pre>
			</div>
		@else
			<div class="empty-state">No readable Hive update has been received yet. Send the test request from Home Assistant, then refresh this page.</div>
		@endif
	</section>
@endsection
