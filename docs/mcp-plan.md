# Plan: MCP-Server für die Inventarverwaltung

Stand: 5. Dezember 2026. Das ist nur ein Plan, gebaut ist noch nichts.

Ziel: Ein MCP-Server unter `APP_URL/mcp`, den Peter in claude.ai als eigenen Konnektor einbindet. Claude kann darüber Gegenstände, Boxen, Räume und Kategorien verwalten, Fotos ansehen und die Inbox abarbeiten. Der Server handelt im Namen des angemeldeten Benutzers und mit dessen Rechten.

---

## 0. Ausgangslage und Hindernisse

Diese Punkte bestimmen die Reihenfolge der Umsetzung.

| Befund | Folge |
|---|---|
| **laravel/mcp verlangt Laravel ≥ 12.41.1** (`illuminate/*: ^12.41.1\|^13.0`). Die App läuft auf **Laravel 11.54**. | Zuerst Laravel aktualisieren. Laravel 11 erhält ohnehin keine Sicherheitsupdates mehr. Empfehlung: über 12 auf **13** (PHP 8.4 ist vorhanden). |
| Validierung und Standortlogik stehen direkt in den Controllern (`$request->validate([...])`, Standort-Exklusivität in `ItemController::store/update`). Es gibt keine FormRequests, Services oder Actions. | Um keine Logik doppelt zu haben, wird sie vorher in Actions ausgelagert. Die API-Controller und die MCP-Werkzeuge rufen dann dieselben Actions auf. |
| **Es gibt keine Tests** (kein `tests/`, kein `phpunit.xml`). | Testgerüst zuerst aufbauen (PHPUnit 11 ist als Abhängigkeit schon da). Die Actions werden vor dem Umbau mit Tests abgesichert. |
| Nginx leitet nur `/api` und `*.php` an PHP weiter; alles andere bekommt `index.html`. | `/mcp`, `/oauth/*`, `/.well-known/*` und `/u/*` (Upload-Link) müssen in `docker/nginx.conf` zusätzlich an PHP gehen. |
| `routes/web.php` hat eine Rückfallroute `/{any}`, die eine nicht vorhandene View `app` rendert (HTTP 500 bei unbekannten Pfaden). | Diese Route korrigieren bzw. auf 404 umstellen, damit sie den neuen Routen nicht in die Quere kommt. |
| Im PHP-Image fehlen **GD und Imagick**. iPhones liefern teils **HEIC**. | Zum Verkleinern der Fotos Imagick mit HEIC-Unterstützung ins Image aufnehmen (Alpine: `imagemagick`, `imagemagick-heic`, PECL `imagick`). |
| Die Raumsuche (`room_id`) findet keine Gegenstände in Boxen, weil bei diesen `room_id` leer ist. | Die neue Such-Action sucht im Raum **einschliesslich** der Boxen und des Zubehörs. |
| Die App meldet sich heute nur über Sanctum-Token an (SPA). Es gibt keine serverseitige Login-Seite mit Session. | OAuth (Passport) braucht für die Freigabe einen angemeldeten Benutzer im Browser. Dafür ist eine schlichte Login- und Freigabeseite (Blade) nötig. |
| Die Access-List im Nginx Proxy Manager hat bis Oktober nicht gegriffen (siehe Sicherheitsprüfung). | Vor dem Freischalten von `/mcp` die Access-List korrigieren und testen. |

---

## 1. Anmeldung (OAuth für claude.ai)

### Was claude.ai verlangt

Quelle: Anthropic-Doku zu eigenen Konnektoren (`support.claude.com` Artikel 11175166, `claude.com/docs/connectors/building/authentication`).

- Transport: **Streamable HTTP**, öffentlich erreichbar auf Port **443**. Andere Ports gehen nicht.
- OAuth 2.1 Authorization Code mit **PKCE S256**. Client Credentials wird nicht unterstützt.
- Client-Registrierung: **automatisch per DCR** (RFC 7591), über CIMD oder mit eigener Client-ID/-Secret («Your own OAuth client» unter «Other options»).
- Redirect-URL: `https://claude.ai/api/mcp/auth_callback`.
- Discovery: Der MCP-Endpunkt antwortet ohne Token mit **401** und `WWW-Authenticate: Bearer resource_metadata="…"`. Die Protected Resource Metadata (RFC 9728) muss im Feld `resource` **genau** `APP_URL/mcp` enthalten. Der Autorisierungsserver liefert RFC-8414-Metadaten.
- Token-Endpunkt: `application/x-www-form-urlencoded`. Refresh-Tokens werden rotiert, bei ungültigem Refresh kommt `invalid_grant`.
- Claude ruft den Server **aus Anthropics Netz** auf, ausgehend von `160.79.104.0/21` und `153.61.208.0/20`. Das gilt auch für Discovery und den Token-Endpunkt.
- Laut Doku stehen eigene Konnektoren in allen Plänen zur Verfügung, auch in der mobilen App.

### Was laravel/mcp bietet

Quelle: `laravel.com/docs/12.x/mcp`.

- `Mcp::oauthRoutes()` registriert die Discovery-Routen und die Client-Registrierung. Es gibt genau einen Scope, `mcp:use`.
- Grundlage ist **Laravel Passport**. Nötig sind ein Guard `api`, ein Benutzermodell mit `OAuthenticatable` und die Passport-Schlüssel.
- Die Freigabeseite wird mit `php artisan vendor:publish --tag=mcp-views` bereitgestellt und mit `Passport::authorizationView(...)` eingebunden.
- Die Route wird geschützt mit `Mcp::web('/mcp', InventarServer::class)->middleware(['auth:api', 'throttle:mcp'])`.
- Nicht dokumentiert sind die genauen `.well-known`-Pfade und ob die Client-Registrierung RFC 7591 (DCR) vollständig umsetzt. Das wird in Schritt 4 mit dem MCP Inspector und einer Verbindung aus claude.ai geprüft. Notfalls trägt Peter Client-ID und Secret von Hand in claude.ai ein.

### Ablauf

1. Peter fügt in claude.ai einen Konnektor mit der Adresse `APP_URL/mcp` hinzu.
2. claude.ai ruft `/mcp` auf, erhält 401, liest die Metadaten und registriert sich per DCR.
3. **Peters Browser** wird auf `APP_URL/oauth/authorize` umgeleitet. Ist er nicht angemeldet, erscheint die neue Login-Seite: Benutzername und Passwort, mit Login-Protokoll und Sperre nach Fehlversuchen wie in der App. Danach kommt die Freigabeseite «Claude möchte in deinem Namen auf das Inventar zugreifen».
4. Nach der Freigabe holt Claude die Tokens vom Token-Endpunkt (aus Anthropics Netz).
5. Jeder MCP-Aufruf läuft danach als Peters Benutzer. Rolle, Kategorie-Rechte und Kaufpreis-Sichtbarkeit gelten wie in der App.

### Netzwerk und Access-List

| Pfad | Muss erreichbar sein von |
|---|---|
| `/mcp`, `/.well-known/*`, `/oauth/token`, `/oauth/register` | Anthropics Netz (`160.79.104.0/21`, `153.61.208.0/20`) |
| `/oauth/authorize`, Login-Seite | **Peters Browser**, also zu Hause oder per VPN |
| `/u/{token}` (Upload-Link) | Peters Handy, zu Hause oder per VPN |
| alle anderen Pfade (App, `/api`) | wie bisher |

Wichtig: Die erste Anmeldung in claude.ai (Schritt 3) geht nur, wenn der Browser die Autorisierungsseite erreicht, also zu Hause oder per VPN. Danach arbeitet Claude mit dem Refresh-Token weiter, auch von unterwegs.

Die Access-List im NPM gilt pro Proxy-Host. Für unterschiedliche Regeln pro Pfad braucht es «Custom Locations» oder eine eigene Nginx-Konfiguration im NPM (offene Frage 1).

### Rechte

- Rolle `viewer`: nur lesende Werkzeuge. Schreibende werden über `shouldRegister()` ausgeblendet.
- Rolle `editor`: lesen und schreiben, ohne Löschen.
- Rolle `admin`: alles, auch Löschen. Das entspricht den Routengruppen in `routes/api.php`.
- `purchase_price` wird ausgeblendet, wenn `canViewKaufpreis()` falsch ist. Die Kategorie-Rechte wirken über `Item::visibleToUser()`.
- Rate-Limit `throttle:mcp` (z. B. 120 Aufrufe pro Minute und Benutzer).

---

## 2. Werkzeuge

Namenskonvention: Kleinbuchstaben mit Bindestrich, ohne Umlaute (MCP erlaubt nur `[a-zA-Z0-9_-]`). Titel und Beschreibungen auf Deutsch.

Annotationen von laravel/mcp: `#[IsReadOnly]`, `#[IsDestructive]`, `#[IsIdempotent]`. claude.ai nutzt `readOnlyHint` und `destructiveHint`, um vor einem Aufruf nachzufragen.

Kennungen: Alle Werkzeuge nehmen Gegenstände, Boxen und Räume als Zahl (`42`) **oder** als Anzeige-ID (`I42`, `B10`, `R3`) an. Personen, Boxen, Räume und Kategorien können zusätzlich über den Namen angegeben werden, wenn er eindeutig ist. Ist er es nicht, antwortet das Werkzeug mit den Kandidaten.

Legende: **L** = nur lesen (`IsReadOnly`), **S** = schreibend, **D** = destruktiv (`IsDestructive`, Claude fragt nach), **A** = nur admin.

### 2.1 Gegenstände

| Werkzeug | Art | Parameter | Wirkung |
|---|---|---|---|
| `gegenstaende-suchen` | L | `text?`, `raum?`, `box?`, `kategorie?`, `status?` (Liste, Standard `aktiv`), `in_inbox?`, `ohne_foto?`, `garantie_laeuft_ab?`, `mit_zubehoer?` (Standard false), `seite?`, `pro_seite?` (Standard 25, max. 100) | Kompakte Trefferliste: ID, Name, Marke/Modell, Kategorie, Standortpfad, Anzahl Fotos. **Raum schliesst Gegenstände in Boxen und Zubehör ein.** |
| `gegenstand-anzeigen` | L | `gegenstand` | Alle Felder, Standortpfad, Zubehör, Ausleihe, Liste der Fotos und Dokumente (ohne Bilddaten) |
| `gegenstand-anlegen` | S | `name`, `beschreibung?`, `marke?`, `modell?`, `seriennummer?`, `ean?`, `artikelnummer?`, `kaufpreis?`, `waehrung?` (CHF), `kaufdatum?`, `garantie_bis?`, `haendler?`, `kaufort?`, `bestellnummer?`, `zustand?`, `menge?`, `einheit?`, `kategorie?`, `besitzer?`, `notizen?`, `box?` \| `raum?` \| `gehoert_zu?` (sonst Inbox) | Gleiche Validierung und Standortregel wie `POST /api/items` |
| `gegenstand-bearbeiten` | S, idempotent | `gegenstand` + beliebige Felder wie bei `anlegen` (ohne Standort) | Nur die übergebenen Felder ändern. Leerer String löscht ein Feld. Standort ändert sich nur über die Verschiebe-Werkzeuge. |
| `gegenstand-in-box-legen` | S, idempotent | `gegenstand`, `box` | wie `assign-box` |
| `gegenstand-in-raum-legen` | S, idempotent | `gegenstand`, `raum` | «aus Box nehmen, lose in Raum». Ohne `raum` gilt der Raum der bisherigen Box. |
| `zubehoer-zuordnen` | S, idempotent | `gegenstand`, `gehoert_zu` | wie `assign-item`, mit Schutz vor Zirkelbezug |
| `gegenstand-verleihen` | S | `gegenstand`, `person` | setzt `loaned_to_person_id` |
| `gegenstand-zuruecknehmen` | S, idempotent | `gegenstand` | leert `loaned_to_person_id` |
| `ausgeliehene-anzeigen` | L | `person?` | wie `GET /api/loans` |
| `gegenstand-loeschen` | D, A | `gegenstand`, `bestaetigung` (Name des Gegenstands) | löscht samt Fotos und Dokumenten. Zubehör wird nicht mitgelöscht, sondern an den Ort des Gegenstands verschoben (offene Frage 6). |
| `gegenstaende-verschieben` | D | `gegenstaende` (Liste, max. 50), `box?` \| `raum?` \| `inbox?` | Massenänderung in einer Transaktion. Antwortet mit einer Liste «vorher → nachher». |
| `gegenstaende-status-setzen` | D | `gegenstaende` (Liste), `status` (`entsorgt`, `verkauft` …), `datum?`, `notiz?` | Massenänderung des Lebenszyklus |

### 2.2 Inbox

| Werkzeug | Art | Parameter | Wirkung |
|---|---|---|---|
| `inbox-anzeigen` | L | `seite?`, `pro_seite?` (Standard 10) | Gegenstände in der Inbox: ID, Name, angelegt am, Anzahl Fotos. Dazu die Boxen in der Inbox. |
| `fotos-anzeigen` | L | `gegenstand`, `max?` (Standard 3, max. 6), `groesse?` (`klein` 512 px / `mittel` 1024 px, Standard `mittel`) | Gibt die Fotos als **Bild-Inhalt** zurück (`Response::image`, verkleinertes JPEG), dazu ein Text mit Foto-IDs. Siehe Abschnitt 3.3. |
| `inbox-eintrag-erledigen` | S | `gegenstand`, `name`, Felder wie bei `bearbeiten`, `box?` \| `raum?` \| `gehoert_zu?` | Bearbeitet und sortiert in einem Schritt ein. Der Gegenstand verlässt damit die Inbox. |
| `box-aus-inbox-einordnen` | S | `box`, `raum` | wie `boxes/{id}/assign-room` |

### 2.3 Boxen

| Werkzeug | Art | Parameter | Wirkung |
|---|---|---|---|
| `boxen-auflisten` | L | `raum?`, `text?` | Boxen mit Raum und Anzahl Gegenständen |
| `box-anzeigen` | L | `box` | Details und Inhalt (wie `gegenstaende-suchen` mit `box`) |
| `box-anlegen` | S | `name`, `raum`, `typ?`, `ort_im_raum?`, `beschreibung?` | wie `POST /api/boxes` |
| `box-umbenennen` | S, idempotent | `box`, `name`, `typ?`, `ort_im_raum?`, `beschreibung?` | wie `PUT /api/boxes/{id}` |
| `box-in-raum-stellen` | S, idempotent | `box`, `raum` | wie `assign-room` |
| `box-loeschen` | D, A | `box`, `inhalt_nach?` (`box:…` \| `raum:…` \| `inbox`) | Leere Box: löschen. Volle Box ohne `inhalt_nach`: Fehler mit Inhaltsliste. Mit `inhalt_nach`: Inhalt verschieben und Box löschen, in einer Transaktion. |

### 2.4 Räume

| Werkzeug | Art | Parameter | Wirkung |
|---|---|---|---|
| `raeume-auflisten` | L | – | Räume mit Anzahl Boxen und Gegenständen |
| `raum-anzeigen` | L | `raum` | Boxen im Raum und lose Gegenstände |
| `raum-anlegen` | S | `name`, `beschreibung?` | wie `POST /api/rooms` |
| `raum-umbenennen` | S, idempotent | `raum`, `name`, `beschreibung?` | wie `PUT /api/rooms/{id}` |
| `raum-loeschen` | D, A | `raum`, `inhalt_nach?` (`raum:…` \| `inbox`) | gleiche Regel wie bei Boxen. Boxen ziehen in den Zielraum (bei `inbox`: in die Inbox). |

### 2.5 Kategorien und Personen

| Werkzeug | Art | Parameter | Wirkung |
|---|---|---|---|
| `kategorien-auflisten` | L | – | Baum mit IDs (sichtbar gemäss Kategorie-Rechten) |
| `kategorie-anlegen` | S | `name`, `oberkategorie?`, `beschreibung?` | wie `POST /api/categories` |
| `personen-auflisten` | L | – | aktive Personen, nötig für Besitzer und Ausleihe |

### 2.6 Fotos und Dokumente

| Werkzeug | Art | Parameter | Wirkung |
|---|---|---|---|
| `upload-link-erstellen` | S | `gegenstand`, `gueltig_minuten?` (Standard 15, max. 60) | Erzeugt einen einmaligen Link `APP_URL/u/{token}`. Siehe 3.1. |
| `foto-loeschen` | D, A | `foto` | wie `DELETE /api/images/{id}` |
| `dokumente-anzeigen` | L | `gegenstand` | Liste der Dokumente (Typ, Name, Grösse). Inhalte werden nicht zurückgegeben. |

Damit sind es **34 Werkzeuge**. Bei Bedarf lässt sich `inbox-eintrag-erledigen` durch `gegenstand-bearbeiten` plus ein Verschiebe-Werkzeug ersetzen.

### Antwortformat

- Text in kurzen Zeilen (z. B. «I42 Bohrmaschine · Bosch PSB 18 · B3 Werkzeugkiste → R5 Keller»), dazu `structuredContent` mit den Rohdaten.
- Ergebnisse höchstens 25 Zeilen pro Seite, mit dem Hinweis «Seite 1 von 4». claude.ai begrenzt ein Werkzeugergebnis auf rund 150 000 Zeichen.
- Fehler über `Response::error()` mit verständlichen deutschen Texten. Claude reagiert auf diese Texte.

---

## 3. Fotos

### 3.1 Weg 1: Upload-Link vom Handy

Ablauf:
1. Peter sagt zu Claude: «Ich will Fotos zu I42 hochladen.»
2. Claude ruft `upload-link-erstellen` auf und antwortet: «Öffne diesen Link auf dem Handy: `APP_URL/u/8f3k…`, gültig bis 19:45 Uhr.»
3. Die Seite `/u/{token}` ist eine schlichte Blade-Seite ohne Anmeldung: Name des Gegenstands, Knopf «Foto aufnehmen / Datei wählen» (`<input type="file" accept="image/*,application/pdf" capture="environment" multiple>`), Auswahl «Foto / Rechnung / Anleitung», Knopf «Hochladen».
4. Fotos gehen über dieselbe Action wie `POST /api/items/{id}/images`, PDFs über die von `POST /api/items/{id}/documents`.
5. Danach zeigt die Seite «3 Dateien hochgeladen». Claude kann sie mit `fotos-anzeigen` ansehen.

Technik:
- Neue Tabelle `upload_links`: `id`, `token_hash` (SHA-256, das Token selbst wird nicht gespeichert), `item_id`, `user_id`, `expires_at`, `used_at`, `max_files` (Standard 10), `files_uploaded`, `created_at`.
- Das Token ist zufällig (32 Byte, Base64-URL) und läuft nach 15 Minuten ab.
- «Einmalig» bedeutet: Der Link gilt für **eine** Upload-Sitzung. Nach dem ersten erfolgreichen Absenden ist er verbraucht (offene Frage 3).
- Hochgeladen wird im Namen des Benutzers, der den Link erzeugt hat (`user_id`).
- Schutz: Rate-Limit pro IP, gleiche Typprüfung wie heute (Endung aus dem Inhalt), max. 15 MB pro Datei, CSRF-Token in der Seite, `Cache-Control: no-store`, keine Referrer-Weitergabe.
- Abgelaufene Links räumt ein geplanter Befehl auf (`upload-links:prune`). Dafür braucht der Container einen Scheduler, z. B. als weiteres Programm in supervisord.

**Prüfung: Kann laravel/mcp Bilder direkt als Parameter annehmen?** Nein, nicht sinnvoll:
- laravel/mcp kennt nur JSON-Schema-Parameter. Ein Datei- oder Bildtyp ist nicht dokumentiert.
- Base64 als String-Parameter wäre technisch möglich. Claude hat in claude.ai aber keinen Zugriff auf die Bytes eines im Chat angehängten Bildes und kann sie nicht als Parameter weitergeben.
- Die Beta-Funktion «File transfers» (`x-mcp-file`) gibt es laut Anthropic-Doku **nicht für eigene Konnektoren**, nur für Konnektoren aus dem Verzeichnis.
- Fazit: Der Upload-Link ist der richtige Weg.

### 3.2 Weg 2: «Schnell erfassen» in der Webseite

Ablauf:
1. In der unteren Leiste am Handy und auf dem Dashboard gibt es einen neuen Knopf **«Schnell erfassen»** (Kamera-Symbol).
2. Er öffnet direkt die Kamera (`<input type="file" accept="image/*" capture="environment">`), ohne Formular. Mehrere Fotos hintereinander sind möglich, jedes wird ein eigener Gegenstand (offene Frage 4).
3. Jedes Foto geht sofort an einen neuen Endpunkt `POST /api/items/quick` (Rolle editor oder admin). Er legt einen Gegenstand mit dem Namen «Schnellerfassung 05.12.2026 19:12» **in der Inbox** an und hängt das Foto an.
4. Rückmeldung: kurzer Toast «In der Inbox gespeichert», die Kamera bleibt bereit.

Abarbeiten mit Claude:
1. «Arbeite die Inbox ab.» Claude ruft `inbox-anzeigen` auf.
2. Pro Eintrag ruft Claude `fotos-anzeigen` auf und erkennt den Gegenstand. Es schlägt Name, Marke, Modell und Beschreibung vor, dazu eine Kategorie aus `kategorien-auflisten`.
3. Claude fragt nach Kaufpreis, Kaufdatum, Garantie und Händler (alles freiwillig) und schlägt eine Box oder einen Raum vor (`boxen-auflisten`, `raeume-auflisten`).
4. Nach Peters Bestätigung ruft Claude `inbox-eintrag-erledigen` auf. Bei vielen gleichartigen Einträgen geht auch `gegenstaende-verschieben`; das ist als destruktiv markiert, Claude fragt also nach.
5. Ist die Rechnung nur als Papier da, erzeugt Claude einen `upload-link-erstellen`.

### 3.3 Fotos an Claude zurückgeben

- `Response::image($bytes, 'image/jpeg')`, mehrere Bilder als Array von Responses.
- Verkleinern beim Abruf mit Imagick: lange Kante 1024 px (`mittel`) oder 512 px (`klein`), JPEG-Qualität 75, EXIF-Drehung anwenden, Metadaten entfernen (GPS!). HEIC wird dabei in JPEG umgewandelt.
- Zwischenspeicher: verkleinerte Fassung unter `storage/app/thumbs/{bild-id}-{groesse}.jpg`, damit nicht jedes Mal neu gerechnet wird.
- Wie claude.ai Bilder auf die 150 000-Zeichen-Grenze anrechnet, ist nicht dokumentiert. Deshalb höchstens 3 Bilder pro Aufruf und Grösse `mittel` (etwa 80–150 KB), in Schritt 9 mit echten Fotos testen.

---

## 4. Gemeinsame Logik (keine doppelte Logik)

Neue Klassen unter `backend/app/Actions/` und `backend/app/Support/`, die **beide** Seiten benutzen:

| Klasse | Inhalt (heute in …) |
|---|---|
| `Support/ItemRules` | Validierungsregeln für Gegenstände (`ItemController::store/update`) |
| `Actions/Items/SearchItems` | Filter und Suche (`ItemController::buildBaseQuery`), erweitert um «Raum einschliesslich Boxen» |
| `Actions/Items/CreateItem`, `UpdateItem` | Anlegen und Ändern inkl. Standort-Exklusivität und Normalisierung leerer Fremdschlüssel |
| `Actions/Items/MoveItem` | `assignToRoom/Box/Item`, `moveToInbox`, Zirkelbezug-Prüfung |
| `Actions/Items/LoanItem` | verleihen, zurücknehmen |
| `Actions/Items/DeleteItem` | Löschen samt Dateien |
| `Actions/Boxes/*`, `Actions/Rooms/*` | Anlegen, Ändern, Löschen mit optionalem Ziel für den Inhalt |
| `Actions/Images/StoreImage`, `Actions/Documents/StoreDocument` | Upload inkl. Typprüfung (`ImageController::store`, `ItemDocumentController::store`) |
| `Actions/Images/ResizedImage` | Verkleinern für MCP und künftig für Vorschaubilder in der App |
| `Support/ItemPresenter` | Kaufpreis ausblenden, kompakte Darstellung |
| `Support/IdResolver` | `I42`/`B10`/`R3`/Zahl/Name → Modell (aus `findByDisplayId`) |

Die Controller werden dünn: validieren mit `ItemRules`, aufrufen der Action, Antwort im bisherigen Format. **Das API-Verhalten bleibt gleich**, die Tests aus Schritt 2 sichern das ab.

Die MCP-Werkzeuge liegen unter `backend/app/Mcp/Tools/…` und der Server unter `backend/app/Mcp/Servers/InventarServer.php`. Ein Werkzeug enthält nur die Parameter-Abbildung (deutsche Namen → Felder), `$request->validate(ItemRules::…)`, den Action-Aufruf und die Antwort.

---

## 5. Tests

- Testgerüst: `phpunit.xml`, `tests/TestCase.php`, SQLite im Speicher, Factories für Room, Box, Item, Category, Person, User (`database/factories/` prüfen bzw. anlegen).
- **API-Tests vor dem Umbau** (Feature-Tests): Anlegen, Bearbeiten, Verschieben, Löschen-Regeln, Suche, Kaufpreis-Ausblendung, Rechte pro Rolle. Sie laufen vor und nach dem Auslagern in Actions gleich.
- **Werkzeug-Tests** mit `InventarServer::actingAs($user)->tool(Tool::class, [...])` und `assertOk()`, `assertSee()`, `assertHasErrors()`. Für jedes Werkzeug mindestens:
  - der Normalfall
  - Validierungsfehler
  - nicht gefunden bzw. mehrdeutiger Name
  - Rechte (viewer sieht keine Schreibwerkzeuge, editor kein Löschen)
  - Kaufpreis ausgeblendet ohne Berechtigung
  - Annotationen (`readOnlyHint`/`destructiveHint` in der Werkzeugliste)
- Upload-Link: gültig, abgelaufen, schon benutzt, falscher Typ (z. B. `.php` als Bild getarnt), zu gross, Rate-Limit.
- Schnell erfassen: legt Gegenstand in der Inbox an, Foto hängt dran, viewer bekommt 403.
- Fotos: Verkleinerung (Grösse, EXIF-Drehung, GPS entfernt, HEIC → JPEG).
- OAuth: `/mcp` ohne Token → 401 mit `WWW-Authenticate`; Metadaten enthalten `resource = APP_URL/mcp`. Der vollständige Ablauf wird von Hand mit dem MCP Inspector und claude.ai geprüft.
- GitHub Actions: neuer Job «Tests», der vor dem Docker-Build läuft. Der Build startet nur, wenn die Tests grün sind.

---

## 6. Umsetzung in kleinen Schritten

Jeder Schritt bekommt einen eigenen Branch, wird von Peter geprüft und danach gemergt. Schritte mit Migration oder Upgrade nur nach einem Proxmox-Snapshot.

| # | Schritt | Branch | Deploy-Risiko |
|---|---|---|---|
| 1 | Testgerüst (PHPUnit, Factories, CI-Job), erste API-Feature-Tests für Gegenstände, Boxen und Räume | `chore/tests` | keines |
| 2 | **Laravel 11 → 12**, dann **12 → 13**, Abhängigkeiten aktualisieren, Tests grün | `chore/laravel-13` | mittel, **Snapshot** |
| 3 | Logik in Actions auslagern (Abschnitt 4), Controller dünn, API unverändert; dabei die 500-Rückfallroute in `web.php` beheben | `refactor/actions` | gering (Tests) |
| 4 | Passport installieren, Login- und Freigabeseite (Blade), `laravel/mcp` installieren, leerer `InventarServer` mit einem Werkzeug `raeume-auflisten`, nginx-Routen, Passport-Schlüssel in der Compose-Datei auf der VM. Dann mit MCP Inspector und claude.ai verbinden (zuerst nur aus dem Heimnetz) | `feature/mcp-grundgeruest` | mittel, Migration (Passport-Tabellen), **Snapshot** |
| 5 | NPM-Access-List pro Pfad (Abschnitt 1) einrichten und von aussen testen | – (NPM, Peter) | – |
| 6 | Lesende Werkzeuge: suchen, anzeigen, Boxen, Räume, Kategorien, Personen, Inbox, Ausleihen | `feature/mcp-lesen` | gering |
| 7 | Schreibende Werkzeuge ohne Löschen: anlegen, bearbeiten, verschieben, Zubehör, verleihen, Box/Raum anlegen und ändern, Kategorie anlegen | `feature/mcp-schreiben` | gering |
| 8 | Destruktive Werkzeuge: Löschen mit `inhalt_nach`, Massenänderungen | `feature/mcp-loeschen` | gering |
| 9 | Imagick/HEIC ins Dockerfile, `ResizedImage`, `fotos-anzeigen`; mit echten Handyfotos in claude.ai testen (Grösse, Anzahl) | `feature/mcp-fotos` | gering (Image grösser) |
| 10 | Upload-Link: Tabelle, Werkzeug, Seite `/u/{token}`, Scheduler fürs Aufräumen | `feature/upload-link` | gering, Migration |
| 11 | «Schnell erfassen»: Endpunkt `POST /api/items/quick`, Knopf in der Webseite | `feature/schnell-erfassen` | gering |
| 12 | Inbox-Abarbeitung mit Claude im Alltag erproben, Texte der Werkzeuge nachschärfen, ggf. MCP-Prompt «Inbox abarbeiten» | `feature/mcp-feinschliff` | keines |

Schritte 9 bis 11 sind unabhängig von 7 und 8 und können vorgezogen werden. Nach Schritt 6 ist der Konnektor schon nützlich (Suchen per Claude).

---

## 7. Offene Fragen

1. **Access-List pro Pfad:** Kann der NPM für `/mcp`, `/.well-known`, `/oauth/token` und `/oauth/register` Anthropics Netz zulassen und für den Rest nur Heimnetz und VPN? Das geht nur über «Custom Locations» oder eine eigene Nginx-Konfiguration. Alternative: ein eigener Proxy-Host (z. B. eine zweite Subdomain nur für MCP und OAuth).
2. **Laravel-Ziel:** direkt auf 13 (empfohlen, weil 12 im Februar 2027 die letzten Sicherheitsupdates bekommt) oder vorerst nur 12?
3. **Upload-Link «einmalig»:** Ist der Link nach dem ersten Absenden verbraucht, oder darf man innerhalb der 15 Minuten mehrmals hochladen (z. B. erst Fotos, dann die Rechnung)? Vorschlag: mehrmals bis `max_files`, aber nur in den 15 Minuten.
4. **Schnell erfassen:** Ist ein Foto ein Gegenstand, oder gehören mehrere Fotos hintereinander zum selben Gegenstand (z. B. Vorderseite und Typenschild)? Vorschlag: Knopf «Weiteres Foto zum selben Gegenstand» nach jedem Foto.
5. **Wer darf schnell erfassen?** Nur editor und admin, oder auch die Kinder (heute `viewer`)? Für die Kinder bräuchte es eine neue Rolle oder ein eigenes Recht «nur erfassen».
6. **Löschen eines Gegenstands mit Zubehör:** Zubehör mitlöschen, an den Ort des Gegenstands verschieben (Vorschlag) oder Löschen verweigern?
7. **Bestätigung bei destruktiven Werkzeugen:** Reicht die Rückfrage von claude.ai (`destructiveHint`), oder soll das Werkzeug zusätzlich einen Parameter `bestaetigung` (Name bzw. Anzahl) verlangen? Vorschlag: beides beim Löschen, nur Hint bei Massenänderungen.
8. **Personen anlegen:** Soll Claude beim Verleihen eine neue Person anlegen dürfen, oder nur aus den bestehenden wählen?
9. **Bilder sind heute öffentlich:** Fotos liegen unter `/storage/images/{uuid}` und sind ohne Anmeldung abrufbar (nur durch die UUID geschützt). Für MCP nicht nötig zu ändern, aber eine Gelegenheit, sie künftig nur angemeldet auszuliefern.
10. **Mehrere Benutzer:** Soll sich nur Peter verbinden, oder auch weitere Familienmitglieder mit eigenem Konnektor? Technisch geht beides. Jeder sieht dann gemäss eigener Rolle.
11. **Scheduler im Container:** Für das Aufräumen der Upload-Links und verfallener OAuth-Tokens braucht es `schedule:work` in supervisord. Ist das in Ordnung?

---

## 8. Quellen

- Laravel MCP: `https://laravel.com/docs/12.x/mcp` (es gibt bereits eine Fassung für 13.x), `composer.json` von `laravel/mcp`
- Anthropic: «Getting started with custom connectors using remote MCP» (support.claude.com, Artikel 11175166); `claude.com/docs/connectors/building` mit den Unterseiten `authentication`, `review-criteria` und `files`; IP-Adressen: `platform.claude.com/docs/en/api/ip-addresses`
