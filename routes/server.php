<?php

// /api/client/servers/{server}/extensions/alerts. The panel lets every person of a server through.
require __DIR__.'/both.php';

// The push address of an uptime monitor belongs to one server.
Route::put('/monitor', [Alerts\AlertsController::class, 'setMonitor']);
Route::delete('/monitor', [Alerts\AlertsController::class, 'dropMonitor']);
