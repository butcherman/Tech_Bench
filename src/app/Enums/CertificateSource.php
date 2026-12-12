<?php

namespace App\Enums;

enum CertificateSource: string
{
    case Manual = 'manual';
    case InternalCa = 'internal_ca';
    case LetsEncrypt = 'lets_encrypt';
    case Csr = 'csr';
}
