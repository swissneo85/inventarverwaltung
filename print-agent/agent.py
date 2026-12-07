"""
Druck-Agent der Inventarverwaltung (Windows, Python 3.12 64-bit).

Holt Etikettenaufträge vom Inventar-Server ab und druckt sie auf dem Brother PT-P710BT.
Ablauf in einer Schleife: Heartbeat → Auftrag holen → drucken → Ergebnis melden.
Es gibt keine eingehenden Verbindungen: Der Agent fragt alle paar Sekunden nach.

Aufruf:
  python agent.py --vordergrund      mit Logausgabe im Fenster (zum Testen)
  python agent.py --diagnose         Drucker, Band und Seitengrösse prüfen, nichts drucken
  python agent.py --einmal           ein Durchgang, dann Ende
  pythonw agent.py                   ohne Fenster (Aufgabenplanung), Log nur in die Datei
"""

import argparse
import base64
import configparser
import ctypes
import io
import logging
import logging.handlers
import os
import socket
import sys
import time
from pathlib import Path

import requests
from PIL import Image

from gemeinsam import DruckFehler, NichtBereit, rand_korrigieren

VERSION = "1.0.0"
HIER = Path(__file__).resolve().parent
log = logging.getLogger("agent")


# ── Konfiguration ─────────────────────────────────────────────────────────

def konfig_laden(pfad: Path) -> configparser.ConfigParser:
    if not pfad.exists():
        raise SystemExit(f"Konfiguration fehlt: {pfad}\nVorlage kopieren: copy config.example.ini config.ini")
    konfig = configparser.ConfigParser(interpolation=None)
    konfig.read(pfad, encoding="utf-8")
    for abschnitt, schluessel in (("server", "url"), ("server", "token"), ("drucker", "name")):
        if not konfig.get(abschnitt, schluessel, fallback="").strip():
            raise SystemExit(f"In {pfad} fehlt [{abschnitt}] {schluessel}")
    return konfig


def logging_einrichten(konfig, vordergrund: bool) -> None:
    datei = Path(konfig.get("agent", "logdatei", fallback="agent.log"))
    if not datei.is_absolute():
        datei = HIER / datei
    stufe = logging.DEBUG if konfig.getboolean("agent", "debug", fallback=False) else logging.INFO

    format_ = logging.Formatter("%(asctime)s %(levelname)-7s %(name)s: %(message)s", "%Y-%m-%d %H:%M:%S")
    handler = [logging.handlers.RotatingFileHandler(datei, maxBytes=1_000_000, backupCount=3, encoding="utf-8")]
    if vordergrund and sys.stdout:
        handler.append(logging.StreamHandler(sys.stdout))
    for h in handler:
        h.setFormatter(format_)
    logging.basicConfig(level=stufe, handlers=handler, force=True)
    logging.getLogger("urllib3").setLevel(logging.WARNING)


def nur_eine_instanz() -> None:
    """Zweiter Start (z. B. Aufgabenplanung und Hand) beendet sich sofort."""
    ctypes.windll.kernel32.CreateMutexW(None, False, "Local\\InventarDruckAgent")
    if ctypes.windll.kernel32.GetLastError() == 183:  # ERROR_ALREADY_EXISTS
        log.info("Agent läuft schon, beende diese Instanz.")
        raise SystemExit(0)


def druckweg_laden(konfig):
    weg = konfig.get("drucker", "druckweg", fallback="bpac").strip().lower()
    if weg == "bpac":
        from druckweg_bpac import BpacDruckweg
        return BpacDruckweg(konfig)
    if weg in ("gdi", "win32", "pywin32"):
        from druckweg_gdi import GdiDruckweg
        return GdiDruckweg(konfig)
    raise SystemExit(f"Unbekannter druckweg «{weg}» (bpac oder gdi)")


# ── Server ────────────────────────────────────────────────────────────────

class Server:
    def __init__(self, konfig):
        self.url = konfig.get("server", "url").rstrip("/") + "/api/print-agent"
        self.timeout = konfig.getfloat("server", "timeout_s", fallback=15)
        self.name = konfig.get("agent", "name", fallback="").strip() or socket.gethostname()
        self.sitzung = requests.Session()
        self.sitzung.headers.update({
            "Authorization": f"Bearer {konfig.get('server', 'token').strip()}",
            "Accept": "application/json",
            "User-Agent": f"inventar-druck-agent/{VERSION}",
        })

    def _post(self, pfad: str, daten: dict) -> requests.Response:
        antwort = self.sitzung.post(f"{self.url}/{pfad}", json={"name": self.name, **daten}, timeout=self.timeout)
        if antwort.status_code in (401, 403, 503):
            # Konfigurationsfehler: deutlich melden, nicht still weiter versuchen
            raise PermissionError(f"Server lehnt ab ({antwort.status_code}): {antwort.text[:200]}")
        antwort.raise_for_status()
        return antwort

    def heartbeat(self, bandbreite, druckerstatus: str) -> dict:
        return self._post("heartbeat", {
            "bandbreite": bandbreite, "druckerstatus": druckerstatus[:255], "version": VERSION,
        }).json()["data"]

    def abholen(self, bandbreite):
        antwort = self._post("jobs/claim", {"bandbreite": bandbreite} if bandbreite else {})
        return None if antwort.status_code == 204 else antwort.json()["data"]["auftrag"]

    def melden(self, auftrag_id: int, status: str, meldung: str = None) -> None:
        self._post(f"jobs/{auftrag_id}/result", {"status": status, "meldung": (meldung or "")[:2000] or None})


# ── Agent ─────────────────────────────────────────────────────────────────

class Agent:
    def __init__(self, konfig):
        self.konfig = konfig
        self.server = Server(konfig)
        self.weg = druckweg_laden(konfig)
        self.intervall = konfig.getfloat("agent", "intervall_s", fallback=4)
        self.sammeln_s = konfig.getfloat("agent", "sammeln_s", fallback=0)
        band = konfig.get("drucker", "bandbreite", fallback="auto").strip().lower()
        self.band_fest = int(band) if band.isdigit() else None
        self.korrektur_erstes = konfig.getfloat("drucker", "rand_korrektur_erstes_mm", fallback=0)
        self.korrektur_alle = konfig.getfloat("drucker", "rand_korrektur_mm", fallback=0)
        # Ergebnisse, die der Server nicht angenommen hat (Netzwerk weg): später nochmals
        self.offene_meldungen = []

    def laufen(self, einmal: bool = False) -> None:
        log.info("Druck-Agent %s gestartet: %s, Druckweg %s, Drucker «%s»",
                 VERSION, self.server.url, self.weg.name, self.konfig.get("drucker", "name"))
        pause = self.intervall
        while True:
            try:
                gedruckt = self.durchgang()
                pause = self.intervall
                if gedruckt and not einmal:
                    continue  # gleich nach dem nächsten Auftrag fragen
            except PermissionError as e:
                log.error("%s — Token und Server-URL in config.ini prüfen.", e)
                pause = 60
            except requests.RequestException as e:
                log.warning("Server nicht erreichbar: %s", e)
                pause = min(60, pause * 2)  # sanft zurückhalten, solange der Server weg ist
            except Exception:
                log.exception("Unerwarteter Fehler")
                pause = 30
            if einmal:
                return
            time.sleep(pause)

    def durchgang(self) -> bool:
        """Ein Durchgang. True, wenn ein Auftrag bearbeitet wurde."""
        self.meldungen_nachholen()

        status = self.weg.status()
        band = self.band_fest or status.bandbreite
        self.server.heartbeat(band, status.text)
        if not status.bereit:
            log.debug("Drucker nicht bereit: %s", status.text)
            return False

        auftrag = self.server.abholen(band)
        if not auftrag:
            return False

        auftraege = [auftrag] + self.weitere_sammeln(auftrag, band)
        self.drucken(auftraege)
        return True

    def weitere_sammeln(self, erster: dict, band) -> list:
        """Optional: Aufträge, die in den nächsten Sekunden kommen, auf denselben Streifen."""
        if self.sammeln_s <= 0:
            return []
        weitere = []
        ende = time.monotonic() + self.sammeln_s
        while time.monotonic() < ende:
            time.sleep(1)
            neu = self.server.abholen(band or erster["bandbreite"])
            if neu:
                weitere.append(neu)
                ende = time.monotonic() + self.sammeln_s
        return weitere

    def drucken(self, auftraege: list) -> None:
        ids = [a["id"] for a in auftraege]
        try:
            bilder = []
            for a in auftraege:
                for e in sorted(a["etiketten"], key=lambda e: e["position"]):
                    bilder.append(Image.open(io.BytesIO(base64.b64decode(e["png_base64"]))).convert("1"))
            einzeln = any(a.get("schnitt") == "einzeln" for a in auftraege)
            bilder = [
                rand_korrigieren(b, self.korrektur_alle + (self.korrektur_erstes if i == 0 or einzeln else 0))
                for i, b in enumerate(bilder)
            ]
            streifen = {**auftraege[0], "schnitt": "einzeln" if einzeln else "kette"}

            log.info("Drucke Auftrag %s: %d Etiketten auf %s mm", ", ".join(f"#{i}" for i in ids),
                     len(bilder), streifen["bandbreite"])
            start = time.monotonic()
            self.weg.drucken(streifen, bilder)
            log.info("Fertig in %.1f s", time.monotonic() - start)
            ergebnis = ("done", None)
        except NichtBereit as e:
            log.warning("Nicht gedruckt, zurück in die Warteschlange: %s", e)
            ergebnis = ("zurueck", str(e))
        except DruckFehler as e:
            log.error("Druckfehler: %s", e)
            ergebnis = ("failed", str(e))
        except Exception as e:
            log.exception("Unerwarteter Fehler beim Drucken")
            ergebnis = ("failed", f"{type(e).__name__}: {e}")

        for auftrag_id in ids:
            self.melden(auftrag_id, *ergebnis)

    def melden(self, auftrag_id: int, status: str, meldung=None) -> None:
        try:
            self.server.melden(auftrag_id, status, meldung)
        except requests.RequestException as e:
            log.warning("Ergebnis für #%s nicht gemeldet (%s), versuche es später nochmals", auftrag_id, e)
            self.offene_meldungen.append((auftrag_id, status, meldung))

    def meldungen_nachholen(self) -> None:
        offen, self.offene_meldungen = self.offene_meldungen, []
        for meldung in offen:
            self.melden(*meldung)


# ── Start ─────────────────────────────────────────────────────────────────

def main() -> None:
    parser = argparse.ArgumentParser(description="Druck-Agent der Inventarverwaltung")
    parser.add_argument("--konfig", default=str(HIER / "config.ini"), help="Pfad zur config.ini")
    parser.add_argument("--vordergrund", action="store_true", help="Log auch im Fenster ausgeben")
    parser.add_argument("--einmal", action="store_true", help="nur ein Durchgang")
    parser.add_argument("--diagnose", action="store_true", help="Drucker prüfen, nichts drucken")
    args = parser.parse_args()

    os.chdir(HIER)
    konfig = konfig_laden(Path(args.konfig))
    logging_einrichten(konfig, args.vordergrund or args.diagnose)

    if args.diagnose:
        weg = druckweg_laden(konfig)
        print(f"Druck-Agent {VERSION}, Python {sys.version.split()[0]} ({ctypes.sizeof(ctypes.c_void_p) * 8}-bit)")
        print(f"Druckweg: {weg.name}")
        for zeile in weg.diagnose():
            print(zeile)
        status = weg.status()
        print(f"Status: bereit={status.bereit}, Band={status.bandbreite}, {status.text}")
        try:
            print(f"Server: {Server(konfig).heartbeat(status.bandbreite, status.text)}")
        except Exception as e:
            print(f"Server: FEHLER {e}")
        return

    nur_eine_instanz()
    Agent(konfig).laufen(einmal=args.einmal)


if __name__ == "__main__":
    main()
