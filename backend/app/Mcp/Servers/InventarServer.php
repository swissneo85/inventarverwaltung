<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AusgelieheneAnzeigen;
use App\Mcp\Tools\BoxAnzeigen;
use App\Mcp\Tools\BoxenAuflisten;
use App\Mcp\Tools\DokumenteAnzeigen;
use App\Mcp\Tools\GegenstaendeSuchen;
use App\Mcp\Tools\GegenstandAnzeigen;
use App\Mcp\Tools\InboxAnzeigen;
use App\Mcp\Tools\KategorienAuflisten;
use App\Mcp\Tools\PersonenAuflisten;
use App\Mcp\Tools\RaeumeAuflisten;
use App\Mcp\Tools\RaumAnzeigen;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Inventar')]
#[Version('0.2.0')]
#[Instructions(<<<'MD'
    Inventarverwaltung einer Familie: Gegenstände liegen lose in einem Raum, in einer Box
    oder gehören als Zubehör zu einem anderen Gegenstand. Neue Gegenstände ohne Ort liegen in der Inbox.

    Kennungen: Gegenstände I42, Boxen B10, Räume R3. Werkzeuge nehmen auch die blosse Zahl.
    Boxen, Räume, Kategorien und Personen können auch über den Namen angegeben werden, wenn er eindeutig ist.
    Du handelst im Namen des angemeldeten Benutzers und siehst nur, was er sehen darf.
    Antworte dem Benutzer auf Deutsch.
    MD)]
class InventarServer extends Server
{
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        GegenstaendeSuchen::class,
        GegenstandAnzeigen::class,
        DokumenteAnzeigen::class,
        AusgelieheneAnzeigen::class,
        InboxAnzeigen::class,
        BoxenAuflisten::class,
        BoxAnzeigen::class,
        RaeumeAuflisten::class,
        RaumAnzeigen::class,
        KategorienAuflisten::class,
        PersonenAuflisten::class,
    ];
}
