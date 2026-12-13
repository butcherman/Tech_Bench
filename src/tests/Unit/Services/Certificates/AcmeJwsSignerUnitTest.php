<?php

namespace Tests\Unit\Services\Certificates;

use App\Services\Certificates\AcmeJwsSigner;
use InvalidArgumentException;
use Tests\TestCase;

class AcmeJwsSignerUnitTest extends TestCase
{
    public function test_it_signs_an_account_creation_request_with_a_jwk(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($key, $privateKeyPem);

        $signer = new AcmeJwsSigner;
        $jws = $signer->sign(
            'https://acme.example/directory/new-account',
            'test-nonce',
            json_encode(['termsOfServiceAgreed' => true], JSON_THROW_ON_ERROR),
            $privateKeyPem
        );

        $protected = json_decode(
            base64_decode(strtr($jws['protected'], '-_', '+/')),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        $this->assertSame('RS256', $protected['alg']);
        $this->assertSame('test-nonce', $protected['nonce']);
        $this->assertSame('https://acme.example/directory/new-account', $protected['url']);
        $this->assertSame('RSA', $protected['jwk']['kty']);
        $this->assertArrayNotHasKey('kid', $protected);

        $signature = base64_decode(strtr($jws['signature'], '-_', '+/'));
        $signingInput = $jws['protected'].'.'.$jws['payload'];

        $privateKey = openssl_pkey_get_private($privateKeyPem);

        $this->assertNotFalse($privateKey);

        $keyDetails = openssl_pkey_get_details($privateKey);

        $this->assertIsArray($keyDetails);
        $this->assertArrayHasKey('key', $keyDetails);

        $publicKey = openssl_pkey_get_public($keyDetails['key']);

        $this->assertNotFalse($publicKey);

        $result = openssl_verify(
            $signingInput,
            $signature,
            $publicKey,
            OPENSSL_ALGO_SHA256
        );

        $this->assertSame(1, $result);
    }

    public function test_it_uses_the_account_kid_for_registered_account_requests(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        openssl_pkey_export($key, $privateKeyPem);

        $jws = (new AcmeJwsSigner)->sign(
            'https://acme.example/order/1',
            'test-nonce',
            null,
            $privateKeyPem,
            'https://acme.example/acct/123'
        );

        $protected = json_decode(
            base64_decode(strtr($jws['protected'], '-_', '+/')),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        $this->assertSame('https://acme.example/acct/123', $protected['kid']);
        $this->assertArrayNotHasKey('jwk', $protected);
        $this->assertSame('', $jws['payload']);
    }

    public function test_it_rejects_non_rsa_account_keys(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        openssl_pkey_export($key, $privateKeyPem);

        $this->expectException(InvalidArgumentException::class);

        (new AcmeJwsSigner)->sign(
            'https://acme.example/new-account',
            'test-nonce',
            '{}',
            $privateKeyPem
        );
    }

    public function test_it_encodes_base64url_without_padding(): void
    {
        $this->assertSame('Zm9v', (new AcmeJwsSigner)->base64UrlEncode('foo'));
        $this->assertSame('Zm8', (new AcmeJwsSigner)->base64UrlEncode('fo'));
    }
}
