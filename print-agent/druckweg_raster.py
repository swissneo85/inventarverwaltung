"""
Druckweg «raster» (Standard): Brother-Rasterbefehle direkt über USB an den Drucker.

Seit Agent 2.0.2 am Windows-Spooler vorbei (usb_drucker.py): Als RAW-Auftrag über die
Warteschlange brachte der Auftrag den Spooler zum Absturz, und Windows druckte ihn nach jedem
Neustart nochmals. Über USB gibt es keine Warteschlange, die etwas wiederholen könnte, und der
Drucker meldet selbst, wann ein Etikett fertig ist.

So steuert der Agent selbst, was der Treiber (PT-P710BT) nicht anbietet:
- Halbschnitt zwischen den Etiketten, Vollschnitt nach dem letzten
- kein Kettendruck: Das letzte Etikett wird ausgeworfen und abgeschnitten
- exakte Länge: jede Rasterzeile ist eine Pixelspalte des PNGs vom Server (180 dpi)
Die Einstellungen im Brother-Treiber spielen keine Rolle.

Befehle laut Brother «Software Developer's Manual – Raster Command Reference
PT-E550W/PT-P750W/PT-P710BT»:
  Invalidate (100 × 00), Initialize (ESC @), Rastermodus (ESC i a 01), pro Etikett:
  Druckinformation (ESC i z), Modus (ESC i M: Auto-Schnitt), Schnitt alle n (ESC i A),
  erweiterter Modus (ESC i K: Halbschnitt, kein Kettendruck), Rand (ESC i d),
  Kompression TIFF (M 02), Rasterzeilen (G … bzw. Z für leer),
  Drucken (0C = weiteres Etikett folgt, 1A = letztes Etikett mit Auswurf).

Druckkopf 128 Punkte; bedruckbarer Bereich je Band mittig: 12 mm 70 Punkte ab Punkt 29,
18 mm 112 ab 8, 24 mm 128 ab 0 (gleiche Höhen, in denen der Server rendert).
"""

import logging
import struct
import threading
import time

from gemeinsam import DruckFehler, Druckerstatus, NichtBereit, mm_zu_px, px_zu_mm

log = logging.getLogger("agent.raster")

KOPF_PUNKTE = 128
ZEILE_BYTES = KOPF_PUNKTE // 8
# Band (mm) → (erster Punkt, bedruckbare Punkte)
BEREICH = {
    3: (52, 24), 4: (52, 24),  # 3,5 mm
    6: (48, 32),
    9: (39, 50),
    12: (29, 70),
    18: (8, 112),
    24: (0, 128),
}

# ESC i M: Bit 6 = Auto-Schnitt
MODUS_AUTO_SCHNITT = 0x40
# ESC i K: Bit 2 = Halbschnitt, Bit 3 = kein Kettendruck (letztes Etikett auswerfen und schneiden)
K_HALBSCHNITT = 0x04
K_KEIN_KETTENDRUCK = 0x08

# ESC i z n1: gültige Felder (Bit 7 = Wiederherstellung, Bit 2 = Bandbreite prüfen)
PI_GUELTIG = 0x80 | 0x04

KOPF = b"\x00" * 100 + b"\x1b@" + b"\x1bia\x01"  # Invalidate, Initialize, Rastermodus
RUECKSETZEN = b"\x00" * 100 + b"\x1b@"


class Abgebrochen(DruckFehler):
    """Am PC abgebrochen (Tray → Druck abbrechen). Wird als «failed» gemeldet, nie wiederholt."""


def rasterzeilen(bild, band: int, drehen: bool = False, spiegeln: bool = False) -> list:
    """PNG (Breite = Länge, Höhe = bedruckbare Höhe) → eine 16-Byte-Zeile pro Pixelspalte."""
    if band not in BEREICH:
        raise DruckFehler(f"{band}-mm-Band wird im Rastermodus nicht unterstützt.")
    erster, punkte = BEREICH[band]
    bild = bild.convert("1")
    if bild.height > punkte:
        raise DruckFehler(f"Etikett ist {bild.height} Punkte hoch, auf {band} mm passen {punkte}.")
    if drehen:
        bild = bild.rotate(180)
    if spiegeln:
        bild = bild.transpose(1)  # FLIP_TOP_BOTTOM
    versatz = erster + (punkte - bild.height) // 2

    px = bild.load()
    zeilen = []
    for x in range(bild.width):
        zeile = bytearray(ZEILE_BYTES)
        for y in range(bild.height):
            if px[x, y] == 0:  # schwarz
                p = versatz + y
                zeile[p // 8] |= 0x80 >> (p % 8)
        zeilen.append(bytes(zeile))
    return zeilen


def schnitt_text(letztes: bool, k: int) -> str:
    """
    Was der Agent nach dem Etikett anfordert, für das Log. Der PT-P710BT übergeht das
    Halbschnitt-Bit und schneidet ganz durch (Teststreifen #5, 10.12.2026: alle Etiketten einzeln).
    """
    if letztes:
        return "Vollschnitt + Auswurf (1A)" if k & K_KEIN_KETTENDRUCK else "Vollschnitt, bleibt im Drucker (1A, Kettendruck)"
    return "Schnitt (0C, Halbschnitt angefordert)" if k & K_HALBSCHNITT else "Vollschnitt (0C)"


def polster(breite_px: int, rand_punkte: int, vorne_punkte: int = 0, mindest_punkte: int = 0) -> tuple:
    """
    (leere Zeilen vorne, leere Zeilen hinten) für ein Etikett.

    Ist ein Etikett samt Rand kürzer als mindest_punkte, verlängert der Drucker es selbst, aber
    nur hinten (Teststreifen 10.12.: «Nur QR» 4–5 mm vorne, 10 mm hinten, Etikett ≈ 25 mm). Der
    Agent verlängert es darum selbst und verteilt das Weiss auf beide Seiten.
    vorne_punkte kommt zusätzlich davor (manueller Ausgleich).
    """
    fehlt = mindest_punkte - (vorne_punkte + breite_px + 2 * rand_punkte)
    if fehlt <= 0:
        return vorne_punkte, 0
    return vorne_punkte + fehlt // 2, fehlt - fehlt // 2


def etikett_befehle(bild, band: int, erstes: bool, letztes: bool, rand_punkte: int = 14, vorne_punkte: int = 0,
                    modus_m: int = MODUS_AUTO_SCHNITT, k: int = K_HALBSCHNITT | K_KEIN_KETTENDRUCK,
                    drehen: bool = False, spiegeln: bool = False, mindest_punkte: int = 0) -> bytes:
    """Ein Etikett. Leere Rasterzeilen davor/danach laut polster() (damit «Nur QR» mittig sitzt)."""
    vorne, hinten = polster(bild.width, rand_punkte, vorne_punkte, mindest_punkte)
    leer = bytes(ZEILE_BYTES)
    zeilen = [leer] * vorne + rasterzeilen(bild, band, drehen, spiegeln) + [leer] * hinten
    # Druckinformation: Felder, Medientyp (0 = nicht prüfen), Breite mm, Länge 0 (Endlosband),
    # Anzahl Rasterzeilen (4 Byte), Seite (0 = erste, 1 = weitere), 0
    daten = bytearray(b"\x1biz" + bytes([PI_GUELTIG, 0x00, band, 0x00]) + struct.pack("<I", len(zeilen))
                      + bytes([0 if erstes else 1, 0x00]))
    daten += b"\x1biM" + bytes([modus_m])
    daten += b"\x1biA\x01"  # nach jedem Etikett schneiden (halb bzw. ganz)
    daten += b"\x1biK" + bytes([k])
    daten += b"\x1bid" + struct.pack("<H", rand_punkte)
    daten += b"M\x02"  # TIFF (PackBits)
    for zeile in zeilen:
        if any(zeile):
            # PackBits ohne Wiederholungen: Kopf 15 = 16 Bytes folgen unverändert
            daten += b"G" + struct.pack("<H", ZEILE_BYTES + 1) + bytes([ZEILE_BYTES - 1]) + zeile
        else:
            daten += b"Z"  # leere Zeile
    daten += b"\x1a" if letztes else b"\x0c"
    return bytes(daten)


def befehle(bilder: list, band: int, schnitt: str = "kette", rand_punkte: int = 14,
            modus_m: int = MODUS_AUTO_SCHNITT, k_kette: int = K_HALBSCHNITT | K_KEIN_KETTENDRUCK,
            k_einzeln: int = K_KEIN_KETTENDRUCK, drehen: bool = False, spiegeln: bool = False,
            vorne_punkte: int = 0, mindest_punkte: int = 0) -> bytes:
    """Ganzer Streifen als ein Datenblock (Tests, Diagnose)."""
    return KOPF + b"".join(teile(bilder, band, schnitt, rand_punkte, modus_m, k_kette, k_einzeln,
                                 drehen, spiegeln, vorne_punkte, mindest_punkte))


def teile(bilder: list, band: int, schnitt: str = "kette", rand_punkte: int = 14,
          modus_m: int = MODUS_AUTO_SCHNITT, k_kette: int = K_HALBSCHNITT | K_KEIN_KETTENDRUCK,
          k_einzeln: int = K_KEIN_KETTENDRUCK, drehen: bool = False, spiegeln: bool = False,
          vorne_punkte: int = 0, mindest_punkte: int = 0) -> list:
    """Befehle pro Etikett (ohne KOPF). Zwischen zwei Teilen kann der Agent sauber abbrechen."""
    if not bilder:
        raise DruckFehler("Keine Etiketten im Auftrag.")
    k = k_einzeln if schnitt == "einzeln" else k_kette
    n = len(bilder)
    return [etikett_befehle(b, band, i == 0, i == n - 1, rand_punkte, vorne_punkte, modus_m, k, drehen, spiegeln,
                            mindest_punkte)
            for i, b in enumerate(bilder)]


class RasterDruckweg:
    name = "Raster (direkt über USB)"

    def __init__(self, konfig, drucker_name=None):
        self.drucker = drucker_name or "Brother P-touch (USB)"
        self.rand_punkte = mm_zu_px(konfig.getfloat("raster", "rand_mm", fallback=2.0))
        self.vorne_punkte = mm_zu_px(konfig.getfloat("raster", "ausgleich_vorne_mm", fallback=0.0))
        self.mindest_punkte = mm_zu_px(konfig.getfloat("raster", "mindestlaenge_mm", fallback=26.0))
        self.modus_m = int(konfig.get("raster", "modus_m", fallback=hex(MODUS_AUTO_SCHNITT)), 0)
        self.k_kette = int(konfig.get("raster", "k_kette", fallback=hex(K_HALBSCHNITT | K_KEIN_KETTENDRUCK)), 0)
        self.k_einzeln = int(konfig.get("raster", "k_einzeln", fallback=hex(K_KEIN_KETTENDRUCK)), 0)
        self.drehen = konfig.getboolean("raster", "drehen", fallback=False)
        self.spiegeln = konfig.getboolean("raster", "spiegeln", fallback=False)
        self.status_intervall_s = konfig.getfloat("raster", "status_intervall_s", fallback=30)
        self.abbruch = threading.Event()
        self._letzter_status = None  # (Zeitpunkt, Druckerstatus)
        self._fertig, self._phase = 0, None

    # ── Status ────────────────────────────────────────────────────────────
    def status(self) -> Druckerstatus:
        """
        Gerät da? (billig, jedes Mal) und Drucker-Status (Band, Fehler) höchstens alle
        status_intervall_s. Die Abfrage setzt den Drucker zurück, darum nie, während Windows
        gerade etwas anderes (P-touch Editor) an ihn schickt.
        """
        import usb_drucker

        try:
            pfade = usb_drucker.geraete()
        except usb_drucker.UsbFehler as e:
            return Druckerstatus(False, None, str(e))
        if not pfade:
            self._letzter_status = None
            return Druckerstatus(False, None, "Drucker aus oder nicht per USB verbunden")

        jetzt = time.monotonic()
        if self._letzter_status and self._letzter_status[1].bereit \
                and jetzt - self._letzter_status[0] < self.status_intervall_s:
            return self._letzter_status[1]
        if spooler_druckt(self.drucker):
            return Druckerstatus(False, None, "belegt: Windows druckt gerade etwas anderes auf diesen Drucker")
        try:
            with usb_drucker.UsbVerbindung(pfade[0]) as usb:
                pt = usb.status_abfragen()
        except usb_drucker.UsbFehler as e:
            return Druckerstatus(False, None, f"Drucker nicht erreichbar: {e}")
        if pt.fehler or not pt.band_mm:
            status = Druckerstatus(False, pt.band_mm, f"Drucker: {pt.text()}")
        else:
            status = Druckerstatus(True, pt.band_mm, f"bereit, {pt.text()}")
        self._letzter_status = (jetzt, status)
        return status

    def abbrechen(self) -> None:
        self.abbruch.set()

    # ── Drucken ───────────────────────────────────────────────────────────
    def drucken(self, auftrag: dict, bilder: list) -> None:
        import usb_drucker

        self.abbruch.clear()
        self._letzter_status = None  # danach frisch abfragen
        self._fertig, self._phase = 0, None  # «Druck fertig»-Meldungen dieses Streifens
        band = int(auftrag["bandbreite"])
        schnitt = auftrag.get("schnitt", "kette")
        k = self.k_einzeln if schnitt == "einzeln" else self.k_kette
        stuecke = teile(bilder, band, schnitt, self.rand_punkte, self.modus_m, self.k_kette, self.k_einzeln,
                        self.drehen, self.spiegeln, self.vorne_punkte, self.mindest_punkte)
        kennungen = auftrag.get("kennungen") or [""] * len(bilder)
        n = len(stuecke)

        try:
            pfade = usb_drucker.geraete()
        except usb_drucker.UsbFehler as e:
            raise NichtBereit(str(e)) from e
        if not pfade:
            raise NichtBereit("Drucker aus oder nicht per USB verbunden")
        if spooler_druckt(self.drucker):
            raise NichtBereit("Windows druckt gerade etwas anderes auf diesen Drucker")

        try:
            usb = usb_drucker.UsbVerbindung(pfade[0])
        except usb_drucker.UsbFehler as e:
            raise NichtBereit(str(e)) from e
        with usb:
            # 1. Zurücksetzen und prüfen: nichts senden, wenn der Drucker nicht kann
            try:
                pt = usb.status_abfragen()
            except usb_drucker.UsbFehler as e:
                raise NichtBereit(f"Drucker antwortet nicht: {e}") from e
            log.info("Drucker vor dem Druck: %s [%s]", pt.kurz(), pt.roh.hex(" "))
            if pt.fehler:
                raise NichtBereit(f"Drucker: {pt.text()}")
            if pt.band_mm != band:
                raise NichtBereit(f"Eingelegt ist {pt.text()}, der Auftrag ist für {band} mm")

            # 2. Senden, Etikett für Etikett
            log.info("Streifen: %d Etiketten, %d mm, Schnitt «%s», ESC i M %#04x, ESC i A 01, ESC i K %#04x, "
                     "Rand %d Punkte, Ausgleich vorne %d Punkte, Mindestlänge %.1f mm", n, band, schnitt, self.modus_m,
                     k, self.rand_punkte, self.vorne_punkte, px_zu_mm(self.mindest_punkte))
            try:
                usb.schreiben(KOPF)
                for i, (stueck, bild) in enumerate(zip(stuecke, bilder)):
                    if self.abbruch.is_set():
                        raise Abgebrochen(f"Am PC abgebrochen, {i} von {n} Etiketten gesendet")
                    usb.schreiben(stueck)
                    vorne, hinten = polster(bild.width, self.rand_punkte, self.vorne_punkte, self.mindest_punkte)
                    log.info("Etikett %d/%d %s: Bild %.1f mm, Weiss vorne %.1f / hinten %.1f mm, "
                             "mit Rand ca. %.1f mm, danach %s", i + 1, n, kennungen[i], px_zu_mm(bild.width),
                             px_zu_mm(vorne + self.rand_punkte), px_zu_mm(hinten + self.rand_punkte),
                             px_zu_mm(vorne + bild.width + hinten + 2 * self.rand_punkte), schnitt_text(i == n - 1, k))
                    self._meldungen_lesen(usb)
                # 3. Warten, bis der Drucker fertig meldet
                self._warten(usb, n)
            except DruckFehler:  # auch Abgebrochen
                self._ruecksetzen(usb)
                raise
            except usb_drucker.UsbFehler as e:
                self._ruecksetzen(usb)
                raise DruckFehler(f"Übertragung abgebrochen: {e}. Bitte Streifen prüfen.") from e

    def _meldungen_lesen(self, usb) -> None:
        """Alles, was der Hintergrund-Leser schon hat (z. B. Fehler während des Sendens). Fehler → DruckFehler."""
        while True:
            pt = usb.status_lesen(0)
            if pt is None:
                return
            self._auswerten(pt)

    def _auswerten(self, pt) -> None:
        """Meldung loggen, «Druck fertig» zählen (auch die, die schon während des Sendens kommen)."""
        import usb_drucker

        log.info("Drucker meldet: %s [%s]", pt.kurz(), pt.roh.hex(" "))
        self._phase = pt.phase
        if pt.art in (usb_drucker.ART_FEHLER, usb_drucker.ART_AUS) or pt.fehler:
            raise DruckFehler(f"Drucker meldet Fehler: {pt.text()}. Bitte Streifen prüfen.")
        if pt.art == usb_drucker.ART_DRUCK_FERTIG:
            self._fertig += 1

    def _warten(self, usb, n: int) -> None:
        """
        Bis der Drucker n× «Druck fertig» gemeldet hat (gezählt ab dem ersten Etikett). Meldet er nur
        einen Teil und danach länger nichts mehr, steht aber wieder auf «empfängt», gilt der Streifen
        als fertig (Warnung im Log). Ohne jede Fertig-Meldung: Fehler, nie stillschweigend «gedruckt».
        """
        ende = time.monotonic() + 30 + 8 * n
        zuletzt = time.monotonic()
        while self._fertig < n and time.monotonic() < ende:
            if self.abbruch.is_set():
                raise Abgebrochen(f"Am PC abgebrochen, {self._fertig} von {n} Etiketten fertig")
            pt = usb.status_lesen(0.5)
            if pt is None:
                if self._fertig and self._phase == 0 and time.monotonic() - zuletzt > 8:
                    log.warning("Drucker meldete %d von %d Etiketten fertig und ist wieder bereit, gilt als fertig",
                                self._fertig, n)
                    return
                continue
            zuletzt = time.monotonic()
            self._auswerten(pt)
        if self._fertig < n:
            raise DruckFehler(f"Drucker hat das Ende nicht gemeldet ({self._fertig} von {n} Etiketten fertig). "
                              "Bitte Streifen prüfen, der Auftrag wird nicht wiederholt.")
        log.info("Drucker meldet alle %d Etiketten fertig", n)

    def _ruecksetzen(self, usb) -> None:
        """Rest im Drucker verwerfen. Was er schon im Speicher hat, druckt er noch fertig."""
        try:
            usb.schreiben(RUECKSETZEN, 5)
            log.info("Drucker zurückgesetzt")
        except Exception as e:
            log.warning("Drucker nicht zurückgesetzt: %s", e)

    # ── Diagnose ──────────────────────────────────────────────────────────
    def diagnose(self) -> list:
        import usb_drucker

        zeilen = [f"Rastermodus über USB: Rand {self.rand_punkte} Punkte, vorne {self.vorne_punkte} Punkte, "
                  f"ESC i M {self.modus_m:#04x}, ESC i K Kette {self.k_kette:#04x} / einzeln {self.k_einzeln:#04x}, "
                  f"drehen={self.drehen}, spiegeln={self.spiegeln}"]
        try:
            pfade = usb_drucker.geraete()
        except usb_drucker.UsbFehler as e:
            return zeilen + [f"USB-Geräte nicht lesbar: {e}"]
        zeilen.append(f"Brother-USB-Geräte: {pfade or 'keine (Drucker aus oder nicht eingesteckt)'}")
        if pfade and not spooler_druckt(self.drucker):
            try:
                with usb_drucker.UsbVerbindung(pfade[0]) as usb:
                    pt = usb.status_abfragen()
                zeilen.append(f"Status: {pt.kurz()}, Modell {pt.modell:#04x}, roh {pt.roh.hex(' ')}")
            except usb_drucker.UsbFehler as e:
                zeilen.append(f"Status nicht lesbar: {e}")
        return zeilen


def spooler_druckt(drucker: str) -> bool:
    """Hat die Windows-Warteschlange gerade Aufträge für diesen Drucker? (Spooler aus → nein)"""
    try:
        import win32print

        h = win32print.OpenPrinter(drucker)
        try:
            return bool(win32print.EnumJobs(h, 0, 10, 1))
        finally:
            win32print.ClosePrinter(h)
    except Exception:
        return False
