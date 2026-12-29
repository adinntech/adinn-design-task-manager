<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// Live calendar: only the roles that have a calendar may listen.
Broadcast::channel('operations-calendar', function ($user) {
    return in_array($user->role, ['admin', 'operations', 'operations_head', 'printing_manager', 'printer'], true);
});
