<?php

use App\\Http\\Controllers\\Certificates\\AcmeHttpChallengeController;
use Illuminate\\Support\\Facades\\Route;

Route::get('/.well-known/acme-challenge/{token}', AcmeHttpChallengeController::class)
    ->where('token', '[A-Za-z0-9_-]+')
    ->name('acme.http-challenge');
