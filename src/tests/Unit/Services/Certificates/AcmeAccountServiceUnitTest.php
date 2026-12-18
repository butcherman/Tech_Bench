<?php

namespace Tests\Unit\Services\Certificates;

use App\Models\CertificateAcmeAccount;
use App\Services\Certificates\AcmeAccountService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class AcmeAccountServiceUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.acme.enabled' => true,
            'certificate-management.acme.directory' => 'https://acme.example/directory',
            'certificate-management.acme.connect_timeout' => 5,
            'certificate-management.acme.timeout' => 30,
        ]);

        Storage::fake('security');
    }

    public function test_it_registers_an_acme_account_and_stores_its_private_key_encrypted(): void
    {
        $this->fakeSuccessfulRegistration();

        $account = app(AcmeAccountService::class)->register('admin@example.com');

        $this->assertSame('registered', $account->status);
        $this->assertSame('https://acme.example/acct/123', $account->account_url);
        $this->assertSame('admin@example.com', $account->contact_email);
        $this->assertNotNull($account->registered_at);

        $disk = Storage::disk('security');
        $this->assertTrue($disk->exists($account->private_key_path));

        $storedValue = $disk->get($account->private_key_path);
        $this->assertStringNotContainsString('PRIVATE KEY', $storedValue);

        $privateKeyPem = Crypt::decryptString($storedValue);
        $this->assertMatchesRegularExpression('/BEGIN (?:RSA )?PRIVATE KEY/', $privateKeyPem);
        $this->assertNotFalse(openssl_pkey_get_private($privateKeyPem));

        $this->assertDatabaseHas('certificate_acme_accounts', [
            'account_id' => $account->account_id,
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'status' => 'registered',
        ]);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://acme.example/new-account') {
                return false;
            }

            $jws = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $payload = $jws['payload'] ?? '';
            $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
            $decodedPayload = json_decode(
                base64_decode(strtr($payload, '-_', '+/'), true),
                true,
                flags: JSON_THROW_ON_ERROR,
            );

            return ($decodedPayload['contact'] ?? null) === ['mailto:admin@example.com']
                && ($decodedPayload['termsOfServiceAgreed'] ?? null) === true;
        });
    }

    public function test_it_returns_an_existing_registered_account_without_contacting_the_acme_server(): void
    {
        $account = CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'account_url' => 'https://acme.example/acct/existing',
            'contact_email' => 'admin@example.com',
            'private_key_path' => 'acme/accounts/existing/account.key.enc',
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $result = app(AcmeAccountService::class)->register('admin@example.com');

        $this->assertSame($account->account_id, $result->account_id);
        Http::assertNothingSent();
    }

    public function test_it_rejects_a_different_contact_email_for_an_existing_account(): void
    {
        CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'account_url' => 'https://acme.example/acct/existing',
            'contact_email' => 'admin@example.com',
            'private_key_path' => 'acme/accounts/existing/account.key.enc',
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('different contact email');

        app(AcmeAccountService::class)->register('other@example.com');
    }

    public function test_it_rejects_an_invalid_contact_email(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(AcmeAccountService::class)->register('not-an-email');
    }

    public function test_it_does_not_register_when_acme_is_disabled(): void
    {
        config(['certificate-management.acme.enabled' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('disabled');

        app(AcmeAccountService::class)->register('admin@example.com');
    }

    public function test_it_marks_the_account_failed_when_the_acme_server_rejects_registration(): void
    {
        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push([
                'type' => 'urn:ietf:params:acme:error:malformed',
                'detail' => 'The request was rejected.',
            ], 400, ['Replay-Nonce' => 'nonce-2']);

        try {
            app(AcmeAccountService::class)->register('admin@example.com');
            $this->fail('Expected ACME registration to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 400', $exception->getMessage());
        }

        $account = CertificateAcmeAccount::query()->sole();

        $this->assertSame('failed', $account->status);
        $this->assertTrue(Storage::disk('security')->exists($account->private_key_path));
    }

    private function fakeSuccessfulRegistration(): void
    {
        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push(
                ['status' => 'valid'],
                201,
                [
                    'Replay-Nonce' => 'nonce-2',
                    'Location' => 'https://acme.example/acct/123',
                ],
            );
    }
}
