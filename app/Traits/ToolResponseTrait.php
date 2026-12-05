<?php

namespace App\Traits;

trait ToolResponseTrait
{
    /**
     * Encode successful tool data using the shared success envelope.
     *
     * @param  array<string, mixed>  $data
     */
    protected function successResponse(array $data): string
    {
        return json_encode(['success' => true, 'data' => $data], JSON_THROW_ON_ERROR);
    }

    /** Encode an expected tool failure with a stable code and a readable message. */
    protected function errorResponse(string $errorCode, string $message): string
    {
        return json_encode([
            'success' => false,
            'error_code' => $errorCode,
            'message' => $message,
        ], JSON_THROW_ON_ERROR);
    }
}
