<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;
use Illuminate\\Database\\Eloquent\\Relations\\HasMany;

class CertificateAcmeAccount extends Model
{
    protected $primaryKey = 'account_id';

    protected $guarded = ['account_id', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'registered_at' => 'datetime',
        ];
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(CertificateAcmeAttempt::class, 'account_id', 'account_id');
    }
}
