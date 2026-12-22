# Mobile API

## Beschreibung
Zentrale API für Flutter und mobile Clients unter `/api/mobile/*`.

## Zweck
Endpoint- und Stabilitätsreferenz ohne Breaking Changes.

## Relevante Dateien im Repo
- `app/Routes/web.php`
- `app/Controllers/MobileApiController.php`
- `flutter_app/API_REFERENCE.md`
- `flutter_app/lib/services/api_service.dart`

## Datenfluss
Flutter `ApiService` → `https://app.therapano.de/api/mobile/*` → `MobileApiController` → Repositories/Services → tenant-spezifische Tabellen.

## Wichtige Regeln
- Responses müssen rückwärtskompatibel bleiben.
- Auth via Bearer-Token.
- JSON-only Antworten (keine HTML-Leaks bei Fehlern).

## Risiken
- Route-Änderungen brechen Flutter sofort.
- Tenant-Auflösung im API-Controller ist sicherheitskritisch.

## Feature-Gating (mobile_api) — Finale Architektur (Mai 2026)

**HARTE REGEL:** `/api/mobile` steht in `FeatureRouteMap` als `null` → kein Auto-Gate durch Router.

**Warum:** Mobile API Requests sind stateless (kein PHP-Session). Beim Bootstrap ist `db->getPrefix() = ''`.  
Jede Gate-Prüfung durch `FeatureMiddleware` zu diesem Zeitpunkt würde immer fehlschlagen  
(Cache leer, kein Tenant-Kontext). Das gilt insbesondere für `/login` — dieser Endpoint nutzt  
`postPublic()` (kein Authorization-Header), so dass ein Header-basierter Bypass hier nie greifen kann.

**Die einzig korrekte Stelle für den `mobile_api` Gate-Check** ist im `MobileApiController`  
selbst, **nach** der Tenant-Prefix-Auflösung:

```php
// In login() nach prefix-Auflösung + Credential-Check:
$gate = Application::getInstance()->getContainer()->get(FeatureGateService::class);
if (!$gate->isEnabled('mobile_api')) {
    $this->error('feature_disabled', 403);
}

// In requireAuth() nach prefix-Auflösung + User-Verifikation:
// (identisches Muster)
```

Zu diesem Zeitpunkt ist `db->getPrefix()` auf den Tenant gesetzt → Gate liest korrekten Cache/SaaS.

**Tenants ohne mobile_api:** 403 `feature_disabled` beim Login und bei allen Requests.  
**Tenants mit mobile_api (pro/ultra/praxis):** werden korrekt durchgelassen.

### Android vs Windows (Bug-Historie)
- Windows schien zu funktionieren weil ein **alter gespeicherter Token** vorhanden war → Bearer-Header → früherer Bypass griff (für alle Requests außer Login)
- Android (Frischinstall/kein Token) → `/login` ohne Bearer → kein Bypass → feature_disabled
- Finaler Fix: `FeatureRouteMap` `/api/mobile => null`, kein Bypass-Workaround nötig

## Neue Endpunkte (03.12.2026, App 2.0)
| Methode | Pfad | Zweck |
|---|---|---|
| GET | `/api/mobile/features` | `features`, `ki_assistance`, `dictation`, `is_trainer`, `tours` |
| POST | `/api/mobile/diktat` | Multipart `audio`, optional `patient_id`, `polish=1` → Text (nur Ultra, nutzt `DictationController::processUpload`) |
| GET | `/api/mobile/touren?date=&from_practice=&exclude=` | Tagestour über `TourService::planDay` |
| GET | `/api/mobile/patients/{id}/unberechnete-termine` | `{appointments:[…]}` für Rechnung aus Terminen |
| POST | `/api/mobile/invoices` | zusätzlich optional `appointment_ids` → Antwort ergänzt `linked_appointments` |

Bestehende Antworten wurden nicht verändert.

## Connect + Tierarzt (22.12.2026, Masterplan Phase 6, App 2.0.7)
`/api/mobile/features` liefert zusätzlich (nur ergänzt): `practice_type`, `connect` (bool), `tierarzt` (Objekt `records`, `vaccinations`, `surgery`, `lab`, `medications`, `got_billing` – leer `{}` außer bei Praxisart `tierarzt`).

| Methode | Pfad | Zweck / Regeln |
|---|---|---|
| GET | `/api/mobile/connect` | `{me, cases[]}` – nur eigene Fälle; für Partner vor Freigabe/nach Widerruf geschwärzt |
| GET | `/api/mobile/connect/faelle/{id}` | `{case, documents[]}` – fremder Fall → 404 |
| GET | `/api/mobile/connect/faelle/{id}/dokumente/{doc}` | PDF (Bearer), nur bei offener Halter-Freigabe, sonst 422; setzt Gelesen-Vermerk, Protokoll `doc.download` |
| POST | `/api/mobile/connect/faelle/{id}/dokumente` | Multipart `file` (nur PDF-Signatur, max. 20 MB), `title` → 201 `{id}` |
| GET | `/api/mobile/tierarzt?q=` | `{modules, patients, due, recent}` |
| GET | `/api/mobile/tierarzt/patient/{id}` | Akte; nur freigeschaltete Module werden ausgeliefert, GOT-Positionen je Konsultation (lesend) |
| POST | `/api/mobile/tierarzt/patient/{id}/konsultation` | JSON wie Web; `corrects_id` = Berichtigung (neuer Eintrag), nie Überschreiben |
| POST | `/api/mobile/tierarzt/patient/{id}/impfung` | JSON; `next_due` muss nach `vaccinated_on` liegen |

Gates serverseitig: `connect` bzw. `tierarzt_records` (+ Teilmodul), Praxisart `tierarzt`; im Zweifel gesperrt (403 `feature_disabled`). Zusätzlich gilt wie überall `mobile_api` im Tarif – **Tarife `basic`, `tierarzt_basic` und `connect_partner` enthalten `mobile_api` derzeit nicht** (Entscheidung Inhaber, ob Connect-Partner die App bekommen). Fehler: 404 „nicht gefunden“, 422 Regelverstoß mit deutscher Meldung. Test: `p6api.js` 45/45.

## TODOs
- Endpoint-Katalog in Teilbereiche splitten (Core, TCP, Mailbox, Portal-Admin).

## Verlinkungen
- [[04-flutter/flutter-app]]
- [[07-features/therapycare-ai]]
- [[08-billing/billing-and-stripe]]
