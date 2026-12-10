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
     Schnitt nach jedem Etikett und Auswurf am Ende steuert der Agent selbst (er schickt
     die Etiketten als Brother-Rasterbefehle direkt über USB an den Drucker, am Treiber und an der
     Windows-Druckwarteschlange vorbei). Für den P-touch Editor kannst du im Treiber einstellen, was
     du willst; empfohlen: Vollschnitt an, Fortlaufender Druck an, Halbton «Binär».
   - Unten rechts in der Taskleiste erscheint das Etiketten-Symbol (orange: wartet auf Zulassung).
3. **Zulassen:** Im Inventar (als Admin) **Druckliste** öffnen. Oben steht «Neuer Drucker –
   zulassen?» mit PC-Name, Drucker und IP-Adresse → **Zulassen**. Nach ein paar Sekunden wird das
   Symbol grün.
4. **Band:** Der Drucker meldet das eingelegte Band selbst (über USB), der Agent holt nur Aufträge
   für dieses Band. Nur bei `druckweg = gdi` muss es im Inventar auf der Druckliste bei
   «Eingelegtes Band» gewählt werden.
5. **Teststreifen:** Rechtsklick auf das Symbol → **Teststreifen drucken** (oder im Inventar unter
   Druckliste → «Teststreifen zum Einstellen»). Er wird genau einmal gedruckt, auch bei einem
   Fehler nie automatisch wiederholt. Prüfen:
   - Jedes Etikett einzeln abgeschnitten, am Ende kein leeres Stück. Der PT-P710BT schneidet
     zwischen den Etiketten ganz durch, obwohl der Agent einen Halbschnitt anfordert (er hat
     offenbar keine Halbschnitt-Klinge). Im Log steht pro Etikett, welcher Schnitt gesendet wurde.
   - QR-Codes «RZ 0», «RZ 1», «RZ 2» mit dem Handy scannen (Inventar → QR-Code). Die kleinste
     Ruhezone, die sicher geht, Claude melden; sie kommt als `ETIKETT_RUHEZONE_12` auf den Server.
   - «Nur QR» mittig? Kurze Etiketten verlängert der Agent auf 26 mm, Weiss gleich verteilt.
     Sonst `[raster] mindestlaenge_mm` bzw. `ausgleich_vorne_mm` (siehe Einstellungen).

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

Menü (Rechtsklick): Status · **Druck abbrechen** (nur während des Drucks) · **Teststreifen drucken** ·
**Druckeinstellungen öffnen** (nur für `druckweg = gdi`) · **Log öffnen** · **Einstellungen öffnen** ·
**Neu koppeln** · **Beenden**.

**Druck abbrechen** sendet keine weiteren Etiketten, setzt den Drucker zurück und meldet den Auftrag
als fehlgeschlagen (er wird nicht wiederholt). Ein Etikett, das der Drucker schon im Speicher hat,
druckt er noch fertig. Ganz sofort stoppt nur der Ein/Aus-Knopf am Drucker.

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
- `[raster] mindestlaenge_mm` (Standard 26): Kürzere Etiketten verlängert der Drucker selbst, aber
  nur hinten (darum sass «Nur QR» nicht mittig). Der Agent verlängert sie vorher auf diese Länge und
  verteilt das Weiss auf beide Seiten.
- `[raster] ausgleich_vorne_mm`: falls «Nur QR» trotzdem nicht mittig ist. Rand links (a) und
  rechts (b) messen, `ausgleich_vorne_mm = (b − a) / 2` (fügt links so viel Weiss ein).
- `[drucker] rand_korrektur_erstes_mm`, `rand_korrektur_mm`: alter Ausgleich (positiv hängt hinten
  Weiss an, negativ nimmt vorne Weiss weg). Für «Nur QR» nicht mehr nötig.
- `[agent] sammeln_s = 5`: Aufträge, die kurz nacheinander kommen, auf einen Streifen.
- `[agent] autostart = false`: kein Autostart.
- `[drucker] druckweg`: `raster` (Standard, siehe unten), `gdi` (Windows-Treiber) oder `bpac`.
- `[raster] drehen = true` / `spiegeln = true`: falls der Druck auf dem Kopf steht oder gespiegelt ist.
- `[raster] rand_mm`: Vorschub vor und nach jedem Etikett (Standard 2 mm).

## Druckwege

- **raster (Standard):** Die exe schickt die Etiketten als Brother-Rasterbefehle (Raster Command
  Reference PT-P710BT) **direkt über USB** an den Drucker, an der Windows-Druckwarteschlange vorbei.
  Jede Pixelspalte des Server-PNGs ist eine Rasterzeile, die Länge ist also exakt. Schnitt nach
  jedem Etikett (Halbschnitt angefordert, der PT-P710BT schneidet ganz durch), Auswurf nach dem
  letzten. Ablauf pro Auftrag:
  1. Drucker zurücksetzen und Status abfragen (Band, Deckel, Fehler). Passt etwas nicht, wird nichts
     gesendet und der Auftrag wartet.
  2. Etikett für Etikett senden, pro Etikett eine Logzeile mit Länge und Schnitt.
  3. Warten, bis der Drucker «Druck fertig» meldet. Erst dann meldet der Agent «gedruckt»
     (die Dauer im Log ist die echte Druckzeit).
  Die Treiber-Einstellungen spielen keine Rolle. Bis 2.0.1 lief dieser Weg als RAW-Auftrag über die
  Warteschlange; das liess den Windows-Spooler abstürzen, und Windows druckte den Auftrag nach jedem
  Neustart nochmals.
- **gdi:** über den Windows-Treiber (`[drucker] druckweg = gdi`). Dann gelten die
  Treiber-Einstellungen: kein Halbschnitt (der PT-P710BT-Treiber bietet ihn nicht an), und bei
  «Fortlaufender Druck» bleibt das letzte Etikett im Drucker, bis das nächste kommt (oder
  Vorschub-Taste). Für diesen Weg «Fortlaufender Druck» aus und das Band im Inventar wählen.

**Nie doppelt drucken:** Die exe merkt sich in `auftraege.json`, welche Aufträge sie begonnen oder
gedruckt hat. Gibt der Server einen Auftrag nochmals aus (z. B. weil die Rückmeldung nicht ankam),
druckt sie ihn nicht ein zweites Mal, sondern meldet das frühere Ergebnis.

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
| «Drucker aus oder nicht per USB verbunden» | Drucker einschalten, USB-Kabel prüfen. Aufträge warten und werden danach gedruckt |
| «Drucker: Deckel offen», «kein Band» usw. | meldet der Drucker selbst. Beheben, Aufträge werden danach gedruckt |
| «belegt: Windows druckt gerade etwas anderes» | P-touch Editor druckt gerade; der Agent wartet, bis die Warteschlange leer ist |
| «Druckwarteschlange läuft nicht» | Windows-Dienst «Druckwarteschlange» ist aus. Für den Rastermodus egal, für `gdi` und den P-touch Editor: Dienste → Druckwarteschlange → Starten |
| «Drucker … ist nicht installiert» | Brother-Treiber installieren; sonst `[drucker] name` setzen |
| «Drucker hat das Ende nicht gemeldet» | Streifen prüfen. Der Auftrag gilt als fehlgeschlagen und wird nicht wiederholt; bei Bedarf neu drucken |
| «Band unbekannt» | nur bei `druckweg = gdi`: im Inventar unter Druckliste das eingelegte Band wählen |
| Druck steht auf dem Kopf oder ist gespiegelt | `[raster] drehen = true` bzw. `spiegeln = true` |
| Drucker blinkt rot nach dem Druck | Falsches Band eingelegt (der Drucker prüft die Bandbreite) → im Inventar das richtige Band wählen, Drucker aus/ein |
| Virenscanner meldet die exe | Bekanntes Problem bei PyInstaller-exe; Datei stammt aus dem GitHub-Release dieses Repos |

Ist der PC aus, bleiben Aufträge auf dem Server «wartend» und werden gedruckt, sobald der Agent
läuft. Hängt ein Auftrag länger als 5 Minuten auf «druckt», geht er zurück in die Warteschlange;
nach 3 Versuchen gilt er als fehlgeschlagen. Teststreifen gehen nie zurück, sie werden gleich als
fehlgeschlagen markiert. Kommt die Rückmeldung des Agents doch noch, übernimmt der Server sie.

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
