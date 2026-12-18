<?php

namespace Tests\Feature\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Enums\CertificateKeyAlgorithm;
use App\Models\CertificateAcmeAccount;
use App\Models\CertificateAcmeAttempt;
use App\Models\CertificateProfile;
use App\Models\CertificateRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcmeHttpChallengeControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_serves_the_key_authorization_for_a_pending_http_challenge_without_authentication(): void
    {
        $attempt = $this->createAttempt(
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::PendingChallenge,
            [[
                'status' => 'pending',
                'token' => 'token_123',
                'path' => '/.well-known/acme-challenge/token_123',
                'value' => 'token_123.expected-thumbprint',
            ]],
        );

        $this->get('/.well-known/acme-challenge/token_123')
            ->assertOk()
            ->assertContent('token_123.expected-thumbprint')
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private');

        $this->assertGuest();
        $this->assertSame(CertificateAcmeAttemptStatus::PendingChallenge, $attempt->fresh()->status);
    }

    public function test_it_continues_serving_an_acknowledged_http_challenge_while_acme_validates_it(): void
    {
        $this->createAttempt(
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::PendingChallenge,
            [[
                'status' => 'acknowledged',
                'token' => 'acknowledged_token',
                'path' => '/.well-known/acme-challenge/acknowledged_token',
                'value' => 'acknowledged_token.expected-thumbprint',
            ]],
        );

        $this->get('/.well-known/acme-challenge/acknowledged_token')
            ->assertOk()
            ->assertContent('acknowledged_token.expected-thumbprint');
    }

    public function test_it_does_not_serve_unknown_or_non_pending_challenges(): void
    {
        $this->createAttempt(
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::PendingChallenge,
            [[
                'status' => 'pending',
                'token' => 'known_token',
                'path' => '/.well-known/acme-challenge/known_token',
                'value' => 'known_token.expected-thumbprint',
            ]],
        );

        $this->get('/.well-known/acme-challenge/unknown_token')->assertNotFound();
        $this->get('/.well-known/acme-challenge/known_token')->assertOk();

        CertificateAcmeAttempt::query()->update([
            'status' => CertificateAcmeAttemptStatus::Processing->value,
        ]);

        $this->get('/.well-known/acme-challenge/known_token')->assertNotFound();
    }

    public function test_it_does_not_serve_dns_challenges_or_expired_attempts(): void
    {
        $this->createAttempt(
            CertificateAcmeChallengeType::Dns01,
            CertificateAcmeAttemptStatus::PendingChallenge,
            [[
                'status' => 'pending',
                'token' => 'dns_token',
                'path' => '/.well-known/acme-challenge/dns_token',
                'value' => 'dns_token.expected-thumbprint',
            ]],
        );

        $expired = $this->createAttempt(
            CertificateAcmeChallengeType::Http01,
            CertificateAcmeAttemptStatus::PendingChallenge,
            [[
                'status' => 'pending',
                'token' => 'expired_token',
                'path' => '/.well-known/acme-challenge/expired_token',
                'value' => 'expired_token.expected-thumbprint',
            ]],
        );
        $expired->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->get('/.well-known/acme-challenge/dns_token')->assertNotFound();
        $this->get('/.well-known/acme-challenge/expired_token')->assertNotFound();
    }

    private function createAttempt(
        CertificateAcmeChallengeType $type,
        CertificateAcmeAttemptStatus $status,
        array $challenges,
    ): CertificateAcmeAttempt {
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
            'sans' => ['example.com'],
            'csr_path' => 'certificate-requests/test/request.csr',
            'private_key_path' => 'certificate-requests/test/private.key.enc',
            'requested_at' => now(),
        ]);

        $account = CertificateAcmeAccount::query()->create([
            'directory_url' => 'https://acme.example/directory',
            'directory_hash' => hash('sha256', random_bytes(32)),
            'account_url' => 'https://acme.example/acct/'.bin2hex(random_bytes(8)),
            'contact_email' => 'admin@example.com',
            'private_key_path' => 'acme/accounts/test/account.key.enc',
            'status' => 'registered',
            'registered_at' => now(),
        ]);

        return CertificateAcmeAttempt::query()->create([
            'profile_id' => $profile->profile_id,
            'account_id' => $account->account_id,
            'request_id' => $request->request_id,
            'challenge_type' => $type,
            'status' => $status,
            'identifiers' => ['example.com'],
            'challenges' => $challenges,
            'order_url' => 'https://acme.example/order/123',
            'authorization_urls' => ['https://acme.example/authz/1'],
            'finalize_url' => 'https://acme.example/order/123/finalize',
            'expires_at' => now()->addHour(),
        ]);
    }
}
