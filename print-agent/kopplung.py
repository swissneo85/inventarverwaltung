"""
Token des Agents: beim ersten Start zufällig erzeugt, lokal gespeichert (mit Windows-DPAPI
verschlüsselt, nur dieser Windows-Benutzer kann es lesen) und beim Server angemeldet.
Gültig wird es erst, wenn ein Admin den Agent in der Web-App zulässt.
"""

import logging
import secrets
from pathlib import Path
from typing import Optional

log = logging.getLogger("agent.kopplung")

_KENNUNG = b"DPAPI:"


class NichtGekoppelt(Exception):
    """Server kennt das Token nicht (unbekannt) oder hat den Agent nicht zugelassen (wartet, abgelehnt)."""

    def __init__(self, kopplung: str, meldung: str = ""):
        super().__init__(meldung or kopplung)
        self.kopplung = kopplung


def neues_token() -> str:
    return secrets.token_urlsafe(32)  # 43 Zeichen


class TokenSpeicher:
    def __init__(self, pfad: Path):
        self.pfad = pfad

    def laden(self) -> Optional[str]:
        if not self.pfad.exists():
            return None
        daten = self.pfad.read_bytes()
        try:
            if daten.startswith(_KENNUNG):
                import win32crypt

                return win32crypt.CryptUnprotectData(daten[len(_KENNUNG):], None, None, None, 0)[1].decode()
            return daten.decode().strip() or None
        except Exception as e:
            log.warning("Gespeichertes Token nicht lesbar (%s), koppele neu.", e)
            return None

    def speichern(self, token: str) -> None:
        self.pfad.parent.mkdir(parents=True, exist_ok=True)
        try:
            import win32crypt

            daten = _KENNUNG + win32crypt.CryptProtectData(token.encode(), "InventarDruckAgent", None, None, None, 0)
        except ImportError:  # nicht Windows (Tests)
            daten = token.encode()
        self.pfad.write_bytes(daten)

    def loeschen(self) -> None:
        self.pfad.unlink(missing_ok=True)

    def holen_oder_erzeugen(self) -> str:
        token = self.laden()
        if not token:
            token = neues_token()
            self.speichern(token)
        return token
