"""
Druckweg «raster» (Standard): Brother-Rasterbefehle direkt an den Drucker.

Die Daten gehen als RAW-Druckauftrag über die Windows-Warteschlange zum Drucker, am
Treiber vorbei. So steuert der Agent selbst, was der Treiber (PT-P710BT) nicht anbietet:
- Halbschnitt zwischen den Etiketten, Vollschnitt nach dem letzten
- kein Kettendruck: Das letzte Etikett wird ausgeworfen und abgeschnitten
- exakte Länge: jede Rasterzeile ist eine Pixelspalte des PNGs vom Server (180 dpi)
Die Einstellungen im Brother-Treiber (Vollschnitt, Fortlaufender Druck, Halbton) spielen keine Rolle.

Befehle laut Brother «Software Developer's Manual – Raster Command Reference
PT-E550W/PT-P750W/PT-P710BT»:
  Invalidate (100 × 00), Initialize (ESC @), Rastermodus (ESC i a 01), pro Etikett:
  Druckinformation (ESC i z), Modus (ESC i M: Auto-Schnitt), Schnitt alle n (ESC i A),
  erweiterter Modus (ESC i K: Halbschnitt, kein Kettendruck), Rand (ESC i d),
  Kompression TIFF (M 02), Rasterzeilen (G … bzw. Z für leer),
  Drucken (0C = weiteres Etikett folgt, 1A = letztes Etikett mit Auswurf).

Druckkopf 128 Punkte; bedruckbarer Bereich je Band mittig: 12 mm 70 Punkte ab Punkt 29,
18 mm 112 ab 8, 24 mm 128 ab 0 (gleiche Höhen, in denen der Server rendert).

Lässt die Warteschlange keine RAW-Daten zu, druckt dieser Weg über den Windows-Treiber (GDI).
"""

import logging
import struct

from gemeinsam import DruckFehler, Druckerstatus, NichtBereit, mm_zu_px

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


def befehle(bilder: list, band: int, schnitt: str = "kette", rand_punkte: int = 14,
            modus_m: int = MODUS_AUTO_SCHNITT, k_kette: int = K_HALBSCHNITT | K_KEIN_KETTENDRUCK,
            k_einzeln: int = K_KEIN_KETTENDRUCK, drehen: bool = False, spiegeln: bool = False) -> bytes:
    """Ganzer Druckauftrag (alle Etiketten eines Streifens) als Rasterbefehle."""
    if not bilder:
        raise DruckFehler("Keine Etiketten im Auftrag.")
    k = k_einzeln if schnitt == "einzeln" else k_kette

    daten = bytearray(b"\x00" * 100)  # Invalidate
    daten += b"\x1b@"  # Initialize
    daten += b"\x1bia\x01"  # Rastermodus
    for i, bild in enumerate(bilder):
        zeilen = rasterzeilen(bild, band, drehen, spiegeln)
        letztes = i == len(bilder) - 1
        # Druckinformation: Felder, Medientyp (0 = nicht prüfen), Breite mm, Länge 0 (Endlosband),
        # Anzahl Rasterzeilen (4 Byte), Seite (0 = erste, 1 = weitere), 0
        daten += b"\x1biz" + bytes([PI_GUELTIG, 0x00, band, 0x00]) + struct.pack("<I", len(zeilen)) \
            + bytes([0 if i == 0 else 1, 0x00])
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


class RawNichtMoeglich(Exception):
    """Die Druckwarteschlange nimmt keine RAW-Daten an."""


class RasterDruckweg:
    name = "Raster (direkt)"

    def __init__(self, konfig):
        from druckweg_gdi import GdiDruckweg

        self.gdi = GdiDruckweg(konfig)  # Status und Rückfall
        self.drucker = self.gdi.drucker
        self.rand_punkte = mm_zu_px(konfig.getfloat("raster", "rand_mm", fallback=2.0))
        self.modus_m = int(konfig.get("raster", "modus_m", fallback=hex(MODUS_AUTO_SCHNITT)), 0)
        self.k_kette = int(konfig.get("raster", "k_kette", fallback=hex(K_HALBSCHNITT | K_KEIN_KETTENDRUCK)), 0)
        self.k_einzeln = int(konfig.get("raster", "k_einzeln", fallback=hex(K_KEIN_KETTENDRUCK)), 0)
        self.drehen = konfig.getboolean("raster", "drehen", fallback=False)
        self.spiegeln = konfig.getboolean("raster", "spiegeln", fallback=False)
        self.raw_geht = True

    def status(self) -> Druckerstatus:
        return self.gdi.status()

    def drucken(self, auftrag: dict, bilder: list) -> None:
        if not self.raw_geht:
            return self.gdi.drucken(auftrag, bilder)
        daten = befehle(bilder, int(auftrag["bandbreite"]), auftrag.get("schnitt", "kette"), self.rand_punkte,
                        self.modus_m, self.k_kette, self.k_einzeln, self.drehen, self.spiegeln)
        try:
            self._senden(f"Inventar #{auftrag['id']}", daten)
        except RawNichtMoeglich as e:
            log.warning("%s Drucke ab jetzt über den Windows-Treiber (ohne Halbschnitt).", e)
            self.raw_geht = False
            self.gdi.drucken(auftrag, bilder)

    def _senden(self, titel: str, daten: bytes) -> None:
        import pywintypes
        import win32print

        try:
            h = win32print.OpenPrinter(self.drucker)
        except pywintypes.error as e:
            raise NichtBereit(f"Drucker «{self.drucker}» lässt sich nicht öffnen: {e.strerror}") from e
        try:
            try:
                win32print.StartDocPrinter(h, 1, (titel, None, "RAW"))
            except pywintypes.error as e:
                if e.winerror == 1804:  # ERROR_INVALID_DATATYPE
                    raise RawNichtMoeglich("Die Druckwarteschlange nimmt keine RAW-Daten an.") from e
                raise DruckFehler(f"Druckauftrag nicht gestartet: {e.strerror}") from e
            try:
                win32print.StartPagePrinter(h)
                geschrieben = win32print.WritePrinter(h, daten)
                win32print.EndPagePrinter(h)
            finally:
                win32print.EndDocPrinter(h)
            if geschrieben != len(daten):
                raise DruckFehler(f"Nur {geschrieben} von {len(daten)} Bytes an den Drucker übergeben.")
            log.debug("%d Bytes Rasterdaten an «%s»", len(daten), self.drucker)
        finally:
            win32print.ClosePrinter(h)

    def diagnose(self) -> list:
        import win32print

        zeilen = [f"Rastermodus: Rand {self.rand_punkte} Punkte, ESC i M {self.modus_m:#04x}, "
                  f"ESC i K Kette {self.k_kette:#04x} / einzeln {self.k_einzeln:#04x}, drehen={self.drehen}, spiegeln={self.spiegeln}"]
        try:
            h = win32print.OpenPrinter(self.drucker)
            try:
                info = win32print.GetPrinter(h, 2)
            finally:
                win32print.ClosePrinter(h)
            zeilen.append(f"Warteschlange: Port {info['pPortName']}, Druckprozessor {info['pPrintProcessor']}, "
                          f"Datentyp {info['pDatatype']}, Treiber {info['pDriverName']}")
        except Exception as e:
            zeilen.append(f"Warteschlange nicht lesbar: {e}")
        zeilen.append("Rückfall über den Windows-Treiber:")
        return zeilen + ["  " + z for z in self.gdi.diagnose()]
