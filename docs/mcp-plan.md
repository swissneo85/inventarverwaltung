# Plan: MCP-Server für die Inventarverwaltung

Stand: 6. Dezember 2026, mit den Entscheidungen von Peter (Abschnitt 7). Schritte 1 bis 6 sind gemergt und in Betrieb. Schritt 7 liegt auf dem Branch `feature/mcp-schreiben`, Schritt 8 darauf aufbauend auf `feature/mcp-loeschen`, Schritt 9 auf `feature/mcp-fotos`, Schritt 10 auf `feature/upload-link` (jeweils aufeinander aufbauend), siehe Abschnitt 6.

Adressen in diesem Dokument:
- `APP_URL`: die bestehende Webseite (`inventar.<Domain>`)
- `MCP_URL`: die neue, zweite Subdomain nur für MCP und OAuth (`inventar-mcp.<Domain>`)

Die echte Domain steht absichtlich nicht hier, weil das Repo öffentlich ist.

Ziel: Ein MCP-Server unter `MCP_URL/mcp`, den Peter in claude.ai als eigenen Konnektor einbindet. Claude kann darüber Gegenstände, Boxen, Räume und Kategorien verwalten, Fotos ansehen und die Inbox abarbeiten. Der Server handelt im Namen des angemeldeten Benutzers und mit dessen Rechten.

---

## 0. Ausgangslage und Hindernisse

Diese Punkte bestimmen die Reihenfolge der Umsetzung.

| Befund | Folge |
|---|---|
| **laravel/mcp verlangt Laravel ≥ 12.41.1** (`illuminate/*: ^12.41.1\|^13.0`). Die App läuft auf **Laravel 11.54**. | Zuerst Laravel aktualisieren. Laravel 11 erhält ohnehin keine Sicherheitsupdates mehr. **Entschieden: direkt auf Laravel 13** (PHP 8.4 ist vorhanden). |
| Validierung und Standortlogik stehen direkt in den Controllern (`$request->validate([...])`, Standort-Exklusivität in `ItemController::store/update`). Es gibt keine FormRequests, Services oder Actions. | Um keine Logik doppelt zu haben, wird sie vorher in Actions ausgelagert. Die API-Controller und die MCP-Werkzeuge rufen dann dieselben Actions auf. |
| **Es gibt keine Tests** (kein `tests/`, kein `phpunit.xml`). | Testgerüst zuerst aufbauen (PHPUnit 11 ist als Abhängigkeit schon da). Die Actions werden vor dem Umbau mit Tests abgesichert. |
| Nginx leitet nur `/api` und `*.php` an PHP weiter; alles andere bekommt `index.html`. | `/mcp`, `/oauth/*`, `/.well-known/*` und `/u/*` (Upload-Link) müssen in `docker/nginx.conf` zusätzlich an PHP gehen. |
| `routes/web.php` hat eine Rückfallroute `/{any}`, die eine nicht vorhandene View `app` rendert (HTTP 500 bei unbekannten Pfaden). | Diese Route korrigieren bzw. auf 404 umstellen, damit sie den neuen Routen nicht in die Quere kommt. **Erledigt in Schritt 3:** Route entfernt, unbekannte Pfade liefern 404. |
| Im PHP-Image fehlen **GD und Imagick**. iPhones liefern teils **HEIC**. | Zum Verkleinern der Fotos Imagick mit HEIC-Unterstützung ins Image aufnehmen (Alpine: `imagemagick`, `imagemagick-heic`, PECL `imagick`). |
| Die Raumsuche (`room_id`) findet keine Gegenstände in Boxen, weil bei diesen `room_id` leer ist. | Die neue Such-Action sucht im Raum **einschliesslich** der Boxen und des Zubehörs. |
| Die App meldet sich heute nur über Sanctum-Token an (SPA). Es gibt keine serverseitige Login-Seite mit Session. | OAuth (Passport) braucht für die Freigabe einen angemeldeten Benutzer im Browser. Dafür ist eine schlichte Login- und Freigabeseite (Blade) nötig. |
| Die Access-List im Nginx Proxy Manager hat bis Oktober nicht gegriffen (siehe Sicherheitsprüfung). | Vor dem Freischalten von `/mcp` die Access-Lists beider Hosts korrigieren und von aussen testen. |
| Fotos und Dokumente liegen unter `/storage/…` und sind **ohne Anmeldung** abrufbar (nur durch die UUID im Namen geschützt). | **Entschieden:** künftig nur noch mit Anmeldung (eigener Schritt 11, vor «Schnell erfassen»). |
| Auf Peters PC gibt es kein PHP, Composer, Docker oder WSL. | Tests laufen in **GitHub Actions** auf jedem Branch-Push. Das baut kein Docker-Image. |

---

## 1. Anmeldung (OAuth für claude.ai)

### Was claude.ai verlangt

Quelle: Anthropic-Doku zu eigenen Konnektoren (`support.claude.com` Artikel 11175166, `claude.com/docs/connectors/building/authentication`).

- Transport: **Streamable HTTP**, öffentlich erreichbar auf Port **443**. Andere Ports gehen nicht.
- OAuth 2.1 Authorization Code mit **PKCE S256**. Client Credentials wird nicht unterstützt.
- Client-Registrierung: **automatisch per DCR** (RFC 7591), über CIMD oder mit eigener Client-ID/-Secret («Your own OAuth client» unter «Other options»).
- Redirect-URL: `https://claude.ai/api/mcp/auth_callback`.
- Discovery: Der MCP-Endpunkt antwortet ohne Token mit **401** und `WWW-Authenticate: Bearer resource_metadata="…"`. Die Protected Resource Metadata (RFC 9728) muss im Feld `resource` **genau** `MCP_URL/mcp` enthalten. Der Autorisierungsserver liefert RFC-8414-Metadaten.
- Token-Endpunkt: `application/x-www-form-urlencoded`. Refresh-Tokens werden rotiert, bei ungültigem Refresh kommt `invalid_grant`.
- Claude ruft den Server **aus Anthropics Netz** auf, ausgehend von `160.79.104.0/21` und `153.61.208.0/20`. Das gilt auch für Discovery und den Token-Endpunkt.

  Beleg: Anthropic, «IP addresses», https://platform.claude.com/docs/en/api/ip-addresses (gelesen am 05.12.2026), Abschnitt «Outbound IP addresses»: *«These are the stable IP addresses that Anthropic uses for outbound requests (for example, when making MCP tool calls to external servers).»* Darunter unter «IPv4»: `160.79.104.0/21`, `153.61.208.0/20`. Für ausgehende Verbindungen sind keine IPv6-Bereiche aufgeführt. Die Seite sagt: *«These addresses will not change without notice.»* Die Bereiche gelten für **alle** Claude-Benutzer, nicht nur für Peter. Den eigentlichen Schutz gibt OAuth, die Access-List ist nur eine zusätzliche Hürde.
- Laut Doku stehen eigene Konnektoren in allen Plänen zur Verfügung, auch in der mobilen App.

### Was laravel/mcp bietet

Quelle: `laravel.com/docs/12.x/mcp`.

- `Mcp::oauthRoutes()` registriert die Discovery-Routen und die Client-Registrierung. Es gibt genau einen Scope, `mcp:use`.
- Grundlage ist **Laravel Passport**. Nötig sind ein Guard `api`, ein Benutzermodell mit `OAuthenticatable` und die Passport-Schlüssel.
- Die Freigabeseite wird mit `php artisan vendor:publish --tag=mcp-views` bereitgestellt und mit `Passport::authorizationView(...)` eingebunden.
- Die Route wird geschützt mit `Mcp::web('/mcp', InventarServer::class)->middleware(['auth:api', 'throttle:mcp'])`.
- Nicht dokumentiert sind die genauen `.well-known`-Pfade und ob die Client-Registrierung RFC 7591 (DCR) vollständig umsetzt. Das wird in Schritt 4 mit dem MCP Inspector und einer Verbindung aus claude.ai geprüft. Notfalls trägt Peter Client-ID und Secret von Hand in claude.ai ein.

### Ablauf

1. Peter fügt in claude.ai einen Konnektor mit der Adresse `MCP_URL/mcp` hinzu.
2. claude.ai ruft `/mcp` auf, erhält 401, liest die Metadaten und registriert sich per DCR.
3. **Peters Browser** wird auf `MCP_URL/oauth/authorize` umgeleitet. Ist er nicht angemeldet, erscheint die neue Login-Seite: Benutzername und Passwort, mit Login-Protokoll und Sperre nach Fehlversuchen wie in der App. Danach kommt die Freigabeseite «Claude möchte in deinem Namen auf das Inventar zugreifen».
4. Nach der Freigabe holt Claude die Tokens vom Token-Endpunkt (aus Anthropics Netz).
5. Jeder MCP-Aufruf läuft danach als Peters Benutzer. Rolle, Kategorie-Rechte und Kaufpreis-Sichtbarkeit gelten wie in der App.

### Netzwerk und Access-List

**Entschieden:** zwei Proxy-Hosts im NPM, beide auf denselben Container (Port 8080).

| Host | Pfade | Access-List im NPM |
|---|---|---|
| `MCP_URL` (`inventar-mcp.<Domain>`) | **nur** `/mcp`, `/.well-known/*`, `/oauth/*` (inkl. Login- und Freigabeseite) | «Heimnetz und Claude und VPN» = Heimnetz + VPN-Netz + `160.79.104.0/21` + `153.61.208.0/20` |
| `APP_URL` (`inventar.<Domain>`) | Webseite, `/api`, `/u/{token}` (Upload-Link) | «Heimnetz und VPN», **ohne** Claude-Netz |

- Auf dem MCP-Host liefert die App **nichts anderes** aus. Laravel bindet die Routen an den Host (`Route::domain(...)`), Nginx im Container gibt für alle anderen Pfade auf diesem Host 404 zurück. Zusätzlich kann im NPM eine «Custom Location» `/` mit `deny all` gesetzt werden.
- Umgekehrt antworten `/mcp` und `/oauth/*` auf dem App-Host mit 404.
- Die erste Anmeldung in claude.ai geht nur, wenn Peters Browser `MCP_URL/oauth/authorize` erreicht, also zu Hause oder per VPN. Danach arbeitet Claude mit dem Refresh-Token weiter, auch wenn Peter unterwegs ist.
- Der Upload-Link liegt auf dem App-Host und ist damit zu Hause oder per VPN erreichbar, nicht für Claude.
- Neue Einstellung `MCP_URL` in `.env`/Compose-Datei. Die OAuth-Metadaten und `resource` verwenden sie, nicht `APP_URL`.
- Die Session-Cookies der Login-Seite gelten nur für den MCP-Host (`SESSION_DOMAIN` nicht teilen).
- Ausprobieren von aussen (Schritt 5): Vom Handy ohne VPN müssen beide Hosts **403** liefern. Vom Heimnetz liefert `MCP_URL/mcp` ohne Token **401**.

### Rechte

- Rolle `viewer`: nur lesende Werkzeuge. Schreibende werden über `shouldRegister()` ausgeblendet.
- Neue Rolle `erfasser` (für die Kinder, siehe 3.2): im MCP wie `viewer`, nur lesend.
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
| `gegenstand-loeschen` | D, A | `gegenstand`, `bestaetigung` (Name des Gegenstands) | löscht samt Fotos und Dokumenten. Zubehör wird nicht mitgelöscht, sondern an den Ort des Gegenstands verschoben (entschieden). |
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
| `upload-link-erstellen` | S | `gegenstand` | Erzeugt einen Link `APP_URL/u/{token}`, 15 Minuten gültig, für bis zu 10 Dateien. Siehe 3.1. |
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
- Neue Tabelle `upload_links`: `id`, `token_hash` (SHA-256, das Token selbst wird nicht gespeichert), `item_id`, `user_id`, `expires_at`, `max_files` (10), `files_uploaded`, `created_at`.
- Das Token ist zufällig (32 Byte, Base64-URL) und läuft nach 15 Minuten ab.
- **Entschieden:** Der Link darf innerhalb der 15 Minuten **mehrmals** benutzt werden (z. B. erst Fotos, dann die Rechnung), insgesamt für **höchstens 10 Dateien**. Danach oder nach Ablauf antwortet er mit «Link abgelaufen». Die Spalte `used_at` entfällt; massgebend sind `expires_at` und `files_uploaded`.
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
2. Er öffnet eine schlichte Seite mit einem grossen Knopf «Foto aufnehmen» (`<input type="file" accept="image/*" capture="environment">`), ohne Formular.
3. Das erste Foto geht sofort an `POST /api/items/quick`. Der Endpunkt legt einen Gegenstand «Schnellerfassung 05.12.2026 19:12» **in der Inbox** an und hängt das Foto an.
4. **Entschieden:** Jedes weitere Foto gehört **zum selben Gegenstand** (z. B. Vorderseite, Typenschild, Kaufbeleg) und geht an `POST /api/items/quick/{id}/images`.
5. Der Knopf **«Nächster Gegenstand»** schliesst den aktuellen ab. Das nächste Foto legt wieder einen neuen Gegenstand an.
6. Rückmeldung: Vorschaubilder der Fotos des aktuellen Gegenstands und der Text «In der Inbox gespeichert».

**Entschieden: neue Rolle `erfasser`** für die Kinder:
- darf alles **lesen** wie `viewer` (Kategorie-Rechte gelten weiter)
- darf **nur** über «Schnell erfassen» neue Gegenstände in die Inbox legen und Fotos an **eigene, noch in der Inbox liegende** Schnellerfassungen anhängen
- darf Gegenstände und Boxen **verschieben** (in eine Box, in einen Raum, als Zubehör, in die Inbox; Entscheid 8, siehe Block «Familien-Webseite» 3a)
- darf sonst nichts ändern, auch nicht die eigenen Einträge bearbeiten oder löschen
- Dafür bekommt `items` eine neue Spalte `created_by` (Benutzer-ID), damit «eigene Schnellerfassung» prüfbar ist. Sie ist auch sonst nützlich: «Wer hat das erfasst?»
- Die Rolle in `users.role` erweitern: eine Migration wie `2026_08_19_000001_fix_role_enum_editor_value` (SQLite-Spalte neu aufbauen), mit funktionierendem `down()`.
- Den bestehenden Benutzer der Kinder von `viewer` auf `erfasser` umstellen. Das ist eine Datenänderung in Produktion und geschieht erst nach Peters OK, in der App unter «Benutzer» und nicht per Migration.
- In der Webseite sieht `erfasser` die Navigation wie `viewer`, zusätzlich den Knopf «Schnell erfassen».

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

### 3.4 Fotos und Dokumente nur mit Anmeldung

**Entschieden**, als eigener Schritt 11 vor «Schnell erfassen».

Heute:
- Dateien liegen auf der Disk `public` (`storage/app/public/images|documents`, auf dem NAS).
- `php artisan storage:link` (in `docker/start.sh`) macht sie unter `/storage/…` erreichbar.
- Nginx liefert sie als statische Dateien aus, ohne Anmeldung.

Problem: Die Webseite zeigt Bilder mit `<img src>`. Ein `<img>` kann keinen `Authorization`-Header mitschicken, und die App meldet sich mit einem Bearer-Token an, nicht mit einem Cookie.

Lösung: **signierte, kurzlebige Links**.
- Neue Route `GET /files/{typ}/{id}` (Typ `image` oder `document`, optional `?groesse=klein|mittel`). Sie ist mit `URL::temporarySignedRoute(...)` signiert, z. B. 2 Stunden gültig. Laravel prüft Signatur und Ablauf und streamt die Datei mit `Cache-Control: private`.
- Die API liefert in `url` bzw. `image_url` künftig diese signierten Links statt `/storage/…`. Signiert wird nur, wenn der anfragende Benutzer den Gegenstand sehen darf (Kategorie-Rechte). Das Frontend muss dafür kaum geändert werden.
- `docker/nginx.conf`: `location /storage { return 404; }`. `storage:link` in `start.sh` entfällt, der Link `public/storage` wird beim Start entfernt.
- Die Dateien bleiben, wo sie sind (kein Verschieben auf dem NAS, keine Datenmigration).
- Gleiche Route für die verkleinerten Fassungen (`ResizedImage`), damit die Listen in der App schneller laden.
- Das ZIP-Backup unter «Einstellungen» liest die Dateien direkt vom Datenträger und ist nicht betroffen.

Zu prüfen in diesem Schritt: Wo baut das Frontend heute selbst `/storage/…`-Pfade zusammen statt `url` aus der API zu nehmen?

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
- Upload-Link: gültig, mehrmals innerhalb der Frist, abgelaufen, 11. Datei abgelehnt, falscher Typ (z. B. `.php` als Bild getarnt), zu gross, Rate-Limit.
- Schnell erfassen: legt Gegenstand in der Inbox an, weitere Fotos hängen am selben Gegenstand, «Nächster Gegenstand» legt einen neuen an; `erfasser` darf nur das (alle anderen Schreib-Endpunkte 403), `viewer` bekommt 403, `erfasser` kann fremde Gegenstände nicht ergänzen.
- Dateien nur mit Anmeldung: `/storage/…` liefert 403/404, signierte Links funktionieren bis zum Ablauf, manipulierte oder abgelaufene Signatur → 403, Rechte (Kategorie, Rolle) gelten auch für Dateien.
- Fotos: Verkleinerung (Grösse, EXIF-Drehung, GPS entfernt, HEIC → JPEG).
- OAuth: `/mcp` ohne Token → 401 mit `WWW-Authenticate`; Metadaten enthalten `resource = MCP_URL/mcp`; MCP- und OAuth-Routen antworten nur auf dem MCP-Host, alle anderen Pfade dort mit 404. Der vollständige Ablauf wird von Hand mit dem MCP Inspector und claude.ai geprüft.
- GitHub Actions: neuer Job «Tests», der vor dem Docker-Build läuft. Der Build startet nur, wenn die Tests grün sind.

---

## 6. Umsetzung in kleinen Schritten

Jeder Schritt bekommt einen eigenen Branch, wird von Peter geprüft und danach gemergt. Schritte mit Migration oder Upgrade nur nach einem Proxmox-Snapshot.

| # | Schritt | Branch | Deploy-Risiko |
|---|---|---|---|
| 1 | Testgerüst (PHPUnit, Factories, CI-Job), erste API-Feature-Tests für Gegenstände, Boxen und Räume | `chore/tests` | keines |
| 2 | **Laravel 11 → 12**, dann **12 → 13**, Abhängigkeiten aktualisieren, Tests grün | `chore/laravel-13` | mittel, **Snapshot** |
| 3 | Logik in Actions auslagern (Abschnitt 4), Controller dünn, API unverändert; dabei die 500-Rückfallroute in `web.php` beheben | `refactor/actions` | gering (Tests) |
| 3a–3c | **Block «Familien-Webseite»** (unten): «In Box verschieben», QR-Etiketten, Scan reparieren | siehe unten | gering |
| 4 | Passport installieren, Login- und Freigabeseite (Blade), `laravel/mcp` installieren, leerer `InventarServer` mit einem Werkzeug `raeume-auflisten`. Routen an den MCP-Host binden, nginx-Routen, Einstellung `MCP_URL`, Passport-Schlüssel in der Compose-Datei auf der VM. Dann mit MCP Inspector und claude.ai verbinden | `feature/mcp-grundgeruest` | mittel, Migration (Passport-Tabellen), **Snapshot** |
| 5 | Zweiter Proxy-Host `inventar-mcp.<Domain>` im NPM mit Access-List «Heimnetz und Claude und VPN»; Access-List der Webseite auf «Heimnetz und VPN» (ohne Claude) korrigieren; beides von aussen testen (Abschnitt 1) | – (NPM, Peter) | – |
| 6 | Lesende Werkzeuge: suchen, anzeigen, Boxen, Räume, Kategorien, Personen, Inbox, Ausleihen | `feature/mcp-lesen` | gering |
| 7 | Schreibende Werkzeuge ohne Löschen: anlegen, bearbeiten, verschieben, Zubehör, verleihen, Box/Raum anlegen und ändern, Kategorie anlegen | `feature/mcp-schreiben` | gering |
| 8 | Destruktive Werkzeuge: Löschen mit `inhalt_nach`, Massenänderungen | `feature/mcp-loeschen` | gering |
| 9 | Imagick/HEIC ins Dockerfile, `ResizedImage`, `fotos-anzeigen`; mit echten Handyfotos in claude.ai testen (Grösse, Anzahl) | `feature/mcp-fotos` | gering (Image grösser) |
| 10 | Upload-Link: Tabelle, Werkzeug, Seite `/u/{token}` (mehrmals in 15 Minuten, bis 10 Dateien), Scheduler fürs Aufräumen | `feature/upload-link` | gering, Migration |
| 11 | **Fotos und Dokumente nur mit Anmeldung** (Abschnitt 3.4): signierte Links, `/storage` sperren, Frontend anpassen | `feature/dateien-geschuetzt` | mittel (alle Bilder der App betroffen) |
| 12 | Rolle `erfasser` (Migration Rollenspalte, Spalte `items.created_by`), Verschiebe-Endpunkte für `erfasser` freigeben (Entscheid 8), Endpunkte `POST /api/items/quick` und `…/quick/{id}/images`, Seite «Schnell erfassen» mit «Nächster Gegenstand» | `feature/schnell-erfassen` | gering, Migration, **Snapshot** |
| 13 | Inbox-Abarbeitung mit Claude im Alltag erproben, Texte der Werkzeuge nachschärfen, ggf. MCP-Prompt «Inbox abarbeiten» | `feature/mcp-feinschliff` | keines |

Schritte 9 bis 12 sind unabhängig von 7 und 8 und können vorgezogen werden, 11 muss aber vor 12 kommen. Nach Schritt 6 ist der Konnektor schon nützlich (Suchen per Claude).

### Stand Schritt 3 (`refactor/actions`)

Umgesetzt und gemergt:
- Actions: `Items/SearchItems`, `CreateItem`, `UpdateItem`, `MoveItem`, `DeleteItem`; `Boxes/CreateBox`, `MoveBox`, `DeleteBox`; `Rooms/DeleteRoom`; `Images/StoreImage`; `Documents/StoreDocument`.
- Support: `ItemRules`, `ItemPresenter` (Kaufpreis), `IdResolver` (Zahl und `I42`/`B10`/`R3`; Namen kommen in Schritt 6).
- Fachliche Fehler werfen `App\Actions\ActionException` (Text + HTTP-Status). Die API gibt sie im bisherigen Format aus, die MCP-Werkzeuge melden den Text an Claude.
- `SearchItems` kann den Raum **einschliesslich Boxen und Zubehör** durchsuchen (Parameter `roomIncludesContents`). Die API nutzt das nicht; ihr Verhalten ist unverändert.
- Behoben: `GET /api/dashboard/categories` (HTTP 500, `having()` ohne `GROUP BY` in SQLite) und die Rückfallroute `/{any}` (HTTP 500, fehlende View). Unbekannte Pfade liefern jetzt 404.
- Bewusst noch nicht gebaut, weil heute keine API sie braucht: `LoanItem` (Schritt 7), `ResizedImage` (Schritt 9), Löschen mit Ziel für den Inhalt und «Zubehör beim Löschen verschieben» (Schritt 8), eigene Actions für Raum anlegen/ändern (heute je eine Zeile, kommen mit Schritt 7).

### Stand Schritt 4 (`feature/mcp-grundgeruest`)

Umgesetzt und gemergt:
- `laravel/passport` 13 und `laravel/mcp` 1.3. Passport-Tabellen als Migrationen (nur neue Tabellen, mit `down()`).
- Alles nur aktiv, wenn `MCP_URL` gesetzt ist. Routen in `routes/mcp.php`, per `Route::domain()` an den MCP-Host gebunden. Middleware `McpHost`: auf dem MCP-Host nur `/mcp`, `/oauth/*`, `/.well-known/*` (sonst 404, auch `/api`); Adressen werden mit `MCP_URL` gebildet; `X-Frame-Options: DENY`.
- Nginx im Container: zweiter `server`-Block für den MCP-Host (den Host setzt `start.sh` aus `MCP_URL` ein), dort alles ausser den drei Pfaden 404.
- Login-Seite `/oauth/login` (Blade, Session nur auf dem MCP-Host) mit derselben Prüfung wie die App: neue Action `Auth/AttemptLogin` (Login-Protokoll, Sperre nach 10 Fehlversuchen in 30 Minuten, deaktivierte Konten). `POST /api/login` nutzt sie ebenfalls, Verhalten unverändert.
- Freigabeseite «Zugriff erlauben?» (eigene Blade-Seite statt der Vorlage von laravel/mcp, die Tailwind/Vite braucht).
- Guard `api` (Passport) mit eigenem Modell `McpUser` (gleiche Tabelle und Rechte wie `User`), weil die Traits von Sanctum und Passport nicht in ein Modell passen.
- DCR nur mit Redirects auf `claude.ai`, `claude.com` und `localhost` (MCP Inspector). Device-Flow aus. Zugriffstoken 1 Stunde, Refresh-Token 90 Tage (rotiert).
- `/mcp` mit `auth:api`, Sperre für deaktivierte Benutzer, `throttle:mcp` (120 pro Minute und Benutzer, `MCP_RATE_LIMIT`).
- `trustProxies` nur für den NPM (`192.168.10.5`): nötig für https hinter NPM. Nebeneffekt: Login-Protokoll und Sperre sehen die echte Client-IP statt der IP des NPM. Andere Absender können X-Forwarded-For nicht fälschen (Test).
- **Abweichung vom Plan:** Die Passport-Schlüssel stehen nicht in der Compose-Datei. `start.sh` erzeugt sie beim ersten Start in `storage/` (Volume auf der VM) und setzt bei jedem Start nach dem `chmod -R 777` wieder Besitzer `www-data` und Rechte 600. Gehen sie verloren, muss der Konnektor neu verbunden werden.
- Neue Einstellungen in der Compose-Datei auf der VM: `MCP_URL=https://inventar-mcp.<Domain>` und `SESSION_SECURE_COOKIE=true`.
- Tests: Hosts getrennt, 401 mit `WWW-Authenticate`, Metadaten (`resource` = `MCP_URL/mcp`), DCR, Login-Seite (Protokoll, Sperre, deaktiviert), deaktivierter Benutzer mit Token, und der ganze Ablauf DCR → Login → Freigabe → Token mit PKCE → Werkzeugaufruf → Refresh mit Rotation.

### Stand Schritt 6 (`feature/mcp-lesen`, baut auf Schritt 4 auf)

Umgesetzt und gemergt:
- 11 lesende Werkzeuge, alle mit `readOnlyHint`, `idempotentHint`, `openWorldHint: false`: `gegenstaende-suchen`, `gegenstand-anzeigen`, `dokumente-anzeigen`, `ausgeliehene-anzeigen`, `inbox-anzeigen`, `boxen-auflisten`, `box-anzeigen`, `raeume-auflisten`, `raum-anzeigen`, `kategorien-auflisten`, `personen-auflisten`.
- `IdResolver`: Boxen, Räume, Kategorien und Personen auch über den Namen (zuerst genau, dann als Teil des Namens). Mehrdeutig → Fehler mit bis zu 10 Kandidaten. Gegenstände nur über Kennung; unsichtbare (Kategorie-Rechte) gelten als nicht gefunden.
- Gemeinsame Basisklasse `InventarTool` (fachliche Fehler als Text an Claude) und `Mcp/Support/Darstellung` (kompakte Zeilen, Kaufpreis nur mit `canViewKaufpreis()`).
- `SearchItems` nimmt zusätzlich `page` (für die MCP-Seiten); die API verhält sich gleich.
- Kategorie-Filter in der Suche schliesst Unterkategorien ein. `kategorien-auflisten` zeigt einem `viewer` nur erlaubte Kategorien. `ausgeliehene-anzeigen` beachtet anders als `GET /api/loans` die Kategorie-Rechte.
- Die Textsuche ist die der App: ein Begriff, kein UND über mehrere Wörter.
- Tests: pro Werkzeug Normalfall, Validierung, nicht gefunden/mehrdeutig, Kategorie-Rechte, Kaufpreis, Annotationen, Werkzeugliste über HTTP.

### Stand Schritt 7 (`feature/mcp-schreiben`)

Umgesetzt, noch nicht gemergt:
- 15 schreibende Werkzeuge: `gegenstand-anlegen`, `gegenstand-bearbeiten`, `gegenstand-in-box-legen`, `gegenstand-in-raum-legen`, `zubehoer-zuordnen`, `gegenstand-verleihen`, `gegenstand-zuruecknehmen`, `person-anlegen`, `inbox-eintrag-erledigen`, `box-anlegen`, `box-umbenennen`, `box-in-raum-stellen`, `raum-anlegen`, `raum-umbenennen`, `kategorie-anlegen`.
- Rechte: Basisklasse `SchreibendesWerkzeug` (nur `editor`/`admin`, wie die API-Gruppe `role:admin,editor`). Für `viewer` erscheinen die Werkzeuge nicht in der Liste (`shouldRegister`), ein Aufruf wird trotzdem abgewiesen.
- `Mcp/Support/Gegenstandsfelder`: deutsche Parameter ↔ Spalten, Validierung mit `ItemRules` unter den deutschen Namen. Leerer String löscht ein Feld; bei `waehrung`, `menge` und `rechnung_vorhanden` (Spalten ohne NULL) setzt er den Standardwert (CHF, 1, nein).
- Doppelte Namen bei Raum, Person und Kategorie (gleiche Oberkategorie) werden abgelehnt, ohne Gross/klein zu beachten.
- Antworten nennen bei Verschiebungen den alten Ort («Verschoben (vorher: R5 Keller)»), damit Claude es rückgängig machen kann.
- Abweichungen vom Plan (Abschnitt 2):
  - `box-aus-inbox-einordnen` entfällt; `box-in-raum-stellen` macht genau dasselbe und nimmt auch Boxen aus der Inbox.
  - `box-anlegen`: `raum` ist freiwillig, ohne Raum landet die Box in der Inbox (wie in der API).
  - `box-umbenennen`, `raum-umbenennen`: alle Felder freiwillig, so lässt sich auch nur der Ort im Raum oder die Beschreibung ändern.
  - `gegenstand-bearbeiten` und `inbox-eintrag-erledigen` setzen keinen `status`; das kommt mit `gegenstaende-status-setzen` (Schritt 8).
- Tests: Rechte (auch über HTTP), Annotationen, pro Werkzeug Normalfall und Fehlerfälle.

### Stand Schritt 8 (`feature/mcp-loeschen`, baut auf Schritt 7 auf)

Umgesetzt, noch nicht gemergt:
- Nur `admin` (Basisklasse `AdminWerkzeug`), alle mit `destructiveHint`: `gegenstand-loeschen`, `box-loeschen`, `raum-loeschen`, `foto-loeschen`.
- Ab `editor`, mit `destructiveHint`: `gegenstaende-verschieben` und `gegenstaende-status-setzen` (je höchstens 50, in einer Transaktion, alles oder nichts).
- Bestätigung (Entscheid 14): Gegenstand, Box und Raum löschen verlangt zusätzlich `bestaetigung` = Name (ohne Gross/klein und doppelte Leerzeichen). `foto-loeschen` und die Massenänderungen haben nur den Hint.
- Neue Actions: `Ziel` (Box, Raum oder Inbox), `MoveItem::toZiel`, `Items/MoveItems`, `Items/SetItemStatus`. `DeleteItem`, `DeleteBox` und `DeleteRoom` nehmen optional ein Ziel für Zubehör bzw. Inhalt.
- **Die API verhält sich unverändert:** Gegenstand mit Zubehör, volle Box und voller Raum werden über die Webseite weiterhin nicht gelöscht. Nur die MCP-Werkzeuge verschieben Zubehör (an den Ort des Gegenstands, Entscheid 6) bzw. den Inhalt (`inhalt_nach`).
- `box-loeschen` ohne `inhalt_nach` liefert bei voller Box die Inhaltsliste (höchstens 25 Zeilen). Gezählt und verschoben werden auch nicht aktive Gegenstände.
- `raum-loeschen`: `inhalt_nach` nur `raum:…` oder `inbox`; Boxen ziehen samt Inhalt mit.
- `gegenstaende-status-setzen`: ohne `datum` gilt heute; Status `aktiv` setzt Datum und Notiz zurück.
- Noch nicht gebaut: `POST /api/items/move` für die Webseite (Block 3a); `MoveItems` ist dafür schon da.
- Tests: Rechte pro Rolle, Annotationen, Bestätigung, Zubehör, Inhalt mit Ziel, Alles-oder-nichts, API unverändert.

### Stand Schritt 9 (`feature/mcp-fotos`, baut auf Schritt 8 auf)

Umgesetzt, noch nicht gemergt:
- Dockerfile: Imagick (PECL) mit `imagemagick-jpeg`, `-heic` und `-webp` aus Alpine. Der Build bricht ab, wenn JPEG oder HEIC fehlen. **Nicht lokal gebaut** (kein Docker auf dem PC): Der erste echte Build läuft nach dem Merge auf `main`. Schlägt er fehl, entsteht kein neues Image und `deploy.sh` wartet vergeblich; Produktion bleibt auf dem alten Image.
- `Support/ResizedImage`: lange Kante 512 oder 1024 px, nie vergrössert, EXIF-Drehung, Metadaten entfernt (GPS), JPEG-Qualität 75, nur das erste Bild (HEIC-Serien, GIF). Zwischenspeicher auf der Disk `local` unter `thumbs/{foto-id}-{kante}.jpg` (im Container `storage/app/private/thumbs`, nicht auf dem NAS); wird beim Löschen des Fotos mitgelöscht. Ohne Imagick (lokal) übernimmt GD für JPEG/PNG/GIF/WebP, aber kein HEIC.
- Werkzeug `fotos-anzeigen` (alle Rollen, nur lesend, Kategorie-Rechte): `gegenstand`, `max` (Standard 3, höchstens 6), `ab` (blättern), `groesse` (`klein`/`mittel`). Antwort: eine Textzeile mit Foto-IDs und «Weitere mit ab=…», dann die Bilder. Fehlt eine Datei, steht das im Text, die übrigen Bilder kommen trotzdem. Die Beschreibung nennt «Wie sieht I57 aus?» (Entscheid 13).
- CI (`tests.yml`) installiert zusätzlich `imagick`; dort laufen die Tests über Imagick, lokal über GD.
- **Noch offen:** mit echten Handyfotos (HEIC vom iPhone, hochkant) in claude.ai prüfen, ob 3 × 1024 px gut durchgehen und die Drehung stimmt.

### Stand Schritt 10 (`feature/upload-link`, baut auf Schritt 9 auf)

Umgesetzt, noch nicht gemergt. **Migration (neue Tabelle `upload_links`): vor dem Deploy Proxmox-Snapshot.**
- Tabelle `upload_links` wie in 3.1 (Token nur als SHA-256), Fremdschlüssel auf Gegenstand und Benutzer mit `cascadeOnDelete`, `down()` löscht die Tabelle.
- Werkzeug `upload-link-erstellen` (ab `editor`): Link `APP_URL/u/{token}` (43 Zeichen, 32 Zufallsbyte), 15 Minuten, mehrmals, bis 10 Dateien.
- Seite `/u/{token}` (Blade, ohne Anmeldung, CSRF, `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, `noindex`, `X-Frame-Options: DENY`): Auswahl Foto / Rechnung / Anleitung / Garantieschein, mehrere Dateien, je höchstens 15 MB. Fotos über `StoreImage`, Dokumente über `StoreDocument`. Die Plätze werden atomar reserviert; fehlgeschlagene Dateien zählen nicht.
- Der Link gilt nicht mehr, wenn er abgelaufen oder aufgebraucht ist, der Gegenstand gelöscht wurde oder der Benutzer deaktiviert bzw. nicht mehr `editor`/`admin` ist (Antwort 410).
- Rate-Limit 30 Aufrufe pro Minute und IP. Auf dem MCP-Host gibt es `/u` nicht.
- `docker/nginx.conf`: `location ^~ /u/` an PHP.
- Scheduler (Entscheid 12): `schedule:work` als `www-data` in supervisord. Neu geplant: `upload-links:prune` (stündlich, löscht Links, die seit mehr als einem Tag abgelaufen sind) und `passport:purge` (täglich 04:30). **Nebenwirkung:** Die schon vorhandenen Einträge `cache:clear` (03:00) und `auth:clear-resets` (04:00) liefen bisher nie und laufen ab jetzt. `cache:clear` leert dabei auch Rate-Limits und die Login-Sperre.
- **Erreichbarkeit:** Die Seite liegt auf `APP_URL`, also hinter der Access-List «Heimnetz und VPN». Am Handy funktioniert der Link nur im WLAN zu Hause oder mit VPN.
- Tests: Werkzeug, Seite, Header, mehrmaliges Hochladen bis zur Grenze, zu viele Dateien, PDF als Dokument, falscher Dateityp, deaktivierter/herabgestufter Benutzer, gelöschter Gegenstand, MCP-Host, Aufräumen, Scheduler.

### MCP-Protokoll (`feature/mcp-protokoll`, Version 1.5.0)

Umgesetzt, noch nicht gemergt. **Migration (neue Tabelle `mcp_logs`): vor dem Deploy Proxmox-Snapshot.**
- Das Login-Protokoll zeigt nur die OAuth-Anmeldung (danach erneuert sich das Token monatelang selbst). Neu kommt jeder Werkzeugaufruf ins Protokoll, auch lesende.
- Geschrieben an einer Stelle: `InventarTool::handle` → `App\Mcp\Support\Protokoll`. Pro Aufruf: Zeit, Benutzer, Werkzeug, `aendernd` (alle `SchreibendesWerkzeug`/`AdminWerkzeug`), Status `ok` / `abgelehnt` (keine Berechtigung, Bestätigung fehlt: `BestaetigungFehlt`) / `fehler` (fachlicher Fehler oder Serverfehler), betroffene Kennungen (aus den Eingaben, bei Änderungen auch aus der Antwort, z. B. die Nummer eines neuen Gegenstands), erste Zeile der Antwort, Eingaben (Texte auf 200 Zeichen gekürzt), OAuth-Client, IP. Ein Fehler beim Protokollieren lässt den Aufruf nie scheitern.
- Uploads über `/u/{token}` kommen als Werkzeug `upload-link` dazu («2 × Foto zu I57 hochgeladen»).
- API `GET /api/logs/mcp` (Filter `user_id`, `werkzeug`, `nur_aenderungen`, `status`, `days`) und `GET /api/logs/mcp/filter`, nur Admin.
- Webseite: Menüpunkt «Login-Protokoll» heisst jetzt «Protokolle», mit Reitern «Logins» und «Claude (MCP)». Kennungen sind Links, ein Klick auf die Zeile zeigt Eingaben, Programm und IP.
- Aufbewahrung 180 Tage: `mcp-logs:prune` täglich 04:45.
- Tests: `tests/Feature/Mcp/McpProtokollTest.php`.

### Block «Familien-Webseite» (nach Schritt 3, vor Schritt 4)

Ziel: Die Familie (auch die Kinder) soll ohne Claude im Alltag mit der Webseite zurechtkommen: Box scannen, sehen was drin ist, Gegenstände in eine andere Box legen. Kein neues Konzept, nur die drei häufigsten Handgriffe einfach machen. **Nur geplant, nicht gebaut.**

Unabhängig vom MCP-Teil, kann vor oder parallel zu Schritt 4 laufen. Keine Migration nötig.

#### 3a «In Box verschieben» (`feature/in-box-verschieben`)

Heute: Verschieben geht nur über «Bearbeiten» (Formular) oder in der Inbox. Auf der Gegenstands- und Boxseite gibt es keinen direkten Knopf.

- **Gegenstandsseite** (`ItemDetail.vue`): Knopf **«In Box verschieben»** neben «Bearbeiten». Öffnet ein schlichtes Fenster:
  - Suchfeld für Boxen (Name oder `B12`, vorhandene Komponente `SearchableSelect`), darunter die zuletzt benutzten Boxen
  - Knopf **«Box scannen»**: öffnet die Kamera wie auf der Scan-Seite und übernimmt die gescannte Box
  - zusätzlich kleine Links «Lose in Raum legen» und «In die Inbox»
  - Bestätigung als Toast «Bohrmaschine liegt jetzt in B12 Werkzeugkiste» mit **«Rückgängig»** (ruft den alten Ort wieder auf)
- **Boxseite** (`BoxDetail.vue`):
  - Knopf **«Gegenstand hineinlegen»**: Gegenstand suchen oder scannen, er landet in dieser Box. Das ist der häufigste Fall («ich stehe vor der Kiste»).
  - In der Inhaltsliste Mehrfachauswahl (Häkchen) und Knopf **«In andere Box verschieben»** für die gewählten Gegenstände.
- Backend: Einzelne Gegenstände nutzen das bestehende `POST /api/items/{id}/assign-box`. Für die Mehrfachauswahl neu `POST /api/items/move` (`item_ids[]`, max. 50, und `box_id` | `room_id` | `inbox`), in einer Transaktion über `MoveItem`. Derselbe Endpunkt dient später dem MCP-Werkzeug `gegenstaende-verschieben`.
- Rechte (Entscheid 8): `editor` und `admin`, künftig auch `erfasser`. Für `viewer` ist der Knopf ausgeblendet. Da es die Rolle `erfasser` erst ab Schritt 12 gibt, gilt in 3a zuerst `editor`/`admin`. In Schritt 12 bekommt `erfasser` die Verschiebe-Endpunkte (`assign-box`, `assign-room`, `assign-item`, `move-to-inbox`, `POST /api/items/move`, Box `assign-room`) in einer eigenen Routengruppe `role:admin,editor,erfasser`. Bearbeiten (`PUT/PATCH`) und Löschen bleiben gesperrt; Tests prüfen beides.
- Tests: Feature-Tests für `POST /api/items/move` (Normalfall, gemischte Ziele abgelehnt, mehr als 50, unbekannte IDs, viewer 403, Kategorie-Rechte, alles oder nichts bei Fehler).

#### 3b QR-Etiketten für Boxen drucken (`feature/qr-etiketten`)

Heute: Boxen haben ein Feld `qr_token` (zufällig, 32 Zeichen). Der QR-Code enthält `APP_URL/scan/{token}`. In der Webseite gibt es keinen Knopf, um ihn zu erzeugen oder zu drucken (der Endpunkt `POST /api/boxes/{id}/qr-code` wird vom Frontend nicht benutzt).

- Neuer Inhalt des QR-Codes: die Anzeige-ID **`B{id}`** statt des Tokens, **nur der Text `B12`, ohne Domain** (Entscheid 9: ein Domainwechsel kann vorkommen). Sie ist kurz, ändert sich nie, steht auch lesbar auf dem Etikett und funktioniert mit der manuellen Eingabe. Gescannt wird in der App (Scan-Seite bzw. Knopf «Box scannen»); die normale Handykamera zeigt nur den Text an, das ist so gewollt.
- Neue Seite **«Etiketten drucken»** (`/boxes/etiketten`, Link auf der Boxenliste und auf der Boxseite):
  - Boxen auswählen: einzelne Häkchen oder «alle im Raum …»
  - Vorschau als Raster, Drucken über den Browser (`window.print()`, eigenes `@media print`-CSS, keine PDF-Bibliothek)
  - Etikett: QR-Code, gross `B12`, darunter Name und Raum
  - Format (Entscheid 10): **normales A4-Papier zum Ausschneiden**. Feste Kästchen (z. B. 3 Spalten, ca. 6 × 6 cm) mit gestrichelter Schnittlinie, Ränder so, dass jeder Drucker sie druckt; kein Kästchen über einen Seitenumbruch (`break-inside: avoid`). Masse als CSS-Variablen, damit später ein Klebeetiketten-Bogen oder ein Etikettendrucker nur ein weiteres Layout ist.
- QR-Code als SVG vom Backend (`simple-qrcode` ist schon installiert): `GET /api/boxes/labels?ids[]=…` liefert pro Box `display_id`, Name, Raum und das SVG. Kein Speichern in der Datenbank nötig, kein `qr_token`.
- Bestehende Token-QR-Codes bleiben gültig (falls schon welche gedruckt wurden, siehe 3c).
- Später gleich für Gegenstände (`I{id}`) und Räume (`R{id}`) möglich, aber nicht in diesem Schritt.
- Tests: Endpunkt liefert gültiges SVG mit dem richtigen Inhalt, nur für angemeldete Benutzer.

#### 3c Scan reparieren (`fix/scan`)

Befund im Code (`frontend/src/views/Scan.vue`), noch nicht auf dem Handy nachgestellt:

1. **Token-QR-Codes gehen nicht.** Der QR-Code enthält `APP_URL/scan/{token}`. Die Scan-Seite prüft nur `I…`/`B…`/`R…` und URLs, ruft aber nie `POST /api/scan` auf. Ein Token endet deshalb immer mit «Unbekannter QR-Code».
2. **Scan einer `…/scan/…`-Adresse in der App tut nichts.** Die Seite leitet auf `/scan/{token}` um, also auf sich selbst. Vue verwendet die Komponente weiter, `onMounted` läuft nicht erneut, und der Parameter wird nicht beobachtet.
3. **Enter in der manuellen Eingabe geht nicht.** `@keydown.enter.prevent="handleScan"` unterdrückt das Absenden des Formulars und übergibt das Tastatur-Ereignis statt des Texts; `handleScan` bricht dann mit einem Fehler ab. Nur der Knopf «Suchen» funktioniert.
4. «Letzte Scans» bleibt immer leer, das Ergebnisfeld wird nie gefüllt (toter Code).
5. Im Kommentar steht eine echte Domain; das Repo ist öffentlich. Entfernen.

Umbau:
- Eine Funktion `resolveScan(text)` für Kamera, manuelle Eingabe und Adresse `/scan/:code`: erkennt `I12`/`B12`/`R12` (Format der neuen Etiketten), Adressen der eigenen App (alte Codes `…/scan/{token}`, `…/boxes/12`), sonst Token → `POST /api/scan`. Fremde Adressen werden **nicht** geöffnet, nur angezeigt.
- Route-Parameter mit `watch` beobachten statt nur in `onMounted`.
- Nach dem Scan einer Box direkt die Boxseite öffnen, mit dem Knopf «Gegenstand hineinlegen» (3a) oben. Nach dem Scan eines Gegenstands die Gegenstandsseite mit «In Box verschieben».
- «Letzte Scans» wirklich füllen oder streichen (Vorschlag: streichen, hält die Seite einfach).
- Prüfen von Hand auf iPhone (Safari) und Android (Chrome): Kamera-Scan, normale Handykamera, manuelle Eingabe, unbekannter Code, alter Token-Code. Es gibt keine Frontend-Tests; `resolveScan` als reine Funktion ist mit Vitest testbar, falls gewünscht.

Reihenfolge: **3c zuerst** (kleinster Schritt, macht Scannen überhaupt erst brauchbar), dann 3b (Etiketten), dann 3a (Verschieben, nutzt den Scan).

**Stand 3c (`fix/scan`, Version 1.5.1 zusammen mit `fix/mcp-protokoll-listen`):** umgesetzt, noch nicht gemergt.
- `frontend/src/utils/scan.js` `resolveScan(text)`: `I12`/`B12`/`R12` (auch `b 12`, `B-12`), Adressen mit `/scan/{code}` oder `/items|boxes|rooms/{id}` von beliebiger Domain (nur der Pfad wird in der App geöffnet), sonst Token (16–64 Zeichen) → `POST /api/scan`. Fremde Adressen werden nur angezeigt.
- `Scan.vue`: ein Ablauf für Kamera, Eingabe und `/scan/:token` (mit `watch`, `router.replace`), Enter funktioniert, «Letzte Scans» und die tote Ergebniskarte gestrichen, Domain aus dem Kommentar entfernt.
- Nach dem Scan direkt die Box- bzw. Gegenstandsseite. Die Knöpfe «Gegenstand hineinlegen» / «In Box verschieben» kommen mit 3a.
- Geprüft: `resolveScan` mit einem Node-Skript (13 Fälle). Von Hand auf iPhone und Android noch zu prüfen.

---

## 7. Entscheidungen und offene Fragen

### Entschieden (Peter, 05.12.2026)

| # | Frage | Entscheidung |
|---|---|---|
| 1 | Access-List pro Pfad | Zweite Subdomain `inventar-mcp.<Domain>` nur für `/mcp`, `/.well-known`, `/oauth/*`, Access-List «Heimnetz und Claude und VPN». Webseite: «Heimnetz und VPN», ohne Claude-Netz. Claude-Netz belegt durch Anthropic, siehe Abschnitt 1. |
| 2 | Laravel-Ziel | direkt Laravel 13 |
| 3 | Upload-Link | mehrmals innerhalb von 15 Minuten, bis 10 Dateien |
| 4 | Schnell erfassen | mehrere Fotos pro Gegenstand, Knopf «Nächster Gegenstand» |
| 5 | Kinder | dürfen erfassen, mit eigener Rolle `erfasser`, die nur in die Inbox erfassen darf |
| 6 | Zubehör beim Löschen | an den Ort des gelöschten Gegenstands verschieben |
| 7 | Dateien öffentlich | Fotos und Dokumente nur noch mit Anmeldung, eigener Schritt vor «Schnell erfassen» |
| 8 | Verschieben für die Kinder (3a) | Ja: Rolle `erfasser` darf Gegenstände und Boxen verschieben, aber nicht bearbeiten oder löschen |
| 9 | Inhalt des QR-Codes (3b) | Nur `B12`, ohne Domain (ein Domainwechsel kann vorkommen). Gescannt wird in der App. |
| 10 | Etikettenformat (3b) | Drucker noch offen, Etiketten heute von Hand. Druckseite für normales Papier zum Ausschneiden; Etikettenformat später |
| 11 | Personen anlegen (früher offen 2) | Claude darf beim Verleihen eine neue Person anlegen (`person-anlegen`), aber nur mit vollem Namen: Ist der Name nicht eindeutig oder unbekannt, fragt Claude zuerst nach Vor- und Nachnamen. |
| 12 | Scheduler (früher offen 4) | `schedule:work` im Container (supervisord) ist erlaubt, z. B. für `passport:purge` und `upload-links:prune`. |
| 13 | Foto anzeigen | «Wie sieht I57 aus?» soll das Bild zeigen: `fotos-anzeigen` (Schritt 9), die Beschreibung muss solche Fragen treffen. |
| 14 | Bestätigung beim Löschen (früher offen 1) | Bestätigt (06.12.2026): Löschen von Gegenstand, Box und Raum verlangt `destructiveHint` und den Namen als `bestaetigung`; Foto löschen und Massenänderungen nur den Hint. |

| 15 | Mehrere Benutzer (früher offen 3) | Nur Peter verbindet sich mit dem MCP-Konnektor. Die Familie benutzt die Webseite. |
| 16 | VPN-Netz (früher offen 5) | Erledigt: Peter hat den Adressbereich im NPM in die Access-Lists eingetragen (nicht im Repo). |

Erprobt (06.12.2026): Werkzeuge über claude.ai (suchen, bearbeiten, in Raum legen) und Upload-Link vom PC.

### Noch offen

6. **Etikettendrucker (3b):** Welcher Drucker bzw. welche Klebeetiketten? Bewusst zurückgestellt, bis die Papier-Version im Alltag läuft.

---

## 8. Quellen

- Laravel MCP: `https://laravel.com/docs/12.x/mcp` (es gibt bereits eine Fassung für 13.x), `composer.json` von `laravel/mcp`
- Anthropic: «Getting started with custom connectors using remote MCP» (support.claude.com, Artikel 11175166); `claude.com/docs/connectors/building` mit den Unterseiten `authentication`, `review-criteria` und `files`; IP-Adressen: https://platform.claude.com/docs/en/api/ip-addresses (Abschnitt «Outbound IP addresses», gelesen am 05.12.2026)
