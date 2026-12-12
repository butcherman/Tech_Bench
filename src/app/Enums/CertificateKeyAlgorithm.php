<?php

namespace App\Enums;

enum CertificateKeyAlgorithm: string
{
    case Rsa = 'rsa';
    case Ecdsa = 'ecdsa';
}
