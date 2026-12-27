<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/** A request that is well-formed but not allowed in the current state. */
class BusinessRuleException extends \RuntimeException
{
    public function __construct(public readonly string $error, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public function report(): bool
    {
        return true; // expected outcome, nothing to log
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => $this->error, 'message' => $this->getMessage()], $this->status);
    }
}
