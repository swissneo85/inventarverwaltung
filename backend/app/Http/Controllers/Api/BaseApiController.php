<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ItemPresenter;

class BaseApiController extends Controller
{
    /**
     * Erfolg-Antwort
     */
    protected function success($data = null, string $message = 'Erfolgreich', int $code = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $code);
    }

    /**
     * Fehler-Antwort (gleiches Format wie App\Actions\ActionException)
     */
    protected function error(string $message = 'Fehler', int $code = 400, $errors = null)
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $code);
    }

    /**
     * Entfernt den Kaufpreis, wenn der eingeloggte Benutzer ihn nicht sehen darf.
     */
    protected function hidePriceIfNeeded(mixed $data): void
    {
        ItemPresenter::hidePriceFor(auth()->user(), $data);
    }
}
