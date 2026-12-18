<?php

namespace Tests\Unit\Services\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Models\CertificateAcmeAttempt;
use App\Services\Certificates\AcmeHttpChallengeVerifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AcmeHttpChallengeVerifierUnitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'certificate-management.acme.http_challenge_connect_timeout' => 2,
            'certificate-management.acme.http_challenge_timeout' => 3,
        ]);
    }

    public function test_it_confirms_each_http_challenge_by_matching_the_public_http_response(): void
    {
        $attempt = $this->createAcmeAttempt([
            $this->challenge('portal.example.com', 'token_one', 'token_one.thumbprint_one'),
            $this->challenge('www.example.com', 'token_two', 'token_two.thumbprint_two'),
        ]);

        Http::fake([
            'http://portal.example.com/.well-known/acme-challenge/token_one' => Http::response('token_one.thumbprint_one', 200),
            'http://www.example.com/.well-known/acme-challenge/token_two' => Http::response('token_two.thumbprint_two', 200),
        ]);

        $this->assertTrue(app(AcmeHttpChallengeVerifier::class)->verify($attempt));

        Http::assertSentCount(2);
    }

    public function test_it_rejects_a_response_with_an_incorrect_key_authorization(): void
    {
        $attempt = $this->createAcmeAttempt([
            $this->challenge('portal.example.com', 'token_one', 'expected.thumbprint'),
        ]);

        Http::fake([
            '*' => Http::response('incorrect.thumbprint', 200),
        ]);

        $this->assertFalse(app(AcmeHttpChallengeVerifier::class)->verify($attempt));
    }

    public function test_it_rejects_unreachable_or_non_successful_http_challenges(): void
    {
        $attempt = $this->createAcmeAttempt([
            $this->challenge('portal.example.com', 'token_one', 'expected.thumbprint'),
        ]);

        Http::fake([
            '*' => Http::response('', 503),
        ]);

        $this->assertFalse(app(AcmeHttpChallengeVerifier::class)->verify($attempt));
    }

    public function test_it_does_not_make_http_requests_for_already_acknowledged_challenges(): void
    {
        $challenge = $this->challenge('portal.example.com', 'token_one', 'expected.thumbprint');
        $challenge['status'] = 'acknowledged';
        $attempt = $this->createAcmeAttempt([$challenge]);

        Http::fake();

        $this->assertTrue(app(AcmeHttpChallengeVerifier::class)->verify($attempt));
        Http::assertNothingSent();
    }

    public function test_it_rejects_invalid_challenge_paths_and_dns_attempts(): void
    {
        $challenge = $this->challenge('portal.example.com', 'token_one', 'expected.thumbprint');
        $challenge['path'] = '/unexpected/token_one';
        $attempt = $this->createAcmeAttempt([$challenge]);

        Http::fake();

        $this->assertFalse(app(AcmeHttpChallengeVerifier::class)->verify($attempt));
        Http::assertNothingSent();

        $dnsAttempt = $this->createAcmeAttempt([$this->challenge('portal.example.com', 'token_one', 'expected.thumbprint')], CertificateAcmeChallengeType::Dns01);
        $this->assertFalse(app(AcmeHttpChallengeVerifier::class)->verify($dnsAttempt));
    }

    private function createAcmeAttempt(array $challenges, CertificateAcmeChallengeType $type = CertificateAcmeChallengeType::Http01): CertificateAcmeAttempt
    {
        return new CertificateAcmeAttempt([
            'challenge_type' => $type,
            'status' => CertificateAcmeAttemptStatus::PendingChallenge,
            'challenges' => $challenges,
            'expires_at' => Carbon::now()->addHour(),
        ]);
    }

    private function challenge(string $identifier, string $token, string $value): array
    {
        return [
            'identifier' => $identifier,
            'status' => 'ready',
            'token' => $token,
            'path' => '/.well-known/acme-challenge/'.$token,
            'value' => $value,
        ];
    }
}
