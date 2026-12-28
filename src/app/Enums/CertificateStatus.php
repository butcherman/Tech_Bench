<?php

namespace App\Enums;

enum CertificateStatus: string
{
    case Pending = 'pending';
    case Valid = 'valid';
    case Active = 'active';
    case Expired = 'expired';
    case Revoked = 'revoked';
    case Failed = 'failed';
    case Superseded = 'superseded';
}
