<?php

namespace App\Models;

use App\Enums\CertificateSource;
use App\Enums\CertificateStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Certificate extends Model
{
    protected $primaryKey = 'certificate_id';

    protected $guarded = ['certificate_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'source' => CertificateSource::class,
            'status' => CertificateStatus::class,
            'subject' => 'array',
            'sans' => 'array',
            'not_before' => 'datetime',
            'expires_at' => 'datetime',
            'issued_at' => 'datetime',
            'installed_at' => 'datetime',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(CertificateProfile::class, 'profile_id', 'profile_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CertificateEvent::class, 'certificate_id', 'certificate_id');
    }

    public function renewalRequests(): HasMany
    {
        return $this->hasMany(CertificateRequest::class, 'renewal_of_certificate_id', 'certificate_id');
    }
}
