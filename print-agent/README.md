# Druck-Agent (Etiketten für die Inventarverwaltung)

Die `druck-agent.exe` läuft auf dem Windows-PC, an dem der Brother-Etikettendrucker
(PT-P710BT) per USB hängt. Sie fragt beim Inventar-Server nach Druckaufträgen und druckt sie.
Es gibt keine eingehenden Verbindungen zum PC. Der Server rendert die Etiketten fertig, die exe
druckt sie nur.

## Kurzanleitung

**Voraussetzung:** Der Brother-Treiber für den Drucker ist installiert, der Drucker erscheint unter
Einstellungen → Bluetooth & Geräte → Drucker & Scanner. Python oder andere Programme braucht es nicht.

1. **Laden:** <https://github.com/swissneo85/inventarverwaltung/releases/latest/download/druck-agent.exe>
   (auch verlinkt im Inventar unter **Druckliste → Drucker-PCs verwalten**).
2. **Starten:** Doppelklick auf `druck-agent.exe`.
   - Windows warnt beim ersten Mal («Der Computer wurde durch Windows geschützt»), weil die exe
     nicht signiert ist: **Weitere Informationen → Trotzdem ausführen**.
   - Es erscheint ein kurzer Hinweis zum Zulassen. **Im Brother-Treiber ist nichts einzustellen:**
     Halbschnitt zwischen den Etiketten und Vollschnitt am Ende steuert der Agent selbst (er schickt
     die Etiketten als Brother-Rasterbefehle direkt an den Drucker, am Treiber vorbei). Für den
     P-touch Editor kannst du im Treiber einstellen, was du willst; empfohlen: Vollschnitt an,
     Fortlaufender Druck an, Halbton «Binär».
   - Unten rechts in der Taskleiste erscheint das Etiketten-Symbol (orange: wartet auf Zulassung).
3. **Zulassen:** Im Inventar (als Admin) **Druckliste** öffnen. Oben steht «Neuer Drucker –
   zulassen?» mit PC-Name, Drucker und IP-Adresse → **Zulassen**. Nach ein paar Sekunden wird das
   Symbol grün.
4. **Band wählen:** Der Windows-Treiber meldet das eingelegte Band nicht. Auf der Druckliste bei
   «Eingelegtes Band» 12, 18 oder 24 mm wählen und **nach jedem Bandwechsel anpassen**. Ohne
   Bandwahl druckt der Agent nichts. So landet kein 24-mm-Auftrag auf 12-mm-Band.
5. **Teststreifen:** Rechtsklick auf das Symbol → **Teststreifen drucken** (oder im Inventar unter
   Druckliste → «Teststreifen zum Einstellen»). Prüfen:
   - Halbschnitte zwischen den Etiketten, Vollschnitt am Ende.
   - QR-Codes «RZ 0», «RZ 1», «RZ 2» mit dem Handy scannen (Inventar → QR-Code). Die kleinste
     Ruhezone, die sicher geht, Claude melden; sie kommt als `ETIKETT_RUHEZONE_12` auf den Server.
   - «Nur QR» mittig? Sonst Rand-Korrektur (siehe Einstellungen).

Das ist alles. Der Agent startet ab jetzt bei jeder Anmeldung von selbst, ohne Fenster.

## Was die exe selbst erledigt

- **Installation:** Sie kopiert sich nach `%LOCALAPPDATA%\InventarDruckAgent\druck-agent.exe` und
  startet von dort. Die heruntergeladene Datei kann danach weg.
- **Autostart:** eine Aufgabe «Inventar Druck-Agent» in der Aufgabenplanung (bei Anmeldung, ohne
  Zeitlimit, Neustart nach Absturz). Geht das nicht, ein Eintrag unter
  `HKCU\…\CurrentVersion\Run`. Keine Admin-Rechte nötig.
- **Server:** `http://192.168.10.7:8080` ist eingebaut.
- **Drucker:** der erste Brother-P-touch-Drucker (PT-…) aus der Windows-Druckerliste.
- **Kopplung:** Beim ersten Start erzeugt die exe ein eigenes, zufälliges Token, speichert es
  verschlüsselt (Windows-DPAPI, nur dein Benutzer kann es lesen) und meldet sich damit beim Server.
  Erst nach «Zulassen» darf sie Aufträge holen. Die Agent-API antwortet nur auf direkte Anfragen
  aus dem LAN, nicht über die öffentlichen Domains.

## Tray-Symbol

| Farbe | Bedeutung |
|---|---|
| grün | bereit (Tooltip zeigt Drucker und Band) |
| blau | druckt |
| orange | wartet auf Zulassung, abgelehnt oder Band nicht gewählt |
| rot | Fehler: Server nicht erreichbar, Drucker aus/offline, kein Drucker gefunden, Druckfehler |
| grau | startet |

Menü (Rechtsklick): Status · **Teststreifen drucken** · **Druckeinstellungen öffnen**
(nur für den Rückfall über den Treiber) · **Log öffnen** · **Einstellungen öffnen** · **Neu koppeln** · **Beenden**.

## Aktualisieren und entfernen

- **Neue Version:** Rechtsklick → Beenden, dann die neue `druck-agent.exe` laden und starten. Sie
  ersetzt die installierte. Die Kopplung bleibt.
- **Entfernen:** Rechtsklick → Beenden, dann in PowerShell
  `& "$env:LOCALAPPDATA\InventarDruckAgent\druck-agent.exe" --autostart-entfernen`, danach den
  Ordner `%LOCALAPPDATA%\InventarDruckAgent` löschen. Im Inventar unter Druckliste → Drucker-PCs
  verwalten → Entfernen.
- **PC wechseln:** neue exe auf dem neuen PC starten und zulassen. Den alten PC im Inventar
  entfernen.

## Einstellungen (optional)

`%LOCALAPPDATA%\InventarDruckAgent\druck-agent.ini` (Tray → Einstellungen öffnen) enthält alle
Optionen, auskommentiert. Nach einer Änderung: Tray → Beenden, exe wieder starten
(`%LOCALAPPDATA%\InventarDruckAgent\druck-agent.exe`).

- `[server] url`: andere Server-Adresse.
- `[drucker] name`: bestimmter Drucker, wenn mehrere P-touch installiert sind.
- `[drucker] bandbreite = 24`: Band fest, statt in der Web-App gewählt.
- `[drucker] rand_korrektur_erstes_mm`, `rand_korrektur_mm`: «Nur QR» mittig rücken. Beim
  Teststreifen Abstand linker Schnitt → QR (a) und QR → rechter Schnitt (b) messen,
  `rand_korrektur_erstes_mm = a − b`.
- `[agent] sammeln_s = 5`: Aufträge, die kurz nacheinander kommen, auf einen Streifen.
- `[agent] autostart = false`: kein Autostart.
- `[drucker] druckweg`: `raster` (Standard, siehe unten), `gdi` (Windows-Treiber) oder `bpac`.
- `[raster] drehen = true` / `spiegeln = true`: falls der Druck auf dem Kopf steht oder gespiegelt ist.
- `[raster] rand_mm`: Vorschub vor und nach jedem Etikett (Standard 2 mm).

## Druckwege

- **raster (Standard):** Die exe schickt die Etiketten als Brother-Rasterbefehle (Raster Command
  Reference PT-P710BT) als RAW-Auftrag über die Windows-Druckwarteschlange an den Drucker. Jede
  Pixelspalte des Server-PNGs ist eine Rasterzeile, die Länge ist also exakt. Halbschnitt zwischen
  den Etiketten, Vollschnitt und Auswurf nach dem letzten. Die Treiber-Einstellungen spielen keine
  Rolle.
- **gdi (Rückfall):** Nimmt die Warteschlange keine RAW-Daten an, druckt die exe automatisch über
  den Windows-Treiber und schreibt das ins Log. Dann gelten die Treiber-Einstellungen: kein
  Halbschnitt (der PT-P710BT-Treiber bietet ihn nicht an), und bei «Fortlaufender Druck» bleibt das
  letzte Etikett im Drucker, bis das nächste kommt (oder Vorschub-Taste). Für diesen Weg
  «Fortlaufender Druck» aus.

## Fehlerbehebung

Log: Tray → **Log öffnen** (`%LOCALAPPDATA%\InventarDruckAgent\agent.log`).
Diagnose: `druck-agent.exe --diagnose` schreibt Drucker, Seitengrösse und Server-Erreichbarkeit nach
`diagnose.txt` und öffnet sie. Die Datei an Claude weitergeben, wenn etwas nicht stimmt.

| Anzeige | Ursache / Lösung |
|---|---|
| «Inventar-Server nicht erreichbar» | VM aus, PC nicht im Heimnetz (VPN?) oder `[server] url` falsch |
| «Server lehnt ab (403): Nur direkte Anfragen aus dem LAN» | Adresse zeigt auf die öffentliche Domain statt `http://192.168.10.7:8080` |
| «Zugriff nur aus dem lokalen Netz» | PC-IP nicht in `PRINT_AGENT_ALLOWED_IPS` auf der VM |
| «Wartet auf Zulassung» | Im Inventar unter Druckliste zulassen (Admin) |
| «Abgelehnt» | Im Inventar unter Drucker-PCs verwalten → Zulassen, oder Tray → Neu koppeln |
| «kein Brother-P-touch-Drucker gefunden» | Treiber installieren / Drucker einschalten; sonst `[drucker] name` setzen |
| «Drucker: offline» | USB, Strom, Deckel. Aufträge warten und werden danach gedruckt |
| «Band unbekannt» | Im Inventar unter Druckliste das eingelegte Band wählen |
| Kein Halbschnitt / letztes Etikett bleibt drin | Log: steht dort «Drucke ab jetzt über den Windows-Treiber», nimmt die Warteschlange keine RAW-Daten an. `--diagnose` an Claude |
| Druck steht auf dem Kopf oder ist gespiegelt | `[raster] drehen = true` bzw. `spiegeln = true` |
| Drucker blinkt rot nach dem Druck | Falsches Band eingelegt (der Drucker prüft die Bandbreite) → im Inventar das richtige Band wählen, Drucker aus/ein |
| Virenscanner meldet die exe | Bekanntes Problem bei PyInstaller-exe; Datei stammt aus dem GitHub-Release dieses Repos |

Ist der PC aus, bleiben Aufträge auf dem Server «wartend» und werden gedruckt, sobald der Agent
läuft. Hängt ein Auftrag länger als 5 Minuten auf «druckt», geht er zurück in die Warteschlange;
nach 3 Versuchen gilt er als fehlgeschlagen.

## Variante b-PAC (optional)

Standard ist der Rastermodus. b-PAC kann das eingelegte Band selbst melden und Kettendruck
und Halbschnitt pro Auftrag setzen, braucht aber zusätzliche Einrichtung:

1. Brother **b-PAC Client Component 64-bit** installieren
   (<https://support.brother.com/g/s/es/dev/en/bpac/download/index.html>).
2. Im P-touch Editor pro Band eine Vorlage: Länge «Auto», ein Bild mit Objektname `bild` in voller
   bedruckbarer Höhe, oben links bündig. Speichern, z. B. `C:\Etiketten\etikett-24.lbx`.
3. In der ini: `[drucker] druckweg = bpac`, `[bpac] vorlage_24 = C:\Etiketten\etikett-24.lbx`
   (und `vorlage_12`, `vorlage_18`).

Fehlt b-PAC oder eine Vorlage, druckt der Agent automatisch über den Windows-Treiber.
Vollschnitt am Ende: falls er fehlt, `[bpac] optionen_kette = 0x4000600` versuchen (bpoCutAtEnd,
nicht bestätigt).

## Entwicklung

```powershell
cd print-agent
py -3.12 -m venv .venv
.\.venv\Scripts\python -m pip install -r requirements.txt
.\.venv\Scripts\python agent.py --vordergrund      # ohne Tray, Log im Fenster
.\.venv\Scripts\python -m unittest discover -s tests -v
```

Die exe baut GitHub Actions (`.github/workflows/druck-agent.yml`) bei jedem Push mit Änderungen in
`print-agent/` (Artefakt) und als Release beim Tag `druck-agent-vX.Y.Z` (muss `VERSION` in
`agent.py` entsprechen).
