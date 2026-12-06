<?php

namespace App\Mcp\Tools;

use App\Actions\BestaetigungFehlt;
use App\Models\User;

/**
 * Werkzeuge, die löschen: nur für admin (wie die API-Routen mit role:admin).
 * Zusätzlich zur Rückfrage von claude.ai (destructiveHint) verlangen sie den Namen
 * als Parameter «bestaetigung» (Entscheid 14).
 */
abstract class AdminWerkzeug extends SchreibendesWerkzeug
{
    protected function erlaubt(?User $user): bool
    {
        return (bool) $user?->canDelete();
    }

    /** @throws BestaetigungFehlt wenn «bestaetigung» nicht der Name ist */
    protected function pruefeBestaetigung(string $name, mixed $bestaetigung): void
    {
        $normal = fn (string $s) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));

        if (! is_string($bestaetigung) || $normal($bestaetigung) !== $normal($name)) {
            throw new BestaetigungFehlt("Nicht gelöscht. Frage den Benutzer, ob «{$name}» wirklich gelöscht werden soll, und gib dann den Namen genau so als bestaetigung an.", 422);
        }
    }
}
