<?php

namespace App\Services\Certificates;

use App\DTO\Certificates\CertificateValidationResult;
use DateTimeImmutable;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use RuntimeException;

class CertificateValidator
{
    /**
     * Validate a parsed certificate bundle for a specific TLS hostname.
     *
     * $trustedCaBundle is an optional PEM bundle of explicitly trusted roots.
     * It is deliberately separate from the supplied intermediate chain.
     */
    public function validate(
        array $bundle,
        string $hostname,
        string $privateKeyPem,
        ?string $trustedCaBundle = null
    ): CertificateValidationResult {
        $errors = [];
        $certificate = $bundle['leaf_certificate'] ?? null;
        $details = $bundle['leaf_details'] ?? null;

        if (! $certificate instanceof OpenSSLCertificate || ! is_array($details)) {
            throw new RuntimeException('A parsed certificate bundle is required.');
        }

        $now = time();
        $notBefore = (int) ($details['validFrom_time_t'] ?? 0);
        $expiresAt = (int) ($details['validTo_time_t'] ?? 0);

        if ($notBefore === 0 || $notBefore > $now) {
            $errors[] = [
                'code' => 'not_yet_valid',
                'message' => 'The certificate is not yet valid.',
            ];
        }

        if ($expiresAt === 0 || $expiresAt < $now) {
            $errors[] = [
                'code' => 'expired',
                'message' => 'The certificate has expired or has no valid expiration date.',
            ];
        }

        $sanExtension = $details['extensions']['subjectAltName'] ?? null;

        if (! is_string($sanExtension) || ! preg_match('/(?:^|,\\s*)DNS:[^,\\s]+/i', $sanExtension)) {
            $errors[] = [
                'code' => 'missing_subject_alt_name',
                'message' => 'The certificate must contain at least one DNS Subject Alternative Name.',
            ];
        } elseif (! $this->matchesHostname($hostname, $sanExtension)) {
            $errors[] = [
                'code' => 'hostname_mismatch',
                'message' => 'The certificate Subject Alternative Names do not cover the configured hostname.',
            ];
        }

        $privateKey = openssl_pkey_get_private($privateKeyPem);

        if (! $privateKey instanceof OpenSSLAsymmetricKey) {
            $errors[] = [
                'code' => 'invalid_private_key',
                'message' => 'The supplied private key could not be read.',
            ];
        } else {
            $certificatePublicKey = openssl_pkey_get_public($certificate);
            $privateKeyDetails = openssl_pkey_get_details($privateKey);
            $certificateKeyDetails = $certificatePublicKey
                ? openssl_pkey_get_details($certificatePublicKey)
                : false;

            if (
                ! is_array($privateKeyDetails)
                || ! is_array($certificateKeyDetails)
                || ! isset($privateKeyDetails['key'], $certificateKeyDetails['key'])
                || $privateKeyDetails['key'] !== $certificateKeyDetails['key']
            ) {
                $errors[] = [
                    'code' => 'private_key_mismatch',
                    'message' => 'The private key does not match the certificate.',
                ];
            }
        }

        $extensions = $details['extensions'] ?? [];
        $extendedKeyUsage = $extensions['extendedKeyUsage'] ?? null;

        if (
            is_string($extendedKeyUsage)
            && ! str_contains($extendedKeyUsage, 'TLS Web Server Authentication')
            && ! str_contains($extendedKeyUsage, '1.3.6.1.5.5.7.3.1')
        ) {
            $errors[] = [
                'code' => 'invalid_extended_key_usage',
                'message' => 'The certificate is not valid for TLS server authentication.',
            ];
        }

        $keyUsage = $extensions['keyUsage'] ?? null;

        if (
            is_string($keyUsage)
            && ! str_contains($keyUsage, 'Digital Signature')
            && ! str_contains($keyUsage, 'Key Encipherment')
            && ! str_contains($keyUsage, 'Key Agreement')
        ) {
            $errors[] = [
                'code' => 'invalid_key_usage',
                'message' => 'The certificate key usage does not permit TLS server authentication.',
            ];
        }

        $chainError = $this->verifyChain(
            $certificate,
            $bundle['chain_certificates'] ?? [],
            $trustedCaBundle
        );

        if ($chainError !== null) {
            $errors[] = $chainError;
        }

        return new CertificateValidationResult(
            $errors,
            $this->metadata($certificate, $details)
        );
    }

    /**
     * Match a DNS hostname against DNS Subject Alternative Names.
     *
     * Wildcards are accepted only as the complete left-most label and match
     * exactly one hostname label. Common Name fallback is intentionally absent.
     */
    private function matchesHostname(string $hostname, string $sanExtension): bool
    {
        $hostname = strtolower($this->withoutTrailingDot($hostname));

        if (! $this->isValidDnsName($hostname)) {
            return false;
        }

        preg_match_all('/(?:^|,\\s*)DNS:([^,\\s]+)/i', $sanExtension, $matches);

        foreach ($matches[1] ?? [] as $san) {
            $san = strtolower($this->withoutTrailingDot($san));

            if (str_starts_with($san, '*.')) {
                $suffix = substr($san, 2);

                // Require a valid multi-label suffix; the wildcard covers one label only.
                if (! $this->isValidDnsName($suffix) || ! str_contains($suffix, '.')) {
                    continue;
                }

                $pattern = '/\\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\\.'.preg_quote($suffix, '/').'\\z/i';

                if (preg_match($pattern, $hostname) === 1) {
                    return true;
                }

                continue;
            }

            if ($this->isValidDnsName($san) && $hostname === $san) {
                return true;
            }
        }

        return false;
    }

    private function withoutTrailingDot(string $hostname): string
    {
        return str_ends_with($hostname, '.') ? substr($hostname, 0, -1) : $hostname;
    }

    private function isValidDnsName(string $hostname): bool
    {
        if ($hostname === '' || strlen($hostname) > 253) {
            return false;
        }

        foreach (explode('.', $hostname) as $label) {
            if (
                strlen($label) > 63
                || preg_match('/\\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\\z/i', $label) !== 1
            ) {
                return false;
            }
        }

        return true;
    }

    private function verifyChain(
        OpenSSLCertificate $leaf,
        array $chain,
        ?string $trustedCaBundle
    ): ?array {
        $temporaryFiles = [];

        try {
            $untrustedPath = null;

            if ($chain !== []) {
                $untrustedPath = tempnam(sys_get_temp_dir(), 'tech-bench-chain-');

                if ($untrustedPath === false) {
                    throw new RuntimeException('Unable to create a temporary certificate-chain file.');
                }

                $temporaryFiles[] = $untrustedPath;
                $chainPem = '';

                foreach ($chain as $certificate) {
                    if (! $certificate instanceof OpenSSLCertificate || ! openssl_x509_export($certificate, $exported)) {
                        return [
                            'code' => 'invalid_chain',
                            'message' => 'The supplied certificate chain contains an invalid certificate.',
                        ];
                    }

                    $chainPem .= $exported."\n";
                }

                if (file_put_contents($untrustedPath, $chainPem) === false) {
                    throw new RuntimeException('Unable to write the temporary certificate-chain file.');
                }
            }

            $caInfo = [];

            if ($trustedCaBundle !== null && trim($trustedCaBundle) !== '') {
                $trustedPath = tempnam(sys_get_temp_dir(), 'tech-bench-trust-');

                if ($trustedPath === false) {
                    throw new RuntimeException('Unable to create a temporary trusted-CA file.');
                }

                $temporaryFiles[] = $trustedPath;

                if (file_put_contents($trustedPath, $trustedCaBundle) === false) {
                    throw new RuntimeException('Unable to write the temporary trusted-CA file.');
                }

                $caInfo['cafile'] = $trustedPath;
            }

            $verified = openssl_x509_checkpurpose(
                $leaf,
                X509_PURPOSE_SSL_SERVER,
                $caInfo,
                $untrustedPath
            );

            if ($verified !== true && $verified !== 1) {
                return [
                    'code' => 'untrusted_or_incomplete_chain',
                    'message' => 'The certificate chain could not be verified to a trusted root CA. Supplied intermediates are not automatically trusted.',
                ];
            }

            return null;
        } finally {
            foreach ($temporaryFiles as $path) {
                @unlink($path);
            }
        }
    }

    private function metadata(OpenSSLCertificate $certificate, array $details): array
    {
        $sans = [];
        $sanExtension = $details['extensions']['subjectAltName'] ?? '';

        if (is_string($sanExtension)) {
            preg_match_all('/DNS:([^,\\s]+)/', $sanExtension, $matches);
            $sans = array_values(array_unique($matches[1] ?? []));
        }

        return [
            'subject' => $details['subject'] ?? [],
            'issuer' => $details['issuer'] ?? [],
            'common_name' => $details['subject']['CN'] ?? null,
            'sans' => $sans,
            'serial_number' => $details['serialNumberHex'] ?? (string) ($details['serialNumber'] ?? ''),
            'fingerprint' => openssl_x509_fingerprint($certificate, 'sha256') ?: null,
            'signature_algorithm' => $details['signatureTypeSN'] ?? null,
            'not_before' => isset($details['validFrom_time_t'])
                ? (new DateTimeImmutable('@'.$details['validFrom_time_t']))->format(DATE_ATOM)
                : null,
            'expires_at' => isset($details['validTo_time_t'])
                ? (new DateTimeImmutable('@'.$details['validTo_time_t']))->format(DATE_ATOM)
                : null,
        ];
    }
}
