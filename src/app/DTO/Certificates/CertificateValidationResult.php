<?php

namespace App\DTO\Certificates;

final readonly class CertificateValidationResult
{
    public function __construct(
        public array $errors,
        public array $metadata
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
