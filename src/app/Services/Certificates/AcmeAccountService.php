<?php

namespace App\Services\Certificates;

use App\Models\CertificateAcmeAccount;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class AcmeAccountService
{
    public function __construct(
        private readonly AcmeHttpClient $client,
    ) {}

    /**
     * Register the application's ACME account, or return the account already
     * registered for the configured directory.
     */
    public function register(string $contactEmail): CertificateAcmeAccount
    {
        if (! config('certificate-management.acme.enabled')) {
            throw new RuntimeException('ACME certificate management is disabled.');
        }

        if (! filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid ACME account contact email address is required.');
        }

        $directoryUrl = (string) config('certificate-management.acme.directory');
        $directoryHash = hash('sha256', $directoryUrl);

        $account = CertificateAcmeAccount::query()
            ->where('directory_hash', $directoryHash)
            ->first();

        if ($account?->status === 'registered' && $account->account_url !== null) {
            if ($account->contact_email !== $contactEmail) {
                throw new RuntimeException(
                    'An ACME account already exists for this directory with a different contact email address.'
                );
            }

            return $account;
        }

        if ($account !== null && $account->contact_email !== $contactEmail) {
            throw new RuntimeException(
                'A pending ACME account exists for this directory with a different contact email address.'
            );
        }

        $disk = Storage::disk('security');

        if ($account === null) {
            $privateKeyPem = $this->generateAccountKey();
            $privateKeyPath = 'acme/accounts/'.Str::uuid().'/account.key.enc';

            if (! $disk->put($privateKeyPath, Crypt::encryptString($privateKeyPem))) {
                throw new RuntimeException('Unable to securely store the ACME account private key.');
            }

            try {
                $account = CertificateAcmeAccount::query()->create([
                    'directory_url' => $directoryUrl,
                    'directory_hash' => $directoryHash,
                    'contact_email' => $contactEmail,
                    'private_key_path' => $privateKeyPath,
                    'status' => 'pending',
                ]);
            } catch (Throwable $exception) {
                $disk->deleteDirectory(dirname($privateKeyPath));

                throw $exception;
            }
        } else {
            $encryptedKey = $disk->get($account->private_key_path);

            if (! is_string($encryptedKey) || $encryptedKey === '') {
                throw new RuntimeException('The stored ACME account private key is missing.');
            }

            try {
                $privateKeyPem = Crypt::decryptString($encryptedKey);
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'The stored ACME account private key could not be decrypted.',
                    previous: $exception,
                );
            }
        }

        try {
            $directory = $this->client->directory();

            $response = $this->client->signedPost(
                url: $directory['newAccount'],
                payload: [
                    'contact' => ['mailto:'.$contactEmail],
                    'termsOfServiceAgreed' => true,
                ],
                privateKeyPem: $privateKeyPem,
            );

            if (! in_array($response->status(), [200, 201], true)) {
                throw new RuntimeException(
                    'ACME account registration failed with HTTP '.$response->status().'.'
                );
            }

            $accountUrl = $response->header('Location');

            if (
                ! is_string($accountUrl) ||
                ! filter_var($accountUrl, FILTER_VALIDATE_URL) ||
                parse_url($accountUrl, PHP_URL_SCHEME) !== 'https'
            ) {
                throw new RuntimeException('The ACME server returned an invalid account URL.');
            }

            if ($response->json('status') !== 'valid') {
                throw new RuntimeException('The ACME server did not confirm that the account is valid.');
            }

            $account->forceFill([
                'account_url' => $accountUrl,
                'status' => 'registered',
                'registered_at' => now(),
            ])->save();

            return $account->refresh();
        } catch (Throwable $exception) {
            $account->forceFill(['status' => 'failed'])->save();

            throw $exception;
        }
    }

    private function generateAccountKey(): string
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);

        if ($key === false || ! openssl_pkey_export($key, $privateKeyPem)) {
            throw new RuntimeException('Unable to generate the ACME account private key.');
        }

        return $privateKeyPem;
    }
}
