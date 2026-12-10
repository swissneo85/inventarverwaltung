# CLAUDE.md — Inventarverwaltung

## Projekt

- `frontend/` — Vue 3 SPA (Vite, Vue Router, Pinia, SCSS)
- `backend/` — Laravel API, SQLite
- Modelle: Box, Category, Item, ItemDocument, ItemImage, LoginLog, Person, Room, User
- Nutzer: Peters Familie (auch Kinder, ohne KI). Die Webseite muss einfach bleiben: Suchen, Filtern, Gegenstände in andere Boxen umbuchen.

## Wo was läuft

- **Entwicklung:** Repo lokal auf Peters PC. Claude Code arbeitet nur hier.
- **Produktion:** Proxmox-VM 103 «inventar» (192.168.10.7), per SSH als `ssh inventar` (root, Schlüssel).
  - Die App läuft als **Docker-Container** `inventarverwaltung`. Auf der VM gibt es kein PHP, Composer oder Node.
  - Compose-Datei: `/opt/inventarverwaltung/docker-compose.yml` (Vorlage im Repo: `deploy/docker-compose.yml`, echter APP_KEY nur auf der VM, **nie committen**)
  - Datenbank: `/opt/inventarverwaltung/data/database.sqlite` (im Container `/app/data/database.sqlite`)
  - Bilder/Dokumente: NFS-Mount `/mnt/nas-inventar` (Synology)
  - Port 8080, öffentlich über Nginx Proxy Manager: https://inventar.peterb.diskstation.me
  - `/opt/inventarverwaltung/repo` auf der VM ist eine alte Kopie und wird für den Betrieb nicht gebraucht.
- **GitHub** `swissneo85/inventarverwaltung`: Jeder Push auf `main` baut über `.github/workflows/docker.yml` ein neues Image (`ghcr.io/swissneo85/inventarverwaltung:hostinger`). Push auf andere Branches baut nichts.

## Git-Arbeitsweise

1. Für jede Änderung einen Branch anlegen (`feature/…`, `fix/…`). **Nicht direkt auf `main` committen**, weil jeder Push auf `main` ein Produktions-Image baut.
2. Lokal entwickeln, committen, Branch pushen.
3. Peter prüft. Erst nach seinem OK nach `main` mergen und pushen.
4. Danach `./deploy.sh`.

Am Ende jeder Session melden, auf welchem Branch die Arbeit liegt und ob sie gepusht ist.

## Versionsnummer

Die Datei `VERSION` im Repo-Ordner enthält die Version `x.y.z`. Der Docker-Build liest sie, die Seitenleiste zeigt sie als `vx.y.z`, und nach dem Build auf `main` setzt GitHub automatisch den Git-Tag `vx.y.z`.

**Jeder Branch, der nach `main` geht, erhöht `VERSION` im selben Branch:**
- **z (hinten)** bei kleinen Änderungen: Fehler beheben, Texte, kleine Anpassungen der Oberfläche
- **y (Mitte)** bei neuen Funktionen; z wird 0
- **x (vorne)** bei grossen Umbauten, die die Bedienung für die Familie deutlich ändern; y und z werden 0

Reine Doku-Branches (`docs/…`) brauchen keine neue Version. Werden mehrere Branches zusammen gemergt, zählt die grösste Änderung einmal. Die Tests warnen, wenn ein Branch die Version nicht erhöht.

## Deploy

```bash
./deploy.sh            # DB-Backup, Image holen, Container neu starten
./deploy.sh --status   # Container, Image-Datum, HTTP-Status
./deploy.sh --backup   # nur DB-Backup
```
Ablauf: Prüfungen (main, sauber, gepusht) → auf GitHub-Build warten → DB-Backup nach `/opt/inventarverwaltung/data/backups/` (die letzten 10 bleiben) → `docker compose pull && docker compose up -d`. Migrationen führt der Container beim Start selbst aus (`docker/start.sh`).

## Befehle auf der VM

```bash
ssh inventar "docker logs --tail 100 inventarverwaltung"
ssh inventar "docker exec inventarverwaltung php artisan migrate:status"
ssh inventar "docker exec inventarverwaltung php artisan route:list"
ssh inventar "docker exec inventarverwaltung sqlite3 /app/data/database.sqlite 'SELECT count(*) FROM items;'"
```
- Lesende Befehle (Logs, `migrate:status`, `route:list`, SELECT) ohne Rückfrage erlaubt.
- **Nur nach Rückfrage bei Peter:** alles, was Daten oder Konfiguration ändert (`migrate`, `db:seed`, `tinker`, UPDATE/DELETE, Dateien auf der VM, `docker compose down`).
- **Nie:** `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe`, Löschen von `data/` oder `/mnt/nas-inventar`.
- Code auf der VM nie direkt ändern. Änderungen laufen immer über Git, GitHub-Build und `deploy.sh`.

## Vor grösseren Änderungen oder Migrationen

- Peter macht von Hand einen **Proxmox-Snapshot von VM 103**. Claude hat keinen Zugriff auf Proxmox, also vorher nachfragen.
- `deploy.sh` macht automatisch ein DB-Backup. Zusätzlich gibt es in der App unter Einstellungen → Backup & Wiederherstellung ein ZIP-Backup (Datenbank und Dateien).
- Migrationen mit funktionierendem `down()`. Daten nicht in derselben Migration löschen, in der sie umgebaut werden.

## Rollback

1. Code: `git revert` des fehlerhaften Commits auf `main`, pushen, `./deploy.sh`.
2. Daten: Backup aus `data/backups/` zurückspielen oder Snapshot zurücksetzen. Beides nur nach Rücksprache mit Peter.

## Etikettendruck

Drucker: Brother PT-P710BT (P-touch Cube Plus) per USB an Peters Windows-PC, normaler Brother-Treiber (kein libusb/Zadig, sonst geht P-touch Editor kaputt). Die VM erreicht den Drucker nicht.

**Architektur:** Warteschlange auf dem Server, Druck-Agent auf dem PC holt Aufträge per Polling ab (keine eingehenden Verbindungen zum PC).

- **Rendering nur auf dem Server:** `App\Support\Etiketten\EtikettRenderer` erzeugt monochrome PNGs (1 Bit, 180 dpi) mit Imagick und `bacon/bacon-qr-code`. Schrift DejaVu Sans aus `backend/resources/fonts`. Der Agent druckt die PNGs nur 1:1, so ist die Vorschau gleich dem Druck.
- **QR-Inhalt ist immer nur die Kennung** (`I145`, `B12`, `R4`), nie eine URL. Fehlerkorrektur M, kleinste Version, Module als ganze Pixel.
- **Vorlagen** (`App\Support\Etiketten\Vorlagen`): `nur_qr`, `qr_kennung`, `qr_angaben`. Auf 9 und 12 mm fällt `qr_angaben` auf `qr_kennung` zurück. Die Länge richtet sich nach dem Inhalt, zu langer Text wird mit «…» gekürzt (nie kleiner als `min_schrift_px`).
- **Konfiguration** `backend/config/etiketten.php`: Druckhöhe und Ruhezone pro Band (9/12/18/24 mm; 9 mm = 50 px, QR-Modul 2 px bei jeder Ruhezone; Standard RZ 1, im Test am 10.12.2026 am besten lesbar, RZ 2 reicht bis an den Bandrand). Nach einem Testdruck ohne neuen Build justierbar über Umgebungsvariablen in der `docker-compose.yml` auf der VM (`ETIKETT_HOEHE_12`, `ETIKETT_RUHEZONE_12` usw.).
- **Daten:** `print_list_items` (Druckliste pro Benutzer), `print_jobs` (pending → printing → done/failed, Quelle web/mcp), `print_job_items` (Reihenfolge, Kennung, PNG als base64), `print_agents` (Heartbeat, Band, Status). `etikett_gedruckt_am` bei `items`, `boxes`, `rooms` wird gesetzt, wenn ein Auftrag erledigt ist; Filter `no_label` («Ohne Etikett») in den Listen.
- Die PNGs werden beim Anlegen des Auftrags gerendert (gedruckt wird, was die Vorschau zeigte). Erledigte und fehlgeschlagene Aufträge löscht `druckauftraege:prune` nach 30 Tagen.
- **Web-API** (`DruckController`): `GET /api/print/status` für alle; Druckliste (`/api/print/list`), Vorschau (`/api/print/preview`), Auftrag (`/api/print/jobs`) und Teststreifen (`/api/print/test`) ab Editor.
- **Ruhezone 18 mm:** Teststreifen 10.12.2026: RZ 2 (Standard) ist Peters Wahl, Handy liest sie sicher. 12 mm noch nicht getestet.
- **Teststreifen:** dieselbe Kennung mit Ruhezone 0, 1 und 2 Modulen («RZ 0» bis «RZ 2») und danach «Nur QR» für die Zentrierung. In der Web-App unter Druckliste → «Teststreifen zum Einstellen».

### Agent-API und Druck-Agent

- **API** (`PrintAgentController`, Middleware `PrintAgentAuth`): `POST /api/print-agent/pair`, `/heartbeat`, `/jobs/claim`, `/jobs/{id}/result`, `/test` (Teststreifen aus dem Tray).
- **Nur direkte LAN-Anfragen** an `http://192.168.10.7:8080`: abgewiesen werden Proxy-Header (`X-Forwarded-*`, `Forwarded`, `X-Real-IP`, `Via`), Anfragen vom NPM (`PRINT_AGENT_PROXY_IPS`, Standard `192.168.10.5`) und öffentliche Hostnamen (APP_URL, MCP_URL); dann IP-Allowlist `PRINT_AGENT_ALLOWED_IPS` (Standard `192.168.10.0/24,127.0.0.1`, gegen REMOTE_ADDR). Hintergrund: Der MCP-Host ist über den NPM öffentlich erreichbar (Allowlist mit den von allen Claude-Nutzern geteilten Anthropic-IPs).
- **Kopplung statt globalem Token** (`PrintAgent`): Die exe erzeugt ihr Token selbst und meldet sich mit `/pair` (PC-Name, Drucker, Version). Gespeichert wird nur der SHA-256-Hash (`token_hash`). Ein Admin lässt den Agent in der Web-App zu (Druckliste: «Neuer Drucker – zulassen?», `POST /api/print/agents/{id}/zulassen|ablehnen`, `DELETE /api/print/agents/{id}`). Unbekanntes Token → 401 `kopplung: unbekannt` (exe koppelt neu), nicht zugelassen → 403 `kopplung: wartet|abgelehnt`. Abgelehnte bleiben gespeichert. Höchstens 5 offene Anfragen; nicht zugelassene nach 7 Tagen weg (`druckauftraege:prune`). `PRINT_AGENT_TOKEN` gibt es nicht mehr.
- **Band:** vom Agent gemeldet (`bandbreite`: Rastermodus fragt den Drucker über USB, b-PAC den Treiber) oder in der Web-App eingestellt (`bandbreite_eingestellt`, `PATCH /api/print/agents/{id}/band`, ab Editor). Claim ohne Band nimmt das eingestellte. Der Agent holt nichts, solange kein Band bekannt ist.
- **Claim** (`App\Actions\Druck\AgentAuftraege`): atomares `UPDATE … WHERE status='pending'`, nur Aufträge für das Band. Aufträge länger als 5 Minuten auf `printing` gehen zurück auf `pending`, nach 3 Versuchen `failed`; Teststreifen (`vorlage = test`) werden nie zurückgestellt, sondern gleich `failed`. Ergebnis `done` setzt `etikett_gedruckt_am`, `failed` speichert die Meldung, `zurueck` stellt den Auftrag ohne Fehlversuch zurück. Späte Meldungen (`done`/`failed` für einen schon einmal abgeholten Auftrag, der nach Zeitüberschreitung `pending` oder `failed` ist) übernimmt der Server, damit nichts doppelt gedruckt wird.
- **Agent** `print-agent/` → `druck-agent.exe` (PyInstaller onefile, Windows 64-bit). Anleitung für Peter: `print-agent/README.md`.
  - Gebaut von `.github/workflows/druck-agent.yml` auf windows-latest (Tests, Autostart-Probe, exe, Selbsttest der exe). Release beim Tag `druck-agent-vX.Y.Z` (= `VERSION` in `agent.py`), Download `…/releases/latest/download/druck-agent.exe` (in der Web-App verlinkt, `PRINT_AGENT_DOWNLOAD`). Tag erst nach Merge auf `main` und Peters OK setzen.
  - Module: `agent.py` (Server, Agent-Schleife, Start), `konfig.py` (eingebaute Standards, Server `http://192.168.10.7:8080`; optionale ini `%LOCALAPPDATA%\InventarDruckAgent\druck-agent.ini`), `kopplung.py` (Token mit DPAPI), `drucker_suche.py` (erster Brother PT), `autostart.py` (Aufgabenplanung per COM, Rückfall HKCU Run), `tray.py` (pystray), `druckweg_raster.py` (Standard: Brother-Rasterbefehle **direkt über USB** via `usb_drucker.py`, am Spooler vorbei; Schnitt nach jedem Etikett und Auswurf am Ende steuert der Agent (Halbschnitt wird angefordert, der PT-P710BT schneidet aber ganz durch, Teststreifen 10.12.2026; «Nur QR» wird auf `[raster] mindestlaenge_mm` 26 verlängert, Weiss beidseitig, weil der Drucker kurze Etiketten nur hinten verlängert), Treiber-Einstellungen egal; vor dem Druck Statusabfrage (Band, Fehler), danach Warten auf «Druck fertig» vom Drucker; Log pro Etikett mit Schnitt; Abbrechen über Tray. **Nie wieder RAW über die Warteschlange:** Das liess am 10.12.2026 den Spooler abstürzen (localspl.dll, 0xc0000409), und Windows druckte den Auftrag nach jedem Neustart erneut), `usb_drucker.py` (SetupAPI/CreateFile per ctypes, Statusmeldungen 32 Byte; das Band meldet der Drucker selbst), `Auftragsbuch` in `agent.py` (`auftraege.json`: begonnene/gedruckte Aufträge werden nie ein zweites Mal gedruckt), `druckweg_gdi.py` (Windows-Treiber, ohne Halbschnitt; Seite `[gdi] zugabe_mm` länger, sonst schneidet der Treiber rechts ab), `druckweg_bpac.py` (optional, braucht .lbx).
  - Zeiten in MCP-Antworten in Europe/Zurich (`Darstellung::zeit()`), gespeichert wird UTC.
  - Die exe kopiert sich nach `%LOCALAPPDATA%\InventarDruckAgent` und startet von dort (Update = neue exe starten). Log `agent.log` dort.
  - Tests ohne Drucker: `print-agent/tests` (Linux-Job `print-agent` in tests.yml und unter Windows im exe-Workflow).

### MCP-Werkzeuge für Etiketten

- `etiketten-drucken` (ab Editor): `kennungen` (I/B/R gemischt, max. 100, Reihenfolge = Streifen) oder `aus_druckliste=true` (druckt die eigene Druckliste und leert sie); `vorlage` (Standard `qr_angaben`), `bandbreite` (Standard: eingelegtes Band, sonst `standard_bandbreite`), `ziel` = `sofort` | `druckliste`, `inhaltsvermerk` (Text statt Name für alle Etiketten des Aufrufs), `schnitt`. Unbekannte Kennungen werden mit Vorschlägen gemeldet (`EtikettZiele::vorschlaege`: blosse Zahl → existierende I/B/R, Text → Namen); gedruckt wird, wenn mindestens eine gültig ist. Antwort: Auftrags-ID, Anzahl, Agent online/offline, Warnung bei anderem eingelegtem Band. Quelle der Aufträge `mcp`.
- `druckliste-anzeigen` (ab Editor), `druckstatus` (alle; optional `auftrag` für einen einzelnen Auftrag).
- Filter `ohne_etikett` in `gegenstaende-suchen`, `boxen-auflisten`, `raeume-auflisten` (für Sammelaufträge).
