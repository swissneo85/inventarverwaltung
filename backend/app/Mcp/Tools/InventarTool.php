<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\BestaetigungFehlt;
use App\Mcp\Support\Protokoll;
use App\Models\McpUser;
use App\Models\User;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Grundlage aller Werkzeuge: fachliche Fehler (ActionException) gehen als
 * verständlicher Text an Claude statt als Serverfehler.
 *
 * Rechte: erlaubt() entscheidet, ob der Benutzer das Werkzeug sieht (shouldRegister)
 * und aufrufen darf (handle). Lesende Werkzeuge sind für alle Rollen da,
 * SchreibendesWerkzeug verlangt editor/admin, AdminWerkzeug admin.
 *
 * Jeder Aufruf kommt ins MCP-Protokoll (App\Mcp\Support\Protokoll).
 */
abstract class InventarTool extends Tool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user();
        $protokoll = fn (string $status, $antwort = null, ?string $meldung = null) => Protokoll::werkzeug(
            $this->name(), $this->aendernd(), $user, $request->all(), $status, $antwort, $meldung,
        );

        if (! $this->erlaubt($user)) {
            $protokoll('abgelehnt', meldung: 'Keine Berechtigung für diese Rolle');

            return Response::error('Keine Berechtigung: Deine Rolle darf dieses Werkzeug nicht benutzen.');
        }

        try {
            $antwort = $this->ausfuehren($request);
        } catch (BestaetigungFehlt $e) {
            $protokoll('abgelehnt', meldung: 'Bestätigung fehlt oder passt nicht');

            return Response::error($e->getMessage());
        } catch (ActionException $e) {
            $protokoll('fehler', meldung: $e->getMessage());

            return Response::error($e->getMessage());
        } catch (Throwable $e) {
            $protokoll('fehler', meldung: 'Serverfehler: '.class_basename($e));

            throw $e;
        }

        $fehler = $antwort instanceof Response && $antwort->isError();
        $protokoll(
            $fehler ? 'fehler' : 'ok',
            $antwort,
            $fehler ? null : $this->protokollZusammenfassung(Protokoll::daten($antwort)),
        );

        return $antwort;
    }

    /**
     * Text für die Spalte «Was» im MCP-Protokoll, aus dem structuredContent.
     * null: die erste Zeile der Antwort. Für Listen ohne Überschrift überschreiben («19 Räume»).
     */
    protected function protokollZusammenfassung(array $daten): ?string
    {
        return null;
    }

    /** Ändert das Werkzeug Daten? Steuert den Filter «nur Änderungen» im Protokoll. */
    protected function aendernd(): bool
    {
        return false;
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
