<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\FlightController;
use App\Http\Controllers\TestBroadcastController;

Route::get('/flights', [FlightController::class, 'index']);
Route::get('/test-broadcast', [TestBroadcastController::class, 'test']);

