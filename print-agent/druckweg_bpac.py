"""
Variante A: Drucken über das Brother b-PAC SDK (COM, «bpac.Document»).

Voraussetzungen: b-PAC Client Component in derselben Bitness wie Python (64-bit),
eine .lbx-Vorlage aus dem P-touch Editor mit einem Bildobjekt (Name: siehe Konfig
[bpac] objekt), Etikettenlänge «Auto», Bildobjekt so hoch wie der bedruckbare Bereich.

Massstab: Der Agent kennt die Einheit der b-PAC-Objektmasse nicht sicher. Er liest
darum die Höhe des Bildobjekts aus der Vorlage und setzt sie gleich der Höhe des PNGs
(beide = bedruckbare Höhe). Daraus folgt die Breite in derselben Einheit.

Schnitt: Kettendruck mit Halbschnitt zwischen den Etiketten und Vollschnitt am Ende über
die StartPrint-Optionen. bpoHalfCut | bpoChainPrint = 0x600 (laut Brother-FAQ).
Den Wert für «Vollschnitt am Ende» (bpoCutAtEnd) bitte in der b-PAC-Hilfe prüfen und in
der Konfiguration [bpac] optionen_kette eintragen.
"""

import logging
import tempfile
from pathlib import Path


from gemeinsam import DruckFehler, Druckerstatus, NichtBereit, bandbreite_aus_text

log = logging.getLogger("agent.bpac")


class BpacDruckweg:
    name = "b-PAC"

    def __init__(self, konfig):
        try:
            import pythoncom  # noqa: F401  (pywin32)
            import win32com.client  # noqa: F401
        except ImportError as e:
            raise SystemExit("pywin32 fehlt: pip install -r requirements.txt") from e

        self.drucker = konfig.get("drucker", "name")
        # Eine Vorlage pro Bandbreite (vorlage_12, vorlage_24, …), sonst «vorlage»
        self.vorlagen = {}
        for schluessel, wert in konfig.items("bpac"):
            if schluessel == "vorlage" or schluessel.startswith("vorlage_"):
                pfad = Path(wert.strip()).expanduser()
                if not pfad.is_absolute():
                    pfad = Path(__file__).resolve().parent / pfad
                self.vorlagen[schluessel] = pfad
        self.objekt = konfig.get("bpac", "objekt", fallback="bild")
        self.optionen_kette = int(konfig.get("bpac", "optionen_kette", fallback="0x600"), 0)
        self.optionen_einzeln = int(konfig.get("bpac", "optionen_einzeln", fallback="0x1"), 0)
        self.temp = Path(tempfile.gettempdir()) / "inventar-druck-agent"
        self.temp.mkdir(exist_ok=True)

        if not self.vorlagen:
            raise SystemExit("In config.ini fehlt [bpac] vorlage_24 (bzw. vorlage_12, vorlage_18 oder vorlage)")
        for pfad in self.vorlagen.values():
            if not pfad.exists():
                raise SystemExit(f"b-PAC-Vorlage nicht gefunden: {pfad}")

    def vorlage(self, bandbreite: int) -> Path:
        pfad = self.vorlagen.get(f"vorlage_{bandbreite}") or self.vorlagen.get("vorlage")
        if not pfad:
            raise NichtBereit(f"Keine b-PAC-Vorlage für {bandbreite}-mm-Band ([bpac] vorlage_{bandbreite}).")
        return pfad

    def _dokument(self):
        import pythoncom
        import win32com.client

        pythoncom.CoInitialize()
        try:
            doc = win32com.client.Dispatch("bpac.Document")
        except Exception as e:
            raise DruckFehler(
                "b-PAC nicht verfügbar (bpac.Document). Ist der b-PAC Client in 64-bit installiert? " + str(e)
            ) from e
        return doc

    def status(self) -> Druckerstatus:
        doc = self._dokument()
        try:
            drucker = doc.Printer
            online = bool(drucker.IsPrinterOnline(self.drucker))
            medium = None
            if online:
                # Liest das eingelegte Band, z. B. «24mm»
                try:
                    medium = drucker.GetMediaName()
                except Exception as e:  # nicht jede b-PAC-Version kann das
                    log.debug("GetMediaName nicht möglich: %s", e)
            band = bandbreite_aus_text(medium)
            if not online:
                return Druckerstatus(False, None, "offline")
            return Druckerstatus(True, band, f"bereit, {medium or 'Band unbekannt'}")
        except Exception as e:
            return Druckerstatus(False, None, f"Status nicht lesbar: {e}")

    def drucken(self, auftrag: dict, bilder: list) -> None:
        vorlage = self.vorlage(auftrag["bandbreite"])
        doc = self._dokument()
        if not doc.Open(str(vorlage)):
            raise DruckFehler(f"Vorlage {vorlage} lässt sich nicht öffnen.")
        try:
            if not doc.SetPrinter(self.drucker, False):
                raise NichtBereit(f"Drucker «{self.drucker}» nicht gefunden.")
            if not doc.Printer.IsPrinterOnline(self.drucker):
                raise NichtBereit("Drucker offline.")

            obj = doc.GetObject(self.objekt)
            if obj is None:
                raise DruckFehler(f"Bildobjekt «{self.objekt}» fehlt in der Vorlage.")

            # Massstab aus der Vorlage: Objekthöhe = bedruckbare Höhe = PNG-Höhe
            einheit_pro_px = float(obj.Height) / bilder[0].height
            log.debug("Vorlage: Objekt X=%s Y=%s B=%s H=%s → %.4f Einheiten/px",
                      obj.X, obj.Y, obj.Width, obj.Height, einheit_pro_px)

            optionen = self.optionen_einzeln if auftrag.get("schnitt") == "einzeln" else self.optionen_kette
            if not doc.StartPrint(f"Inventar #{auftrag['id']}", optionen):
                raise DruckFehler(f"StartPrint fehlgeschlagen ({self._fehler(doc)}).")

            for i, bild in enumerate(bilder, start=1):
                datei = self.temp / f"etikett-{auftrag['id']}-{i}.bmp"
                bild.convert("1").save(datei)
                obj.Width = round(bild.width * einheit_pro_px)
                # Option 4: Bild ersetzen, Seitenverhältnis behalten (b-PAC 3, laut Brother-FAQ)
                obj.SetData(0, str(datei), 4)
                if not doc.PrintOut(1, optionen):
                    doc.EndPrint()
                    raise DruckFehler(f"PrintOut bei Etikett {i} fehlgeschlagen ({self._fehler(doc)}).")

            if not doc.EndPrint():
                raise DruckFehler(f"EndPrint fehlgeschlagen ({self._fehler(doc)}).")
        finally:
            try:
                doc.Close()
            except Exception:
                pass
            for datei in self.temp.glob(f"etikett-{auftrag['id']}-*.bmp"):
                datei.unlink(missing_ok=True)

    @staticmethod
    def _fehler(doc) -> str:
        for quelle in (doc, getattr(doc, "Printer", None)):
            code = getattr(quelle, "ErrorCode", None) if quelle is not None else None
            if code:
                return f"Fehlercode {code}"
        return "ohne Fehlercode"

    def diagnose(self) -> list:
        zeilen = []
        doc = self._dokument()
        zeilen.append("b-PAC: bpac.Document lässt sich erzeugen")
        drucker = doc.Printer
        try:
            installiert = list(drucker.GetInstalledPrinters() or [])
            zeilen.append(f"b-PAC sieht Drucker: {installiert}")
        except Exception as e:
            zeilen.append(f"GetInstalledPrinters nicht möglich: {e}")
        zeilen.append(f"online: {drucker.IsPrinterOnline(self.drucker)}")
        try:
            zeilen.append(f"Band (GetMediaName): {drucker.GetMediaName()!r}")
        except Exception as e:
            zeilen.append(f"GetMediaName nicht möglich: {e}")
        for name, pfad in self.vorlagen.items():
            zeilen.append(f"{name}: {pfad}")
            if not doc.Open(str(pfad)):
                zeilen.append("  FEHLER: Vorlage lässt sich nicht öffnen")
                continue
            obj = doc.GetObject(self.objekt)
            if obj is None:
                zeilen.append(f"  FEHLER: Objekt «{self.objekt}» fehlt in der Vorlage")
            else:
                zeilen.append(f"  Objekt «{self.objekt}»: X={obj.X} Y={obj.Y} Breite={obj.Width} Höhe={obj.Height}")
            for feld in ("Width", "Length"):
                zeilen.append(f"  Dokument {feld}: {getattr(doc, feld, 'unbekannt')}")
            doc.Close()
        return zeilen
