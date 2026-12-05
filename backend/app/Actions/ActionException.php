<?php

namespace App\Actions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Fachlicher Fehler aus einer Action (z. B. Zirkelbezug, Box nicht leer).
 *
 * Die API gibt ihn im gewohnten Format aus ({success: false, message, errors}),
 * die MCP-Werkzeuge fangen ihn ab und melden die Nachricht an Claude.
 * Wird nicht ins Log geschrieben (siehe bootstrap/app.php).
 */
class ActionException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $this->getMessage(),
            'errors' => null,
        ], $this->status);
    }
}
