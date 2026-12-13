<?php

namespace App\\Enums;

enum CertificateAcmeChallengeType: string
{
    case Http01 = 'http-01';
    case Dns01 = 'dns-01';
}
