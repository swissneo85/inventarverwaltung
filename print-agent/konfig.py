"""
Konfiguration mit eingebauten Standards: Die exe läuft ohne jede Einstellung.

Überschreiben in %LOCALAPPDATA%\InventarDruckAgent\druck-agent.ini (wird beim ersten Start
mit allen Optionen auskommentiert angelegt; Tray-Menü «Einstellungen öffnen»).
"""

import configparser
import os
from pathlib import Path

# Datenordner: Konfiguration, Token, Log, installierte exe
DATEN = Path(os.environ.get("LOCALAPPDATA") or Path.home()) / "InventarDruckAgent"
INI = DATEN / "druck-agent.ini"

STANDARD = {
    "server": {
        # Interne Adresse der Inventar-VM (die Agent-API antwortet nur direkt aus dem LAN)
        "url": "http://192.168.10.7:8080",
        "timeout_s": "15",
    },
    "agent": {
        "name": "",  # leer = Computername
        "intervall_s": "4",
        "sammeln_s": "0",
        "debug": "false",
        "autostart": "true",
    },
    "drucker": {
        "name": "",  # leer = erster Brother-PT-Drucker aus der Windows-Druckerliste
        "druckweg": "raster",  # raster = direkt über USB, gdi = Windows-Treiber, bpac = b-PAC
        "bandbreite": "auto",  # auto = vom Drucker bzw. in der Web-App eingestellt; sonst 9, 12, 18, 24
        "rand_korrektur_erstes_mm": "0",
        "rand_korrektur_mm": "0",
    },
    "bpac": {
        "objekt": "bild",
        "optionen_kette": "0x600",
        "optionen_einzeln": "0x1",
    },
    "gdi": {
        "ausrichtung": "quer",
        "papierlaenge_setzen": "true",
        "zugabe_mm": "3",
    },
    "raster": {
        "rand_mm": "2",
        "ausgleich_vorne_mm": "0",
        "mindestlaenge_mm": "26",
        "drehen": "false",
        "spiegeln": "false",
        "status_intervall_s": "30",
    },
}

VORLAGE = """\
; Druck-Agent der Inventarverwaltung – Einstellungen
; Alles ist auskommentiert: Es gelten die eingebauten Standards.
; Zum Ändern das «;» vor einer Zeile entfernen, speichern und den Agent neu starten
; (Tray-Symbol → Beenden, dann druck-agent.exe wieder starten).

[server]
; url = http://192.168.10.7:8080

[agent]
; Name in der Web-App (Standard: Computername)
; name =
; Aufträge, die innerhalb so vieler Sekunden nacheinander kommen, auf einen Streifen drucken
; sammeln_s = 0
; Ausführliches Log
; debug = false
; Beim Anmelden automatisch starten
; autostart = true

[drucker]
; Name wie unter «Drucker & Scanner» (Standard: erster Brother-PT-Drucker)
; name = Brother PT-P710BT
; raster = Rasterbefehle direkt über USB an den Drucker (Standard: Schnitt nach jedem Etikett, Auswurf am Ende,
;          Band erkennt der Drucker selbst)
; gdi = Windows-Treiber (ohne Halbschnitt), bpac = Brother b-PAC SDK (braucht .lbx-Vorlagen)
; druckweg = raster
; Eingelegtes Band fest einstellen (Standard: meldet der Drucker, sonst in der Web-App wählen)
; bandbreite = 24
; Alter Rand-Ausgleich (positiv = hinten Weiss anhängen, negativ = vorne Weiss wegnehmen).
; Für «Nur QR» mittig besser [raster] ausgleich_vorne_mm.
; rand_korrektur_erstes_mm = 0
; rand_korrektur_mm = 0

[bpac]
; Eine .lbx-Vorlage pro Band mit Bildobjekt «bild» in voller Höhe
; vorlage_24 = C:\Etiketten\etikett-24.lbx
; vorlage_12 = C:\Etiketten\etikett-12.lbx
; optionen_kette = 0x600

[gdi]
; quer = Etikettenlänge ist die Seitenbreite (P-touch-Treiber), hoch = gedreht
; ausrichtung = quer
; papierlaenge_setzen = true
; So viel länger als das Etikett die Seite anlegen, damit rechts nichts abgeschnitten wird
; zugabe_mm = 3

[raster]
; Vorschub vor und nach jedem Etikett in mm (mindestens 2)
; rand_mm = 2
; Kürzere Etiketten (samt Rand) verlängert der Drucker selbst, aber nur hinten. Der Agent
; verlängert sie darum vorher auf diese Länge, Weiss gleich verteilt («Nur QR» mittig).
; mindestlaenge_mm = 26
; Falls «Nur QR» trotzdem nicht mittig ist: so viel Weiss zusätzlich VOR jedes Etikett (links).
; Rand links (a) und rechts (b) in mm messen, dann ausgleich_vorne_mm = (b − a) / 2.
; ausgleich_vorne_mm = 0
; So oft (Sekunden) Band und Fehler beim Drucker abfragen, solange er bereit ist
; status_intervall_s = 30
; Druck um 180° drehen bzw. spiegeln, falls der Drucker es falsch herum druckt
; drehen = false
; spiegeln = false
"""


def laden(pfad: Path = INI) -> configparser.ConfigParser:
    konfig = configparser.ConfigParser(interpolation=None)
    konfig.read_dict(STANDARD)
    if pfad.exists():
        konfig.read(pfad, encoding="utf-8")
    return konfig


def vorlage_anlegen(pfad: Path = INI) -> None:
    """Legt die ini mit allen Optionen auskommentiert an, falls es sie noch nicht gibt."""
    if not pfad.exists():
        pfad.parent.mkdir(parents=True, exist_ok=True)
        pfad.write_text(VORLAGE, encoding="utf-8")
