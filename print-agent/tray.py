"""Tray-Symbol mit Status (Farbe + Tooltip) und Menü."""

import logging
import os
import threading

import pystray
from PIL import Image, ImageDraw

log = logging.getLogger("agent.tray")

FARBEN = {
    "start": (156, 163, 175),          # grau
    "nicht_gekoppelt": (245, 158, 11),  # orange
    "bereit": (16, 185, 129),           # grün
    "druckt": (59, 130, 246),           # blau
    "fehler": (239, 68, 68),            # rot
}


def symbol(zustand: str, groesse: int = 64) -> Image.Image:
    """Etikett mit QR-Andeutung auf farbigem Kreis."""
    s = groesse
    bild = Image.new("RGBA", (s, s), (0, 0, 0, 0))
    d = ImageDraw.Draw(bild)
    d.ellipse((0, 0, s - 1, s - 1), fill=FARBEN.get(zustand, FARBEN["start"]))
    # weisses Etikett
    d.rounded_rectangle((s * 0.18, s * 0.30, s * 0.82, s * 0.70), radius=s * 0.06, fill="white")
    # QR-Andeutung: drei Finder-Quadrate
    m = s * 0.09
    for x, y in ((0.24, 0.36), (0.24, 0.52), (0.40, 0.36)):
        d.rectangle((s * x, s * y, s * x + m, s * y + m), fill=(31, 41, 55))
    # Textzeilen
    for y in (0.40, 0.52):
        d.rectangle((s * 0.55, s * y, s * 0.76, s * y + s * 0.05), fill=(31, 41, 55))
    return bild


class Tray:
    def __init__(self, agent, logdatei, einstellungen, druckeinstellungen_oeffnen):
        self.agent = agent
        self.logdatei = logdatei
        self.einstellungen = einstellungen
        self.druckeinstellungen_oeffnen = druckeinstellungen_oeffnen
        self.icon = pystray.Icon("druck-agent", symbol("start"), "Druck-Agent: startet …", self._menue())
        agent.bei_zustand = self.aktualisieren

    def _menue(self):
        M = pystray.MenuItem
        return pystray.Menu(
            M(lambda _: self.agent.zustand_text, None, enabled=False),
            pystray.Menu.SEPARATOR,
            M("Druck abbrechen", self._abbrechen, enabled=lambda _: self.agent.zustand == "druckt"),
            M("Teststreifen drucken", self._teststreifen, enabled=lambda _: self.agent.zustand == "bereit"),
            M("Druckeinstellungen öffnen", lambda: self.druckeinstellungen_oeffnen()),
            M("Log öffnen", lambda: os.startfile(self.logdatei)),
            M("Einstellungen öffnen", lambda: os.startfile(self.einstellungen)),
            M("Neu koppeln", self._neu_koppeln),
            pystray.Menu.SEPARATOR,
            M("Beenden", self._beenden),
        )

    def aktualisieren(self, zustand: str, text: str) -> None:
        self.icon.icon = symbol(zustand)
        self.icon.title = f"Druck-Agent: {text}"[:127]  # Windows-Tooltip höchstens 127 Zeichen
        self.icon.update_menu()

    def melden(self, text: str, titel: str = "Druck-Agent") -> None:
        try:
            self.icon.notify(text, titel)
        except Exception as e:  # Benachrichtigungen ausgeschaltet
            log.debug("Benachrichtigung nicht möglich: %s", e)

    def _teststreifen(self):
        def los():
            try:
                self.melden(self.agent.teststreifen())
            except Exception as e:
                self.melden(f"Teststreifen nicht möglich: {e}", "Druck-Agent – Fehler")
        threading.Thread(target=los, daemon=True).start()

    def _abbrechen(self):
        # Setzt nur ein Signal; der Agent bricht beim nächsten Etikett ab und setzt den Drucker zurück
        self.agent.abbrechen()
        self.melden("Druck wird abgebrochen. Ein Etikett, das der Drucker schon hat, wird noch fertig gedruckt.")

    def _neu_koppeln(self):
        self.agent.neu_koppeln()
        self.melden("Neue Kopplungsanfrage gesendet. Bitte in der Web-App unter Druckliste zulassen.")

    def _beenden(self):
        self.agent.stoppen()
        self.icon.stop()

    def laufen(self, arbeiter) -> None:
        """Tray im Hauptthread, Agent-Schleife im Hintergrund."""
        def start(icon):
            icon.visible = True
            threading.Thread(target=arbeiter, name="agent", daemon=True).start()
        self.icon.run(setup=start)
