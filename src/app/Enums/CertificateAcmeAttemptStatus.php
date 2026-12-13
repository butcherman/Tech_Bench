<?php

namespace App\\Enums;

enum CertificateAcmeAttemptStatus: string
{
    case PendingChallenge = 'pending_challenge';
    case Processing = 'processing';
    case Issued = 'issued';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
