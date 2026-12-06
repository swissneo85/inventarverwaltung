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
