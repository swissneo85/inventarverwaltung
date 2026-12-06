<?php

namespace App\Mcp\Support;

use App\Models\McpLog;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Content\Text;
use Laravel\Passport\Passport;
use Throwable;

/**
 * Schreibt das MCP-Protokoll (Einstellung: nur Admins sehen es unter «Protokolle»).
 *
 * Betroffene Objekte: Kennungen (I57, B3, R2) aus den Eingaben, bei ändernden
 * Werkzeugen zusätzlich aus der Antwort (z. B. die Nummer eines neuen Gegenstands).
 * Ein Fehler beim Protokollieren darf den Werkzeugaufruf nie scheitern lassen.
 */
class Protokoll
{
    private const MAX_TEXT = 200;

    private const MAX_OBJEKTE = 30;

    /** Eingabe-Schlüssel, deren blosse Zahl eine Kennung meint. */
    private const PRAEFIX = [
        'gegenstand' => 'I', 'gegenstaende' => 'I', 'gehoert_zu' => 'I', 'zubehoer' => 'I',
        'box' => 'B', 'raum' => 'R',
    ];

    public static function werkzeug(
        string $werkzeug,
        bool $aendernd,
        ?User $user,
        array $eingaben,
        string $status,
        Response|ResponseFactory|null $antwort = null,
        ?string $meldung = null,
    ): void {
        try {
            $objekte = self::kennungenAusEingaben($eingaben);
            if ($aendernd && $antwort instanceof ResponseFactory && $status === 'ok') {
                $objekte = array_merge($objekte, self::kennungenAusDaten(self::daten($antwort)));
            }

            self::schreiben([
                'user_id' => $user?->id,
                'username' => $user?->username,
                'werkzeug' => $werkzeug,
                'aendernd' => $aendernd,
                'status' => $status,
                'objekte' => self::objekteText($objekte),
                'zusammenfassung' => Str::limit($meldung ?? self::ersteZeile($antwort), 480),
                'eingaben' => self::kuerzen($eingaben),
                'client' => self::client($user),
                'ip_address' => request()?->ip(),
            ]);
        } catch (Throwable $e) {
            Log::warning('MCP-Protokoll konnte nicht geschrieben werden: '.$e->getMessage());
        }
    }

    /** Upload über einen Upload-Link (ohne Anmeldung, im Namen des Link-Erstellers). */
    public static function upload(?User $user, string $itemKennung, string $zusammenfassung, string $status = 'ok'): void
    {
        try {
            self::schreiben([
                'user_id' => $user?->id,
                'username' => $user?->username,
                'werkzeug' => 'upload-link',
                'aendernd' => true,
                'status' => $status,
                'objekte' => $itemKennung,
                'zusammenfassung' => Str::limit($zusammenfassung, 480),
                'eingaben' => null,
                'client' => 'Upload-Link',
                'ip_address' => request()?->ip(),
            ]);
        } catch (Throwable $e) {
            Log::warning('MCP-Protokoll konnte nicht geschrieben werden: '.$e->getMessage());
        }
    }

    /** structuredContent einer Antwort (laravel/mcp hat dafür keinen Getter). */
    public static function daten(Response|ResponseFactory|null $antwort): array
    {
        return $antwort instanceof ResponseFactory
            ? ($antwort->mergeStructuredContent([])['structuredContent'] ?? [])
            : [];
    }

    private static function schreiben(array $werte): void
    {
        McpLog::create($werte);
    }

    /** @return list<string> */
    public static function kennungenAusEingaben(array $eingaben): array
    {
        $kennungen = [];
        foreach ($eingaben as $schluessel => $wert) {
            foreach ((array) $wert as $einzeln) {
                if (! is_scalar($einzeln)) {
                    continue;
                }
                $text = trim((string) $einzeln);
                if (preg_match('/^[IBR]\d+$/i', $text)) {
                    $kennungen[] = strtoupper($text);
                } elseif (ctype_digit($text) && isset(self::PRAEFIX[$schluessel])) {
                    $kennungen[] = self::PRAEFIX[$schluessel].$text;
                } elseif (preg_match('/^(box|raum):\s*([BR]?\d+)$/i', $text, $m)) {
                    // inhalt_nach: «box:B3», «raum:5»
                    $kennungen[] = (strtolower($m[1]) === 'box' ? 'B' : 'R').ltrim(strtoupper($m[2]), 'BR');
                }
            }
        }

        return $kennungen;
    }

    /** Alle «id»-Werte der Form I57/B3/R2, auch verschachtelt. @return list<string> */
    public static function kennungenAusDaten(array $daten): array
    {
        $kennungen = [];
        array_walk_recursive($daten, function ($wert, $schluessel) use (&$kennungen) {
            if ($schluessel === 'id' && is_string($wert) && preg_match('/^[IBR]\d+$/', $wert)) {
                $kennungen[] = $wert;
            }
        });

        return $kennungen;
    }

    private static function objekteText(array $objekte): ?string
    {
        $objekte = array_values(array_unique($objekte));
        if ($objekte === []) {
            return null;
        }
        $mehr = count($objekte) - self::MAX_OBJEKTE;
        $text = implode(' ', array_slice($objekte, 0, self::MAX_OBJEKTE));

        return $mehr > 0 ? "{$text} (+{$mehr})" : $text;
    }

    private static function ersteZeile(Response|ResponseFactory|null $antwort): ?string
    {
        $erste = $antwort instanceof ResponseFactory ? $antwort->responses()->first() : $antwort;
        if (! $erste instanceof Response) {
            return null;
        }
        if (! $erste->content() instanceof Text) {
            return null;
        }
        $text = trim((string) $erste->content());

        if ($text === '') {
            return null;
        }
        // «Angelegt:» allein sagt nichts, dann die nächste Zeile dazu.
        // «5 Boxen:» genügt, die Liste darunter gehört nicht ins Protokoll.
        $zeilen = preg_split('/\R/', $text);
        if (preg_match('/^\S+:$/u', $zeilen[0]) && isset($zeilen[1])) {
            return $zeilen[0].' '.$zeilen[1];
        }

        return rtrim($zeilen[0], ':');
    }

    /** Lange Texte kürzen, damit das Protokoll klein bleibt. */
    private static function kuerzen(array $eingaben): ?array
    {
        if ($eingaben === []) {
            return null;
        }
        array_walk_recursive($eingaben, function (&$wert) {
            if (is_string($wert)) {
                $wert = Str::limit($wert, self::MAX_TEXT);
            }
        });

        return $eingaben;
    }

    private static function client(?User $user): ?string
    {
        if (! $user || ! method_exists($user, 'currentAccessToken')) {
            return null;
        }
        try {
            $clientId = $user->currentAccessToken()?->oauth_client_id;

            return $clientId ? Str::limit((string) Passport::client()->newQuery()->find($clientId)?->name, 95) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
