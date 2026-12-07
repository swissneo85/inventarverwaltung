"""
Tests für die Logik des Agents ohne Drucker und ohne Server (laufen auch unter Linux in CI).
Aufruf im Ordner print-agent: python -m unittest discover -s tests
"""

import base64
import configparser
import io
import sys
import unittest
from pathlib import Path

import requests
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

import agent as agent_modul  # noqa: E402
from gemeinsam import DruckFehler, Druckerstatus, NichtBereit, bandbreite_aus_text, mm_zu_px, rand_korrigieren  # noqa: E402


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
    def __init__(self, auftraege=()):
        self.auftraege = list(auftraege)
        self.meldungen = []
        self.heartbeats = []
        self.abgeholt_mit = []
        self.melden_kaputt = False

    def heartbeat(self, band, text):
        self.heartbeats.append((band, text))
        return {"offen": len(self.auftraege)}

    def abholen(self, band):
        self.abgeholt_mit.append(band)
        return self.auftraege.pop(0) if self.auftraege else None

    def melden(self, auftrag_id, status, meldung=None):
        if self.melden_kaputt:
            raise requests.ConnectionError("weg")
        self.meldungen.append((auftrag_id, status, meldung))


class FalscherDruckweg:
    name = "Test"

    def __init__(self, status=None, fehler=None):
        self._status = status or Druckerstatus(True, 24, "bereit, 24mm")
        self.fehler = fehler
        self.gedruckt = []

    def status(self):
        return self._status

    def drucken(self, auftrag, bilder):
        if self.fehler:
            raise self.fehler
        self.gedruckt.append((auftrag, bilder))


def agent(server, weg, **konfig):
    a = agent_modul.Agent.__new__(agent_modul.Agent)
    a.konfig = configparser.ConfigParser()
    a.konfig.read_dict({"drucker": {"name": "Test"}})
    a.server, a.weg = server, weg
    a.intervall, a.sammeln_s = 0, 0
    a.band_fest = konfig.get("band_fest")
    a.korrektur_erstes = konfig.get("korrektur_erstes", 0)
    a.korrektur_alle = konfig.get("korrektur_alle", 0)
    a.offene_meldungen = []
    return a


class AgentTest(unittest.TestCase):
    def test_druckt_auftrag_als_einen_streifen_und_meldet_done(self):
        server, weg = FalscherServer([auftrag(7, 3)]), FalscherDruckweg()
        self.assertTrue(agent(server, weg).durchgang())

        self.assertEqual(1, len(weg.gedruckt))
        streifen, bilder = weg.gedruckt[0]
        self.assertEqual(3, len(bilder))
        self.assertEqual("kette", streifen["schnitt"])
        self.assertEqual([(7, "done", None)], server.meldungen)
        self.assertEqual([24], server.abgeholt_mit)  # nur Aufträge fürs eingelegte Band

    def test_drucker_nicht_bereit_holt_nichts_ab(self):
        server = FalscherServer([auftrag()])
        weg = FalscherDruckweg(Druckerstatus(False, None, "offline"))

        self.assertFalse(agent(server, weg).durchgang())
        self.assertEqual([], server.abgeholt_mit)
        self.assertEqual([(None, "offline")], server.heartbeats)

    def test_druckfehler_meldet_failed(self):
        server = FalscherServer([auftrag(3)])
        agent(server, FalscherDruckweg(fehler=DruckFehler("Band leer"))).durchgang()
        self.assertEqual([(3, "failed", "Band leer")], server.meldungen)

    def test_nicht_bereit_beim_drucken_gibt_auftrag_zurueck(self):
        server = FalscherServer([auftrag(4)])
        agent(server, FalscherDruckweg(fehler=NichtBereit("Deckel offen"))).durchgang()
        self.assertEqual([(4, "zurueck", "Deckel offen")], server.meldungen)

    def test_meldung_wird_nachgeholt_wenn_server_weg_war(self):
        server = FalscherServer([auftrag(5)])
        server.melden_kaputt = True
        a = agent(server, FalscherDruckweg())
        a.durchgang()
        self.assertEqual([], server.meldungen)

        server.melden_kaputt = False
        a.durchgang()
        self.assertEqual([(5, "done", None)], server.meldungen)

    def test_feste_bandbreite_aus_konfig(self):
        server = FalscherServer()
        agent(server, FalscherDruckweg(Druckerstatus(True, None, "bereit")), band_fest=12).durchgang()
        self.assertEqual([12], server.abgeholt_mit)

    def test_rand_korrektur_nur_beim_ersten_etikett(self):
        server, weg = FalscherServer([auftrag(1, 2)]), FalscherDruckweg()
        agent(server, weg, korrektur_erstes=2.0).durchgang()
        _, bilder = weg.gedruckt[0]
        self.assertEqual(40 + mm_zu_px(2.0), bilder[0].width)
        self.assertEqual(40, bilder[1].width)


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


if __name__ == "__main__":
    unittest.main()
