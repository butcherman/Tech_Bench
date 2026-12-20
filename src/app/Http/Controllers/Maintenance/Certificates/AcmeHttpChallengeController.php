<?php

namespace App\Http\Controllers\Maintenance\Certificates;

use App\Enums\CertificateAcmeAttemptStatus;
use App\Enums\CertificateAcmeChallengeType;
use App\Http\Controllers\Controller;
use App\Models\CertificateAcmeAttempt;
use Illuminate\Http\Response;

class AcmeHttpChallengeController extends Controller
{
    public function __invoke(string $token): Response
    {
        $attempts = CertificateAcmeAttempt::query()
            ->where('challenge_type', CertificateAcmeChallengeType::Http01->value)
            ->where('status', CertificateAcmeAttemptStatus::PendingChallenge->value)
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()))
            ->get(['attempt_id', 'challenges']);

        foreach ($attempts as $attempt) {
            foreach ($attempt->challenges ?? [] as $challenge) {
                if (
                    ! is_array($challenge) ||
                    ! in_array($challenge['status'] ?? null, ['pending', 'ready', 'acknowledged'], true) ||
                    ! is_string($challenge['token'] ?? null) ||
                    ! hash_equals($challenge['token'], $token) ||
                    ($challenge['path'] ?? null) !== '/.well-known/acme-challenge/'.$token ||
                    ! is_string($challenge['value'] ?? null) ||
                    $challenge['value'] === ''
                ) {
                    continue;
                }

                return response($challenge['value'], 200, $this->responseHeaders());
            }
        }

        return response('', 404, $this->responseHeaders());
    }

    /**
     * @return array<string, string>
     */
    private function responseHeaders(): array
    {
        return [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
