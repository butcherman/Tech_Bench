<?php

namespace Tests\Unit\Services\Certificates;

use App\Services\Certificates\CertificateParser;
use App\Services\Certificates\CertificateValidator;
use Tests\TestCase;

class CertificateValidatorUnitTest extends TestCase
{
    public function test_it_accepts_a_valid_certificate_with_matching_key_and_trusted_root(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair();
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'portal.example.test',
            $privateKeyPem,
            $rootPem
        );

        $this->assertTrue($result->isValid(), json_encode($result->errors));
        $this->assertSame('portal.example.test', $result->metadata['common_name']);
        $this->assertContains('portal.example.test', $result->metadata['sans']);
    }

    public function test_it_does_not_trust_a_root_certificate_merely_because_it_is_in_the_supplied_chain(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair();
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'portal.example.test',
            $privateKeyPem
        );

        $this->assertFalse($result->isValid());
        $this->assertContains('untrusted_or_incomplete_chain', array_column($result->errors, 'code'));
    }

    public function test_it_rejects_a_hostname_not_covered_by_the_certificate(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair();
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'other.example.test',
            $privateKeyPem,
            $rootPem
        );

        $this->assertFalse($result->isValid());
        $this->assertContains('hostname_mismatch', array_column($result->errors, 'code'));
    }

    public function test_it_rejects_a_private_key_that_does_not_match_the_certificate(): void
    {
        [$rootPem, $leafPem] = $this->createCertificatePair();
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);
        $wrongKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($wrongKey, $wrongKeyPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'portal.example.test',
            $wrongKeyPem,
            $rootPem
        );

        $this->assertFalse($result->isValid());
        $this->assertContains('private_key_mismatch', array_column($result->errors, 'code'));
    }

    private function createCertificatePair(): array
    {
        $rootConfig = tempnam(sys_get_temp_dir(), 'tb-root-test-');
        file_put_contents($rootConfig, <<<'CONF'
[req]
distinguished_name = dn
x509_extensions = v3_ca
prompt = no
[dn]
CN = Test Root CA
[v3_ca]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
CONF);

        $rootKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $rootCsr = openssl_csr_new(['commonName' => 'Test Root CA'], $rootKey, ['config' => $rootConfig]);
        $rootCertificate = openssl_csr_sign($rootCsr, null, $rootKey, 30, [
            'config' => $rootConfig,
            'x509_extensions' => 'v3_ca',
        ]);
        openssl_x509_export($rootCertificate, $rootPem);

        $serverConfig = tempnam(sys_get_temp_dir(), 'tb-server-test-');
        file_put_contents($serverConfig, <<<'CONF'
[req]
distinguished_name = dn
req_extensions = v3_server
prompt = no
[dn]
CN = portal.example.test
[v3_server]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:portal.example.test
CONF);

        $leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $leafCsr = openssl_csr_new(['commonName' => 'portal.example.test'], $leafKey, [
            'config' => $serverConfig,
            'req_extensions' => 'v3_server',
        ]);
        $leafCertificate = openssl_csr_sign($leafCsr, $rootCertificate, $rootKey, 30, [
            'config' => $serverConfig,
            'x509_extensions' => 'v3_server',
        ]);
        openssl_x509_export($leafCertificate, $leafPem);
        openssl_pkey_export($leafKey, $privateKeyPem);

        @unlink($rootConfig);
        @unlink($serverConfig);

        return [$rootPem, $leafPem, $privateKeyPem];
    }
}
