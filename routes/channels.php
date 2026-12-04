<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (string) $user->id === (string) $id;
});

// Live device updates for the dashboard and device pages.
Broadcast::channel('devices', function ($user) {
    return $user->hasPermission('devices.view');
});
