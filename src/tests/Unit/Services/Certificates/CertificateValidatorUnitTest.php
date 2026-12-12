<?php

namespace Tests\\Unit\\Services\\Certificates;

use App\\Services\\Certificates\\CertificateParser;
use App\\Services\\Certificates\\CertificateValidator;
use Tests\\TestCase;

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

    public function test_it_accepts_a_wildcard_for_exactly_one_leftmost_label(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair(
            'DNS:*.example.test',
            'portal.example.test'
        );
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'portal.example.test',
            $privateKeyPem,
            $rootPem
        );

        $this->assertTrue($result->isValid(), json_encode($result->errors));
    }

    public function test_it_does_not_allow_a_wildcard_to_match_the_apex_domain_or_multiple_labels(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair(
            'DNS:*.example.test',
            'portal.example.test'
        );
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        foreach (['example.test', 'api.portal.example.test'] as $hostname) {
            $result = app(CertificateValidator::class)->validate(
                $bundle,
                $hostname,
                $privateKeyPem,
                $rootPem
            );

            $this->assertFalse($result->isValid(), $hostname);
            $this->assertContains('hostname_mismatch', array_column($result->errors, 'code'));
        }
    }

    public function test_it_rejects_partial_label_wildcards(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair(
            'DNS:www*.example.test',
            'www1.example.test'
        );
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'www1.example.test',
            $privateKeyPem,
            $rootPem
        );

        $this->assertFalse($result->isValid());
        $this->assertContains('hostname_mismatch', array_column($result->errors, 'code'));
    }

    public function test_it_does_not_fall_back_to_a_matching_common_name_when_san_does_not_match(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair(
            'DNS:other.example.test',
            'portal.example.test'
        );
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'portal.example.test',
            $privateKeyPem,
            $rootPem
        );

        $this->assertFalse($result->isValid());
        $this->assertContains('hostname_mismatch', array_column($result->errors, 'code'));
    }

    public function test_it_rejects_a_certificate_without_a_dns_subject_alt_name(): void
    {
        [$rootPem, $leafPem, $privateKeyPem] = $this->createCertificatePair(
            null,
            'portal.example.test'
        );
        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $result = app(CertificateValidator::class)->validate(
            $bundle,
            'portal.example.test',
            $privateKeyPem,
            $rootPem
        );

        $this->assertFalse($result->isValid());
        $this->assertContains('missing_subject_alt_name', array_column($result->errors, 'code'));
    }

    private function createCertificatePair(
        ?string $subjectAltName = 'DNS:portal.example.test',
        string $commonName = 'portal.example.test'
    ): array {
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
        $sanConfig = $subjectAltName === null ? '' : "subjectAltName = {$subjectAltName}\n";
        file_put_contents($serverConfig, <<<CONF
[req]
distinguished_name = dn
req_extensions = v3_server
prompt = no
[dn]
CN = {$commonName}
[v3_server]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
{$sanConfig}CONF);

        $leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $leafCsr = openssl_csr_new(['commonName' => $commonName], $leafKey, [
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
