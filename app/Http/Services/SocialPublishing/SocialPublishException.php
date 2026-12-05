<?php

namespace App\Http\Services\SocialPublishing;

use RuntimeException;
use Throwable;

class SocialPublishException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode = 'publish_error',
        private readonly bool $transient = false,
        private readonly bool $ambiguous = false,
        private readonly array $executionMetadata = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function isTransient(): bool
    {
        return $this->transient;
    }

    public function isAmbiguous(): bool
    {
        return $this->ambiguous;
    }

    public function getExecutionMetadata(): array
    {
        return $this->executionMetadata;
    }
}
