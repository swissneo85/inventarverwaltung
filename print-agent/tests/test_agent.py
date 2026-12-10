"""
Tests für die Logik des Agents ohne Drucker und ohne Server (laufen auch unter Linux in CI).
Aufruf im Ordner print-agent: python -m unittest discover -s tests
"""

import base64
import io
import sys
import tempfile
import time
import unittest
from pathlib import Path

import requests
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import agent as agent_modul  # noqa: E402
import konfig as konfig_modul  # noqa: E402
from drucker_suche import ist_ptouch, waehlen  # noqa: E402
from gemeinsam import DruckFehler, Druckerstatus, NichtBereit, bandbreite_aus_text, mm_zu_px, rand_korrigieren  # noqa: E402
from kopplung import NichtGekoppelt, TokenSpeicher  # noqa: E402


def png(breite=40, hoehe=20, schwarz_ab=10) -> str:
    bild = Image.new("1", (breite, hoehe), 1)
    for x in range(schwarz_ab, breite - schwarz_ab):
        for y in range(hoehe):
            bild.putpixel((x, y), 0)
    puffer = io.BytesIO()
    bild.save(puffer, "PNG")
    return base64.b64encode(puffer.getvalue()).decode()


def auftrag(id_=1, anzahl=2, band=24, schnitt="kette"):
    return {
        "id": id_, "bandbreite": band, "vorlage": "nur_qr", "schnitt": schnitt,
        "etiketten": [{"position": i + 1, "kennung": f"I{i}", "png_base64": png()} for i in range(anzahl)],
    }


class FalscherServer:
    def __init__(self, auftraege=(), kopplung="zugelassen", band_server=None):
        self.auftraege = list(auftraege)
        self.kopplung = kopplung
        self.band_server = band_server
        self.meldungen, self.heartbeats, self.abgeholt_mit, self.kopplungen = [], [], [], []
        self.melden_kaputt = False
        self.melden_abgelehnt = False
        self.heartbeat_fehler = None
        self.token = None
        self.name = "PC"
        self.url = "http://test"

    def token_setzen(self, token):
        self.token = token

    def koppeln(self, token, drucker):
        self.kopplungen.append((token, drucker))
        return self.kopplung

    def heartbeat(self, band, status, drucker):
        if self.heartbeat_fehler:
            raise self.heartbeat_fehler
        self.heartbeats.append((band, status.text, drucker))
        return {"offen": len(self.auftraege), "bandbreite": band or self.band_server}

    def abholen(self, band):
        self.abgeholt_mit.append(band)
        return self.auftraege.pop(0) if self.auftraege else None

    def melden(self, auftrag_id, status, meldung=None):
        if self.melden_kaputt:
            raise requests.ConnectionError("weg")
        if self.melden_abgelehnt:
            raise agent_modul.EndgueltigAbgelehnt("409: nicht in Arbeit")
        self.meldungen.append((auftrag_id, status, meldung))


class FalscherDruckweg:
    name = "Test"
    drucker = "Brother PT-P710BT"

    def __init__(self, status=None, fehler=None):
        self._status = status or Druckerstatus(True, 24, "bereit, 24mm")
        self.fehler = fehler
        self.gedruckt = []
        self.abgebrochen = False

    def status(self):
        return self._status

    def abbrechen(self):
        self.abgebrochen = True

    def drucken(self, auftrag, bilder):
        if self.fehler:
            raise self.fehler
        self.gedruckt.append((auftrag, bilder))


class Agent(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.speicher = TokenSpeicher(Path(self.tmp.name) / "token.dat")

    def tearDown(self):
        self.tmp.cleanup()

    def agent(self, server, weg=None, **drucker):
        konfig = konfig_modul.laden(Path(self.tmp.name) / "fehlt.ini")
        for k, v in drucker.items():
            konfig.set("drucker", k, str(v))
        weg = weg or FalscherDruckweg()

        def fabrik():
            if weg == "keiner":
                raise agent_modul.KeinDrucker("keiner")
            return weg

        a = agent_modul.Agent(konfig, server, self.speicher, fabrik)
        a.intervall = 0
        return a


class DruckenTest(Agent):
    def test_druckt_auftrag_als_einen_streifen_und_meldet_done(self):
        server, weg = FalscherServer([auftrag(7, 3)]), FalscherDruckweg()
        a = self.agent(server, weg)
        a.laufen(einmal=True)

        self.assertEqual(1, len(weg.gedruckt))
        streifen, bilder = weg.gedruckt[0]
        self.assertEqual(3, len(bilder))
        self.assertEqual("kette", streifen["schnitt"])
        self.assertEqual([(7, "done", None)], server.meldungen)
        self.assertEqual([24], server.abgeholt_mit)  # nur Aufträge fürs eingelegte Band
        self.assertEqual("bereit", a.zustand)

    def test_drucker_nicht_bereit_holt_nichts_ab(self):
        server = FalscherServer([auftrag()])
        a = self.agent(server, FalscherDruckweg(Druckerstatus(False, None, "offline")))
        a.laufen(einmal=True)

        self.assertEqual([], server.abgeholt_mit)
        self.assertEqual([(None, "offline", "Brother PT-P710BT")], server.heartbeats)
        self.assertEqual("fehler", a.zustand)

    def test_ohne_bekanntes_band_wird_nichts_geholt(self):
        server = FalscherServer([auftrag()])
        a = self.agent(server, FalscherDruckweg(Druckerstatus(True, None, "bereit, Band unbekannt")))
        a.laufen(einmal=True)

        self.assertEqual([], server.abgeholt_mit)
        self.assertIn("Band unbekannt", a.zustand_text)

    def test_band_aus_der_web_app(self):
        server = FalscherServer([auftrag(band=12)], band_server=12)
        weg = FalscherDruckweg(Druckerstatus(True, None, "bereit, Band unbekannt"))
        self.agent(server, weg).laufen(einmal=True)

        # Der Agent kennt das Band nicht, der Server wählt nach dem eingestellten
        self.assertEqual([None], server.abgeholt_mit)
        self.assertEqual(1, len(weg.gedruckt))

    def test_kein_drucker_meldet_das_dem_server(self):
        server = FalscherServer([auftrag()])
        a = self.agent(server, "keiner")
        a.laufen(einmal=True)

        self.assertEqual([(None, "kein Brother-P-touch-Drucker gefunden", None)], server.heartbeats)
        self.assertEqual([], server.abgeholt_mit)

    def test_druckfehler_meldet_failed(self):
        server = FalscherServer([auftrag(3)])
        self.agent(server, FalscherDruckweg(fehler=DruckFehler("Band leer"))).laufen(einmal=True)
        self.assertEqual([(3, "failed", "Band leer")], server.meldungen)

    def test_nicht_bereit_beim_drucken_gibt_auftrag_zurueck(self):
        server = FalscherServer([auftrag(4)])
        self.agent(server, FalscherDruckweg(fehler=NichtBereit("Deckel offen"))).laufen(einmal=True)
        self.assertEqual([(4, "zurueck", "Deckel offen")], server.meldungen)

    def test_meldung_wird_nachgeholt_wenn_server_weg_war(self):
        server = FalscherServer([auftrag(5)])
        server.melden_kaputt = True
        a = self.agent(server)
        a.laufen(einmal=True)
        self.assertEqual([], server.meldungen)

        server.melden_kaputt = False
        a.laufen(einmal=True)
        self.assertEqual([(5, "done", None)], server.meldungen)

    def test_server_nicht_erreichbar(self):
        server = FalscherServer()
        server.heartbeat_fehler = requests.ConnectionError("weg")
        a = self.agent(server)
        a.laufen(einmal=True)
        self.assertEqual("fehler", a.zustand)
        self.assertIn("nicht erreichbar", a.zustand_text)

    def test_feste_bandbreite_aus_konfig(self):
        server = FalscherServer()
        self.agent(server, FalscherDruckweg(Druckerstatus(True, None, "bereit")), bandbreite=12).laufen(einmal=True)
        self.assertEqual([12], server.abgeholt_mit)

    def test_derselbe_auftrag_wird_nie_zweimal_gedruckt(self):
        # Server gibt #8 nach Zeitüberschreitung nochmals aus (Meldung kam nicht an)
        server, weg = FalscherServer([auftrag(8), auftrag(8)]), FalscherDruckweg()
        a = self.agent(server, weg)
        a.laufen(einmal=True)
        a.laufen(einmal=True)

        self.assertEqual(1, len(weg.gedruckt))
        self.assertEqual([(8, "done", None), (8, "done", None)], server.meldungen)

    def test_auftragsbuch_ueberlebt_neustart(self):
        pfad = Path(self.tmp.name) / "auftraege.json"
        buch = agent_modul.Auftragsbuch(pfad)
        buch.setzen(9, agent_modul.Auftragsbuch.BEGONNEN)

        # Agent neu gestartet, mitten im Druck unterbrochen: nicht wiederholen, sondern failed
        server, weg = FalscherServer([auftrag(9)]), FalscherDruckweg()
        a = self.agent(server, weg)
        a.buch = agent_modul.Auftragsbuch(pfad)
        a.laufen(einmal=True)

        self.assertEqual([], weg.gedruckt)
        self.assertEqual(9, server.meldungen[0][0])
        self.assertEqual("failed", server.meldungen[0][1])
        self.assertIn("nicht abgeschlossen", server.meldungen[0][2])

    def test_nicht_bereit_darf_spaeter_gedruckt_werden(self):
        server = FalscherServer([auftrag(10)])
        weg = FalscherDruckweg(fehler=NichtBereit("Deckel offen"))
        a = self.agent(server, weg)
        a.laufen(einmal=True)
        self.assertEqual((None, None), a.buch.stand(10))

        weg.fehler = None
        server.auftraege = [auftrag(10)]
        a.laufen(einmal=True)
        self.assertEqual(1, len(weg.gedruckt))

    def test_kennungen_fuers_log(self):
        server, weg = FalscherServer([auftrag(11, 2)]), FalscherDruckweg()
        self.agent(server, weg).laufen(einmal=True)
        self.assertEqual(["#11/1 I0", "#11/2 I1"], weg.gedruckt[0][0]["kennungen"])

    def test_abgelehnte_meldung_wird_nicht_wiederholt(self):
        server = FalscherServer([auftrag(12)])
        server.melden_abgelehnt = True
        a = self.agent(server)
        a.laufen(einmal=True)
        self.assertEqual([], a.offene_meldungen)

    def test_abbrechen_geht_an_den_druckweg(self):
        weg = FalscherDruckweg()
        a = self.agent(FalscherServer(), weg)
        a.laufen(einmal=True)
        a.abbrechen()
        self.assertTrue(weg.abgebrochen)

    def test_rand_korrektur_nur_beim_ersten_etikett(self):
        server, weg = FalscherServer([auftrag(1, 2)]), FalscherDruckweg()
        self.agent(server, weg, rand_korrektur_erstes_mm=2.0).laufen(einmal=True)
        _, bilder = weg.gedruckt[0]
        self.assertEqual(40 + mm_zu_px(2.0), bilder[0].width)
        self.assertEqual(40, bilder[1].width)


class KopplungTest(Agent):
    def test_erster_start_erzeugt_token_und_wartet(self):
        server = FalscherServer([auftrag()], kopplung="wartet")
        a = self.agent(server)
        a.laufen(einmal=True)

        token = self.speicher.laden()
        self.assertGreaterEqual(len(token), 32)
        self.assertEqual([(token, "Brother PT-P710BT")], server.kopplungen)
        self.assertEqual(token, server.token)
        self.assertEqual([], server.heartbeats)  # vor der Zulassung nichts
        self.assertEqual("nicht_gekoppelt", a.zustand)

        # Admin lässt zu: nächster Durchgang druckt, mit demselben Token
        server.kopplung = "zugelassen"
        a.laufen(einmal=True)
        self.assertEqual(token, server.kopplungen[-1][0])
        self.assertEqual([(1, "done", None)], server.meldungen)

    def test_abgelehnt(self):
        a = self.agent(FalscherServer(kopplung="abgelehnt"))
        a.laufen(einmal=True)
        self.assertIn("Abgelehnt", a.zustand_text)

    def test_im_inventar_entfernt_neues_token(self):
        server = FalscherServer()
        a = self.agent(server)
        a.laufen(einmal=True)
        altes = self.speicher.laden()

        server.heartbeat_fehler = NichtGekoppelt("unbekannt")
        a.laufen(einmal=True)
        self.assertIsNone(self.speicher.laden())

        server.heartbeat_fehler = None
        server.kopplung = "wartet"
        a.laufen(einmal=True)
        self.assertNotEqual(altes, self.speicher.laden())
        self.assertEqual("nicht_gekoppelt", a.zustand)

    def test_token_speicher(self):
        self.assertIsNone(self.speicher.laden())
        t = self.speicher.holen_oder_erzeugen()
        self.assertEqual(t, TokenSpeicher(self.speicher.pfad).laden())
        self.assertEqual(t, self.speicher.holen_oder_erzeugen())
        self.speicher.loeschen()
        self.assertIsNone(self.speicher.laden())


class GemeinsamTest(unittest.TestCase):
    def test_bandbreite_aus_text(self):
        self.assertEqual(24, bandbreite_aus_text("24mm"))
        self.assertEqual(12, bandbreite_aus_text('12 mm (0.47")'))
        self.assertEqual(18, bandbreite_aus_text("TZe 18mm"))
        self.assertIsNone(bandbreite_aus_text(""))
        self.assertIsNone(bandbreite_aus_text("unbekannt"))

    def test_negative_korrektur_schneidet_nur_weiss_weg(self):
        bild = Image.open(io.BytesIO(base64.b64decode(png(40, 20, 10))))
        self.assertEqual(40 - 7, rand_korrigieren(bild, -7 * 25.4 / 180).width)
        # Mehr als der weisse Rand: höchstens bis zum ersten Schwarz
        self.assertEqual(30, rand_korrigieren(bild, -10).width)

    def test_drucker_suche(self):
        drucker = [
            ("Microsoft Print to PDF", "Microsoft Print To PDF"),
            ("Brother MFC-L2710DW series", "Brother MFC-L2710DW series"),
            ("Etiketten", "Brother PT-P710BT"),
            ("Brother PT-P750W", "Brother PT-P750W"),
        ]
        self.assertEqual("Etiketten", waehlen(drucker))
        self.assertTrue(ist_ptouch("Brother PT-P710BT"))
        self.assertTrue(ist_ptouch("Brother PT P900W"))
        self.assertFalse(ist_ptouch("Brother MFC-L2710DW"))
        self.assertFalse(ist_ptouch("Dymo LabelWriter", "PT-irgendwas"))
        self.assertIsNone(waehlen([("HP LaserJet", "HP")]))

    def test_konfig_standards_ohne_datei(self):
        with tempfile.TemporaryDirectory() as tmp:
            k = konfig_modul.laden(Path(tmp) / "fehlt.ini")
            self.assertEqual("http://192.168.10.7:8080", k.get("server", "url"))
            self.assertEqual("raster", k.get("drucker", "druckweg"))

            # Die angelegte Vorlage ist komplett auskommentiert: ändert nichts
            ini = Path(tmp) / "druck-agent.ini"
            konfig_modul.vorlage_anlegen(ini)
            self.assertEqual("http://192.168.10.7:8080", konfig_modul.laden(ini).get("server", "url"))

            ini.write_text("[server]\nurl = http://anders:1\n", encoding="utf-8")
            self.assertEqual("http://anders:1", konfig_modul.laden(ini).get("server", "url"))
            self.assertEqual("raster", konfig_modul.laden(ini).get("drucker", "druckweg"))


class RasterTest(unittest.TestCase):
    """Brother-Rasterbefehle (druckweg_raster) ohne Drucker."""

    def bild(self, breite=5, hoehe=112):
        b = Image.new("1", (breite, hoehe), 1)
        b.putpixel((1, 0), 0)  # Spalte 1, oberste Zeile
        b.putpixel((2, hoehe - 1), 0)  # Spalte 2, unterste Zeile
        return b

    def test_rasterzeilen_mittig_eine_zeile_pro_pixelspalte(self):
        from druckweg_raster import rasterzeilen

        z = rasterzeilen(self.bild(), 18)
        self.assertEqual(5, len(z))
        self.assertTrue(all(len(zeile) == 16 for zeile in z))
        self.assertEqual(bytes(16), z[0])
        # 18 mm: bedruckbar ab Punkt 8 → oberste Bildzeile = Punkt 8, unterste = Punkt 119
        self.assertEqual(0x80, z[1][1])
        self.assertEqual(0x01, z[2][14])

        # 12 mm: 70 Punkte ab Punkt 29
        z12 = rasterzeilen(self.bild(hoehe=70), 12)
        self.assertEqual(0x80 >> 5, z12[1][3])  # Punkt 29
        with self.assertRaises(DruckFehler):
            rasterzeilen(self.bild(hoehe=112), 12)

    def test_kette_halbschnitt_letztes_etikett_auswerfen(self):
        from druckweg_raster import befehle

        d = befehle([self.bild(), self.bild(), self.bild()], 18, "kette", 14)
        self.assertTrue(d.startswith(bytes(100) + b"\x1b@\x1bia\x01"))
        self.assertEqual(3, d.count(b"\x1biz"))
        self.assertEqual(3, d.count(b"\x1biK\x0c"))  # Halbschnitt + kein Kettendruck
        self.assertEqual(3, d.count(b"\x1biM\x40"))  # Auto-Schnitt
        self.assertEqual(3, d.count(b"\x1bid\x0e\x00"))  # 14 Punkte Rand
        self.assertTrue(d.endswith(b"\x1a"))  # letztes Etikett: drucken mit Auswurf
        self.assertEqual(2, d.count(b"Z\x0c"))  # davor: weiteres Etikett folgt
        # Druckinformation: Breite 18 mm, 5 Rasterzeilen, erste Seite 0, danach 1
        i = d.index(b"\x1biz")
        self.assertEqual(bytes([0x84, 0, 18, 0, 5, 0, 0, 0, 0, 0]), d[i + 3:i + 13])
        j = d.index(b"\x1biz", i + 1)
        self.assertEqual(1, d[j + 11])
        # Gefüllte Spalten als «G» mit 17 Bytes (PackBits-Kopf + 16), leere als «Z»
        self.assertIn(b"G\x11\x00\x0f", d)

    def test_einzeln_ohne_halbschnitt(self):
        from druckweg_raster import befehle

        d = befehle([self.bild(), self.bild()], 18, "einzeln")
        self.assertEqual(2, d.count(b"\x1biK\x08"))
        self.assertNotIn(b"\x1biK\x0c", d)

    def test_falsches_band_wird_abgewiesen(self):
        from druckweg_raster import befehle

        with self.assertRaises(DruckFehler):
            befehle([self.bild()], 15)
        with self.assertRaises(DruckFehler):
            befehle([], 18)

    def test_ausgleich_vorne_setzt_leere_zeilen_davor(self):
        from druckweg_raster import etikett_befehle

        d = etikett_befehle(self.bild(), 18, True, True, vorne_punkte=7)
        # Druckinformation zählt die 7 leeren Zeilen mit: 5 + 7 = 12
        self.assertEqual(bytes([12, 0, 0, 0]), d[7:11])
        # Raster beginnt mit 7 + 1 leeren Zeilen (Spalte 0 des Bildes ist leer), dann «G»
        raster = d[d.index(b"M\x02") + 2:]
        self.assertTrue(raster.startswith(b"Z" * 8 + b"G"))

    def test_kurze_etiketten_auf_mindestlaenge_beidseitig(self):
        from druckweg_raster import etikett_befehle, polster

        # «Nur QR» 18 mm: 112 px Bild + 2 × 14 Rand = 140; Mindestlänge 26 mm = 184 px → 44 fehlen
        self.assertEqual((22, 22), polster(112, 14, 0, mm_zu_px(26)))
        self.assertEqual((22, 23), polster(111, 14, 0, mm_zu_px(26)))
        # Lange Etiketten bleiben, wie sie sind
        self.assertEqual((0, 0), polster(280, 14, 0, mm_zu_px(26)))
        self.assertEqual((5, 0), polster(280, 14, 5, mm_zu_px(26)))

        d = etikett_befehle(self.bild(), 18, True, True, rand_punkte=14, mindest_punkte=40)
        # 5 Bildzeilen + 2 × 14 Rand = 33 → 7 fehlen: 3 vorne, 4 hinten → 12 Rasterzeilen
        self.assertEqual(bytes([12, 0, 0, 0]), d[7:11])
        raster = d[d.index(b"M\x02") + 2:]
        self.assertTrue(raster.startswith(b"Z" * 4 + b"G"))  # 3 Polster + leere Bildspalte 0
        self.assertTrue(raster.endswith(b"Z" * 6 + b"\x1a"))  # 2 leere Bildspalten + 4 Polster

    def test_teile_pro_etikett_mit_schnitt(self):
        from druckweg_raster import KOPF, befehle, schnitt_text, teile

        t = teile([self.bild(), self.bild()], 18, "kette")
        self.assertEqual(2, len(t))
        self.assertTrue(t[0].endswith(b"\x0c"))
        self.assertTrue(t[1].endswith(b"\x1a"))
        self.assertEqual(KOPF + t[0] + t[1], befehle([self.bild(), self.bild()], 18, "kette"))
        self.assertEqual("Schnitt (0C, Halbschnitt angefordert)", schnitt_text(False, 0x0C))
        self.assertEqual("Vollschnitt + Auswurf (1A)", schnitt_text(True, 0x0C))


class UsbStatusTest(unittest.TestCase):
    # Echte Antwort des PT-P710BT von PC-Buero (10.12.2026): 18 mm, laminiert, keine Fehler
    ANTWORT = bytes.fromhex("80 20 42 30 76 30 00 00 00 00 12 01 00 00 00 00 "
                            "00 00 00 00 00 00 00 00 01 08 00 00 00 00 00 00")

    def test_status_lesen(self):
        from usb_drucker import ART_ANTWORT, PtStatus

        s = PtStatus.lesen(self.ANTWORT)
        self.assertEqual(0x76, s.modell)
        self.assertEqual(18, s.band_mm)
        self.assertEqual(ART_ANTWORT, s.art)
        self.assertEqual([], s.fehler)
        self.assertEqual("18 mm, laminiert", s.text())

    def test_fehler_und_druck_fertig(self):
        from usb_drucker import ART_DRUCK_FERTIG, PtStatus

        roh = bytearray(self.ANTWORT)
        roh[9] = 0x10  # Deckel offen
        self.assertEqual(["Deckel offen"], PtStatus.lesen(bytes(roh)).fehler)
        roh = bytearray(self.ANTWORT)
        roh[8], roh[10], roh[11] = 0x01, 0, 0
        self.assertEqual("kein Band", PtStatus.lesen(bytes(roh)).text())
        roh = bytearray(self.ANTWORT)
        roh[18] = ART_DRUCK_FERTIG
        self.assertIn("Druck fertig", PtStatus.lesen(bytes(roh)).kurz())

    def test_unvollstaendig(self):
        from usb_drucker import PtStatus

        self.assertIsNone(PtStatus.lesen(self.ANTWORT[:20]))
        self.assertIsNone(PtStatus.lesen(b"\x00" * 32))

    def meldung(self, art, phase=1):
        from usb_drucker import PtStatus

        roh = bytearray(self.ANTWORT)
        roh[18], roh[19] = art, phase
        return PtStatus.lesen(bytes(roh))

    def test_fertig_meldungen_waehrend_des_sendens_zaehlen_mit(self):
        """Auftrag #5 (10.12.): 3 × «Druck fertig» kamen schon beim Senden, nur 1 danach."""
        from druckweg_raster import RasterDruckweg
        from usb_drucker import ART_DRUCK_FERTIG, ART_PHASENWECHSEL

        class FalscheUsb:
            def __init__(self, meldungen):
                self.meldungen = list(meldungen)

            def status_lesen(self, timeout_s):
                return self.meldungen.pop(0) if self.meldungen else None

        with tempfile.TemporaryDirectory() as tmp:
            weg = RasterDruckweg(konfig_modul.laden(Path(tmp) / "fehlt.ini"))
        weg._fertig, weg._phase = 0, None
        beim_senden = [self.meldung(ART_PHASENWECHSEL), self.meldung(ART_DRUCK_FERTIG),
                       self.meldung(ART_PHASENWECHSEL, 0)] * 3
        weg._meldungen_lesen(FalscheUsb(beim_senden))
        self.assertEqual(3, weg._fertig)

        start = time.monotonic()
        with self.assertLogs("agent.raster", "INFO") as logs:
            weg._warten(FalscheUsb([self.meldung(ART_DRUCK_FERTIG)]), 4)
        self.assertLess(time.monotonic() - start, 1)  # nicht 8 s auf Ruhe warten
        self.assertIn("alle 4 Etiketten fertig", logs.output[-1])

    def test_ohne_windows_keine_geraete(self):
        import usb_drucker

        if sys.platform != "win32":
            self.assertEqual([], usb_drucker.geraete())


class SpoolerTextTest(unittest.TestCase):
    def test_meldungen_unterscheiden(self):
        from gemeinsam import spooler_fehler_text

        class WinFehler(Exception):
            def __init__(self, code, text):
                super().__init__(code, "OpenPrinter", text)
                self.winerror, self.strerror = code, text

        self.assertIn("Druckwarteschlange läuft nicht", spooler_fehler_text(WinFehler(1722, "RPC-Server nicht verfügbar")))
        self.assertIn("nicht installiert", spooler_fehler_text(WinFehler(1801, "Ungültiger Druckername"), "PT"))
        self.assertIn("Fehler 5", spooler_fehler_text(WinFehler(5, "Zugriff verweigert"), "PT"))

if __name__ == "__main__":
    unittest.main()
