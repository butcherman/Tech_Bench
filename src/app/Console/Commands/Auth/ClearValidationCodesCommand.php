<?php

namespace App\Console\Commands\Auth;

use App\Models\UserVerificationCode;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('auth:clear-validation-codes')]
#[Description('Remove expired Authorization Codes')]
class ClearValidationCodesCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle()
    {
        Log::debug('Running auth:clear-validation-codes command');

        $codeList = UserVerificationCode::expired()->get();

        $count = $codeList->count();

        UserVerificationCode::destroy($codeList);

        Log::debug('Cleared '.$count.' verification codes.');

        $this->line('Cleared '.$count.' verification codes.');
    }
}
