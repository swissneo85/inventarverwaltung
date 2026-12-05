# Bestandsaufnahme Inventarverwaltung

Stand: 5. Dezember 2026, Commit `f220568` auf `main`. Nur Ist-Zustand, es wurde nichts geändert.

---

## 1. Datenmodell

SQLite, Laravel-Migrationen in `backend/database/migrations/`. Kennungen in der Oberfläche: `R{id}` (Raum), `B{id}` (Box), `I{id}` (Gegenstand).

### Überblick

```
Room 1 ──< Box 1 ──< Item
  │                   │ ╲
  └────────< Item     │  ╲ parent_item_id (Zubehör, beliebig tief)
                      │
Category (Baum) ──< Item (category_id, subcategory_id)
Person ──< Item (person_id = Besitzer, loaned_to_person_id = ausgeliehen an)
Item ──< ItemDocument
Room / Box / Item ──< ItemImage (polymorph)
User ──< LoginLog,  User >──< Category (user_category_permissions)
```

### Standort eines Gegenstands

Ein Gegenstand hat **genau einen** Standort. Die vier Felder schliessen sich gegenseitig aus (durchgesetzt in `Item::assignTo*()` und `ItemController::update`):

| Standort | gesetzt | Rest |
|---|---|---|
| Inbox | `is_in_inbox = 1` | alle anderen NULL |
| Raum (lose) | `room_id` | `box_id`, `parent_item_id` NULL |
| Box | `box_id` | `room_id` **NULL**, der Raum ergibt sich über `box.room_id` |
| Zubehör eines anderen Gegenstands | `parent_item_id` | `room_id`, `box_id` NULL, Ort ergibt sich über den Eltern-Gegenstand |

`Item::location_path` baut daraus z. B. «I42 Spielhaus → B10 Spielzeugkiste → R3 Kinderzimmer».

### Tabellen

**rooms** (`Room`)
| Feld | Typ | Bemerkung |
|---|---|---|
| id, name, description | | |
| image | string, nullable | alt, Bilder laufen heute über `item_images` |
| sort_order | int | |
| active | bool | |

Beziehungen: `boxes()` (ohne Inbox-Boxen), `items()` (lose Gegenstände, nicht in Box, nicht Inbox), `allItems()`, `images()` (polymorph). **Kein QR-Token.**

**boxes** (`Box`)
| Feld | Typ | Bemerkung |
|---|---|---|
| id, name, description | | |
| room_id | FK rooms, nullable, `set null` | |
| is_in_inbox | bool | |
| location_detail | string | z. B. «oberstes Regal» |
| box_type | string | Kiste, Schublade, Regal … |
| qr_token | string(64), unique | |
| nfc_code | string, unique | wird nirgends verwendet |
| image, sort_order | | |

Beziehungen: `room()`, `items()`, `images()`. Boxen können nicht verschachtelt werden (keine Box in Box).

**items** (`Item`)
| Gruppe | Felder |
|---|---|
| Allgemein | name, description, category_id, subcategory_id (beide FK categories), brand, model, serial_number, article_number, ean, inventory_number |
| Standort | room_id, box_id, parent_item_id (FK items), is_in_inbox |
| Personen | person_id (Besitzer), loaned_to_person_id (ausgeliehen an), beide FK persons |
| Menge/Zustand | quantity (decimal), unit, condition, notes |
| Lebenszyklus | status (`aktiv`, `entsorgt`, `verkauft`, `verschenkt`, `verloren`, `defekt_entsorgt`), status_datum, status_notiz |
| Kauf | purchased_at, warranty_until, purchase_price (nur sichtbar mit `kaufpreis_sichtbar`), currency (CHF), purchase_location, dealer, order_number, invoice_present, invoice_file |
| Technik | image (alt), qr_token (unique) |

Beziehungen: `room()`, `box()`, `parentItem()`, `childItems()`, `category()`, `subcategory()`, `person()`, `loanedToPerson()`, `images()`, `documents()`.

**categories** (`Category`): id, name, description, parent_id (Baum), active. Beziehungen `parent()`, `children()`, `items()`.

**persons** (`Person`): id, name, is_active. Beziehungen `items()` (Besitz), `loanedItems()`.

**item_images** (`ItemImage`): polymorph `imageable_type/imageable_id` (Room, Box oder Item), filename, path, mime_type, size, sort_order. Dateien liegen auf dem NAS.

**item_documents** (`ItemDocument`): item_id (cascade), type (quittung, anleitung, garantie, foto, sonstiges), name, file_path, mime_type, file_size.

**users** (`User`): name, username, email, password, role (`admin`, `editor`, `viewer`), active, last_login_at, kaufpreis_sichtbar.

**user_category_permissions**: user_id × category_id. Schränkt ein, welche Kategorien ein Benutzer sieht (`Item::scopeVisibleToUser`).

**login_logs** (`LoginLog`): user_id, username, ip_address, user_agent, success, failure_reason, login_at.

Laravel-Systemtabellen: sessions, password_reset_tokens, cache, cache_locks, jobs, job_batches, failed_jobs, personal_access_tokens (Sanctum).

**Nebenbefund:** Die Tabelle `user_categories` existiert in der Produktiv-DB noch. Commit `8cca9cb` hat den Code dazu entfernt, die Tabelle wird aber weiterhin von `2024_01_01_000002_create_categories_table.php` angelegt. Sie ist verwaist.

---

## 2. Seiten im Frontend

Navigation: Seitenleiste am Desktop; am Handy eine untere Leiste mit Start, Gegenstände, **Scan**, Boxen, Inbox.

| Route | Seite | Was man dort tun kann |
|---|---|---|
| `/login` | Login | Anmelden mit Benutzername und Passwort |
| `/` | Dashboard | Kennzahlen (Gegenstände, Boxen, Räume, Kategorien), Garantie-Warnungen, letzte Gegenstände, Schnellaktionen «Neuer Gegenstand» und «Scannen», Link zur Inbox |
| `/items` | Gegenstände | Suchen; filtern nach Raum, Kategorie, Besitzer, Status; Zubehör ein-/ausblenden; Ansicht Liste/Tabelle/Galerie; pro Zeile «Details» und «Bearbeiten» |
| `/items/:id` | Gegenstand Detail | Alle Angaben in Abschnitten (Allgemein, Kauf & Garantie, Ausleihe, Standort, Zubehör, Dokumente, Zusätzliches), Bilder; Knopf «Bearbeiten», Links «+ … ergänzen» für fehlende Felder |
| `/items/new`, `/items/:id/edit` | Gegenstand bearbeiten | Langes Formular mit allen Feldern, Fotos und Dokumente hochladen, **Standort wählen** (Inbox / Raum / Box / Item), löschen (Admin). Entwurf bleibt erhalten, wenn man unterwegs einen neuen Raum/Box/Person anlegt |
| `/rooms` | Räume | Liste der Räume, ansehen, bearbeiten, löschen |
| `/rooms/:id` | Raum Detail | Details, Boxen im Raum, lose Gegenstände im Raum |
| `/rooms/new`, `/rooms/:id/edit` | Raum bearbeiten | Name, Beschreibung, Bilder, löschen |
| `/boxes` | Boxen | Suchen, filtern, Ansicht Liste/Tabelle/Galerie, ansehen, bearbeiten, löschen |
| `/boxes/:id` | Box Detail | Details der Box, Gegenstände darin (Liste/Tabelle/Galerie). **Keine Aktion zum Hinzufügen oder Herausnehmen** |
| `/boxes/new`, `/boxes/:id/edit` | Box bearbeiten | Name, Typ, Raum, Standortdetail, Bilder, löschen |
| `/inbox` | Inbox | Noch nicht zugeordnete Gegenstände und Boxen. Pro Zeile Raum oder Box wählen und «Zuweisen»; Mehrfachauswahl mit «Markierte zuweisen»; «Mehr laden» |
| `/loans` | Ausgeliehen | Ausgeliehene Gegenstände, gruppiert nach Person |
| `/categories` | Kategorien | Kategorienbaum, bearbeiten, löschen |
| `/categories/new`, `/:id/edit` | Kategorie bearbeiten | Name, Beschreibung, Oberkategorie |
| `/persons` | Personen | Liste, bearbeiten, löschen |
| `/persons/new`, `/:id/edit` | Person bearbeiten | Name, aktiv |
| `/scan/:token?` | QR-Code scannen | Kamera-Scanner und manuelle Eingabe, siehe Abschnitt 5 |
| `/users`, `/users/new`, `/users/:id/edit` | Benutzer (nur Admin) | Benutzer anlegen/bearbeiten, Rolle, Kaufpreis-Sichtbarkeit, Kategorie-Rechte |
| `/logs` | Login-Protokoll (nur Admin) | Anmeldeversuche |
| `/settings` | Einstellungen | Profil, Passwort ändern, Backup erstellen und wiederherstellen (ZIP) |

Zusätzlich: globale Suche in der Kopfzeile (`GlobalSearch.vue`, nutzt `/search/quick`) und ein Schnellerfassungs-Dialog (`ItemModal.vue`) auf dem Dashboard.

---

## 3. API-Routen

Datei `backend/routes/api.php`, alle unter `/api`. Rechte: **alle** = jeder eingeloggte Benutzer (auch `viewer`), **E** = `admin` + `editor`, **A** = nur `admin`.

### Öffentlich
| Methode | Pfad | Zweck |
|---|---|---|
| POST | `/login` | Anmelden (Sanctum-Token) |
| GET | `/version` | App-Version |

Ausserhalb von `/api`: `GET /health`, alles andere liefert die Vue-App aus (`web.php`).

### Lesen (alle)
| Methode | Pfad | Zweck |
|---|---|---|
| POST | `/logout`, `/refresh` | Abmelden, Token erneuern |
| GET | `/me` | eigener Benutzer |
| PUT | `/profile` | eigenes Profil |
| GET | `/dashboard/stats`, `/recent`, `/inbox`, `/warranties`, `/categories`, `/rooms` | Dashboard-Daten |
| GET | `/search`, `/search/quick` | Suche |
| POST | `/scan` | QR-Token auflösen → `{type: item\|box, data}` |
| GET | `/inbox/items`, `/inbox/boxes` | Inbox (paginiert) |
| GET | `/rooms`, `/rooms/{id}`, `/rooms/{id}/items`, `/rooms/{id}/boxes`, `/rooms/{id}/images` | Räume |
| GET | `/boxes`, `/boxes/{id}`, `/boxes/{id}/items`, `/boxes/{id}/images` | Boxen |
| GET | `/items`, `/items/field-suggestions`, `/items/filter-counts`, `/items/{id}`, `/items/{id}/images`, `/items/{id}/documents`, `/items/{id}/items` | Gegenstände |
| GET | `/loans` | Ausgeliehene Gegenstände |
| GET | `/persons/all`, `/persons`, `/persons/{id}` | Personen |
| GET | `/categories/tree`, `/categories`, `/categories/{id}`, `/categories/{id}/items` | Kategorien |

### Schreiben (E)
| Methode | Pfad | Zweck |
|---|---|---|
| POST, PUT/PATCH | `/rooms`, `/rooms/{id}` | Raum anlegen/ändern |
| POST | `/rooms/{id}/images`, `/rooms/{id}/images/reorder` | Bilder |
| POST, PUT/PATCH | `/boxes`, `/boxes/{id}` | Box anlegen/ändern |
| POST | `/boxes/{id}/assign-room` | Box in Raum stellen |
| POST | `/boxes/{id}/move-to-inbox` | Box in Inbox |
| POST | `/boxes/{id}/qr-code` | **neuen** QR-Token erzeugen, liefert PNG (Base64) |
| POST | `/boxes/{id}/images`, `…/reorder` | Bilder |
| POST, PUT/PATCH | `/items`, `/items/{id}` | Gegenstand anlegen/ändern (inkl. Standort) |
| POST | `/items/{id}/assign-room` | in Raum verschieben |
| POST | `/items/{id}/assign-box` | **in Box verschieben** (`{box_id}`) |
| POST | `/items/{id}/assign-item` | als Zubehör unter anderen Gegenstand |
| POST | `/items/{id}/move-to-inbox` | in Inbox |
| POST | `/items/{id}/qr-code` | **neuen** QR-Token erzeugen, liefert PNG (Base64) |
| POST | `/items/{id}/images`, `…/reorder`, `/items/{id}/documents` | Bilder, Dokumente |
| POST, PUT/PATCH | `/persons`, `/persons/{id}` | Personen |
| POST, PUT/PATCH | `/categories`, `/categories/{id}` | Kategorien |

### Löschen und Verwaltung (A)
| Methode | Pfad | Zweck |
|---|---|---|
| DELETE | `/rooms/{id}`, `/boxes/{id}`, `/items/{id}`, `/items/{id}/documents/{documentId}`, `/images/{imageId}`, `/persons/{id}`, `/categories/{id}` | Löschen |
| REST | `/users` (apiResource) | Benutzerverwaltung |
| GET, PUT | `/users/{id}/category-permissions` | Kategorie-Rechte |
| GET | `/logs/login`, `/logs/login/failed`, `/logs/login/stats` | Login-Protokoll |
| POST | `/admin/backup/create`, `/preview`, `/restore` | Backup & Wiederherstellung |

---

## 4. Gegenstand in eine andere Box verschieben (heute)

Das Backend kann es mit einem einzigen Aufruf (`POST /items/{id}/assign-box`). Im Frontend wird dieser Aufruf aber **nur in der Inbox** verwendet. Für alle anderen Gegenstände geht es nur über das grosse Bearbeiten-Formular.

### Weg A: Gegenstand liegt schon irgendwo (Normalfall)

Am Handy, ausgehend von einer beliebigen Seite:

| # | Aktion |
|---|---|
| 1 | Unten «Gegenstände» antippen |
| 2 | Ins Suchfeld tippen, Namen eingeben (Tastatur) |
| 3 | Beim Treffer «Bearbeiten» (Stift) antippen — oder Zeile antippen und auf der Detailseite «Bearbeiten» (+1) |
| 4 | Im Formular zum Abschnitt «Standort» scrollen, Option «Box» antippen (entfällt, wenn der Gegenstand schon in einer Box ist) |
| 5 | Box-Auswahl öffnen |
| 6 | Ziel-Box antippen (bei vielen Boxen vorher Namen tippen) |
| 7 | Ganz nach unten scrollen, «Speichern» antippen |

**Ergebnis: 5 bis 7 Klicks**, plus Tippen und zweimal Scrollen durch ein langes Formular. Danach landet man auf der Detailseite des Gegenstands, nicht wieder in der Liste. Mehrere Gegenstände nacheinander umbuchen heisst: alles von vorne.

### Weg B: Gegenstand liegt in der Inbox

| # | Aktion |
|---|---|
| 1 | «Inbox» antippen |
| 2 | Bei der Zeile «Box wählen…» öffnen |
| 3 | Box antippen |
| 4 | «Zuweisen» |

**4 Klicks**, ohne Formular. Mit Mehrfachauswahl: Häkchen setzen, «Markierte zuweisen», Box wählen, bestätigen.

### Was fehlt

- Auf der **Box-Detailseite** kann man keine Gegenstände herausnehmen oder hinzufügen.
- Auf der **Gegenstand-Detailseite** gibt es keinen Knopf «Verschieben».
- In der **Gegenstände-Liste** keine Mehrfachauswahl zum Umbuchen (gibt es nur in der Inbox).
- **Kein Umbuchen per Scan** (Gegenstand scannen → Box scannen).

---

## 5. QR-Codes und Scannen

### Was vorhanden ist

**Backend**
- `items.qr_token` und `boxes.qr_token` (je 64 Zeichen, eindeutig). Räume haben keinen QR-Token. `boxes.nfc_code` existiert, wird aber nirgends genutzt.
- `POST /items/{id}/qr-code` und `POST /boxes/{id}/qr-code` erzeugen einen **neuen** Zufalls-Token (32 Zeichen) und liefern das QR-Bild als PNG/Base64 (Paket `simplesoftwareio/simple-qrcode`). Achtung: Jeder Aufruf ersetzt den alten Token, ein bereits gedrucktes Etikett wird damit ungültig.
- Der QR-Code enthält die URL `APP_URL/scan/{token}`, in Produktion also `https://inventar.peterb.diskstation.me/scan/{token}`.
- `POST /api/scan` mit `{token}` findet den Gegenstand oder die Box zum Token.

**Frontend: `Scan.vue`** (Route `/scan/:token?`, in der unteren Handy-Leiste prominent)
- Kamera-Scanner mit `jsQR` (Rückkamera, braucht HTTPS — ist in Produktion gegeben).
- Manuelle Eingabe.
- Erkennt die Formate `I123`, `B45`, `R12` (auch klein geschrieben) und springt direkt zur Detailseite.
- Erkennt URLs und springt zum Pfad der URL.

### Was nicht funktioniert oder fehlt

Aus dem Code abgeleitet, nicht im Browser getestet:

1. **Token werden nie aufgelöst.** `Scan.vue` ruft `POST /api/scan` nirgends auf. Ein Aufruf von `/scan/<token>` endet in «Unbekannter QR-Code: …».
2. **Mit der Kamera einen App-QR-Code scannen tut nichts.** Die URL `…/scan/<token>` führt per `router.push` auf dieselbe Seite; Vue verwendet die Komponente weiter, `onMounted` läuft nicht erneut, der Token wird nicht verarbeitet (und würde ohnehin an Punkt 1 scheitern).
3. **Enter-Taste im Eingabefeld führt zu einem Fehler.** `@keydown.enter.prevent="handleScan"` übergibt das Tastatur-Ereignis statt des Textes, `handleScan` ruft darauf `.trim()` auf → JavaScript-Fehler. Nur der Knopf «Suchen» funktioniert.
4. **Ergebnis-Karte und «Letzte Scans» bleiben immer leer.** `result` und `addToRecent()` werden nie befüllt bzw. aufgerufen; das ist toter Code.
5. **Keine Oberfläche zum Erzeugen, Anzeigen oder Drucken von QR-Codes.** Die Store-Funktion `generateQrCode` in `stores/items.js` wird von keiner Seite genutzt; für Boxen gibt es gar keine. In der Produktiv-DB hat **kein** Gegenstand und **keine** Box einen QR-Token (siehe Abschnitt 6).
6. **Scannen kann nur anzeigen, nicht handeln.** Nach dem Scan landet man auf der Detailseite; Umbuchen ist von dort nicht direkt möglich (siehe Abschnitt 4).

**Was heute schon klappen würde:** Ein selbst gedrucktes Etikett, dessen QR-Code nur den Text `B12` (oder `I123`, `R3`) enthält, öffnet beim Scannen direkt die richtige Seite. Die stabile Kennung `B{id}` wäre als QR-Inhalt robuster als der Zufalls-Token, weil sie sich nie ändert.

---

## 6. Zahlen aus der Produktiv-DB

Abgefragt am 5. Dezember 2026 per `ssh inventar` mit `SELECT`-Abfragen auf `/app/data/database.sqlite`.

| Was | Anzahl |
|---|---|
| **Räume** | **24** (alle aktiv) |
| **Boxen** | **9** (alle einem Raum zugeordnet, keine in der Inbox) |
| Räume, in denen Boxen stehen | 3 |
| **Gegenstände** | **165** (163 mit Status «aktiv») |
| davon in einer Box | 35 (max. 13 in einer Box) |
| davon lose in einem Raum | 78 |
| davon Zubehör eines anderen Gegenstands | 15 |
| davon in der Inbox | 37 |
| davon ohne Standort | 0 |
| Gegenstände mit QR-Token | 0 |
| Boxen mit QR-Token | 0 |
| Kategorien | 11 |
| Personen | 4 |
| Benutzer | 3 |
| Bilder | 170 |
| Dokumente | 0 |

Auffällig: Boxen werden bisher wenig genutzt (9 Boxen in 3 von 24 Räumen, gut ein Fünftel der Gegenstände liegt in Boxen). Fast ein Viertel der Gegenstände (37) liegt noch in der Inbox.
