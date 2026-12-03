@extends('layouts.control-panel')
@section('title', 'Battery')

@section('content')
	<div class="page-heading">
		<div>
			<h1>Battery</h1>
			<p class="intro">The latest battery and inverter readings reported to SolaX Cloud.</p>
		</div>
		@if($configured)
			<a class="button secondary" href="{{ route('battery') }}">Refresh</a>
		@endif
	</div>

	@if(!$configured)
		<div class="notice information">
			<div>
				<strong>Connect SolaX Cloud.</strong> Set <code>SOLAX_CLIENT_ID</code>, <code>SOLAX_CLIENT_SECRET</code> and <code>SOLAX_INVERTER_SERIAL</code> in the app’s <code>.env</code> file. Use a <a href="https://developer.solaxcloud.com/home">SolaX Developer Portal</a> application with Data Monitoring Service access.
			</div>
		</div>
	@elseif($error)
		<div class="notice error" role="alert">{{ $error }}</div>
	@else
		@foreach($sections as $key => $section)
			<section aria-labelledby="{{ $key }}-heading">
				<h2 id="{{ $key }}-heading">{{ $section['title'] }}</h2>
				@if($section['error'])
					<div class="notice error" role="alert">{{ $section['error'] }}</div>
				@else
					@forelse($section['devices'] as $device)
						<p class="battery-report">
							@if($device['serial'])
								<span>{{ $device['serial'] }} · </span>
							@endif
							@if($device['reportedAt'])
								Reported <time datetime="{{ $device['reportedAt']->toIso8601String() }}">{{ $device['reportedAt']->format('j M Y, H:i:s T') }}</time>
								({{ $device['reportedAt']->diffForHumans() }})
							@else
								Report time unavailable
							@endif
						</p>
						<div class="metric-grid">
							@foreach($device['readings'] as $reading)
								<div class="metric-card">
									<div class="metric-label">{{ $reading['label'] }}</div>
									@if($reading['value'] === null)
										<div class="metric-value">—</div>
										<div class="metric-foot">Unavailable</div>
									@else
										<div class="metric-value">{{ $reading['value'] }}<small>{{ $reading['unit'] }}</small></div>
										@if($reading['direction'])
											<div class="metric-foot">{{ $reading['direction'] }}</div>
										@endif
									@endif
								</div>
							@endforeach
						</div>
					@empty
						<div class="notice information">
							<div>
								SolaX returned no {{ strtolower($section['title']) }} readings.
								@if($key === 'battery')
									If your battery has its own serial number in SolaX Cloud, set <code>SOLAX_BATTERY_SERIAL</code> in the app’s <code>.env</code> file.
								@else
									Check that the inverter is online and its serial number matches <code>SOLAX_INVERTER_SERIAL</code>.
								@endif
							</div>
						</div>
					@endforelse
				@endif
			</section>
		@endforeach
	@endif

	@if($configured)
		@include('battery.cloud-charging-windows')
	@endif
	@if($scheduleConfigured)
		@include('battery.charging-windows')
	@endif
@endsection
