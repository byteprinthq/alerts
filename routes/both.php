<?php

declare(strict_types=1);

use Alerts\AlertsController;
use Illuminate\Support\Facades\Route;

// The same for one server and for the owner of the panel. Each action checks its own right.
Route::controller(AlertsController::class)->whereNumber(['place', 'rule', 'post'])->group(function (): void {
    Route::get('/', 'index');
    Route::get('/history', 'history');
    Route::get('/posts/{post}', 'post');
    Route::post('/places', 'makePlace');
    Route::put('/places/{place}', 'changePlace');
    Route::delete('/places/{place}', 'dropPlace');
    Route::put('/places/{place}/on', 'turnPlace');
    Route::post('/places/{place}/take', 'takePlace');
    Route::post('/places/{place}/key', 'key');
    Route::post('/places/{place}/test', 'test');
    Route::post('/rules', 'makeRules');
    Route::put('/rules/{rule}', 'changeRule');
    Route::delete('/rules/{rule}', 'dropRule');
    Route::put('/rules/{rule}/on', 'turnRule');
});
