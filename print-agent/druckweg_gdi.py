"""
Variante B: Drucken über den normalen Windows-Treiber (GDI), ohne b-PAC.

Alle Etiketten eines Auftrags gehen als EIN Druckjob raus, jedes Etikett eine Seite.
Die Seitenlänge wird pro Etikett über DEVMODE gesetzt (ResetDC zwischen den Seiten),
so bleibt die Länge dynamisch.

Kettendruck und Halbschnitt lassen sich per Code nicht zuverlässig setzen (sie stecken im
privaten Teil des Brother-DEVMODE). Sie müssen einmal als Standard in den Druckeinstellungen
des Treibers eingestellt werden. Der Agent übernimmt die Standard-Einstellungen des Treibers
und ändert nur Ausrichtung und Papierlänge. Achtung: Diese Standards gelten auch für den
P-touch Editor.

Bandbreite kann der Treiber nicht melden → in der Web-App (Druckliste) einstellen oder [drucker] bandbreite.
"""

import ctypes
import logging
import struct
from ctypes import wintypes

from PIL import Image, ImageWin

from gemeinsam import DPI, DruckFehler, Druckerstatus, NichtBereit, mm_zu_px, spooler_fehler_text

log = logging.getLogger("agent.gdi")

# DEVMODEW: Felder nach dmDeviceName (32 WCHAR = 64 Byte)
OFS_FIELDS = 72
OFS_ORIENTATION = 76
OFS_PAPERSIZE = 78
OFS_PAPERLENGTH = 80
OFS_PAPERWIDTH = 82
DM_ORIENTATION = 0x1
DM_PAPERSIZE = 0x2
DM_PAPERLENGTH = 0x4
DM_PAPERWIDTH = 0x8
DMORIENT_PORTRAIT = 1
DMORIENT_LANDSCAPE = 2
DMPAPER_USER = 256
DM_OUT_BUFFER = 2
DM_IN_BUFFER = 8

# GetDeviceCaps
HORZRES, VERTRES, LOGPIXELSX, LOGPIXELSY = 8, 10, 88, 90
PHYSICALWIDTH, PHYSICALHEIGHT, PHYSICALOFFSETX, PHYSICALOFFSETY = 110, 111, 112, 113
COLORONCOLOR = 3

# Druckerstatus (PRINTER_INFO_2)
PRINTER_STATUS_PAUSED = 0x1
PRINTER_STATUS_ERROR = 0x2
PRINTER_STATUS_PAPER_OUT = 0x10
PRINTER_STATUS_OFFLINE = 0x80
PRINTER_STATUS_NOT_AVAILABLE = 0x1000
PRINTER_ATTRIBUTE_WORK_OFFLINE = 0x400


class DOCINFOW(ctypes.Structure):
    _fields_ = [
        ("cbSize", ctypes.c_int),
        ("lpszDocName", wintypes.LPCWSTR),
        ("lpszOutput", wintypes.LPCWSTR),
        ("lpszDatatype", wintypes.LPCWSTR),
        ("fwType", wintypes.DWORD),
    ]


_winspool = ctypes.WinDLL("winspool.drv")
_gdi = ctypes.WinDLL("gdi32")
# DEVMODE-Puffer als c_char_p: nimmt ctypes.create_string_buffer direkt an
_winspool.DocumentPropertiesW.argtypes = [wintypes.HWND, wintypes.HANDLE, wintypes.LPWSTR, ctypes.c_char_p, ctypes.c_char_p, wintypes.DWORD]
_winspool.DocumentPropertiesW.restype = ctypes.c_long
_gdi.CreateDCW.argtypes = [wintypes.LPCWSTR, wintypes.LPCWSTR, wintypes.LPCWSTR, ctypes.c_char_p]
_gdi.CreateDCW.restype = wintypes.HDC
_gdi.ResetDCW.argtypes = [wintypes.HDC, ctypes.c_char_p]
_gdi.ResetDCW.restype = wintypes.HDC
_gdi.StartDocW.argtypes = [wintypes.HDC, ctypes.POINTER(DOCINFOW)]
_gdi.GetDeviceCaps.argtypes = [wintypes.HDC, ctypes.c_int]
for _f in ("StartPage", "EndPage", "EndDoc", "AbortDoc", "DeleteDC"):
    getattr(_gdi, _f).argtypes = [wintypes.HDC]
_gdi.SetStretchBltMode.argtypes = [wintypes.HDC, ctypes.c_int]


class GdiDruckweg:
    name = "GDI (Windows-Treiber)"

    def __init__(self, konfig):
        try:
            import win32print  # noqa: F401  (pywin32)
        except ImportError as e:
            raise SystemExit("pywin32 fehlt: pip install -r requirements.txt") from e

        self.drucker = konfig.get("drucker", "name")
        band = konfig.get("drucker", "bandbreite", fallback="auto").strip().lower()
        self.bandbreite = int(band) if band.isdigit() else None
        self.quer = konfig.get("gdi", "ausrichtung", fallback="quer").strip().lower() != "hoch"
        self.papier_setzen = konfig.getboolean("gdi", "papierlaenge_setzen", fallback=True)
        # Der Treiber legt Rand an; ohne Zugabe fehlt rechts ein Stück (Teststreifen 2.0.0)
        self.zugabe_px = mm_zu_px(konfig.getfloat("gdi", "zugabe_mm", fallback=3.0))

    # ── Status ────────────────────────────────────────────────────────────
    def status(self) -> Druckerstatus:
        import win32print

        try:
            h = win32print.OpenPrinter(self.drucker)
        except Exception as e:
            return Druckerstatus(False, self.bandbreite, spooler_fehler_text(e, self.drucker))
        try:
            info = win32print.GetPrinter(h, 2)
        finally:
            win32print.ClosePrinter(h)

        st, attr = info["Status"], info["Attributes"]
        probleme = []
        if attr & PRINTER_ATTRIBUTE_WORK_OFFLINE or st & (PRINTER_STATUS_OFFLINE | PRINTER_STATUS_NOT_AVAILABLE):
            probleme.append("Drucker aus oder nicht verbunden (offline)")
        if st & PRINTER_STATUS_PAUSED:
            probleme.append("angehalten")
        if st & PRINTER_STATUS_ERROR:
            probleme.append("Fehler")
        if st & PRINTER_STATUS_PAPER_OUT:
            probleme.append("kein Band")
        band = f"{self.bandbreite} mm (Konfig)" if self.bandbreite else "Band unbekannt"
        if probleme:
            return Druckerstatus(False, self.bandbreite, ", ".join(probleme))
        return Druckerstatus(True, self.bandbreite, f"bereit, {band}")

    def abbrechen(self) -> None:
        """Eigene Aufträge («Inventar #…») aus der Windows-Warteschlange löschen."""
        import win32print

        h = win32print.OpenPrinter(self.drucker)  # eigene Aufträge darf der Besitzer löschen
        try:
            for job in win32print.EnumJobs(h, 0, 100, 1):
                if str(job.get("pDocument", "")).startswith("Inventar #"):
                    win32print.SetJob(h, job["JobId"], 0, None, win32print.JOB_CONTROL_DELETE)
                    log.info("Windows-Auftrag %s («%s») gelöscht", job["JobId"], job["pDocument"])
        finally:
            win32print.ClosePrinter(h)

    # ── Drucken ───────────────────────────────────────────────────────────
    def drucken(self, auftrag: dict, bilder: list) -> None:
        band = auftrag["bandbreite"]
        devmode = self._devmode(band, bilder[0].width)
        hdc = _gdi.CreateDCW("WINSPOOL", self.drucker, None, devmode)
        if not hdc:
            raise NichtBereit(f"Drucker «{self.drucker}» lässt sich nicht öffnen.")

        try:
            doc = DOCINFOW(ctypes.sizeof(DOCINFOW), f"Inventar #{auftrag['id']}", None, None, 0)
            if _gdi.StartDocW(hdc, ctypes.byref(doc)) <= 0:
                raise DruckFehler("StartDoc fehlgeschlagen.")
            try:
                for i, bild in enumerate(bilder):
                    if i > 0:
                        # Neue Seitenlänge für dieses Etikett (zwischen den Seiten erlaubt)
                        self._laenge_setzen(devmode, band, bild.width)
                        if not _gdi.ResetDCW(hdc, devmode):
                            raise DruckFehler(f"ResetDC vor Etikett {i + 1} fehlgeschlagen.")
                    if _gdi.StartPage(hdc) <= 0:
                        raise DruckFehler(f"StartPage bei Etikett {i + 1} fehlgeschlagen.")
                    self._zeichnen(hdc, bild)
                    if _gdi.EndPage(hdc) <= 0:
                        raise DruckFehler(f"EndPage bei Etikett {i + 1} fehlgeschlagen.")
            except Exception:
                _gdi.AbortDoc(hdc)
                raise
            if _gdi.EndDoc(hdc) <= 0:
                raise DruckFehler("EndDoc fehlgeschlagen.")
        finally:
            _gdi.DeleteDC(hdc)

    def _zeichnen(self, hdc, bild: Image.Image) -> None:
        """Bild 1:1 (bei 180 dpi Gerät) links, senkrecht mittig auf die Seite setzen."""
        if not self.quer:
            bild = bild.rotate(90, expand=True)
        dpi_x = _gdi.GetDeviceCaps(hdc, LOGPIXELSX) or DPI
        dpi_y = _gdi.GetDeviceCaps(hdc, LOGPIXELSY) or DPI
        breite = round(bild.width * dpi_x / DPI)
        hoehe = round(bild.height * dpi_y / DPI)
        seite_h = _gdi.GetDeviceCaps(hdc, VERTRES)
        y = max(0, (seite_h - hoehe) // 2) if self.quer else 0
        if (dpi_x, dpi_y) != (DPI, DPI):
            log.debug("Gerät hat %sx%s dpi, Bild wird skaliert", dpi_x, dpi_y)
        _gdi.SetStretchBltMode(hdc, COLORONCOLOR)  # nicht glätten
        ImageWin.Dib(bild.convert("RGB")).draw(hdc, (0, y, breite, y + hoehe))

    def _devmode(self, band: int, breite_px: int):
        """Standard-DEVMODE des Treibers holen (mit Kettendruck/Halbschnitt aus den Standards)."""
        import win32print

        h = win32print.OpenPrinter(self.drucker)
        try:
            groesse = _winspool.DocumentPropertiesW(None, int(h), self.drucker, None, None, 0)
            if groesse <= 0:
                raise NichtBereit("Treibereinstellungen nicht lesbar.")
            puffer = ctypes.create_string_buffer(groesse)
            if _winspool.DocumentPropertiesW(None, int(h), self.drucker, puffer, None, DM_OUT_BUFFER) < 0:
                raise NichtBereit("Treibereinstellungen nicht lesbar.")
            self._laenge_setzen(puffer, band, breite_px)
            # Vom Treiber prüfen und zusammenführen lassen
            ergebnis = ctypes.create_string_buffer(groesse)
            if _winspool.DocumentPropertiesW(None, int(h), self.drucker, ergebnis, puffer, DM_IN_BUFFER | DM_OUT_BUFFER) < 0:
                raise DruckFehler("Treiber lehnt die Einstellungen ab.")
            return ergebnis
        finally:
            win32print.ClosePrinter(h)

    def _laenge_setzen(self, devmode, band: int, breite_px: int) -> None:
        felder = struct.unpack_from("<I", devmode, OFS_FIELDS)[0] | DM_ORIENTATION
        struct.pack_into("<h", devmode, OFS_ORIENTATION, DMORIENT_LANDSCAPE if self.quer else DMORIENT_PORTRAIT)
        if self.papier_setzen:
            # Einheit 0,1 mm. Hochformat-Begriffe: Breite = Band, Länge = Etikett
            laenge = round((breite_px + self.zugabe_px) * 254 / DPI)
            struct.pack_into("<h", devmode, OFS_PAPERSIZE, DMPAPER_USER)
            struct.pack_into("<h", devmode, OFS_PAPERLENGTH, laenge)
            struct.pack_into("<h", devmode, OFS_PAPERWIDTH, band * 10)
            felder |= DM_PAPERSIZE | DM_PAPERLENGTH | DM_PAPERWIDTH
        struct.pack_into("<I", devmode, OFS_FIELDS, felder)

    # ── Diagnose ──────────────────────────────────────────────────────────
    def diagnose(self) -> list:
        import win32print

        zeilen = ["Installierte Drucker:"]
        for p in win32print.EnumPrinters(win32print.PRINTER_ENUM_LOCAL | win32print.PRINTER_ENUM_CONNECTIONS, None, 2):
            zeilen.append(f"  - {p['pPrinterName']} (Treiber {p['pDriverName']}, Port {p['pPortName']})")
        zeilen.append(f"Status «{self.drucker}»: {self.status().text}")

        for band, laenge_mm in ((self.bandbreite or 24, 30), (self.bandbreite or 24, 60)):
            breite_px = round(laenge_mm * DPI / 25.4)
            try:
                hdc = _gdi.CreateDCW("WINSPOOL", self.drucker, None, self._devmode(band, breite_px))
            except Exception as e:
                zeilen.append(f"DC für {band} mm × {laenge_mm} mm nicht möglich: {e}")
                continue
            werte = {n: _gdi.GetDeviceCaps(hdc, c) for n, c in (
                ("HORZRES", HORZRES), ("VERTRES", VERTRES), ("dpi_x", LOGPIXELSX), ("dpi_y", LOGPIXELSY),
                ("PHYSICALWIDTH", PHYSICALWIDTH), ("PHYSICALHEIGHT", PHYSICALHEIGHT),
                ("OFFSET_X", PHYSICALOFFSETX), ("OFFSET_Y", PHYSICALOFFSETY))}
            _gdi.DeleteDC(hdc)
            zeilen.append(f"Seite für {band} mm × {laenge_mm} mm: {werte}")
        zeilen.append(
            "Erwartet bei Ausrichtung «quer»: HORZRES ≈ Etikettenlänge in Pixeln (30 mm ≈ 213), "
            "VERTRES ≈ bedruckbare Höhe (24 mm-Band ≈ 128). Sind sie vertauscht: [gdi] ausrichtung = hoch."
        )
        return zeilen
