<?php

namespace App\Services\Certificates;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateRequestStatus;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class CertificateCsrService
{
    private const DNS_NAME_PATTERN = '/^(?=.{1,253}$)(?:\*\.)?(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)*[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/';

    /**
     * Generate a CSR and retain its matching private key without touching
     * any currently installed certificate or key.
     *
     * Expected data: common_name, sans[], subject[], key_algorithm,
     * and optionally key_size for RSA or curve for ECDSA.
     */
    public function create(CertificateProfile $profile, array $data): CertificateRequest
    {
        $commonName = $this->validateDnsName($data['common_name'] ?? '');
        $sans = $this->validateSans($data['sans'] ?? [$commonName]);
        $algorithm = CertificateKeyAlgorithm::tryFrom($data['key_algorithm'] ?? '');

        if (! $algorithm) {
            throw new InvalidArgumentException('The requested certificate key algorithm is not supported.');
        }

        $keySize = $algorithm === CertificateKeyAlgorithm::Rsa
            ? (int) ($data['key_size'] ?? 2048)
            : null;

        if ($algorithm === CertificateKeyAlgorithm::Rsa && ! in_array($keySize, [2048, 3072, 4096], true)) {
            throw new InvalidArgumentException('RSA key size must be 2048, 3072, or 4096 bits.');
        }

        $curve = $algorithm === CertificateKeyAlgorithm::Ecdsa
            ? ($data['curve'] ?? 'prime256v1')
            : null;

        if ($algorithm === CertificateKeyAlgorithm::Ecdsa && $curve !== 'prime256v1') {
            throw new InvalidArgumentException('Only the ECDSA P-256 curve is currently supported.');
        }

        $subject = $this->validateSubject($data['subject'] ?? [], $commonName);
        $configPath = $this->buildOpenSslConfig($sans);
        $keyOptions = [
            'config' => $configPath,
            'digest_alg' => 'sha256',
            'private_key_type' => $algorithm === CertificateKeyAlgorithm::Rsa
                ? OPENSSL_KEYTYPE_RSA
                : OPENSSL_KEYTYPE_EC,
        ];

        if ($algorithm === CertificateKeyAlgorithm::Rsa) {
            $keyOptions['private_key_bits'] = $keySize;
        } else {
            $keyOptions['curve_name'] = $curve;
        }

        $csrOptions = [
            'config' => $configPath,
            'digest_alg' => 'sha256',
            'req_extensions' => 'v3_req',
        ];

        $directory = 'certificate-requests/'.Str::uuid();

        try {
            $privateKey = openssl_pkey_new($keyOptions);

            if ($privateKey === false) {
                throw new RuntimeException('OpenSSL could not generate the certificate private key: '.$this->opensslErrors());
            }

            $csr = openssl_csr_new($subject, $privateKey, $csrOptions);

            if ($csr === false) {
                throw new RuntimeException('OpenSSL could not generate the certificate signing request: '.$this->opensslErrors());
            }

            if (! openssl_csr_export($csr, $csrPem)) {
                throw new RuntimeException('OpenSSL could not export the certificate signing request: '.$this->opensslErrors());
            }

            if (! openssl_pkey_export($privateKey, $privateKeyPem)) {
                throw new RuntimeException('OpenSSL could not export the private key: '.$this->opensslErrors());
            }

            $disk = Storage::disk('security');
            $csrPath = $directory.'/request.csr';
            $privateKeyPath = $directory.'/private.key.enc';

            if (! $disk->put($csrPath, $csrPem)) {
                throw new RuntimeException('Unable to securely store the certificate signing request.');
            }

            if (! $disk->put($privateKeyPath, Crypt::encryptString($privateKeyPem))) {
                throw new RuntimeException('Unable to securely store the certificate private key.');
            }

            return DB::transaction(fn () => CertificateRequest::create([
                'profile_id' => $profile->profile_id,
                'status' => CertificateRequestStatus::Pending,
                'key_algorithm' => $algorithm,
                'key_size' => $keySize,
                'curve' => $curve,
                'common_name' => $commonName,
                'subject' => $subject,
                'sans' => $sans,
                'csr_path' => $csrPath,
                'private_key_path' => $privateKeyPath,
                'requested_at' => now(),
            ]));
        } catch (Throwable $exception) {
            Storage::disk('security')->deleteDirectory($directory);

            throw $exception;
        } finally {
            @unlink($configPath);
        }
    }

    private function validateDnsName(mixed $name): string
    {
        if (! is_string($name) || ! preg_match(self::DNS_NAME_PATTERN, $name)) {
            throw new InvalidArgumentException('A valid DNS hostname is required. Wildcard names such as *.example.com are supported.');
        }

        return strtolower($name);
    }

    /**
     * @return array<int, string>
     */
    private function validateSans(mixed $sans): array
    {
        if (! is_array($sans) || $sans === []) {
            throw new InvalidArgumentException('At least one DNS Subject Alternative Name is required.');
        }

        $validated = [];

        foreach ($sans as $name) {
            $validated[] = $this->validateDnsName($name);
        }

        return array_values(array_unique($validated));
    }

    private function validateSubject(mixed $subject, string $commonName): array
    {
        if (! is_array($subject)) {
            throw new InvalidArgumentException('Certificate subject information must be an array.');
        }

        $allowed = ['countryName', 'stateOrProvinceName', 'localityName', 'organizationName', 'organizationalUnitName', 'emailAddress'];
        $validated = ['commonName' => $commonName];

        foreach ($allowed as $field) {
            if (! array_key_exists($field, $subject)) {
                continue;
            }

            if (! is_string($subject[$field]) || trim($subject[$field]) === '' || str_contains($subject[$field], "\0")) {
                throw new InvalidArgumentException("The certificate subject field {$field} is invalid.");
            }

            $validated[$field] = trim($subject[$field]);
        }

        return $validated;
    }

    /**
     * Create a minimal, per-request OpenSSL configuration. DNS names are
     * validated before being written, preventing config-section injection.
     */
    private function buildOpenSslConfig(array $sans): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tech-bench-csr-');

        if ($path === false) {
            throw new RuntimeException('Unable to create a temporary OpenSSL configuration file.');
        }

        $lines = [
            '[req]',
            'distinguished_name = req_distinguished_name',
            'req_extensions = v3_req',
            'prompt = no',
            '',
            '[req_distinguished_name]',
            '',
            '[v3_req]',
            'subjectAltName = @alt_names',
            '',
            '[alt_names]',
        ];

        foreach ($sans as $index => $name) {
            $lines[] = 'DNS.'.($index + 1).' = '.$name;
        }

        if (file_put_contents($path, implode("\n", $lines)."\n") === false) {
            @unlink($path);

            throw new RuntimeException('Unable to write the temporary OpenSSL configuration file.');
        }

        @chmod($path, 0600);

        return $path;
    }

    private function opensslErrors(): string
    {
        $errors = [];

        while ($error = openssl_error_string()) {
            $errors[] = $error;
        }

        return $errors === [] ? 'No OpenSSL error details were provided.' : implode('; ', $errors);
    }
}
