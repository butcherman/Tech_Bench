<?php

namespace App\\Models;

use App\\Enums\\CertificateAcmeAttemptStatus;
use App\\Enums\\CertificateAcmeChallengeType;
use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\BelongsTo;

class CertificateAcmeAttempt extends Model
{
    protected $primaryKey = 'attempt_id';

    protected $guarded = ['attempt_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'challenge_type' => CertificateAcmeChallengeType::class,
            'status' => CertificateAcmeAttemptStatus::class,
            'identifiers' => 'array',
            'authorization_urls' => 'array',
            'challenges' => 'array',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(CertificateProfile::class, 'profile_id', 'profile_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(CertificateAcmeAccount::class, 'account_id', 'account_id');
    }

    public function certificateRequest(): BelongsTo
    {
        return $this->belongsTo(CertificateRequest::class, 'request_id', 'request_id');
    }
}
