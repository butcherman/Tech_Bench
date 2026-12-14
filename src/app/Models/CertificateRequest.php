<?php

namespace App\Models;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateRequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertificateRequest extends Model
{
    protected $primaryKey = 'request_id';

    protected $guarded = ['request_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'status' => CertificateRequestStatus::class,
            'key_algorithm' => CertificateKeyAlgorithm::class,
            'subject' => 'array',
            'sans' => 'array',
            'requested_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(CertificateProfile::class, 'profile_id', 'profile_id');
    }

    public function renewalOf(): BelongsTo
    {
        return $this->belongsTo(Certificate::class, 'renewal_of_certificate_id', 'certificate_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CertificateEvent::class, 'request_id', 'request_id');
    }
}
