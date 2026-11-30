<?php

namespace App\Http\Requests\Auth;

use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest as RequestsTwoFactorLoginRequest;

class TwoFactorLoginRequest extends RequestsTwoFactorLoginRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'code' => 'nullable|string',
            'recovery_code' => 'nullable|string',
            'remember_device' => 'nullable|boolean',
        ];
    }
}
