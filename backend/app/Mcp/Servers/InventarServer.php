<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\RaeumeAuflisten;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Inventar')]
#[Version('0.1.0')]
#[Instructions(<<<'MD'
    Inventarverwaltung einer Familie: Gegenstände liegen lose in einem Raum, in einer Box
    oder gehören als Zubehör zu einem anderen Gegenstand. Neue Gegenstände ohne Ort liegen in der Inbox.

    Kennungen: Gegenstände I42, Boxen B10, Räume R3. Werkzeuge nehmen auch die blosse Zahl.
    Du handelst im Namen des angemeldeten Benutzers und siehst nur, was er sehen darf.
    Antworte dem Benutzer auf Deutsch.
    MD)]
class InventarServer extends Server
{
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        RaeumeAuflisten::class,
    ];
}
