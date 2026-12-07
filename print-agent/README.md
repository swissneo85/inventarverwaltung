# Druck-Agent (Etiketten für die Inventarverwaltung)

Der Agent läuft auf dem Windows-PC, an dem der **Brother PT-P710BT** per USB hängt. Er fragt
alle paar Sekunden beim Inventar-Server nach Druckaufträgen (Polling), druckt sie und meldet
das Ergebnis. Der Server rendert die Etiketten fertig als PNG; der Agent druckt sie nur.
Es gibt keine eingehenden Verbindungen zum PC.

```
Web-App / Claude (MCP) ──► Warteschlange auf dem Server ◄── Agent auf dem PC ──► PT-P710BT
                                                        (Heartbeat, Auftrag holen, Ergebnis)
```

Zwei Druckwege, umschaltbar in `config.ini`:

| | Variante A: `bpac` (empfohlen) | Variante B: `gdi` |
|---|---|---|
| Technik | Brother b-PAC SDK (COM) | normaler Windows-Treiber (GDI) |
| Kettendruck, Halbschnitt | pro Auftrag per Code | einmal als Treiber-Standard einstellen |
| Bandbreite | wird vom Drucker gelesen | fest in `config.ini` |
| Braucht | b-PAC Client Component (64-bit), `.lbx`-Vorlage | nichts extra |

Beide Wege benutzen den normalen Brother-Treiber. **Kein libusb/Zadig**: Das würde den
Brother-Treiber ersetzen und P-touch Editor unbrauchbar machen.

---

## Erster Test am PC – Schritt für Schritt

Der Agent liegt im Repo unter `C:\Users\Peter\Projekte\inventarverwaltung\print-agent`.
Alle Befehle unten in **PowerShell** in diesem Ordner:

```powershell
cd C:\Users\Peter\Projekte\inventarverwaltung\print-agent
```

### Schritt 1: Python 3.12 (64-bit) installieren

1. Von <https://www.python.org/downloads/windows/> den **Windows installer (64-bit)** für die
   neueste 3.12.x laden.
2. Im Installer **«Add python.exe to PATH»** anhaken, dann «Install Now».
3. Der Windows-Platzhalter «python» aus dem Microsoft Store kann stören: Einstellungen →
   Apps → Erweiterte App-Einstellungen → **App-Ausführungsaliase** → «python.exe» und
   «python3.exe» ausschalten.
4. Neues PowerShell-Fenster öffnen und prüfen. Es muss `64` ausgeben:

   ```powershell
   py -3.12 -c "import struct, sys; print(sys.version); print(struct.calcsize('P') * 8)"
   ```

### Schritt 2: Virtuelle Umgebung und Abhängigkeiten

```powershell
py -3.12 -m venv .venv
.\.venv\Scripts\python -m pip install --upgrade pip
.\.venv\Scripts\python -m pip install -r requirements.txt
```

Installiert werden `requests`, `Pillow` und `pywin32`. Der Ordner `.venv` ist nicht im Git.

### Schritt 3: b-PAC installieren (nur Variante A)

1. Brother Developer Center → **b-PAC** → Download:
   <https://support.brother.com/g/s/es/dev/en/bpac/download/index.html>
2. Die **b-PAC Client Component, Ver. 3.4.x, 64-bit** laden und installieren.
   Das SDK selbst ist nicht nötig, enthält aber die Hilfe mit allen Konstanten
   (Start → Brother b-PAC3 SDK).
3. **Bitness muss passen:** Python ist 64-bit, also muss auch b-PAC 64-bit sein. Mit der
   32-bit-Version kommt beim Agent «b-PAC nicht verfügbar» bzw. «Automation Server can't
   create object». Laut Brother unterstützt b-PAC 3.2 bis 3.4 den PT-P710BT in 32- und 64-bit.

### Schritt 4: `.lbx`-Vorlage im P-touch Editor anlegen (nur Variante A)

Eine Vorlage pro Bandbreite, zuerst 24 mm (danach gleich für 12 mm):

1. 24-mm-Band einlegen, P-touch Editor öffnen, neues Layout, Drucker PT-P710BT.
2. **Papier/Format:** Band 24 mm, **Länge «Auto»**, Ränder so klein wie möglich.
3. **Bild einfügen** (irgendein Bild, es wird beim Drucken ersetzt).
4. Bild markieren → Eigenschaften:
   - **Objektname: `bild`** (muss zu `[bpac] objekt` in `config.ini` passen).
   - **Höhe = ganze bedruckbare Höhe** (bei 24 mm: 18 mm), oben bündig, links bündig.
   - Seitenverhältnis nicht sperren.
5. Speichern als `print-agent\vorlage\etikett-24.lbx` (Ordner `vorlage` anlegen).
6. Dasselbe mit 12-mm-Band → `vorlage\etikett-12.lbx` (bedruckbare Höhe dort etwa 9,9 mm).

Der Agent liest die Höhe des Bildobjekts und rechnet damit die Länge jedes Etiketts aus.
Darum muss das Objekt genau die volle Höhe haben.

### Schritt 5: `config.ini` ausfüllen

```powershell
copy config.example.ini config.ini
notepad config.ini
```

- `[server] url = http://192.168.10.7:8080`
- `[server] token =` der Wert von `PRINT_AGENT_TOKEN` aus der `docker-compose.yml` auf der VM
  (bekommst du von Claude bzw. aus `/opt/inventarverwaltung/docker-compose.yml`)
- `[drucker] name =` genau wie unter Einstellungen → Drucker & Scanner (meist `Brother PT-P710BT`)
- `[drucker] druckweg = bpac` (oder `gdi`, siehe Variante B unten)
- `[bpac] vorlage_24`, `vorlage_12`: Pfade aus Schritt 4

`config.ini` enthält das Token und ist nicht im Git.

### Schritt 6: Diagnose (druckt nichts)

```powershell
.\.venv\Scripts\python agent.py --diagnose
```

Prüfen:

- `Python 3.12.x (64-bit)`
- b-PAC: `bpac.Document lässt sich erzeugen`, `online: True`, `Band (GetMediaName): '24mm'`
- `vorlage_24: … Objekt «bild»: X=… Y=… Breite=… Höhe=…`
- `Server: {'offen': 0, …}` – sonst Token/URL prüfen (`401` = Token falsch, `403` = PC nicht im LAN)

Die Ausgabe gerne an Claude weitergeben, falls etwas nicht stimmt.

### Schritt 7: Agent im Vordergrund starten (mit Logausgabe)

```powershell
.\.venv\Scripts\python agent.py --vordergrund
```

Erwartet:

```
… INFO    agent: Druck-Agent 1.0.0 gestartet: http://192.168.10.7:8080/api/print-agent, Druckweg b-PAC, Drucker «Brother PT-P710BT»
```

In der Web-App unter **Druckliste** muss jetzt «Drucker bereit · 24-mm-Band eingelegt» stehen.
Für ausführlichere Ausgaben in `config.ini` `[agent] debug = true` setzen.
Beenden mit **Ctrl+C**.

### Schritt 8: Teststreifen drucken und auswerten

Agent läuft weiter (Schritt 7). In der Web-App: **Druckliste → «Teststreifen zum Einstellen»**,
Band wählen, «Teststreifen drucken». Erst 24 mm, dann 12-mm-Band einlegen und nochmals.

Der Streifen hat vier Etiketten: **RZ 0, RZ 1, RZ 2** (gleicher QR-Code mit 0, 1 und 2 Modulen
Ruhezone) und zum Schluss **«Nur QR»**.

Prüfen:

1. **Schnitte:** Halbschnitt zwischen den Etiketten, Vollschnitt am Schluss.
   - Kein Vollschnitt am Ende: in `config.ini` `optionen_kette = 0x4000600` (bpoCutAtEnd,
     Wert in der b-PAC-Hilfe prüfen) und nochmals drucken.
2. **Länge/Massstab:** Etiketten nicht verzerrt, QR quadratisch. Sonst Höhe des Bildobjekts in
   der Vorlage prüfen (Schritt 4).
3. **Scannen (vor allem 12 mm):** Jedes Etikett mit dem Handy scannen (Web-App → QR-Code).
   Welche Ruhezone liest das Handy zuverlässig? Die kleinste, die sicher geht, ist die beste
   (grössere Module). Ergebnis an Claude melden; der Wert kommt als `ETIKETT_RUHEZONE_12` in die
   `docker-compose.yml` auf der VM.
4. **Zentrierung «Nur QR»:** Abstand vom linken Schnitt bis zum QR (**a**) und vom QR bis zum
   rechten Schnitt (**b**) messen. In `config.ini`:
   - `rand_korrektur_erstes_mm = a − b` (gilt fürs erste Etikett eines Streifens, das den längeren
     Vorlauf hat)
   - Sind auch die anderen Etiketten schief: `rand_korrektur_mm` entsprechend.
   Agent neu starten (Ctrl+C, Schritt 7) und den Teststreifen wiederholen.

Im Log steht pro Auftrag `Drucke Auftrag #… : N Etiketten auf 24 mm` und `Fertig in … s`.
In der Web-App wechselt der Auftrag auf «gedruckt».

### Schritt 9: Aufgabenplanung einrichten

Wenn der Test passt: Agent im Vordergrund mit Ctrl+C beenden, dann

```powershell
powershell -ExecutionPolicy Bypass -File .\aufgabe-einrichten.ps1
```

Das richtet die Aufgabe **«Inventar Druck-Agent»** ein: Start bei deiner Anmeldung, ohne
Fenster (`pythonw`), ohne Zeitlimit (sonst beendet Windows sie nach 3 Tagen), Neustart nach
einer Minute, falls sie abstürzt. Keine Admin-Rechte nötig. Läuft schon ein Agent, beendet sich
der zweite sofort.

Prüfen: Aufgabenplanung → «Inventar Druck-Agent» → Status «Wird ausgeführt»; in der Web-App
«Drucker bereit». Entfernen: `.\aufgabe-einrichten.ps1 -Entfernen`.

---

## Variante B: über den Windows-Treiber (`gdi`)

Falls b-PAC nicht geht:

1. In `config.ini`: `druckweg = gdi` und `bandbreite = 24` (bzw. das eingelegte Band – der
   Treiber kann es nicht melden; beim Bandwechsel anpassen und Agent neu starten).
2. **Treiber-Standards einstellen:** Einstellungen → Drucker & Scanner → Brother PT-P710BT →
   **Druckeinstellungen** → Kettendruck ein, Halbschnitt ein, automatisch schneiden ein
   (genaue Bezeichnungen je nach Treiberversion).
   **Achtung: Diese Standards gelten auch für den P-touch Editor.** Wer dort einzeln
   abgeschnittene Etiketten will, muss das im Druckdialog des Editors umstellen.
3. `python agent.py --diagnose` zeigt die Seitengrösse, die der Treiber liefert. Bei
   Ausrichtung «quer» muss `HORZRES` ungefähr die Etikettenlänge in Pixeln sein (30 mm ≈ 213)
   und `VERTRES` die bedruckbare Höhe (24 mm-Band ≈ 128). Sind sie vertauscht:
   `[gdi] ausrichtung = hoch`. Ignoriert der Treiber die Länge: `papierlaenge_setzen = false`
   ausprobieren und Claude die Diagnose zeigen.
4. Weiter mit Schritt 7.

---

## Betrieb

- **Log:** `print-agent\agent.log` (rotiert bei 1 MB, 3 alte Dateien).
- **Aktualisieren:** `git pull` im Repo, dann in der Aufgabenplanung die Aufgabe beenden und
  neu starten (oder abmelden/anmelden). Bei neuen Abhängigkeiten zuerst Schritt 2 wiederholen.
- **PC aus:** Aufträge bleiben auf dem Server «wartend» und werden gedruckt, sobald der Agent
  wieder läuft. Hängt ein Auftrag länger als 5 Minuten auf «druckt» (z. B. PC während des
  Drucks ausgeschaltet), geht er zurück in die Warteschlange; nach 3 Versuchen gilt er als
  fehlgeschlagen.
- **Falsches Band eingelegt:** Der Agent holt nur Aufträge für das eingelegte Band. Die übrigen
  warten; die Web-App zeigt «… warten auf 12-mm-Band».
- **Sammeln:** `[agent] sammeln_s = 5` druckt Aufträge, die kurz nacheinander kommen, auf einen
  Streifen (spart den Vorlauf des Schneiders). Standard: aus.

## Fehlerbehebung

| Meldung | Ursache / Lösung |
|---|---|
| `Server lehnt ab (401)` | Token in `config.ini` passt nicht zu `PRINT_AGENT_TOKEN` auf der VM |
| `Server lehnt ab (403)` | Nur direkte Anfragen aus dem LAN: `url` muss `http://192.168.10.7:8080` sein (nicht die öffentliche Domain), PC-IP in `PRINT_AGENT_ALLOWED_IPS`, kein Proxy dazwischen. Der Grund steht im Log |
| `Server lehnt ab (503)` | `PRINT_AGENT_TOKEN` auf der VM nicht gesetzt |
| `Server nicht erreichbar` | VM aus / URL falsch; der Agent versucht es automatisch weiter |
| `b-PAC nicht verfügbar` | b-PAC fehlt oder 32-bit statt 64-bit (Schritt 3) |
| `Objekt «bild» fehlt` | Objektname in der Vorlage prüfen (Schritt 4) |
| `Keine b-PAC-Vorlage für 18-mm-Band` | `vorlage_18` in `config.ini` eintragen |
| Drucker «offline» | USB, Strom, Deckel; Agent wartet und holt dann ab |

## Entwicklung

Tests der Logik (ohne Drucker, laufen auch in GitHub Actions unter Linux):

```powershell
.\.venv\Scripts\python -m unittest discover -s tests -v
```
