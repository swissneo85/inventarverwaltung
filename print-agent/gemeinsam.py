"""Gemeinsame Typen für die Druckwege (b-PAC und GDI)."""

import re
from dataclasses import dataclass
from typing import Optional

from PIL import Image

DPI = 180  # Auflösung der Etiketten-PNGs vom Server (= Druckkopf PT-P710BT)


class DruckFehler(Exception):
    """Drucken ist fehlgeschlagen. Der Auftrag wird als «failed» gemeldet."""


class NichtBereit(Exception):
    """Drucker gerade nicht bereit (aus, kein Band). Der Auftrag geht zurück in die Warteschlange."""


@dataclass
class Druckerstatus:
    bereit: bool
    bandbreite: Optional[int]  # eingelegtes Band in mm, None = unbekannt
    text: str  # für Log und Web-App, z. B. «bereit, 24 mm»


# Windows-Fehler beim Zugriff auf die Druckwarteschlange
SPOOLER_AUS = {1722, 1726, 1706, 1753, 1775}  # RPC-Server nicht verfügbar u. ä.: Spooler läuft nicht
DRUCKER_FEHLT = {1801}  # ungültiger Druckername


def spooler_fehler_text(e: Exception, drucker: str = "") -> str:
    """Windows-Fehler (pywintypes.error, OSError) → verständliche Meldung."""
    code = getattr(e, "winerror", None)
    if code is None and getattr(e, "args", None) and isinstance(e.args[0], int):
        code = e.args[0]
    if code in SPOOLER_AUS:
        return "Druckwarteschlange läuft nicht (Windows-Dienst «Druckwarteschlange» neu starten)"
    if code in DRUCKER_FEHLT:
        return f"Drucker «{drucker}» ist nicht installiert" if drucker else "Drucker ist nicht installiert"
    text = getattr(e, "strerror", None) or str(e)
    return f"Drucker «{drucker}» nicht erreichbar: {text} (Fehler {code})" if drucker else f"{text} (Fehler {code})"


def mm_zu_px(mm: float) -> int:
    return round(mm * DPI / 25.4)


def px_zu_mm(px: int) -> float:
    return px * 25.4 / DPI


def bandbreite_aus_text(text: Optional[str]) -> Optional[int]:
    """«24mm», «24 mm (0.94")», «TZe 12mm» → 24 bzw. 12."""
    if not text:
        return None
    treffer = re.search(r"(\d+(?:[.,]\d+)?)\s*mm", str(text), re.IGNORECASE)
    return round(float(treffer.group(1).replace(",", "."))) if treffer else None


def rand_korrigieren(bild: Image.Image, korrektur_mm: float) -> Image.Image:
    """
    Rand-Ausgleich, damit «Nur QR» mittig auf dem abgeschnittenen Etikett sitzt.

    Positiv: so viel Weiss hinten anhängen (gleicht einen längeren Vorlauf vorne aus).
    Negativ: so viel vom weissen Rand vorne wegnehmen (höchstens bis zum ersten Schwarz).
    """
    px = mm_zu_px(abs(korrektur_mm))
    if px == 0:
        return bild

    bild = bild.convert("1")
    if korrektur_mm > 0:
        neu = Image.new("1", (bild.width + px, bild.height), 1)
        neu.paste(bild, (0, 0))
        return neu

    # Erste Spalte mit Schwarz finden, nicht darüber hinaus schneiden
    box = bild.point(lambda p: 255 - p).getbbox()  # Bereich mit schwarzen Pixeln
    weiss_vorne = box[0] if box else bild.width
    px = min(px, weiss_vorne)
    return bild.crop((px, 0, bild.width, bild.height))
