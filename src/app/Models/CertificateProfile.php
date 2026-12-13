<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class CertificateProfile extends Model
{
    protected $primaryKey = 'profile_id';

    protected $guarded = ['profile_id', 'created_at', 'updated_at'];

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class, 'profile_id', 'profile_id');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(CertificateRequest::class, 'profile_id', 'profile_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CertificateEvent::class, 'profile_id', 'profile_id');
    }

    public function acmeAttempts(): HasMany
    {
        return $this->hasMany(CertificateAcmeAttempt::class, 'profile_id', 'profile_id');
    }
}
