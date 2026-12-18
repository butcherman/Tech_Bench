<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateKeyAlgorithm;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use App\Services\Certificates\AcmeChallengeService;
use App\Services\Certificates\AcmeDnsChallengeVerifier;
use App\Services\Certificates\DnsTxtRecordResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class AcmeChallengeServiceUnitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.acme.enabled' => true,
            'certificate-management.acme.directory' => 'https://acme.example/directory',
            'certificate-management.acme.connect_timeout' => 5,
            'certificate-management.acme.timeout' => 30,
            'certificate-management.acme.challenge_ttl_minutes' => 15,
            'certificate-management.acme.dns_verification_attempts' => 3,
            'certificate-management.acme.dns_verification_delay_ms' => 0,
        ]);

        Storage::fake('security');
    }

    public function test_it_prepares_dns_challenges_and_skips_authorizations_already_valid(): void
    {
        [$attempt] = $this->createAttempt(CertificateAcmeChallengeType::Dns01);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push([
                'status' => 'pending',
                'identifier' => ['type' => 'dns', 'value' => 'example.com'],
                'challenges' => [[
                    'type' => 'dns-01',
                    'url' => 'https://acme.example/challenge/1',
                    'token' => 'token_123',
                ]],
            ], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push([
                'status' => 'valid',
                'identifier' => ['type' => 'dns', 'value' => 'www.example.com'],
            ], 200, ['Replay-Nonce' => 'nonce-4']);

        $challenges = app(AcmeChallengeService::class)->prepare($attempt);

        $keyAuthorization = 'token_123.'.$this->expectedThumbprint($attempt->account);
        $expectedValue = rtrim(strtr(base64_encode(hash('sha256', $keyAuthorization, true)), '+/', '-_'), '=');

        $this->assertCount(2, $challenges);
        $this->assertSame('_acme-challenge.example.com', $challenges[0]['record_name']);
        $this->assertSame($expectedValue, $challenges[0]['value']);
        $this->assertSame('pending', $challenges[0]['status']);
        $this->assertSame('valid', $challenges[1]['status']);
        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
        $this->assertCount(2, $attempt->fresh()->challenges);
        $this->assertSame('token_123', $attempt->fresh()->challenge_token);
    }

    public function test_it_prepares_http_challenges_as_ready_with_the_key_authorization_response(): void
    {
        [$attempt] = $this->createAttempt(CertificateAcmeChallengeType::Http01);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push([
                'status' => 'pending',
                'identifier' => ['type' => 'dns', 'value' => 'example.com'],
                'challenges' => [[
                    'type' => 'http-01',
                    'url' => 'https://acme.example/challenge/1',
                    'token' => 'http_token_123',
                ]],
            ], 200, ['Replay-Nonce' => 'nonce-2'])
            ->push([
                'status' => 'valid',
                'identifier' => ['type' => 'dns', 'value' => 'www.example.com'],
            ], 200, ['Replay-Nonce' => 'nonce-3']);

        $challenges = app(AcmeChallengeService::class)->prepare($attempt);

        $expectedValue = 'http_token_123.'.$this->expectedThumbprint($attempt->account);

        $this->assertCount(2, $challenges);
        $this->assertSame('ready', $challenges[0]['status']);
        $this->assertSame('valid', $challenges[1]['status']);
        $this->assertSame('/.well-known/acme-challenge/http_token_123', $challenges[0]['path']);
        $this->assertSame($expectedValue, $challenges[0]['value']);
        $this->assertSame('ready', $attempt->fresh()->challenges[0]['status']);
        $this->assertSame('/.well-known/acme-challenge/http_token_123', $attempt->fresh()->challenge_path);
    }

    public function test_it_fails_the_attempt_when_the_requested_challenge_is_not_offered(): void
    {
        [$attempt] = $this->createAttempt(CertificateAcmeChallengeType::Http01);

        Http::fakeSequence()
            ->push([
                'newNonce' => 'https://acme.example/new-nonce',
                'newAccount' => 'https://acme.example/new-account',
                'newOrder' => 'https://acme.example/new-order',
            ])
            ->push('', 200, ['Replay-Nonce' => 'nonce-1'])
            ->push([
                'status' => 'pending',
                'identifier' => ['type' => 'dns', 'value' => 'example.com'],
                'challenges' => [[
                    'type' => 'dns-01',
                    'url' => 'https://acme.example/challenge/1',
                    'token' => 'token_123',
                ]],
            ], 200, ['Replay-Nonce' => 'nonce-2']);

        try {
            app(AcmeChallengeService::class)->prepare($attempt);
            $this->fail('Expected challenge preparation to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not offer', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('authorization_preparation_failed', $attempt->fresh()->failure_code);
        $this->assertNotNull($attempt->fresh()->completed_at);
    }

    public function test_it_verifies_the_expected_dns_txt_value_after_a_propagation_retry(): void
    {
        [$attempt] = $this->createAttempt(CertificateAcmeChallengeType::Dns01);
        $attempt->forceFill(['challenges' => [[
            'status' => 'pending',
            'record_name' => '_acme-challenge.example.com',
            'value' => 'expected-txt-value',
        ]]])->save();

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldReceive('records')
            ->twice()
            ->with('_acme-challenge.example.com')
            ->andReturn([], ['another-value', 'expected-txt-value']);

        $verified = app(AcmeDnsChallengeVerifier::class)->verify($attempt);

        $this->assertSame(['_acme-challenge.example.com'], $verified);
        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
        $this->assertNull($attempt->fresh()->completed_at);
    }

    public function test_it_fails_the_attempt_when_the_expected_dns_txt_value_is_not_present(): void
    {
        [$attempt] = $this->createAttempt(CertificateAcmeChallengeType::Dns01);
        $attempt->forceFill(['challenges' => [[
            'status' => 'pending',
            'record_name' => '_acme-challenge.example.com',
            'value' => 'expected-txt-value',
        ]]])->save();

        $resolver = $this->mock(DnsTxtRecordResolver::class);
        $resolver->shouldReceive('records')
            ->times(3)
            ->with('_acme-challenge.example.com')
            ->andReturn(['incorrect-value']);

        try {
            app(AcmeDnsChallengeVerifier::class)->verify($attempt);
            $this->fail('Expected DNS verification to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('missing or does not contain', $exception->getMessage());
        }

        $this->assertSame(CertificateAcmeAttemptStatus::Failed, $attempt->fresh()->status);
        $this->assertSame('dns_challenge_verification_failed', $attempt->fresh()->failure_code);
        $this->assertNotNull($attempt->fresh()->completed_at);
    }

    private function createAttempt(CertificateAcmeChallengeType $type): array
    {
        $profile = CertificateProfile::firstOrCreate(
            ['identifier' => 'tech-bench-web'],
            ['name' => 'Tech Bench Web', 'consumer' => 'nginx', 'renewal_enabled' => false],
        );

        $request = CertificateRequest::query()->create([
            'profile_id' => $profile->profile_id,
            'status' => 'pending',
            'key_algorithm' => CertificateKeyAlgorithm::Rsa,
            'key_size' => 2048,
            'common_name' => 'example.com',
            'subject' => ['commonName' => 'example.com'],
            'sans' => ['example.com', 'www.example.com'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);

        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($privateKey, $privateKeyPem);

        $keyPath = 'acme/accounts/test/account.key.enc';
        Storage::disk('security')->put($keyPath, Crypt::encryptString($privateKeyPem));

        $account = CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', 'https://acme.example/directory'),
            'account_url' => 'https://acme.example/acct/123',
            'contact_email' => 'admin@example.com',
            'private_key_path' => $keyPath,
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        $attempt = CertificateAcmeAttempt::query()->create([
            'profile_id' => $profile->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => $type,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'identifiers' => ['example.com', 'www.example.com'],
            'order_url' => 'https://acme.example/order/123',
            'authorization_urls' => [
                'https://acme.example/authz/1',
                'https://acme.example/authz/2',
            ],
            'finalize_url' => 'https://acme.example/order/123/finalize',
            'expires_at' => now()->addHour(),
        ]);

        return [$attempt, $account, $privateKeyPem];
    }

    private function expectedThumbprint(CertificateAcmeAccount $account): string
    {
        $encrypted = Storage::disk('security')->get($account->private_key_path);
        $privateKey = openssl_pkey_get_private(Crypt::decryptString($encrypted));
        $details = openssl_pkey_get_details($privateKey);

        $jwk = [
            'e' => rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '='),
            'kty' => 'RSA',
            'n' => rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '='),
        ];

        return rtrim(strtr(base64_encode(hash('sha256', json_encode($jwk), true)), '+/', '-_'), '=');
    }
}
