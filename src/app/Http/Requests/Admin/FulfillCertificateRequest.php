<?php

namespace App\\Http\\Requests\\Admin;

use App\\Models\\AppSettings;
use Illuminate\\Foundation\\Http\\FormRequest;

class FulfillCertificateRequest extends FormRequest
{
    protected $errorBag = 'fulfillment_error';

    public function authorize(): bool
    {
        return $this->user()?->can('update', AppSettings::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'certificate' => ['required', 'string', 'max:1000000'],
            'intermediate_chain' => ['nullable', 'string', 'max:1000000'],
            'trusted_ca_bundle' => ['nullable', 'string', 'max:1000000'],
        ];
    }
}
