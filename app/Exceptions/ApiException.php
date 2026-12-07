<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** Pelanggaran aturan bisnis yang dikembalikan ke klien dengan kode error tetap (docs/05). */
class ApiException extends Exception
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode, 'errors' => (object) []], $this->status);
    }

    // Error yang memang diharapkan tidak perlu masuk log.
    public function report(): bool
    {
        return true;
    }
}
