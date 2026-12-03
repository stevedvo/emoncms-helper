<?php
	use App\Http\Controllers\WeatherController;
	use App\Http\Controllers\HiveDataController;
	use App\Http\Controllers\SolaXScheduleAutomationController;
	use Illuminate\Http\Request;
	use Illuminate\Support\Facades\Route;

	/*
	|--------------------------------------------------------------------------
	| API Routes
	|--------------------------------------------------------------------------
	|
	| Here is where you can register API routes for your application. These
	| routes are loaded by the RouteServiceProvider and all of them will
	| be assigned to the "api" middleware group. Make something great!
	|
	*/

	Route::middleware('auth:sanctum')->get('/user', function(Request $request)
	{
		return $request->user();
	});

	Route::post("/weather_data", [WeatherController::class, "receiveWeatherData"]);
	Route::post('/hive_data', [HiveDataController::class, 'receive'])->name('hive-data.receive');
	Route::post('/solax-schedule/claim', [SolaXScheduleAutomationController::class, 'claim']);
	Route::post('/solax-schedule/result', [SolaXScheduleAutomationController::class, 'result']);
