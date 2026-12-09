<?php

namespace App\Exceptions;

use App\Enums\GradingStatus;
use RuntimeException;

class GradingFailure extends RuntimeException
{
    public function __construct(
        public readonly GradingStatus $status,
        public readonly string $errorCode,
        public readonly bool $retryable = false,
    ) {
        parent::__construct($errorCode);
    }
}
