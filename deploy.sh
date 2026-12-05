#!/usr/bin/env bash
# deploy.sh – neue Version der Inventarverwaltung auf der VM «inventar» ausrollen
#
# So kommt eine Änderung live:
#   1. Push auf main  ->  GitHub Actions baut das Docker-Image
#      (ghcr.io/swissneo85/inventarverwaltung:hostinger, Dauer ein paar Minuten)
#   2. ./deploy.sh    ->  DB-Backup, neues Image holen, Container neu starten
#      Beim Start führt der Container ausstehende Migrationen selbst aus (docker/start.sh).
#
# Aufruf (im Repo-Ordner auf dem PC, z. B. in Git Bash):
#   ./deploy.sh            normaler Deploy
#   ./deploy.sh --yes      Deploy ohne Rückfrage «Build fertig?»: wartet stattdessen
#                          über die GitHub-API, bis der Build des Commits grün ist
#   ./deploy.sh --backup   nur DB-Backup, kein Deploy
#   ./deploy.sh --status   nur Zustand anzeigen
#
# Voraussetzung: SSH-Host-Alias «inventar» in ~/.ssh/config

set -euo pipefail

HOST="${DEPLOY_HOST:-inventar}"
DIR="/opt/inventarverwaltung"      # dort liegt docker-compose.yml auf der VM
CONTAINER="inventarverwaltung"
MODE="deploy"
YES=0
REPO="swissneo85/inventarverwaltung"

case "${1:-}" in
  "")        ;;
  -y|--yes)  YES=1 ;;
  --backup)  MODE="backup" ;;
  --status)  MODE="status" ;;
  -h|--help) sed -n '2,18p' "$0"; exit 0 ;;
  *) echo "Unbekannte Option: $1" >&2; exit 1 ;;
esac

say() { printf '\n==> %s\n' "$*"; }

ssh -o BatchMode=yes -o ConnectTimeout=5 "$HOST" true 2>/dev/null \
  || { echo "Abbruch: SSH auf '$HOST' geht nicht." >&2; exit 1; }

backup() {
  say "DB-Backup"
  ssh "$HOST" "set -e
    mkdir -p $DIR/data/backups
    f=backups/db-\$(date +%Y%m%d-%H%M%S).sqlite
    docker exec $CONTAINER sqlite3 /app/data/database.sqlite \".backup /app/data/\$f\"
    echo \"gesichert: $DIR/data/\$f\"
    ls -1t $DIR/data/backups/db-*.sqlite | tail -n +11 | xargs -r rm --"
}

status() {
  say "Zustand auf $HOST"
  ssh "$HOST" "cd $DIR && docker compose ps
    echo
    docker image inspect \$(docker inspect $CONTAINER --format '{{.Image}}') --format 'Image gebaut: {{.Created}}'
    echo -n 'HTTP-Status: '; curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/"

  # Commit, aus dem das laufende Image gebaut wurde (Label von docker/metadata-action)
  local rev
  rev="$(ssh "$HOST" "docker image inspect \$(docker inspect $CONTAINER --format '{{.Image}}') \
    --format '{{index .Config.Labels \"org.opencontainers.image.revision\"}}'" 2>/dev/null || true)"
  if [[ -z "$rev" ]]; then
    echo "Image-Commit: unbekannt (kein Label)"
  else
    echo "Image-Commit: $(git log -1 --format='%h %s' "$rev" 2>/dev/null || echo "${rev:0:7} (lokal nicht bekannt, git fetch?)")"
    git fetch -q origin main 2>/dev/null || true
    if [[ "$rev" == "$(git rev-parse origin/main 2>/dev/null)" ]]; then
      echo "Stand: entspricht origin/main"
    else
      echo "Stand: WEICHT von origin/main ab ($(git rev-parse --short origin/main 2>/dev/null))"
    fi
  fi
}

if [[ "$MODE" == "status" ]]; then status; exit 0; fi
if [[ "$MODE" == "backup" ]]; then backup; exit 0; fi

# --- Prüfungen auf dem PC -----------------------------------------------------
say "Prüfungen"
[[ "$(git rev-parse --abbrev-ref HEAD)" == "main" ]] \
  || { echo "Abbruch: Deploy nur von main aus (zuerst Branch mergen)." >&2; exit 1; }
[[ -z "$(git status --porcelain)" ]] \
  || { echo "Abbruch: Es gibt nicht committete Änderungen." >&2; git status --short >&2; exit 1; }
git fetch -q origin main
[[ "$(git rev-parse HEAD)" == "$(git rev-parse origin/main)" ]] \
  || { echo "Abbruch: main ist nicht gepusht oder nicht aktuell (git push / git pull)." >&2; exit 1; }
echo "Stand: $(git log -1 --format='%h %s')"

echo "Hinweis: Bei neuen Migrationen vorher einen Proxmox-Snapshot von VM 103 machen."

# --- GitHub-Build abwarten ----------------------------------------------------
if command -v gh >/dev/null 2>&1; then
  say "Warte auf GitHub-Build"
  run_id="$(gh run list --workflow docker.yml --branch main --limit 1 --json databaseId -q '.[0].databaseId')"
  gh run watch "$run_id" --exit-status
elif [[ "$YES" == 1 ]]; then
  # Ohne gh: Status von docker.yml (Tests + Build) für den aktuellen Commit über die öffentliche
  # GitHub-API abfragen. Nur diesen Workflow, nicht den Lauf von tests.yml desselben Commits.
  sha="$(git rev-parse HEAD)"
  say "Warte auf GitHub-Build für ${sha:0:7} (max. 15 Minuten)"
  for _ in $(seq 1 90); do
    run="$(curl -fsS "https://api.github.com/repos/$REPO/actions/workflows/docker.yml/runs?head_sha=$sha&per_page=1" || true)"
    st="$(grep -oE '"status": ?"[a-z_]+"' <<<"$run" | head -1 | grep -oE '[a-z_]+"$' | tr -d '"' || true)"
    co="$(grep -oE '"conclusion": ?"[a-z_]+"' <<<"$run" | head -1 | grep -oE '[a-z_]+"$' | tr -d '"' || true)"
    if [[ "$st" == "completed" ]]; then
      [[ "$co" == "success" ]] && { echo "Build grün."; break; }
      echo "Abbruch: Build ist fehlgeschlagen ($co)." >&2; exit 1
    fi
    echo "  Build: ${st:-noch nicht gestartet}"
    sleep 10
  done
  [[ "$st" == "completed" ]] || { echo "Abbruch: Build nach 15 Minuten nicht fertig." >&2; exit 1; }
else
  echo
  echo "Bitte auf GitHub unter «Actions» prüfen, ob «Build and Push Docker Image»"
  echo "für den letzten Commit grün (fertig) ist."
  read -r -p "Build fertig? Deploy starten? [j/N] " a
  [[ "$a" =~ ^[jJyY]$ ]] || { echo "Abgebrochen."; exit 1; }
fi

# --- Ausrollen -----------------------------------------------------------------
backup

say "Neues Image holen und Container neu starten"
ssh "$HOST" "cd $DIR && docker compose pull && docker compose up -d"

say "Warte auf Start (Migrationen laufen automatisch)"
sleep 10
ssh "$HOST" "docker logs --tail 20 $CONTAINER"

status
say "Fertig."
