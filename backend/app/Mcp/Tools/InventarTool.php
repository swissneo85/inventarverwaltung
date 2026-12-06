<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Models\McpUser;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * Grundlage aller Werkzeuge: fachliche Fehler (ActionException) gehen als
 * verständlicher Text an Claude statt als Serverfehler.
 *
 * Rechte: erlaubt() entscheidet, ob der Benutzer das Werkzeug sieht (shouldRegister)
 * und aufrufen darf (handle). Lesende Werkzeuge sind für alle Rollen da,
 * SchreibendesWerkzeug verlangt editor/admin, AdminWerkzeug admin.
 */
abstract class InventarTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        if (! $this->erlaubt($request->user())) {
            return Response::error('Keine Berechtigung: Deine Rolle darf dieses Werkzeug nicht benutzen.');
        }

        try {
            return $this->ausfuehren($request);
        } catch (ActionException $e) {
            return Response::error($e->getMessage());
        }
    }

    /** Wird von laravel/mcp beim Auflisten der Werkzeuge aufgerufen. */
    public function shouldRegister(): bool
    {
        return $this->erlaubt(auth()->user());
    }

    protected function erlaubt(?User $user): bool
    {
        return $user !== null;
    }

    abstract protected function ausfuehren(Request $request): Response|ResponseFactory;

    protected function benutzer(Request $request): McpUser
    {
        return $request->user();
    }

    /** Text für Claude plus die Rohdaten als structuredContent. */
    protected function antwort(string $text, array $daten): ResponseFactory
    {
        return Response::make(Response::text($text))->withStructuredContent($daten);
    }

    /** «Seite 2 von 4 (87 Treffer)» */
    protected function seitenhinweis(int $seite, int $seiten, int $total, string $einheit = 'Treffer'): string
    {
        return "Seite {$seite} von ".max($seiten, 1)." ({$total} {$einheit})";
    }
}
