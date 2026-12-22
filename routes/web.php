<?php
	use Illuminate\Support\Facades\Route;
	use App\Http\Controllers\DashboardController;
	use App\Http\Controllers\SettingsController;
	use App\Http\Controllers\SessionController;
	use App\Http\Controllers\LogBrowserController;
	use App\Http\Controllers\HiveDataController;
	use App\Http\Controllers\HolidayScheduleController;
	use App\Http\Controllers\BatteryController;
	use App\Http\Controllers\SolaXScheduleAutomationController;

	/*
	|--------------------------------------------------------------------------
	| Web Routes
	|--------------------------------------------------------------------------
	|
	| Here is where you can register web routes for your application. These
	| routes are loaded by the RouteServiceProvider and all of them will
	| be assigned to the "web" middleware group. Make something great!
	|
	*/

	Route::middleware('guest')->group(function()
	{
		Route::get('/login', [SessionController::class, 'create'])->name('login');
		Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:6,1');
	});

	Route::middleware('auth')->group(function()
	{
		Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
		Route::redirect('/home', '/');
		Route::get('/dashboard/feeds', [DashboardController::class, 'feeds'])->name('dashboard.feeds');
		Route::get('/battery', [BatteryController::class, 'show'])->name('battery');
		Route::post('/battery/schedule/pair', [SolaXScheduleAutomationController::class, 'pair'])->name('battery.schedule.pair');
		Route::post('/battery/schedule/manual-change', [SolaXScheduleAutomationController::class, 'manualChange'])->name('battery.schedule.manual-change');
		Route::put('/battery/charging-windows/{window}', [BatteryController::class, 'updateWindow'])->where('window', '[12]')->name('battery.charging-windows.update');
		Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
		Route::get('/settings/holidays', [HolidayScheduleController::class, 'index'])->name('settings.holidays');
		Route::post('/settings/holidays', [HolidayScheduleController::class, 'store'])->name('settings.holidays.store');
		Route::get('/settings/holidays/{holiday}/edit', [HolidayScheduleController::class, 'index'])->whereNumber('holiday')->name('settings.holidays.edit');
		Route::put('/settings/holidays/{holiday}', [HolidayScheduleController::class, 'update'])->whereNumber('holiday')->name('settings.holidays.update');
		Route::delete('/settings/holidays/{holiday}', [HolidayScheduleController::class, 'destroy'])->whereNumber('holiday')->name('settings.holidays.destroy');
		Route::get('/settings/hive', [HiveDataController::class, 'show'])->name('settings.hive');
		Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
		Route::put('/settings/tariff', [SettingsController::class, 'updateTariff'])->name('settings.tariff.update');
		Route::put('/settings/solax-schedule', [SettingsController::class, 'updateSolaXSchedule'])->name('settings.solax-schedule.update');
		Route::get('/logs/{type}', [LogBrowserController::class, 'index'])->whereIn('type', ['activity', 'api'])->name('logs.index');
		Route::post('/logs/{type}/searches', [LogBrowserController::class, 'store'])->whereIn('type', ['activity', 'api'])->name('logs.searches.store');
		Route::delete('/logs/{type}/searches/{search}', [LogBrowserController::class, 'destroy'])->whereIn('type', ['activity', 'api'])->whereNumber('search')->name('logs.searches.destroy');
		Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
	});
