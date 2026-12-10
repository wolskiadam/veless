<?php
declare(strict_types=1);

namespace Pase\Api;

/** Błąd API z kodem HTTP i krótkim kodem do rozpoznania przez program (np. not_found). */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
