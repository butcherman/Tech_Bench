<?php

namespace App\\Services\\Certificates;

use App\\Enums\\CertificateAcmeAttemptStatus;
use App\\Enums\\CertificateAcmeChallengeType;
use App\\Models\\CertificateAcmeAttempt;
use Illuminate\\Support\\Facades\\Http;
use Throwable;

class AcmeHttpChallengeVerifier
{
    /**
     * Confirm that every outstanding HTTP-01 key authorization is reachable
     * through the certificate hostname on public HTTP port 80.
     */
    public function verify(CertificateAcmeAttempt $attempt): bool
    {
        if ($attempt->challenge_type !== CertificateAcmeChallengeType::Http01) {
            return false;
        }

        if (
            $attempt->status !== CertificateAcmeAttemptStatus::PendingChallenge ||
            ($attempt->expires_at && $attempt->expires_at->isPast())
        ) {
            return false;
        }

        $challenges = $attempt->challenges;

        if (! is_array($challenges) || $challenges === []) {
            return false;
        }

        foreach ($challenges as $challenge) {
            if (! is_array($challenge)) {
                return false;
            }

            $status = $challenge['status'] ?? null;

            if (in_array($status, ['acknowledged', 'valid'], true)) {
                continue;
            }

            $identifier = $challenge['identifier'] ?? null;
            $token = $challenge['token'] ?? null;
            $path = $challenge['path'] ?? null;
            $expected = $challenge['value'] ?? null;

            if (
                $status !== 'ready' ||
                ! is_string($identifier) ||
                ! preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $identifier) ||
                ! is_string($token) ||
                ! preg_match('/^[A-Za-z0-9_-]+$/', $token) ||
                $path !== '/.well-known/acme-challenge/'.$token ||
                ! is_string($expected) ||
                $expected === ''
            ) {
                return false;
            }

            $url = 'http://'.$identifier.$path;

            try {
                $response = Http::connectTimeout(max(1, (int) config('certificate-management.acme.http_challenge_connect_timeout', 5)))
                    ->timeout(max(1, (int) config('certificate-management.acme.http_challenge_timeout', 10)))
                    ->withOptions(['allow_redirects' => false])
                    ->get($url);
            } catch (Throwable) {
                return false;
            }

            if (! $response->successful() || ! hash_equals($expected, $response->body())) {
                return false;
            }
        }

        return true;
    }
}
