<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/*
|------------------------------------------------------------------------------
| Administrative Channel for Broadcasting Admin Level Events
|------------------------------------------------------------------------------
*/

Broadcast::channel('administration-channel', function (User $user) {
    Log::debug(
        'User '.$user->username.' connecting to Administration Broadcast Channel'
    );

    return Gate::allows('admin-link', $user);
});
