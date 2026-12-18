<?php

namespace App\Exceptions\Auth;

use Exception;
use Illuminate\Support\Facades\Log;

class InvalidMultiFactorAuthException extends Exception
{
    public function report(): void
    {
        Log::error($this->message);
    }

    public function render(): never
    {
        abort(500, $this->message);
    }
}
