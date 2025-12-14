<?php

use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

// Public telemetry channels for each flight
Broadcast::channel('telemetry.flight.{flightId}', function ($user, $flightId) {
    // Allow public access to telemetry data
    return true;
});


