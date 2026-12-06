<?php

namespace App\Mcp\Support;

use App\Actions\ActionException;
use App\Actions\Ziel;
use App\Models\Item;
use App\Models\User;
use App\Support\IdResolver;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;

/**
 * Ziele und Gegenstandslisten aus den Parametern der MCP-Werkzeuge.
 */
class Zielangabe
{
    /**
     * «box:B3», «raum:R5» oder «inbox» → Ziel. $erlaubt schränkt die Arten ein.
     *
     * @param  list<string>  $erlaubt
     * @throws ActionException
     */
    public static function inhaltNach(string $angabe, array $erlaubt = ['box', 'raum', 'inbox']): Ziel
    {
        $angabe = trim($angabe);
        $beispiele = implode(' | ', array_map(fn ($a) => $a === 'inbox' ? 'inbox' : "{$a}:…", $erlaubt));

        if (in_array('inbox', $erlaubt, true) && strcasecmp($angabe, 'inbox') === 0) {
            return Ziel::inbox();
        }

        [$art, $ref] = array_pad(explode(':', $angabe, 2), 2, '');
        $art = mb_strtolower(trim($art));

        return match (true) {
            $art === 'box' && in_array('box', $erlaubt, true) && trim($ref) !== '' => Ziel::box(IdResolver::boxOrFail($ref)),
            $art === 'raum' && in_array('raum', $erlaubt, true) && trim($ref) !== '' => Ziel::raum(IdResolver::roomOrFail($ref)),
            default => throw new ActionException("inhalt_nach «{$angabe}» verstehe ich nicht. Erlaubt: {$beispiele}, z. B. raum:R5.", 422),
        };
    }

    /**
     * Genau eines von box, raum, inbox=true → Ziel.
     *
     * @throws ActionException
     */
    public static function ausRequest(Request $request): Ziel
    {
        $box = $request->get('box');
        $raum = $request->get('raum');
        $inbox = filter_var($request->get('inbox', false), FILTER_VALIDATE_BOOLEAN);

        $anzahl = (int) filled($box) + (int) filled($raum) + (int) $inbox;
        if ($anzahl !== 1) {
            throw new ActionException('Bitte genau ein Ziel angeben: box, raum oder inbox.', 422);
        }

        return match (true) {
            filled($box) => Ziel::box(IdResolver::boxOrFail($box)),
            filled($raum) => Ziel::raum(IdResolver::roomOrFail($raum)),
            default => Ziel::inbox(),
        };
    }

    /**
     * Liste von Kennungen → Gegenstände (ohne Doppelte, Reihenfolge wie angegeben).
     * Ist eine Kennung unbekannt, wird nichts geändert.
     *
     * @return Collection<int, Item>
     * @throws ActionException
     */
    public static function gegenstaende(mixed $liste, ?User $user, int $max): Collection
    {
        if (! is_array($liste) || $liste === []) {
            throw new ActionException('Bitte mindestens einen Gegenstand angeben (Liste von Kennungen wie I42).', 422);
        }
        if (count($liste) > $max) {
            throw new ActionException("Höchstens {$max} Gegenstände auf einmal.", 422);
        }

        return collect($liste)
            ->map(fn ($ref) => IdResolver::itemOrFail(is_scalar($ref) ? (string) $ref : '', $user))
            ->unique('id')->values();
    }
}
