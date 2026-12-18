<?php

namespace Tests\Unit\Services\Certificates;

use App\Services\Certificates\CertificateParser;
use InvalidArgumentException;
use Tests\TestCase;

class CertificateParserUnitTest extends TestCase
{
    public function test_it_rejects_data_without_a_pem_certificate(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(CertificateParser::class)->parse('not a certificate');
    }

    public function test_it_parses_a_leaf_certificate_and_ca_chain(): void
    {
        [$rootPem, $leafPem] = $this->createCertificatePair();

        $bundle = app(CertificateParser::class)->parse($leafPem.$rootPem);

        $this->assertStringContainsString('BEGIN CERTIFICATE', $bundle['leaf_pem']);
        $this->assertStringContainsString('BEGIN CERTIFICATE', $bundle['chain_pem']);
        $this->assertSame(1, count($bundle['chain_certificates']));
        $this->assertSame('portal.example.test', $bundle['leaf_details']['subject']['CN']);
    }

    public function test_it_rejects_a_bundle_that_contains_only_a_ca_certificate(): void
    {
        [$rootPem] = $this->createCertificatePair();

        $this->expectException(InvalidArgumentException::class);

        app(CertificateParser::class)->parse($rootPem);
    }

    private function createCertificatePair(): array
    {
        $config = tempnam(sys_get_temp_dir(), 'tb-cert-test-');

        file_put_contents($config, <<<'CONF'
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
        $rootCsr = openssl_csr_new(['commonName' => 'Test Root CA'], $rootKey, ['config' => $config]);
        $rootCertificate = openssl_csr_sign($rootCsr, null, $rootKey, 30, ['config' => $config, 'x509_extensions' => 'v3_ca']);
        openssl_x509_export($rootCertificate, $rootPem);

        $leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $serverConfig = $this->serverConfig();
        $leafCsr = openssl_csr_new(
            ['commonName' => 'portal.example.test'],
            $leafKey,
            [
                'digest_alg' => 'sha256',
                'req_extensions' => 'v3_server',
                'config' => $serverConfig,
            ]
        );
        $leafCertificate = openssl_csr_sign($leafCsr, $rootCertificate, $rootKey, 30, [
            'config' => $serverConfig,
            'x509_extensions' => 'v3_server',
        ]);
        openssl_x509_export($leafCertificate, $leafPem);

        @unlink($config);
        @unlink($serverConfig);

        return [$rootPem, $leafPem];
    }

    private function serverConfig(): string
    {
        $config = tempnam(sys_get_temp_dir(), 'tb-cert-server-');
        file_put_contents($config, <<<'CONF'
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

        return $config;
    }
}
