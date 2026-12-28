<?php

namespace App\Http\Requests\Maintenance;

use App\Enums\CertificateSource;
use App\Models\AppSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ImportCertificateRequest extends FormRequest
{
    protected $errorBag = 'form_error';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('update', AppSettings::class);
    }

    /**
     * Get the validation rules that apply to the request.
     */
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

    /**
     * Verify that the configured URL for the TB is a valid FQDN, not an IP Address
     */
    public function after(): array
    {
        $hostname = parse_url((string) config('app.url'), PHP_URL_HOST);

        return [
            function (Validator $validator) use ($hostname) {
                if (! is_string($hostname) || $hostname === '') {
                    $validator->errors()->add(
                        'certificate',
                        'The configured Tech Bench application URL does not contain a valid hostname.'
                    );
                }
            },
        ];
    }
}
