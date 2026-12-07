<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AusgelieheneAnzeigen;
use App\Mcp\Tools\BoxAnlegen;
use App\Mcp\Tools\BoxAnzeigen;
use App\Mcp\Tools\BoxenAuflisten;
use App\Mcp\Tools\BoxInRaumStellen;
use App\Mcp\Tools\BoxLoeschen;
use App\Mcp\Tools\BoxUmbenennen;
use App\Mcp\Tools\DokumenteAnzeigen;
use App\Mcp\Tools\DrucklisteAnzeigen;
use App\Mcp\Tools\Druckstatus;
use App\Mcp\Tools\EtikettenDrucken;
use App\Mcp\Tools\FotoLoeschen;
use App\Mcp\Tools\FotosAnzeigen;
use App\Mcp\Tools\FotoVonUrlHinzufuegen;
use App\Mcp\Tools\GegenstaendeStatusSetzen;
use App\Mcp\Tools\GegenstaendeSuchen;
use App\Mcp\Tools\GegenstaendeVerschieben;
use App\Mcp\Tools\GegenstandAnlegen;
use App\Mcp\Tools\GegenstandAnzeigen;
use App\Mcp\Tools\GegenstandBearbeiten;
use App\Mcp\Tools\GegenstandInBoxLegen;
use App\Mcp\Tools\GegenstandInRaumLegen;
use App\Mcp\Tools\GegenstandLoeschen;
use App\Mcp\Tools\GegenstandVerleihen;
use App\Mcp\Tools\GegenstandZuruecknehmen;
use App\Mcp\Tools\InboxAnzeigen;
use App\Mcp\Tools\InboxEintragErledigen;
use App\Mcp\Tools\KategorieAnlegen;
use App\Mcp\Tools\KategorienAuflisten;
use App\Mcp\Tools\PersonAnlegen;
use App\Mcp\Tools\PersonenAuflisten;
use App\Mcp\Tools\RaeumeAuflisten;
use App\Mcp\Tools\RaumAnlegen;
use App\Mcp\Tools\RaumAnzeigen;
use App\Mcp\Tools\RaumLoeschen;
use App\Mcp\Tools\RaumUmbenennen;
use App\Mcp\Tools\UploadLinkErstellen;
use App\Mcp\Tools\ZubehoerZuordnen;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Inventar')]
#[Version('0.9.0')]
#[Instructions(<<<'MD'
    Inventarverwaltung einer Familie: Gegenstände liegen lose in einem Raum, in einer Box
    oder gehören als Zubehör zu einem anderen Gegenstand. Neue Gegenstände ohne Ort liegen in der Inbox.

    Kennungen: Gegenstände I42, Boxen B10, Räume R3. Werkzeuge nehmen auch die blosse Zahl.
    Boxen, Räume, Kategorien und Personen können auch über den Namen angegeben werden, wenn er eindeutig ist.
    Du handelst im Namen des angemeldeten Benutzers und siehst nur, was er sehen darf.
    Welche Werkzeuge du hast, hängt von seiner Rolle ab (Lesen, Bearbeiten, Löschen).

    Vor dem Anlegen prüfen, ob es Gegenstand, Box, Raum, Kategorie oder Person schon gibt.
    Personen nur mit vollem Namen anlegen; bei nur einem Vornamen zuerst nachfragen.
    Löschen und Massenänderungen nur nach ausdrücklicher Zustimmung des Benutzers.
    Etiketten (QR-Code mit der Kennung) druckt etiketten-drucken auf dem Etikettendrucker an Peters PC;
    ist der PC aus, wartet der Auftrag. Stand mit druckstatus.
    Antworte dem Benutzer auf Deutsch.
    MD)]
class InventarServer extends Server
{
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        // Lesen (alle Rollen)
        GegenstaendeSuchen::class,
        GegenstandAnzeigen::class,
        FotosAnzeigen::class,
        DokumenteAnzeigen::class,
        AusgelieheneAnzeigen::class,
        InboxAnzeigen::class,
        BoxenAuflisten::class,
        BoxAnzeigen::class,
        RaeumeAuflisten::class,
        RaumAnzeigen::class,
        KategorienAuflisten::class,
        PersonenAuflisten::class,
        Druckstatus::class,

        // Schreiben (editor, admin)
        GegenstandAnlegen::class,
        GegenstandBearbeiten::class,
        GegenstandInBoxLegen::class,
        GegenstandInRaumLegen::class,
        ZubehoerZuordnen::class,
        GegenstandVerleihen::class,
        GegenstandZuruecknehmen::class,
        InboxEintragErledigen::class,
        BoxAnlegen::class,
        BoxUmbenennen::class,
        BoxInRaumStellen::class,
        RaumAnlegen::class,
        RaumUmbenennen::class,
        KategorieAnlegen::class,
        PersonAnlegen::class,
        UploadLinkErstellen::class,
        FotoVonUrlHinzufuegen::class,
        DrucklisteAnzeigen::class,
        EtikettenDrucken::class,

        // Massenänderungen (editor, admin; destruktiv markiert)
        GegenstaendeVerschieben::class,
        GegenstaendeStatusSetzen::class,

        // Löschen (nur admin)
        GegenstandLoeschen::class,
        BoxLoeschen::class,
        RaumLoeschen::class,
        FotoLoeschen::class,
    ];
}
