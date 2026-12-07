"""Brother-P-touch-Drucker in der Windows-Druckerliste finden."""

import re
from typing import Iterable, Optional, Tuple

_PT = re.compile(r"\bpt[-\s]?[a-z]?\d", re.IGNORECASE)  # PT-P710BT, PT-P750W, PT-E550W, PT P900 …


def ist_ptouch(name: str, treiber: str = "") -> bool:
    text = f"{name} {treiber}"
    return "brother" in text.lower() and bool(_PT.search(text))


def waehlen(drucker: Iterable[Tuple[str, str]]) -> Optional[str]:
    """Erster Brother-PT-Drucker aus (Name, Treiber)-Paaren, sonst None."""
    for name, treiber in drucker:
        if ist_ptouch(name, treiber):
            return name
    return None


def alle() -> list:
    """(Name, Treiber) aller installierten Drucker (Windows)."""
    import win32print

    flags = win32print.PRINTER_ENUM_LOCAL | win32print.PRINTER_ENUM_CONNECTIONS
    return [(p["pPrinterName"], p["pDriverName"]) for p in win32print.EnumPrinters(flags, None, 2)]


def finden() -> Optional[str]:
    return waehlen(alle())
