<?php

namespace App\\Http\\Requests\\Admin;

use App\\Models\\AppSettings;
use Illuminate\\Foundation\\Http\\FormRequest;
use Illuminate\\Validation\\Rule;

class CreateCertificateRequest extends FormRequest
{
    protected $errorBag = 'csr_error';

    public function authorize(): bool
    {
        return $this->user()?->can('update', AppSettings::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'common_name' => ['required', 'string', 'max:253'],
            'sans' => ['required', 'array', 'min:1', 'max:100'],
            'sans.*' => ['required', 'string', 'max:253'],
            'organization' => ['nullable', 'string', 'max:255'],
            'organizational_unit' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'size:2'],
            'state' => ['nullable', 'string', 'max:255'],
            'locality' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'key_algorithm' => ['required', Rule::in(['rsa', 'ecdsa'])],
            'key_size' => ['required_if:key_algorithm,rsa', 'nullable', 'integer', Rule::in([2048, 3072, 4096])],
        ];
    }
}
