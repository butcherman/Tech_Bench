<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Inertia\Inertia;

class TwoFactorSetupEmailController extends Controller
{
    //
    public function setup()
    {
        return Inertia::render('Auth/TwoFactorSetupEmail');
    }

    public function verify()
    {
        return 'confirmation';
    }
}
