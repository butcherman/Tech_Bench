<?php

namespace App\Services\Certificates;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

class AcmeJwsSigner
{
    /**
     * Build an ACME JWS request using an RSA account key.
     *
     * ACME account keys are deliberately limited to RSA here so the JOSE
     * signature encoding remains unambiguous (RS256 uses the OpenSSL
     * signature representation directly).
     *
     * @return array{protected: string, payload: string, signature: string}
     */
    public function sign(
        string $url,
        string $nonce,
        ?string $payload,
        string $privateKeyPem,
        ?string $accountUrl = null
    ): array {
        $privateKey = openssl_pkey_get_private($privateKeyPem);

        if (! $privateKey instanceof OpenSSLAsymmetricKey) {
            throw new InvalidArgumentException('The ACME account private key is invalid.');
        }

        $details = openssl_pkey_get_details($privateKey);

        if (! is_array($details) || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new InvalidArgumentException('The ACME account key must be an RSA key.');
        }

        $protected = [
            'alg' => 'RS256',
            'nonce' => $nonce,
            'url' => $url,
        ];

        if ($accountUrl !== null) {
            $protected['kid'] = $accountUrl;
        } else {
            $protected['jwk'] = [
                'kty' => 'RSA',
                'n' => $this->base64UrlEncode($details['rsa']['n']),
                'e' => $this->base64UrlEncode($details['rsa']['e']),
            ];
        }

        $protectedJson = json_encode($protected, JSON_THROW_ON_ERROR);
        $protectedEncoded = $this->base64UrlEncode($protectedJson);
        $payloadEncoded = $payload === null
            ? ''
            : $this->base64UrlEncode($payload);
        $signingInput = $protectedEncoded.'.'.$payloadEncoded;

        if (! openssl_sign($signingInput, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Unable to sign the ACME request.');
        }

        return [
            'protected' => $protectedEncoded,
            'payload' => $payloadEncoded,
            'signature' => $this->base64UrlEncode($signature),
        ];
    }

    public function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
