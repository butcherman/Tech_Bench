<?php

namespace App\Http\Requests\Admin;

use App\Models\AppSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Override;

class CreateCertificateRequest extends FormRequest
{
    protected $errorBag = 'form_error';

    public function authorize(): bool
    {
        return $this->user()?->can('update', AppSettings::class) ?? false;
    }

    #[Override]
    protected function prepareForValidation()
    {
        $array = Str::of($this->input('sans'))
            ->split('/[\r\n,]+/')
            ->map(fn ($item) => trim($item))
            ->filter()
            ->values()
            ->toArray();

        $this->merge(['sans' => $array]);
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
