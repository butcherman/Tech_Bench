<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateEvent extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'event_id';

    protected $guarded = ['event_id'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(CertificateProfile::class, 'profile_id', 'profile_id');
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'certificate_id', 'certificate_id');
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(CertificateRequest::class, 'request_id', 'request_id');
    }
}
