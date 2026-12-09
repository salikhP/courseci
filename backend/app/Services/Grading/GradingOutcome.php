<?php

namespace App\Services\Grading;

use App\Enums\GradingStatus;

class GradingOutcome
{
    /** @param list<array<string, mixed>> $checks */
    public function __construct(
        public GradingStatus $status,
        public array $checks = [],
        public string $stdout = '',
        public string $stderr = '',
        public ?int $exitCode = null,
        public ?string $errorCode = null,
        public ?string $commitSha = null,
        public bool $retryable = false,
    ) {}
}
