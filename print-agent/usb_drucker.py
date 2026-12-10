"""
Brother P-touch direkt über USB, am Windows-Spooler vorbei.

Warum: Rasterdaten als RAW-Auftrag über die Warteschlange liessen am 10.12.2026 den Spooler
(localspl.dll, 0xc0000409) am Auftragsende abstürzen. Windows startete ihn neu, fand den Auftrag
noch im Spool-Ordner und druckte ihn erneut → Teststreifen mehrfach, danach Fehler 1722.

Der Brother-Treiber bleibt installiert (P-touch Editor geht weiter). Windows legt für jeden
USB-Drucker eine Geräteschnittstelle an (usbprint.sys, GUID_DEVINTERFACE_USBPRINT); die öffnet
der Agent mit CreateFile und schreibt die Rasterbefehle dorthin. Über dieselbe Verbindung meldet
der Drucker seinen Status (32 Byte): eingelegtes Band, Fehler, «Druck fertig».

Nur ctypes (kein pywin32), damit das Modul auch unter Linux importierbar ist (Tests).
"""

import ctypes
import logging
import queue
import sys
import threading
import time
import uuid
from dataclasses import dataclass
from typing import List, Optional

log = logging.getLogger("agent.usb")

BROTHER_VID = "vid_04f9"
USBPRINT_GUID = uuid.UUID("28d78fad-5a12-11d1-ae5b-0000f803a8c2")

# Befehle (Brother Raster Command Reference PT-E550W/PT-P750W/PT-P710BT)
INVALIDATE = bytes(100)
INITIALISIEREN = b"\x1b@"
STATUS_ABFRAGE = b"\x1biS"
RUECKSETZEN = INVALIDATE + INITIALISIEREN

# Statusart (Byte 18)
ART_ANTWORT = 0x00
ART_DRUCK_FERTIG = 0x01
ART_FEHLER = 0x02
ART_AUS = 0x04
ART_BENACHRICHTIGUNG = 0x05
ART_PHASENWECHSEL = 0x06

FEHLER_1 = {0: "kein Band", 1: "Bandende", 2: "Schneider blockiert", 3: "Akku schwach",
            4: "Drucker belegt", 5: "Drucker ausgeschaltet", 6: "falsches Netzteil", 7: "Lüfterfehler"}
FEHLER_2 = {0: "falsches Band", 1: "Puffer voll", 2: "Übertragungsfehler", 3: "Empfangspuffer voll",
            4: "Deckel offen", 5: "Druckkopf überhitzt", 6: "Markierung nicht erkannt", 7: "Systemfehler"}
MEDIEN = {0x00: "kein Band", 0x01: "laminiert", 0x03: "nicht laminiert", 0x11: "Schrumpfschlauch",
          0x17: "TZe-Flexi", 0xFF: "nicht kompatibel"}
ARTEN = {ART_ANTWORT: "Antwort", ART_DRUCK_FERTIG: "Druck fertig", ART_FEHLER: "Fehler", ART_AUS: "ausgeschaltet",
         ART_BENACHRICHTIGUNG: "Benachrichtigung", ART_PHASENWECHSEL: "Phasenwechsel"}


class UsbFehler(Exception):
    """Gerät nicht gefunden, nicht zu öffnen oder Übertragung gescheitert."""

    def __init__(self, text: str, winerror: int = 0):
        super().__init__(text)
        self.winerror = winerror


@dataclass
class PtStatus:
    """Statusmeldung des Druckers (32 Byte)."""
    roh: bytes

    @classmethod
    def lesen(cls, daten: bytes) -> Optional["PtStatus"]:
        if len(daten) < 32 or daten[0] != 0x80 or daten[1] != 0x20:
            return None
        return cls(bytes(daten[:32]))

    @property
    def modell(self) -> int:
        return self.roh[4]

    @property
    def band_mm(self) -> Optional[int]:
        return self.roh[10] or None

    @property
    def medium(self) -> int:
        return self.roh[11]

    @property
    def art(self) -> int:
        return self.roh[18]

    @property
    def phase(self) -> int:
        """0 = empfängt (bereit), 1 = druckt."""
        return self.roh[19]

    @property
    def fehler(self) -> List[str]:
        f1, f2 = self.roh[8], self.roh[9]
        return [t for b, t in FEHLER_1.items() if f1 & (1 << b)] + [t for b, t in FEHLER_2.items() if f2 & (1 << b)]

    def text(self) -> str:
        if self.fehler:
            return ", ".join(self.fehler)
        if not self.band_mm or self.medium == 0x00:
            return "kein Band"
        return f"{self.band_mm} mm, {MEDIEN.get(self.medium, hex(self.medium))}"

    def kurz(self) -> str:
        """Für das Log: «Druck fertig, Phase empfängt, 18 mm, laminiert»."""
        phase = "druckt" if self.phase == 1 else "empfängt"
        return f"{ARTEN.get(self.art, hex(self.art))}, Phase {phase}, {self.text()}"


# ── Windows ───────────────────────────────────────────────────────────────

if sys.platform == "win32":
    _k32 = ctypes.WinDLL("kernel32", use_last_error=True)
    _setup = ctypes.WinDLL("setupapi", use_last_error=True)

    class _GUID(ctypes.Structure):
        _fields_ = [("Data1", ctypes.c_uint32), ("Data2", ctypes.c_uint16), ("Data3", ctypes.c_uint16),
                    ("Data4", ctypes.c_ubyte * 8)]

    class _SP_DEVICE_INTERFACE_DATA(ctypes.Structure):
        _fields_ = [("cbSize", ctypes.c_uint32), ("InterfaceClassGuid", _GUID), ("Flags", ctypes.c_uint32),
                    ("Reserved", ctypes.c_void_p)]

    class _OVERLAPPED(ctypes.Structure):
        _fields_ = [("Internal", ctypes.c_void_p), ("InternalHigh", ctypes.c_void_p), ("Offset", ctypes.c_uint32),
                    ("OffsetHigh", ctypes.c_uint32), ("hEvent", ctypes.c_void_p)]

    _setup.SetupDiGetClassDevsW.argtypes = [ctypes.POINTER(_GUID), ctypes.c_wchar_p, ctypes.c_void_p, ctypes.c_uint32]
    _setup.SetupDiGetClassDevsW.restype = ctypes.c_void_p
    _setup.SetupDiEnumDeviceInterfaces.argtypes = [ctypes.c_void_p, ctypes.c_void_p, ctypes.POINTER(_GUID),
                                                   ctypes.c_uint32, ctypes.POINTER(_SP_DEVICE_INTERFACE_DATA)]
    _setup.SetupDiGetDeviceInterfaceDetailW.argtypes = [ctypes.c_void_p, ctypes.POINTER(_SP_DEVICE_INTERFACE_DATA),
                                                        ctypes.c_void_p, ctypes.c_uint32,
                                                        ctypes.POINTER(ctypes.c_uint32), ctypes.c_void_p]
    _setup.SetupDiDestroyDeviceInfoList.argtypes = [ctypes.c_void_p]

    _k32.CreateFileW.argtypes = [ctypes.c_wchar_p, ctypes.c_uint32, ctypes.c_uint32, ctypes.c_void_p,
                                 ctypes.c_uint32, ctypes.c_uint32, ctypes.c_void_p]
    _k32.CreateFileW.restype = ctypes.c_void_p
    _k32.CreateEventW.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.c_int, ctypes.c_wchar_p]
    _k32.CreateEventW.restype = ctypes.c_void_p
    for _f in ("WriteFile", "ReadFile"):
        getattr(_k32, _f).argtypes = [ctypes.c_void_p, ctypes.c_void_p, ctypes.c_uint32, ctypes.c_void_p,
                                      ctypes.POINTER(_OVERLAPPED)]
    _k32.GetOverlappedResult.argtypes = [ctypes.c_void_p, ctypes.POINTER(_OVERLAPPED),
                                         ctypes.POINTER(ctypes.c_uint32), ctypes.c_int]
    _k32.CancelIoEx.argtypes = [ctypes.c_void_p, ctypes.POINTER(_OVERLAPPED)]
    _k32.WaitForSingleObject.argtypes = [ctypes.c_void_p, ctypes.c_uint32]
    _k32.WaitForSingleObject.restype = ctypes.c_uint32
    _k32.ResetEvent.argtypes = [ctypes.c_void_p]
    _k32.CloseHandle.argtypes = [ctypes.c_void_p]

_UNGUELTIG = ctypes.c_void_p(-1).value
ERROR_IO_PENDING = 997
WAIT_OBJECT_0 = 0


def geraete() -> List[str]:
    """Gerätepfade aller angeschlossenen Brother-USB-Drucker (leer, wenn aus oder ausgesteckt)."""
    if sys.platform != "win32":
        return []
    guid = _GUID.from_buffer_copy(USBPRINT_GUID.bytes_le)
    liste = _setup.SetupDiGetClassDevsW(ctypes.byref(guid), None, None, 0x02 | 0x10)  # PRESENT | DEVICEINTERFACE
    if liste in (None, _UNGUELTIG):
        raise UsbFehler("USB-Geräteliste nicht lesbar", ctypes.get_last_error())
    pfade = []
    try:
        i = 0
        while True:
            daten = _SP_DEVICE_INTERFACE_DATA()
            daten.cbSize = ctypes.sizeof(daten)
            if not _setup.SetupDiEnumDeviceInterfaces(liste, None, ctypes.byref(guid), i, ctypes.byref(daten)):
                break
            i += 1
            noetig = ctypes.c_uint32(0)
            _setup.SetupDiGetDeviceInterfaceDetailW(liste, ctypes.byref(daten), None, 0, ctypes.byref(noetig), None)
            puffer = ctypes.create_string_buffer(noetig.value)
            ctypes.c_uint32.from_buffer(puffer).value = 8 if ctypes.sizeof(ctypes.c_void_p) == 8 else 6
            if _setup.SetupDiGetDeviceInterfaceDetailW(liste, ctypes.byref(daten), puffer, noetig,
                                                       ctypes.byref(noetig), None):
                pfad = ctypes.wstring_at(ctypes.addressof(puffer) + 4)
                if BROTHER_VID in pfad.lower():
                    pfade.append(pfad)
    finally:
        _setup.SetupDiDestroyDeviceInfoList(liste)
    return pfade


class UsbVerbindung:
    """
    Offene Verbindung zum Drucker. Als Kontextmanager verwenden, damit der Handle sicher zugeht.

    Ein Hintergrund-Thread hält ständig eine Leseanfrage offen und sammelt die Statusmeldungen
    in einer Warteschlange. So kann der Drucker seine Meldungen jederzeit loswerden, auch während
    der Agent minutenlang schreibt, und keine Leseanfrage wird mitten im Druck abgebrochen
    (2.0.2-Test 1: «Übertragungsfehler» am Streifenende, als nur zwischen den Etiketten kurz
    gelesen und die Anfrage nach 50 ms abgebrochen wurde).
    """

    def __init__(self, pfad: str):
        self.pfad = pfad
        # GENERIC_READ | GENERIC_WRITE, FILE_SHARE_READ | FILE_SHARE_WRITE, OPEN_EXISTING, FILE_FLAG_OVERLAPPED
        h = _k32.CreateFileW(pfad, 0xC0000000, 0x3, None, 3, 0x40000000, None)
        if h in (None, _UNGUELTIG):
            fehler = ctypes.get_last_error()
            raise UsbFehler(f"Drucker lässt sich nicht öffnen ({ctypes.FormatError(fehler).strip()})", fehler)
        self._h = h
        self._schreib_ereignis = _k32.CreateEventW(None, True, False, None)
        self._meldungen = queue.Queue()
        self._stopp = threading.Event()
        self._leser = threading.Thread(target=self._lesen, name="usb-lesen", daemon=True)
        self._leser.start()

    def __enter__(self):
        return self

    def __exit__(self, *_):
        self.schliessen()

    def schliessen(self) -> None:
        if self._h:
            self._stopp.set()
            self._leser.join(3)
            _k32.CloseHandle(self._h)
            _k32.CloseHandle(self._schreib_ereignis)
            self._h = None

    # ── Lesen (Hintergrund) ───────────────────────────────────────────────
    def _lesen(self) -> None:
        ereignis = _k32.CreateEventW(None, True, False, None)
        puffer = ctypes.create_string_buffer(64)
        rest = b""
        try:
            while not self._stopp.is_set():
                _k32.ResetEvent(ereignis)
                ov = _OVERLAPPED()
                ov.hEvent = ereignis
                if not _k32.ReadFile(self._h, puffer, 64, None, ctypes.byref(ov)):
                    fehler = ctypes.get_last_error()
                    if fehler != ERROR_IO_PENDING:
                        self._meldungen.put(UsbFehler(f"USB-Lesefehler ({ctypes.FormatError(fehler).strip()})", fehler))
                        return
                    # Offen lassen, bis etwas kommt; abgebrochen wird nur beim Schliessen
                    while _k32.WaitForSingleObject(ereignis, 200) != WAIT_OBJECT_0:
                        if self._stopp.is_set():
                            _k32.CancelIoEx(self._h, ctypes.byref(ov))
                            n = ctypes.c_uint32(0)
                            _k32.GetOverlappedResult(self._h, ctypes.byref(ov), ctypes.byref(n), True)
                            return
                n = ctypes.c_uint32(0)
                if not _k32.GetOverlappedResult(self._h, ctypes.byref(ov), ctypes.byref(n), True):
                    fehler = ctypes.get_last_error()
                    self._meldungen.put(UsbFehler(f"USB-Lesefehler ({ctypes.FormatError(fehler).strip()})", fehler))
                    return
                if n.value == 0:
                    time.sleep(0.05)  # usbprint meldet «nichts da» sofort
                    continue
                daten = puffer.raw[:n.value]
                log.debug("USB empfangen: %s", daten.hex(" "))
                rest += daten
                while True:
                    # Auf den Anfang einer Meldung synchronisieren
                    start = rest.find(b"\x80\x20")
                    if start < 0:
                        rest = rest[-1:]
                        break
                    rest = rest[start:]
                    if len(rest) < 32:
                        break
                    status, rest = PtStatus.lesen(rest[:32]), rest[32:]
                    if status:
                        self._meldungen.put(status)
        finally:
            _k32.CloseHandle(ereignis)

    def status_lesen(self, timeout_s: float) -> Optional[PtStatus]:
        """Nächste Statusmeldung oder None nach timeout_s (0 = nur nachsehen)."""
        try:
            meldung = self._meldungen.get(timeout=timeout_s) if timeout_s > 0 else self._meldungen.get_nowait()
        except queue.Empty:
            return None
        if isinstance(meldung, Exception):
            raise meldung
        return meldung

    # ── Schreiben ─────────────────────────────────────────────────────────
    def schreiben(self, daten: bytes, timeout_s: float = 30) -> None:
        """Alles schreiben. Der Drucker bremst über USB, solange sein Puffer voll ist."""
        puffer = ctypes.create_string_buffer(daten, len(daten))
        gesendet = 0
        while gesendet < len(daten):
            n = self._schreiben_teil(ctypes.byref(puffer, gesendet), len(daten) - gesendet, timeout_s)
            if n < 0:
                raise UsbFehler(f"Drucker nimmt keine Daten an (nach {gesendet} von {len(daten)} Byte, {timeout_s:.0f} s)")
            gesendet += n

    def _schreiben_teil(self, puffer, laenge: int, timeout_s: float) -> int:
        """Überlapptes Schreiben mit Zeitlimit. -1 = Zeitlimit (Vorgang abgebrochen)."""
        _k32.ResetEvent(self._schreib_ereignis)
        ov = _OVERLAPPED()
        ov.hEvent = self._schreib_ereignis
        if not _k32.WriteFile(self._h, puffer, laenge, None, ctypes.byref(ov)):
            fehler = ctypes.get_last_error()
            if fehler != ERROR_IO_PENDING:
                raise UsbFehler(f"USB-Schreibfehler ({ctypes.FormatError(fehler).strip()})", fehler)
            if _k32.WaitForSingleObject(self._schreib_ereignis, int(timeout_s * 1000)) != WAIT_OBJECT_0:
                _k32.CancelIoEx(self._h, ctypes.byref(ov))
                n = ctypes.c_uint32(0)
                # Warten, bis der Vorgang wirklich zu ist (Puffer erst danach frei)
                if _k32.GetOverlappedResult(self._h, ctypes.byref(ov), ctypes.byref(n), True) and n.value:
                    return n.value
                return -1
        n = ctypes.c_uint32(0)
        if not _k32.GetOverlappedResult(self._h, ctypes.byref(ov), ctypes.byref(n), True):
            fehler = ctypes.get_last_error()
            raise UsbFehler(f"USB-Übertragung gescheitert ({ctypes.FormatError(fehler).strip()})", fehler)
        return n.value

    def status_abfragen(self, timeout_s: float = 3, ruecksetzen: bool = True) -> PtStatus:
        """Drucker zurücksetzen (Puffer leeren) und Status abfragen."""
        while self.status_lesen(0):  # Altes verwerfen
            pass
        self.schreiben((RUECKSETZEN if ruecksetzen else b"") + STATUS_ABFRAGE, timeout_s)
        ende = time.monotonic() + timeout_s
        while time.monotonic() < ende:
            status = self.status_lesen(ende - time.monotonic())
            if status is None:
                break
            if status.art == ART_ANTWORT:
                return status
        raise UsbFehler("Drucker antwortet nicht auf die Statusabfrage")
