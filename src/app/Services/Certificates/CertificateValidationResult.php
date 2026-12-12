<?php

namespace App\Services\Certificates;

class CertificateValidationResult
{
    public function __construct(
        public readonly array $errors,
        public readonly array $metadata
    ) {}

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    public function toArray(): array
    {
        return [
            'is_valid' => $this->isValid(),
            'errors' => $this->errors,
            'metadata' => $this->metadata,
        ];
    }
}
