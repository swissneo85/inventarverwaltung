"""
Druck-Agent der Inventarverwaltung (druck-agent.exe, Windows 64-bit).

Fühlt sich an wie ein Netzwerkdrucker: exe starten, im Inventar unter «Druckliste» zulassen, fertig.

- Server http://192.168.10.7:8080 ist eingebaut, der Drucker wird gesucht (erster Brother P-touch).
- Kopplung: eigenes Token pro PC, gilt erst nach «Zulassen» durch einen Admin (kopplung.py).
- Polling: Heartbeat → Auftrag holen → drucken → Ergebnis melden. Keine eingehenden Verbindungen.
- Tray-Symbol mit Status und Menü (tray.py), Autostart über die Aufgabenplanung (autostart.py).
- Die exe kopiert sich beim ersten Start nach %LOCALAPPDATA%\\InventarDruckAgent und startet
  von dort (so zeigt der Autostart nicht auf den Download-Ordner). Eine neuere exe starten = Update.

Aufruf (Entwicklung): python agent.py --vordergrund   (Log im Fenster, ohne Tray)
Weitere Optionen: --diagnose, --einmal, --autostart-entfernen, --selbsttest DATEI
"""

import argparse
import base64
import ctypes
import io
import json
import logging
import logging.handlers
import os
import shutil
import socket
import subprocess
import sys
import threading
import time
from pathlib import Path

import requests
from PIL import Image

import konfig as konfig_modul
from gemeinsam import DruckFehler, Druckerstatus, NichtBereit, rand_korrigieren, spooler_fehler_text
from kopplung import NichtGekoppelt, TokenSpeicher

VERSION = "2.0.2"
EXE_NAME = "druck-agent.exe"
GEFROREN = getattr(sys, "frozen", False)  # als exe (PyInstaller)
log = logging.getLogger("agent")


class KeinDrucker(Exception):
    """Kein Brother-P-touch-Drucker installiert (oder der eingestellte fehlt)."""


class EndgueltigAbgelehnt(Exception):
    """Server lehnt die Anfrage inhaltlich ab (404, 409, 422): nicht wiederholen."""


# ── Auftragsbuch ──────────────────────────────────────────────────────────

class Auftragsbuch:
    """
    Merkt sich, welche Aufträge dieser PC begonnen, gedruckt oder mit Fehler beendet hat.
    Gibt der Server einen Auftrag nochmals aus (z. B. nach Zeitüberschreitung, weil die Meldung
    nicht ankam), druckt der Agent ihn nicht ein zweites Mal. Ohne Pfad nur im Speicher (Tests).
    """

    BEGONNEN, GEDRUCKT, FEHLER = "begonnen", "gedruckt", "fehler"

    def __init__(self, pfad: Path = None, max_eintraege: int = 500):
        self.pfad = pfad
        self.max_eintraege = max_eintraege
        self.eintraege = {}
        if pfad and pfad.exists():
            try:
                self.eintraege = json.loads(pfad.read_text(encoding="utf-8"))
            except (OSError, ValueError) as e:
                log.warning("Auftragsbuch nicht lesbar (%s), beginne neu", e)

    def stand(self, auftrag_id):
        """(Stand, Meldung) oder (None, None)."""
        e = self.eintraege.get(str(auftrag_id))
        return (e["stand"], e.get("meldung")) if e else (None, None)

    def setzen(self, auftrag_id, stand: str, meldung: str = None) -> None:
        self.eintraege[str(auftrag_id)] = {"stand": stand, "meldung": meldung, "zeit": time.time()}
        self._speichern()

    def entfernen(self, auftrag_id) -> None:
        if self.eintraege.pop(str(auftrag_id), None):
            self._speichern()

    def _speichern(self) -> None:
        if len(self.eintraege) > self.max_eintraege:
            aelteste = sorted(self.eintraege, key=lambda k: self.eintraege[k]["zeit"])
            for k in aelteste[:len(self.eintraege) - self.max_eintraege]:
                del self.eintraege[k]
        if not self.pfad:
            return
        try:
            tmp = self.pfad.with_suffix(".tmp")
            tmp.write_text(json.dumps(self.eintraege), encoding="utf-8")
            os.replace(tmp, self.pfad)
        except OSError as e:
            log.warning("Auftragsbuch nicht gespeichert: %s", e)


# ── Server ────────────────────────────────────────────────────────────────

class Server:
    def __init__(self, url: str, name: str, timeout: float = 15):
        self.url = url.rstrip("/") + "/api/print-agent"
        self.name = name
        self.timeout = timeout
        self.sitzung = requests.Session()
        self.sitzung.headers.update({"Accept": "application/json", "User-Agent": f"inventar-druck-agent/{VERSION}"})

    def token_setzen(self, token: str) -> None:
        self.sitzung.headers["Authorization"] = f"Bearer {token}"

    def _post(self, pfad: str, daten: dict) -> requests.Response:
        antwort = self.sitzung.post(f"{self.url}/{pfad}", json=daten, timeout=self.timeout)
        if antwort.status_code in (401, 403, 429):
            try:
                inhalt = antwort.json()
            except ValueError:
                inhalt = {}
            meldung = inhalt.get("message") or antwort.text[:200]
            if inhalt.get("kopplung"):
                raise NichtGekoppelt(inhalt["kopplung"], meldung)
            # LAN-/Proxy-Prüfung oder zu viele Anfragen: Einstellung, nicht still weiter versuchen
            raise PermissionError(f"Server lehnt ab ({antwort.status_code}): {meldung}")
        if antwort.status_code in (404, 409, 422):
            try:
                meldung = antwort.json().get("message")
            except ValueError:
                meldung = None
            raise EndgueltigAbgelehnt(f"{antwort.status_code}: {meldung or antwort.text[:200]}")
        antwort.raise_for_status()
        return antwort

    def koppeln(self, token: str, drucker) -> str:
        daten = self._post("pair", {"token": token, "name": self.name, "drucker": drucker, "version": VERSION}).json()["data"]
        return daten["kopplung"]

    def heartbeat(self, bandbreite, status: Druckerstatus, drucker) -> dict:
        return self._post("heartbeat", {
            "name": self.name, "drucker": drucker, "bandbreite": bandbreite,
            "druckerstatus": status.text[:255], "version": VERSION,
        }).json()["data"]

    def abholen(self, bandbreite):
        antwort = self._post("jobs/claim", {"bandbreite": bandbreite} if bandbreite else {})
        return None if antwort.status_code == 204 else antwort.json()["data"]["auftrag"]

    def melden(self, auftrag_id: int, status: str, meldung: str = None) -> None:
        self._post(f"jobs/{auftrag_id}/result", {"status": status, "meldung": (meldung or "")[:2000] or None})

    def teststreifen(self) -> str:
        return self._post("test", {}).json()["message"]


# ── Agent ─────────────────────────────────────────────────────────────────

class Agent:
    """
    Zustände (für das Tray-Symbol): start, nicht_gekoppelt, bereit, druckt, fehler.
    weg_fabrik() liefert den Druckweg oder wirft KeinDrucker; sie wird erneut versucht,
    bis ein Drucker da ist (z. B. später eingesteckt).
    """

    def __init__(self, konfig, server: Server, speicher: TokenSpeicher, weg_fabrik, buch: Auftragsbuch = None):
        self.konfig = konfig
        self.server = server
        self.speicher = speicher
        self.weg_fabrik = weg_fabrik
        self.buch = buch or Auftragsbuch()
        self.weg = None
        self.intervall = konfig.getfloat("agent", "intervall_s", fallback=4)
        self.sammeln_s = konfig.getfloat("agent", "sammeln_s", fallback=0)
        band = konfig.get("drucker", "bandbreite", fallback="auto").strip().lower()
        self.band_fest = int(band) if band.isdigit() else None
        self.korrektur_erstes = konfig.getfloat("drucker", "rand_korrektur_erstes_mm", fallback=0)
        self.korrektur_alle = konfig.getfloat("drucker", "rand_korrektur_mm", fallback=0)
        self.offene_meldungen = []  # Ergebnisse, die der Server nicht angenommen hat
        self.kopplung = None  # wartet | zugelassen | abgelehnt
        self.band_server = None  # eingelegtes Band laut Server (Treiber oder Web-App)
        self.zustand, self.zustand_text = "start", "startet …"
        self.bei_zustand = None
        self._stopp = threading.Event()

    # ── Zustand ───────────────────────────────────────────────────────────
    def _setzen(self, zustand: str, text: str) -> None:
        if (zustand, text) == (self.zustand, self.zustand_text):
            return
        self.zustand, self.zustand_text = zustand, text
        log.info("Zustand: %s", text)
        if self.bei_zustand:
            try:
                self.bei_zustand(zustand, text)
            except Exception:
                log.debug("Tray nicht aktualisiert", exc_info=True)

    @property
    def drucker_name(self):
        return getattr(self.weg, "drucker", None)

    # ── Schleife ──────────────────────────────────────────────────────────
    def laufen(self, einmal: bool = False) -> None:
        log.info("Druck-Agent %s, Server %s, PC «%s»", VERSION, self.server.url, self.server.name)
        pause = self.intervall
        while not self._stopp.is_set():
            try:
                if not self.koppeln():
                    pause = 60 if self.kopplung == "abgelehnt" else 5
                else:
                    gedruckt = self.durchgang()
                    pause = self.intervall
                    if gedruckt and not einmal:
                        continue  # gleich nach dem nächsten Auftrag fragen
            except NichtGekoppelt as e:
                if e.kopplung == "unbekannt":
                    # Im Inventar entfernt: neues Token, neue Anfrage
                    log.warning("Server kennt diesen Agent nicht mehr, koppele neu.")
                    self.speicher.loeschen()
                self.kopplung = None if e.kopplung == "unbekannt" else e.kopplung
                pause = 2
            except PermissionError as e:
                self._setzen("fehler", str(e))
                pause = 60
            except requests.RequestException as e:
                self._setzen("fehler", f"Inventar-Server nicht erreichbar ({self.server.url})")
                log.debug("Netzwerkfehler: %s", e)
                pause = min(60, max(pause, self.intervall) * 2)
            except Exception as e:
                log.exception("Unerwarteter Fehler")
                self._setzen("fehler", f"Fehler: {e}")
                pause = 30
            if einmal:
                return
            self._stopp.wait(pause)

    def stoppen(self) -> None:
        self._stopp.set()

    def koppeln(self) -> bool:
        """True, wenn zugelassen. Sonst Kopplungsanfrage senden bzw. Stand abfragen."""
        if self.kopplung == "zugelassen":
            return True
        token = self.speicher.holen_oder_erzeugen()
        self.server.token_setzen(token)
        self._drucker_suchen()
        self.kopplung = self.server.koppeln(token, self.drucker_name)
        if self.kopplung == "zugelassen":
            log.info("Zugelassen.")
            return True
        if self.kopplung == "abgelehnt":
            self._setzen("nicht_gekoppelt", "Abgelehnt – im Inventar unter Druckliste zulassen oder «Neu koppeln»")
        else:
            self._setzen("nicht_gekoppelt", "Wartet auf Zulassung im Inventar (Druckliste)")
        return False

    def neu_koppeln(self) -> None:
        self.speicher.loeschen()
        self.kopplung = None

    def _drucker_suchen(self) -> None:
        if self.weg is None:
            try:
                self.weg = self.weg_fabrik()
                log.info("Drucker: «%s» über %s", self.weg.drucker, self.weg.name)
            except KeinDrucker as e:
                log.debug("%s", e)
            except Exception as e:
                # z. B. Spooler aus (1722): Koppeln und Heartbeat sollen trotzdem gehen
                log.warning("Drucker nicht gefunden: %s", spooler_fehler_text(e))

    def durchgang(self) -> bool:
        """Ein Durchgang. True, wenn ein Auftrag bearbeitet wurde."""
        self.meldungen_nachholen()
        self._drucker_suchen()

        if self.weg is None:
            status = Druckerstatus(False, None, "kein Brother-P-touch-Drucker gefunden")
        else:
            status = self.weg.status()
        band = self.band_fest or status.bandbreite
        antwort = self.server.heartbeat(band, status, self.drucker_name)
        self.band_server = antwort.get("bandbreite")

        if not status.bereit:
            self._setzen("fehler", f"Drucker: {status.text}")
            return False
        if not (band or self.band_server):
            # Ohne bekanntes Band nichts holen: sonst landet ein 24-mm-Auftrag auf 12-mm-Band
            self._setzen("nicht_gekoppelt", "Band unbekannt – im Inventar unter Druckliste das eingelegte Band wählen")
            return False
        self._setzen("bereit", f"Bereit · {self.drucker_name} · {band or self.band_server}-mm-Band")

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

    def schon_bearbeitet(self, auftraege: list) -> list:
        """
        Aufträge, die dieser PC schon gedruckt oder begonnen hat, nicht nochmals drucken, sondern
        das frühere Ergebnis melden. Gibt die übrigen zurück.
        """
        offen = []
        for a in auftraege:
            stand, meldung = self.buch.stand(a["id"])
            if stand == Auftragsbuch.GEDRUCKT:
                log.warning("Auftrag #%s ist auf diesem PC schon gedruckt, wird nicht nochmals gedruckt", a["id"])
                self.melden(a["id"], "done")
            elif stand in (Auftragsbuch.BEGONNEN, Auftragsbuch.FEHLER):
                meldung = meldung or ("Druck wurde schon einmal begonnen und nicht abgeschlossen (Agent oder PC "
                                      "unterbrochen). Nicht wiederholt: bitte Etiketten prüfen und bei Bedarf neu drucken.")
                log.warning("Auftrag #%s wurde schon einmal begonnen, wird nicht wiederholt", a["id"])
                self.melden(a["id"], "failed", meldung)
            else:
                offen.append(a)
        return offen

    def drucken(self, auftraege: list) -> None:
        auftraege = self.schon_bearbeitet(auftraege)
        if not auftraege:
            return
        ids = [a["id"] for a in auftraege]
        nummern = ", ".join(f"#{i}" for i in ids)
        begonnen = False
        try:
            bilder, kennungen = [], []
            for a in auftraege:
                for e in sorted(a["etiketten"], key=lambda e: e["position"]):
                    bilder.append(Image.open(io.BytesIO(base64.b64decode(e["png_base64"]))).convert("1"))
                    kennungen.append(f"#{a['id']}/{e['position']} {e.get('kennung', '')}".strip())
            einzeln = any(a.get("schnitt") == "einzeln" for a in auftraege)
            bilder = [
                rand_korrigieren(b, self.korrektur_alle + (self.korrektur_erstes if i == 0 or einzeln else 0))
                for i, b in enumerate(bilder)
            ]
            streifen = {**auftraege[0], "schnitt": "einzeln" if einzeln else "kette", "kennungen": kennungen}

            self._setzen("druckt", f"Druckt Auftrag {nummern} ({len(bilder)} Etiketten)")
            log.info("Auftrag %s: %d Etiketten über %s", nummern, len(bilder), self.weg.name)
            for i in ids:
                self.buch.setzen(i, Auftragsbuch.BEGONNEN)
            begonnen = True
            start = time.monotonic()
            self.weg.drucken(streifen, bilder)
            log.info("Auftrag %s fertig in %.1f s", nummern, time.monotonic() - start)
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

        for i in ids:
            if ergebnis[0] == "done":
                self.buch.setzen(i, Auftragsbuch.GEDRUCKT)
            elif ergebnis[0] == "zurueck":
                self.buch.entfernen(i)  # nichts gedruckt: darf später nochmals
            elif begonnen:
                self.buch.setzen(i, Auftragsbuch.FEHLER, ergebnis[1])

        if ergebnis[0] == "done":
            self._setzen("bereit", f"Bereit · {self.drucker_name} · zuletzt Auftrag {nummern} gedruckt")
        else:
            self._setzen("fehler", f"Auftrag {nummern}: {ergebnis[1]}")
        for auftrag_id in ids:
            self.melden(auftrag_id, *ergebnis)

    def abbrechen(self) -> None:
        """Tray → Druck abbrechen. Blockiert nicht: Der Druckweg bricht beim nächsten Schritt ab."""
        log.warning("Abbrechen angefordert")
        if self.weg is not None and hasattr(self.weg, "abbrechen"):
            try:
                self.weg.abbrechen()
            except Exception as e:
                log.warning("Abbrechen nicht möglich: %s", e)

    def melden(self, auftrag_id: int, status: str, meldung=None) -> None:
        try:
            self.server.melden(auftrag_id, status, meldung)
        except EndgueltigAbgelehnt as e:
            # z. B. 409: Auftrag schon anders erledigt. Nicht endlos wiederholen.
            log.warning("Ergebnis «%s» für #%s vom Server abgelehnt (%s), wird nicht wiederholt", status, auftrag_id, e)
        except requests.RequestException as e:
            log.warning("Ergebnis für #%s nicht gemeldet (%s), versuche es später nochmals", auftrag_id, e)
            self.offene_meldungen.append((auftrag_id, status, meldung))

    def meldungen_nachholen(self) -> None:
        offen, self.offene_meldungen = self.offene_meldungen, []
        for meldung in offen:
            self.melden(*meldung)

    def teststreifen(self) -> str:
        return self.server.teststreifen()


# ── Druckweg ──────────────────────────────────────────────────────────────

def weg_fabrik(konfig):
    """Druckweg für den eingestellten oder gefundenen Drucker. Standard raster (direkt), sonst gdi oder bpac."""
    def erzeugen():
        import drucker_suche

        weg = konfig.get("drucker", "druckweg").strip().lower()
        name = konfig.get("drucker", "name").strip()
        try:
            installiert = drucker_suche.alle()
        except Exception as e:
            # Spooler aus: Raster geht direkt über USB trotzdem, die anderen Wege nicht
            if weg != "raster":
                raise KeinDrucker(spooler_fehler_text(e)) from e
            log.warning("Druckerliste nicht lesbar (%s), drucke direkt über USB", spooler_fehler_text(e))
            installiert = None

        if installiert is not None:
            name = name or drucker_suche.waehlen(installiert)
            if weg != "raster":
                if not name:
                    raise KeinDrucker("Kein Brother-P-touch-Drucker in der Windows-Druckerliste.")
                if name not in [n for n, _ in installiert]:
                    raise KeinDrucker(f"Drucker «{name}» ist nicht installiert.")
        if name:
            konfig.set("drucker", "name", name)

        if weg == "raster":
            # Direkt über USB: braucht weder Spooler noch Treiber-Einstellungen (Name nur für die Anzeige)
            from druckweg_raster import RasterDruckweg
            return RasterDruckweg(konfig, name or None)
        if weg == "bpac":
            try:
                from druckweg_bpac import BpacDruckweg
                return BpacDruckweg(konfig)
            except (SystemExit, Exception) as e:
                log.warning("b-PAC nicht verwendbar (%s), drucke über den Windows-Treiber.", e)
        from druckweg_gdi import GdiDruckweg
        return GdiDruckweg(konfig)
    return erzeugen


# ── Windows-Hilfen ────────────────────────────────────────────────────────

def nachricht(text: str, titel: str = "Druck-Agent", frage: bool = False) -> bool:
    """Meldungsfenster. frage=True: Ja/Nein, gibt True bei Ja zurück."""
    MB_YESNO, MB_ICONINFORMATION, MB_SETFOREGROUND, IDYES = 0x4, 0x40, 0x10000, 6
    flags = MB_ICONINFORMATION | MB_SETFOREGROUND | (MB_YESNO if frage else 0)
    return ctypes.windll.user32.MessageBoxW(None, text, titel, flags) == IDYES


def druckeinstellungen_oeffnen(drucker) -> None:
    if drucker:
        subprocess.Popen(["rundll32", "printui.dll,PrintUIEntry", "/e", "/n", drucker])
    else:
        os.startfile("ms-settings:printers")


def nur_eine_instanz() -> bool:
    ctypes.windll.kernel32.CreateMutexW(None, False, "Local\\InventarDruckAgent")
    return ctypes.windll.kernel32.GetLastError() != 183  # ERROR_ALREADY_EXISTS


def installieren_und_starten(args) -> None:
    """
    Läuft die exe nicht aus dem Datenordner (z. B. aus «Downloads»): dorthin kopieren und von
    dort starten. Läuft dort schon ein Agent, ist die Datei gesperrt → Hinweis.
    """
    ziel = konfig_modul.DATEN / EXE_NAME
    quelle = Path(sys.executable)
    if quelle.resolve() == ziel.resolve():
        return
    konfig_modul.DATEN.mkdir(parents=True, exist_ok=True)
    try:
        shutil.copy2(quelle, ziel)
    except PermissionError:
        nachricht("Der Druck-Agent läuft schon (Symbol unten rechts in der Taskleiste).\n\n"
                  "Zum Aktualisieren dort «Beenden» wählen und diese Datei nochmals starten.")
        sys.exit(0)
    umgebung = {**os.environ, "PYINSTALLER_RESET_ENVIRONMENT": "1"}  # eigener Entpack-Ordner
    subprocess.Popen([str(ziel), *args], cwd=str(ziel.parent), env=umgebung,
                     creationflags=subprocess.DETACHED_PROCESS | subprocess.CREATE_NEW_PROCESS_GROUP)
    sys.exit(0)


def erster_start_hinweis(drucker_finden) -> None:
    """Einmal pro PC: Hinweis aufs Zulassen im Inventar."""
    merker = konfig_modul.DATEN / "hinweis-gezeigt"
    if merker.exists():
        return
    merker.touch()
    try:
        drucker = drucker_finden()
    except Exception:
        drucker = None
    text = (
        "Der Druck-Agent hat sich beim Inventar gemeldet.\n\n"
        "1. Im Inventar unter «Druckliste» den neuen Drucker zulassen (Admin).\n\n"
        "2. Dort das eingelegte Band wählen und über das Tray-Symbol einen Teststreifen drucken.\n\n"
        "Halbschnitt und Abschneiden steuert der Agent selbst, die Einstellungen im Brother-Treiber "
        "spielen dafür keine Rolle.\n\n"
        + (f"Gefundener Drucker: {drucker}" if drucker else
           "Achtung: Kein Brother-P-touch-Drucker gefunden. Bitte Drucker anschliessen und Treiber installieren.")
    )
    nachricht(text, "Druck-Agent – erster Start")


# ── Start ─────────────────────────────────────────────────────────────────

def logging_einrichten(konfig, konsole: bool) -> Path:
    datei = konfig_modul.DATEN / "agent.log"
    datei.parent.mkdir(parents=True, exist_ok=True)
    stufe = logging.DEBUG if konfig.getboolean("agent", "debug", fallback=False) else logging.INFO
    format_ = logging.Formatter("%(asctime)s %(levelname)-7s %(name)s: %(message)s", "%Y-%m-%d %H:%M:%S")
    handler = [logging.handlers.RotatingFileHandler(datei, maxBytes=1_000_000, backupCount=3, encoding="utf-8")]
    if konsole and sys.stdout:
        handler.append(logging.StreamHandler(sys.stdout))
    for h in handler:
        h.setFormatter(format_)
    logging.basicConfig(level=stufe, handlers=handler, force=True)
    logging.getLogger("urllib3").setLevel(logging.WARNING)
    logging.getLogger("PIL").setLevel(logging.WARNING)
    return datei


def selbsttest(pfad: str) -> None:
    """Für CI: Lassen sich alle Module in der exe laden?"""
    import pystray  # noqa: F401
    import pythoncom  # noqa: F401
    import win32com.client  # noqa: F401
    import win32crypt  # noqa: F401
    import win32print  # noqa: F401

    import autostart  # noqa: F401
    import drucker_suche
    import druckweg_bpac  # noqa: F401
    import druckweg_gdi  # noqa: F401
    import druckweg_raster  # noqa: F401
    import tray  # noqa: F401
    import usb_drucker

    usb_drucker.geraete()  # SetupAPI-Aufrufe laufen
    drucker = drucker_suche.alle()
    Path(pfad).write_text(f"ok {VERSION}, {len(drucker)} Drucker\n", encoding="utf-8")


def diagnose(konfig) -> None:
    import drucker_suche

    zeilen = [f"Druck-Agent {VERSION}, Python {sys.version.split()[0]} ({ctypes.sizeof(ctypes.c_void_p) * 8}-bit)",
              f"Datenordner: {konfig_modul.DATEN}", f"Server: {konfig.get('server', 'url')}", "", "Installierte Drucker:"]
    try:
        for name, treiber in drucker_suche.alle():
            zeilen.append(f"  {'*' if drucker_suche.ist_ptouch(name, treiber) else ' '} {name} (Treiber {treiber})")
    except Exception as e:
        zeilen.append(f"  nicht lesbar: {spooler_fehler_text(e)}")
    try:
        weg = weg_fabrik(konfig)()
        zeilen += ["", f"Druckweg: {weg.name}, Drucker «{weg.drucker}»", *weg.diagnose()]
    except Exception as e:
        zeilen.append(f"Druckweg: FEHLER {e}")
    try:
        r = requests.get(konfig.get("server", "url").rstrip("/") + "/api/version", timeout=10)
        zeilen.append(f"Server erreichbar: {r.status_code} {r.text[:100]}")
    except Exception as e:
        zeilen.append(f"Server: FEHLER {e}")

    datei = konfig_modul.DATEN / "diagnose.txt"
    datei.write_text("\n".join(zeilen) + "\n", encoding="utf-8")
    if sys.stdout:
        print("\n".join(zeilen))
    if GEFROREN:
        os.startfile(datei)


def main() -> None:
    parser = argparse.ArgumentParser(description="Druck-Agent der Inventarverwaltung")
    parser.add_argument("--vordergrund", action="store_true", help="ohne Tray, Log im Fenster (Entwicklung)")
    parser.add_argument("--einmal", action="store_true", help="nur ein Durchgang")
    parser.add_argument("--diagnose", action="store_true", help="Drucker und Server prüfen, nichts drucken")
    parser.add_argument("--autostart-entfernen", action="store_true", help="Autostart entfernen und beenden")
    parser.add_argument("--selbsttest", metavar="DATEI", help=argparse.SUPPRESS)
    parser.add_argument("--version", action="version", version=VERSION)
    args = parser.parse_args()

    if args.selbsttest:
        selbsttest(args.selbsttest)
        return
    if args.autostart_entfernen:
        import autostart
        autostart.entfernen()
        return
    if GEFROREN and not args.diagnose:
        installieren_und_starten(sys.argv[1:])

    konfig_modul.vorlage_anlegen()
    konfig = konfig_modul.laden()
    logdatei = logging_einrichten(konfig, args.vordergrund or args.diagnose)

    if args.diagnose:
        diagnose(konfig)
        return

    if not nur_eine_instanz():
        log.info("Agent läuft schon, beende diese Instanz.")
        return

    if GEFROREN and konfig.getboolean("agent", "autostart", fallback=True):
        import autostart
        try:
            log.info("Autostart: %s", autostart.einrichten(Path(sys.executable)))
        except Exception:
            log.exception("Autostart nicht eingerichtet")

    name = konfig.get("agent", "name").strip() or socket.gethostname()
    server = Server(konfig.get("server", "url"), name, konfig.getfloat("server", "timeout_s"))
    agent = Agent(konfig, server, TokenSpeicher(konfig_modul.DATEN / "token.dat"), weg_fabrik(konfig),
                  Auftragsbuch(konfig_modul.DATEN / "auftraege.json"))

    import drucker_suche
    finden = lambda: konfig.get("drucker", "name").strip() or drucker_suche.finden()  # noqa: E731
    threading.Thread(target=erster_start_hinweis, args=(finden,), daemon=True).start()

    if args.vordergrund or args.einmal:
        agent.laufen(einmal=args.einmal)
        return

    from tray import Tray
    Tray(agent, logdatei, konfig_modul.INI, lambda: druckeinstellungen_oeffnen(agent.drucker_name or finden())).laufen(agent.laufen)


if __name__ == "__main__":
    main()
