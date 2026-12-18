<?php

namespace App\Services\Certificates;

use InvalidArgumentException;
use OpenSSLCertificate;

class CertificateParser
{
    /**
     * Parse a PEM certificate bundle and identify its leaf and CA certificates.
     *
     * @return array{
     *     leaf_pem: string,
     *     chain_pem: string,
     *     leaf_certificate: OpenSSLCertificate,
     *     leaf_details: array,
     *     chain_certificates: array<int, OpenSSLCertificate>,
     *     chain_details: array<int, array>
     * }
     */
    public function parse(string $pem): array
    {
        preg_match_all(
            '/-----BEGIN CERTIFICATE-----\s+.+?\s+-----END CERTIFICATE-----/s',
            $pem,
            $matches
        );

        $certificates = $matches[0] ?? [];

        if ($certificates === []) {
            throw new InvalidArgumentException('The supplied data does not contain a PEM-encoded X.509 certificate.');
        }

        $remaining = preg_replace(
            '/-----BEGIN CERTIFICATE-----\s+.+?\s+-----END CERTIFICATE-----/s',
            '',
            $pem
        );

        if (trim((string) $remaining) !== '') {
            throw new InvalidArgumentException('The certificate bundle contains data outside the PEM certificate blocks.');
        }

        $leafCertificates = [];
        $chainCertificates = [];
        $chainDetails = [];

        foreach ($certificates as $certificatePem) {
            $certificate = openssl_x509_read($certificatePem);

            if ($certificate === false) {
                throw new InvalidArgumentException('The certificate bundle contains an invalid X.509 certificate.');
            }

            $details = openssl_x509_parse($certificate);

            if ($details === false) {
                throw new InvalidArgumentException('Unable to read certificate metadata.');
            }

            $isCa = str_contains(
                strtoupper($details['extensions']['basicConstraints'] ?? ''),
                'CA:TRUE'
            );

            if ($isCa) {
                $chainCertificates[] = $certificate;
                $chainDetails[] = $details;

                continue;
            }

            $leafCertificates[] = [
                'pem' => $certificatePem,
                'certificate' => $certificate,
                'details' => $details,
            ];
        }

        if (count($leafCertificates) !== 1) {
            throw new InvalidArgumentException(
                count($leafCertificates) === 0
                    ? 'The certificate bundle does not contain a leaf/server certificate.'
                    : 'The certificate bundle contains more than one leaf/server certificate.'
            );
        }

        return [
            'leaf_pem' => $leafCertificates[0]['pem'],
            'chain_pem' => implode("\n", array_map(
                static fn (OpenSSLCertificate $certificate): string => self::exportCertificate($certificate),
                $chainCertificates
            )),
            'leaf_certificate' => $leafCertificates[0]['certificate'],
            'leaf_details' => $leafCertificates[0]['details'],
            'chain_certificates' => $chainCertificates,
            'chain_details' => $chainDetails,
        ];
    }

    private static function exportCertificate(OpenSSLCertificate $certificate): string
    {
        if (! openssl_x509_export($certificate, $pem)) {
            throw new InvalidArgumentException('Unable to export a certificate from the supplied chain.');
        }

        return $pem;
    }
}
