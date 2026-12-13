<?php

namespace App\Http\Requests\Admin;

use App\Enums\CertificateSource;
use App\Models\AppSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ImportCertificateRequest extends FormRequest
{
    protected $errorBag = 'form_error';

    public function authorize(): bool
    {
        return $this->user()?->can('update', AppSettings::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'source' => [
                'required',
                Rule::in([
                    CertificateSource::Manual->value,
                    CertificateSource::InternalCa->value,
                ]),
            ],
            'certificate' => ['required', 'string', 'max:1000000'],
            'private_key' => ['required', 'string', 'max:100000'],
            'intermediate_chain' => ['nullable', 'string', 'max:1000000'],
            'trusted_ca_bundle' => ['nullable', 'string', 'max:1000000'],
        ];
    }
}
