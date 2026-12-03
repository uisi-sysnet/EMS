<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\StationController;
use App\Http\Controllers\WaterLevelStationController;
use App\Http\Controllers\AboutController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\ApiFileController;
use App\Http\Controllers\EnvEditorController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\LogController;
use App\Http\Controllers\ApiLogController;
use App\Http\Controllers\SmsController;
use App\Http\Controllers\RecentLogsController;
use App\Http\Controllers\NetworkController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\SeismicStationController;
use App\Http\Controllers\ServicesController;
use App\Http\Controllers\TerminalAuthController;
use App\Http\Controllers\TelegramSettingsController;
use App\Http\Controllers\SentinelSettingsController;
use App\Http\Controllers\CameraController;
use App\Http\Controllers\CalibrationController; 
use App\Models\Camera;

// No public registration: superAdmin/admin create accounts on the User page.
Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:5,1');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

Route::middleware(['role:superAdmin,admin,user'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('home');
    Route::get('/dashboard/report', [DashboardController::class, 'generateReport'])->name('dashboard.report');
    Route::get('/dashboard/data', [DashboardController::class, 'data'])->name('dashboard.data');
    Route::get('/citywatch', [DashboardController::class, 'citywatch'])->name('citywatch');
    Route::get('/citywatch/data', [DashboardController::class, 'citywatchData'])->name('citywatch.data');
});

// Add this to your routes file (web.php) inside the superAdmin middleware group
Route::middleware(['role:superAdmin'])->group(function () {
    Route::post('/change-password', [UserController::class, 'changePassword'])->name('password.change');
    Route::post('/logs/delete-all', [LogController::class, 'deleteAll'])->name('logs.delete-all');
});

Route::middleware(['role:superAdmin,admin'])->group(function () {

    Route::get('/about', [AboutController::class, 'about'])->name('about');
    
    // User Management Routes
    Route::get('/user', [UserController::class, 'index'])->name('user.index');
    Route::post('/user', [UserController::class, 'store'])->name('user.store');
    Route::get('/user/{id}/edit', [UserController::class, 'edit'])->name('user.edit');
    Route::put('/user/{id}', [UserController::class, 'update'])->name('user.update');
    Route::delete('/user/{id}', [UserController::class, 'destroy'])->name('user.destroy');

    Route::get('/sms', [SmsController::class, 'index'])->name('sms.index');

    Route::get('/inventory/stations', [StationController::class, 'index'])->name('inventory.stations.index');
    Route::post('/inventory/stations', [StationController::class, 'store'])->name('inventory.stations.store');
    Route::put('/inventory/stations/{station}', [StationController::class, 'update'])->name('inventory.stations.update');
    Route::get('/inventory/stations/{station}/edit', [StationController::class, 'edit'])->name('inventory.stations.edit');
    Route::delete('/inventory/stations/{station}', [StationController::class, 'destroy'])->name('inventory.stations.destroy');
    Route::post('/inventory/stations/{station_mn}/restore', [StationController::class, 'restore'])->name('inventory.stations.restore');
    Route::get('/inventory/stations/{station_mn}/check-data', [StationController::class, 'checkData'])->name('inventory.stations.check-data');
    Route::post('/inventory/stations/{station_mn}/maintenance', [StationController::class, 'maintenance'])->name('inventory.stations.maintenance');
    Route::delete('/allowed-networks', [ApiKeyController::class, 'destroyIp'])->name('allowed-networks.destroy');

    // Water Level Station Routes (mirrors inventory.stations pattern)
    Route::get('/inventory/water-level-stations', [WaterLevelStationController::class, 'index'])->name('inventory.water-level-stations.index');
    Route::post('/inventory/water-level-stations', [WaterLevelStationController::class, 'store'])->name('inventory.water-level-stations.store');
    Route::put('/inventory/water-level-stations/{station_mn}', [WaterLevelStationController::class, 'update'])->name('inventory.water-level-stations.update');
    Route::get('/inventory/water-level-stations/{station_mn}/edit', [WaterLevelStationController::class, 'edit'])->name('inventory.water-level-stations.edit');
    Route::delete('/inventory/water-level-stations/{station_mn}', [WaterLevelStationController::class, 'destroy'])->name('inventory.water-level-stations.destroy');
    Route::post('/inventory/water-level-stations/{station_mn}/restore', [WaterLevelStationController::class, 'restore'])->name('inventory.water-level-stations.restore');
    Route::get('/inventory/water-level-stations/{station_mn}/check-data', [WaterLevelStationController::class, 'checkData'])->name('inventory.water-level-stations.check-data');
    Route::post('/inventory/water-level-stations/{station_mn}/sms-test', [WaterLevelStationController::class, 'smsTest'])->name('inventory.water-level-stations.sms-test');
    Route::get('/inventory/water-level-stations/{station_mn}/sms-test', [WaterLevelStationController::class, 'smsTestStatus'])->name('inventory.water-level-stations.sms-test-status');
    Route::post('/inventory/water-level-stations/{station_mn}/maintenance', [WaterLevelStationController::class, 'maintenance'])->name('inventory.water-level-stations.maintenance');
    Route::post('/inventory/water-level-stations/{station_mn}/restart', [WaterLevelStationController::class, 'stationRestart'])->name('inventory.water-level-stations.restart');
    Route::post('/inventory/water-level-gateway/restart', [WaterLevelStationController::class, 'gatewayRestart'])->name('inventory.water-level-gateway.restart');
    Route::get('/inventory/water-level-commands/{id}', [WaterLevelStationController::class, 'commandStatus'])->whereNumber('id')->name('inventory.water-level-commands.status');
    Route::get('/inventory/water-level-gateway', [WaterLevelStationController::class, 'gateway'])->name('inventory.water-level-gateway');
    Route::post('/inventory/water-level-gateway', [WaterLevelStationController::class, 'gatewaySave'])->name('inventory.water-level-gateway.save');

    Route::get('/env-editor', [EnvEditorController::class, 'index'])->name('env.editor');
    Route::get('/load-env', [EnvEditorController::class, 'load'])->name('env.load');
    Route::post('/save-env', [EnvEditorController::class, 'save'])->name('env.save');

    Route::get('/env/mqtt-editor', [EnvEditorController::class, 'mqttIndex'])->name('mqtt.editor');
    Route::get('/env/mqtt/load', [EnvEditorController::class, 'loadMqtt'])->name('env.mqtt.load');
    Route::post('/env/mqtt/save', [EnvEditorController::class, 'saveMqtt'])->name('env.mqtt.save');
    Route::post('/env/mqtt/peek', [EnvEditorController::class, 'peekMqtt'])->name('env.mqtt.peek');

    Route::get('/api-editor', [ApiKeyController::class, 'index'])->name('api.editor');
    Route::post('/api-keys/save', [ApiKeyController::class, 'save'])->name('api.keys.save');
    Route::get('/api-keys/generate', [ApiKeyController::class, 'generate'])->name('api.keys.generate');
    Route::delete('/api-keys/{token}', [ApiKeyController::class, 'destroy'])->name('api.keys.destroy');

    Route::post('/allowed-networks', [ApiKeyController::class, 'store'])->name('allowed-networks.store');
    Route::delete('/allowed-networks/{cidr}', [ApiKeyController::class, 'destroyIp'])->name('allowed-networks.destroy');

    Route::get('/logs', [LogController::class, 'index'])->name('logs.index');
    Route::get('/logs/export', [LogController::class, 'exportCsv'])->name('logs.export');
    Route::post('/logs/mark-as-seen', [LogController::class, 'markAsSeen'])->name('logs.mark-as-seen');

    Route::get('/api-logs', [ApiLogController::class, 'index'])->name('api-logs.index');
    Route::get('/api-logs/export', [ApiLogController::class, 'exportCsv'])->name('api-logs.export');
    Route::post('/api-logs/mark-as-seen', [ApiLogController::class, 'markAsSeen'])->name('api-logs.mark-as-seen');

    Route::get('/recent-logs', [RecentLogsController::class, 'index'])->name('recent-logs');
    Route::get('/recent-logs/count', [RecentLogsController::class, 'count'])->name('recent-logs.count');
    Route::post('/mark-log-seen', [RecentLogsController::class, 'markLogAsSeen'])->name('recent-logs.mark-seen');
    Route::post('/mark-all-logs-seen', [RecentLogsController::class, 'markAllAsSeen'])->name('logs.mark-all-seen');

    Route::get('/network', [NetworkController::class, 'index'])->name('network.index');
    Route::get('/network/load', [NetworkController::class, 'load'])->name('network.load');
    Route::post('/network/save', [NetworkController::class, 'save'])->name('network.save');
    Route::post('/network/restart-eth', [NetworkController::class, 'restartEth'])->name('network.restart-eth');

    Route::get('/maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
    Route::get('/maintenance/interfaces', [MaintenanceController::class, 'interfaces'])->name('maintenance.interfaces');
    Route::post('/maintenance/ping', [MaintenanceController::class, 'ping'])->name('maintenance.ping');
    Route::post('/maintenance/traceroute', [MaintenanceController::class, 'traceroute'])->name('maintenance.traceroute');   

    Route::get('/seismic-stations', [SeismicStationController::class, 'index'])->name('seismic-stations.index');
    Route::post('/seismic-stations', [SeismicStationController::class, 'store'])->name('seismic-stations.store');
    Route::get('/seismic-stations/future-readings', [SeismicStationController::class, 'futureReadings'])->name('seismic-stations.future');
    Route::delete('/seismic-stations/future-readings', [SeismicStationController::class, 'deleteFutureReadings'])->name('seismic-stations.future.delete');
    Route::get('/seismic-stations/{station_id}/edit', [SeismicStationController::class, 'edit']);
    Route::put('/seismic-stations/{station_id}', [SeismicStationController::class, 'update'])->name('seismic-stations.update');
    Route::post('/seismic-stations/{station_id}/maintenance', [SeismicStationController::class, 'maintenance'])->name('seismic-stations.maintenance');
    Route::delete('/seismic-stations/{station_id}', [SeismicStationController::class, 'destroy'])->name('seismic-stations.destroy');

    Route::get('/maintenance/services', [ServicesController::class, 'index'])->name('services.index');
    Route::get('/maintenance/services/status', [ServicesController::class, 'status'])->name('services.status');
    Route::post('/maintenance/services/{service}/action', [ServicesController::class, 'action'])->name('services.action');
    Route::post('/maintenance/terminal/token', [TerminalAuthController::class, 'issue'])->name('terminal.token');
    Route::get('/maintenance/terminal', [ServicesController::class, 'terminal'])->name('services.terminal');

    Route::get('/maintenance/cameras', [CameraController::class, 'index'])->name('cameras.index');
    Route::post('/maintenance/cameras', [CameraController::class, 'store'])->name('cameras.store');
    Route::put('/maintenance/cameras/{camera}', [CameraController::class, 'update'])->name('cameras.update');
    Route::delete('/maintenance/cameras/{camera}', [CameraController::class, 'destroy'])->name('cameras.destroy');
    Route::post('/maintenance/cameras/{camera}/refresh', [CameraController::class, 'refresh'])->name('cameras.refresh');
    Route::get('/maintenance/cameras/live', [CameraController::class, 'live'])->name('cameras.live');
    Route::post('/cctv-stream/{slug}/ptz', [CameraController::class, 'ptz'])->name('cameras.ptz');
    
    Route::get('/dashboard/report/image', [DashboardController::class, 'generateImageReport'])
    ->name('dashboard.report.image');

    Route::get('/settings/telegram', [TelegramSettingsController::class, 'edit'])->name('settings.telegram.edit');
    Route::put('/settings/telegram', [TelegramSettingsController::class, 'update'])->name('settings.telegram.update');
    Route::post('/settings/telegram/test', [TelegramSettingsController::class, 'test'])->name('settings.telegram.test');

    Route::get('/settings/sentinel', [SentinelSettingsController::class, 'edit'])->name('settings.sentinel.edit');
    Route::put('/settings/sentinel', [SentinelSettingsController::class, 'update'])->name('settings.sentinel.update');
    Route::post('/settings/sentinel/test', [SentinelSettingsController::class, 'test'])->name('settings.sentinel.test');
    
    Route::get('/inventory/cameras', [CameraController::class, 'index'])->name('inventory.cameras.index');
    Route::get('/inventory/cameras/live', [CameraController::class, 'live'])->name('inventory.cameras.live');
    Route::post('/inventory/cameras', [CameraController::class, 'store'])->name('inventory.cameras.store');
    Route::put('/inventory/cameras/{id}', [CameraController::class, 'update'])->name('inventory.cameras.update');
    Route::get('/inventory/cameras/{id}/edit', [CameraController::class, 'edit'])->name('inventory.cameras.edit');
    Route::delete('/inventory/cameras/{id}', [CameraController::class, 'destroy'])->name('inventory.cameras.destroy');
    Route::get('/inventory/cameras/export', [CameraController::class, 'export'])->name('inventory.cameras.export');
    Route::get('/inventory/cameras/download-format', [CameraController::class, 'downloadFormat'])->name('cameras.download-format');
    Route::post('/inventory/cameras/import', [CameraController::class, 'import'])->name('inventory.cameras.import');
    /* Route::patch('/inventory/cameras/{id}/restore', [CameraController::class, 'restore'])->name('inventory.cameras.restore'); */

    Route::get('/settings/calibration', [CalibrationController::class, 'index'])->name('settings.calibration.index'); 

    Route::prefix('settings/calibration')->group(function () {
        Route::post('/test', [CalibrationController::class, 'test'])->name('settings.calibration.test');
        Route::get('/{id}/fetch-response', [CalibrationController::class, 'fetchResponse'])->name('settings.calibration.fetch-response'); 
        Route::post('/', [CalibrationController::class, 'store'])->name('settings.calibration.store');
        Route::get('/{id}', [CalibrationController::class, 'show'])->name('settings.calibration.show');
        Route::put('/{id}', [CalibrationController::class, 'update'])->name('settings.calibration.update');
        Route::delete('/{id}', [CalibrationController::class, 'destroy'])->name('settings.calibration.destroy');
    });
});