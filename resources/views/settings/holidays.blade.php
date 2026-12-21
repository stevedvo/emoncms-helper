@extends('layouts.control-panel')
@section('title', 'Holiday Mode')
@section('content')
	<div class="page-heading">
		<div>
			<h1>Holiday Mode</h1>
			<p class="intro">Schedule lower heating targets for the radiator (Rad) zone, the underfloor heating (UFH) zone, or both.</p>
		</div>
		<a class="button secondary" href="{{ route('settings') }}">Back to Settings</a>
	</div>
	@if($errors->any())
		<div class="notice error" role="alert">
			<ul>
				@foreach($errors->all() as $error)
					<li>{{ $error }}</li>
				@endforeach
			</ul>
		</div>
	@endif
	<section class="panel settings-section holiday-settings" id="holiday-editor" aria-labelledby="holiday-heading">
		<div class="section-heading">
			<h2 id="holiday-heading">{{ $holiday ? 'Edit schedule' : 'Add a schedule' }}</h2>
			<span class="pill neutral">UK local time</span>
		</div>
		<form class="holiday-form" method="post" action="{{ $holiday ? route('settings.holidays.update', $holiday) : route('settings.holidays.store') }}">
			@csrf
			@if($holiday)
				@method('PUT')
			@endif
			<div class="holiday-fields">
				@foreach(['starts_at' => 'From', 'ends_at' => 'To'] as $field => $label)
					<div>
						<label for="holiday-{{ $field }}">{{ $label }}</label>
						<input type="datetime-local" id="holiday-{{ $field }}" name="{{ $field }}" value="{{ old($field, $holiday?->$field->setTimezone($timezone)->format('Y-m-d\TH:i')) }}" required @if($errors->has($field)) aria-invalid="true" @endif>
					</div>
				@endforeach
				@foreach(['rad_reduction' => 'Rad zone', 'ufh_reduction' => 'UFH zone'] as $field => $label)
					@php($value = old($field, $holiday?->$field))
					<div>
						<label for="holiday-{{ $field }}">{{ $label }}</label>
						<select id="holiday-{{ $field }}" name="{{ $field }}" @if($errors->has($field) || $errors->has('zones')) aria-invalid="true" @endif>
							<option value="" @selected($value === null || $value === '')>Normal operation</option>
							<option value="0" @selected((string)$value === '0')>On holiday at 0°C reduction</option>
							@for($reduction = 1; $reduction <= \App\Models\HolidaySchedule::MAX_REDUCTION; $reduction++)
								<option value="{{ $reduction }}" @selected((string)$value === (string)$reduction)>Reduce by {{ $reduction }}°C</option>
							@endfor
						</select>
					</div>
				@endforeach
			</div>
			<div class="holiday-help">
				<p>The schedule ends at the To time. Overlapping schedules use the largest reduction for each zone.</p>
				<p>When both zones are away, the app pauses new hot-water recharges and boosts. A recharge already running can finish. The heat pump’s own schedules and periodic cycles run independently.</p>
			</div>
			<div class="holiday-actions">
				<button class="button primary" type="submit">{{ $holiday ? 'Save schedule' : 'Add schedule' }}</button>
				@if($holiday)
					<a class="button secondary" href="{{ route('settings.holidays') }}">Cancel edit</a>
				@endif
			</div>
		</form>
	</section>
	<section class="panel settings-section holiday-settings" aria-labelledby="saved-holidays-heading">
		<div class="section-heading">
			<h2 id="saved-holidays-heading">Saved schedules</h2>
		</div>
		@forelse($schedules as $schedule)
			<div class="holiday-row">
				<div>
					<time datetime="{{ $schedule->starts_at->toIso8601String() }}">{{ $schedule->starts_at->setTimezone($timezone)->format('D j M Y, H:i T') }}</time>
					<span> to </span>
					<time datetime="{{ $schedule->ends_at->toIso8601String() }}">{{ $schedule->ends_at->setTimezone($timezone)->format('D j M Y, H:i T') }}</time>
				</div>
				<div class="holiday-zones">
					@if($schedule->rad_reduction !== null)
						<span>Rad targets reduced by {{ $schedule->rad_reduction }}°C</span>
					@endif
					@if($schedule->ufh_reduction !== null)
						<span>UFH thresholds reduced by {{ $schedule->ufh_reduction }}°C</span>
					@endif
				</div>
				@if($now < $schedule->starts_at)
					<span class="pill neutral">Scheduled</span>
				@elseif($now < $schedule->ends_at)
					<span class="pill green">Active</span>
				@else
					<span class="pill neutral">Ended</span>
				@endif
				<div class="holiday-actions">
					<a class="button secondary" href="{{ route('settings.holidays.edit', $schedule) }}#holiday-editor">Edit</a>
					<form method="post" action="{{ route('settings.holidays.destroy', $schedule) }}">
						@csrf
						@method('DELETE')
						<button class="button secondary" type="submit">Remove</button>
					</form>
				</div>
			</div>
		@empty
			<p class="panel-note">No holiday schedules yet.</p>
		@endforelse
	</section>
@endsection
