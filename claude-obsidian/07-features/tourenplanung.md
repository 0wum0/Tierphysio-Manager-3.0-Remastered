# Tourenplanung (Hausbesuche)

Stand: 2026-12-03 · Roadmap P1. Menü „Tourenplanung“ (`/touren`, nicht für Hundeschul-Tenants), für alle Tarife.

## Funktion
- Tag wählen (‹ › Heute). Alle Termine des Tages (ohne abgesagt/nicht erschienen/ganztägig) mit Adresse des Tierhalters (`appointments.owner_id` oder Halter des Patienten).
- Karte (Leaflet + OSM-Kacheln) mit nummerierten Stopps, Praxis = „P“, Route als Linie.
- Je Stopp: Zeit, Tier, Halter (Telefon klickbar), Adresse, Fahrzeit/km vom vorherigen Stopp.
- **Warnung**, wenn Fahrzeit > Zeit zwischen Ende des vorherigen und Beginn des nächsten Termins.
- **Vorschlag** für bessere Reihenfolge (Nearest Neighbour + 2-opt) mit Ersparnis – verschiebt **keine** Termine.
- Termin „entfernen“ (nur Ansicht), „ab/bis Praxis“ (Praxisadresse aus Einstellungen `company_street/zip/city`), Google-Maps-Navigation (max. 9 Zwischenstopps), Drucken.
- Termine ohne gefundene Adresse werden unten gelistet.

## Technik
- `app/Services/TourService.php` – Geokodierung **Nominatim** (structured query, DE/AT/CH, UA `TheraPano-Tourenplanung/1.0`, max. 20 neue Adressen/Anfrage, 1,1 s Abstand), Cache-Tabelle `{prefix}geo_cache` (wird bei Bedarf angelegt, auch „nicht gefunden“ wird gecacht; Dienstausfall nicht). Routing **OSRM** (`router.project-osrm.org`), Fallback Luftlinie × 1,3 bei 55 km/h.
- `app/Controllers/TourController.php` – `GET /touren`, `GET /api/touren?datum=&start=1&ohne=ids`.
- `templates/tours/index.twig`, Menü in `storage/themes/smart-tierphysio/layout.twig`.
- CSP (`public/.htaccess`): `img-src` um `https://tile.openstreetmap.org` erweitert.
- Test: `tests/ci/run_tests.php` „Tourenplanung …“.

## Hinweise
- Öffentliche OSM-Dienste (Nominatim/OSRM-Demo) haben Fair-Use-Grenzen. Bei vielen Praxen → eigener Dienst oder kommerzieller Anbieter (z. B. OpenRouteService-Key) einplanen.
- Adressen gehen zur Koordinaten-Umrechnung an OpenStreetMap (nur Straße/PLZ/Ort, keine Namen).

## TODO
- [x] Reihenfolge-Vorschlag in den Kalender übernehmen: Knopf unter dem Vorschlag, Bestätigungsdialog mit alt → neu und Überschneidungs-Warnung. Die Zeitfenster des Tages bleiben, jeder Termin behält seine Dauer. Verschoben wird per `POST /api/kalender/events/{id}/reschedule` (inkl. Google-Sync-Hook), danach wird neu berechnet.
- [ ] Optional: Besitzer automatisch über neue Uhrzeit informieren.
- [ ] Kennzeichnung „Hausbesuch“ vs. „in der Praxis“ am Termin.
