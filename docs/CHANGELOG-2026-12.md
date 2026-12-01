# TheraPano – Änderungen Dezember 2026

Hallo zusammen,

wir haben viele Fehler behoben und Dinge verbessert. **Bitte schaut euch die Änderungen kurz an** und meldet uns, wenn etwas nicht stimmt (am besten mit Screenshot und Uhrzeit). Neben jeder Änderung steht, wo ihr sie findet.

> Hinweis: Einige Änderungen sind erst sichtbar, wenn die neue Version auf dem Server eingespielt ist. Im Browser einmal neu laden (am Handy: Seite nach unten ziehen) hilft, falls noch das Alte erscheint.

---

## Schnell-Checkliste zum Prüfen

| Was prüfen | Wo |
|---|---|
| Menüs oben rechts (Nachrichten, Benachrichtigungen, Profil) liegen vorne | Handy, jede Seite, oben auf die Symbole tippen |
| Burger-Menü schließt, wenn man daneben tippt | Handy, Symbol oben links |
| Dashboard-Reihenfolge am Handy: Termine, Geburtstage, Einnahmen | Dashboard (am Handy) |
| Therapiefortschritt lädt in der Akte | Patienten → Patient öffnen → Tab „Fortschritt“ |
| Tabellen am Handy als Karten | Tierhalter, Ausgaben, Patienten |
| Anmeldeformular mit Datenschutz, Behandlungsvertrag, Anamnese | Link „Anmeldung“ der Praxis |
| Erinnerungen an Besitzer nur sonntags | Besitzerportal / E-Mails an Besitzer |

---

## 1. Therapiefortschritt (TherapyCare) in der Patientenakte
**Wo:** Patienten → Patient anklicken → Tab **Fortschritt** (und Button „Vollansicht“).

**Das Problem:** Es stand „TherapyCare Pro nicht aktiv“ bzw. „Daten nicht verfügbar – Plugin prüfen“, obwohl das Plugin aktiv ist. Diese Meldung erschien bei *jedem* Fehler im Hintergrund, nicht nur wenn das Plugin wirklich aus war. Wahrscheinlicher Grund: Der Praxis fehlten interne Datentabellen für diese Funktion.

**Was geändert wurde:**
- Fehlende Tabellen werden jetzt automatisch angelegt und die Daten danach neu geladen.
- Fällt ein Teilbereich aus (z. B. Medien), funktioniert der Rest trotzdem.
- Gibt es weiter einen Fehler, steht jetzt der **genaue Grund** da und ein Knopf **„Erneut versuchen“**.

**Bitte prüfen:** Akte öffnen → Fortschritt. Funktioniert es nicht, bitte Screenshot mit dem angezeigten Fehlertext schicken.

---

## 2. Menüs oben rechts verschwanden hinter dem Inhalt
**Wo:** Symbole oben rechts (Nachrichten, Benachrichtigungen, Profil).

**Das Problem:** Beim Antippen öffnete sich das Menü hinter dem Seiteninhalt, Texte liefen ineinander. Das hatte unsere eigene Verbesserung der Seitenwechsel verursacht.

**Was geändert wurde:** Die Menüs liegen wieder vorne und sind deckend.

**Bitte prüfen:** Alle drei Symbole antippen (Handy und Computer).

---

## 3. Burger-Menü (Handy) schließt bei Klick daneben
**Wo:** Symbol mit den drei Strichen oben links am Handy.

**Das Problem:** Das Menü ging nur zu, wenn man einen Link oder das Logo antippte.

**Was geändert wurde:** Ein Tipp neben das Menü schließt es.

---

## 4. Dashboard: feste Reihenfolge am Handy, Verschieben nur am Computer
**Wo:** Dashboard.

**Was geändert wurde:**
- Am **Handy/Tablet** ist die Reihenfolge immer: **Termine → Geburtstage → Umsatz/Einnahmen** → Rest. Verschieben ist dort aus.
- Am **Computer** lassen sich die Kacheln weiter verschieben (an der Überschrift ziehen), die Anordnung wird gespeichert.
- Neu: **„Neue Besitzer (Quartal)“** und **„Neue Besitzer (Jahr)“** in der Liste neben „Besitzer gesamt“.

**Noch offen:** Ein eigenes Ausgaben-Feld gibt es auf dem Dashboard noch nicht (Ausgaben stehen unter **Ausgaben**).

---

## 5. Patientenakte am Handy
**Wo:** Patienten → Patient öffnen.

**Was geändert wurde:** Foto, Patientendaten und Besitzer sitzen sauber in der Karte. Tab-Leisten haben keinen grellen Balken mehr. Das Upload-Formular (Vorher/Nachher) steht untereinander statt gequetscht. Die Vollansicht „Therapiefortschritt“ ist am Handy ein Vollbild.

---

## 6. Anmeldeformular: Datenschutz, Behandlungsvertrag, Anamnese
**Wo:** Der Anmelde-Link der Praxis (Endung `/anmeldung/…`). Eingegangene Anmeldungen: Seitenleiste → **Eingangsmeldungen** → Eintrag öffnen.

**Was geändert wurde:**
- **Datenschutz** muss aktiv bestätigt werden („zur Kenntnis genommen“). Zeitpunkt und Version werden gespeichert.
- **Behandlungsvertrag** (aufklappbar) mit eigenem Pflicht-Haken, ebenfalls mit Nachweis. Enthält eine Regel zu **Terminabsagen** (Absage bis 24 Stunden vorher kostenlos, danach 50 % Ausfallhonorar abzüglich ersparter Kosten).
- **Kurz-Anamnese** (freiwillig): Vorerkrankungen, Medikamente, Allergien, Operationen/Unfälle, Haustierarzt. Beim Übernehmen landet sie in den Notizen des Patienten.
- In der Eingangsmeldung sieht man Anamnese und Zustimmungsnachweis.

**Wichtig – bitte beachten:**
- Der Vertragstext ist eine **Vorlage**. Er sollte vor dem Einsatz von einer **Fachperson (Rechtsanwalt)** geprüft werden.
- Die Seite „Datenschutzerklärung“ enthält noch **Platzhaltertext**. Eine echte Datenschutzerklärung der Praxis muss noch eingetragen werden.
- Absagefrist und Prozentsatz stehen aktuell in den Einstellungen als Werte (`contract_cancellation_hours`, `contract_no_show_percent`). Eine Eingabemaske dafür gibt es noch nicht.

---

## 7. Erinnerungen im Besitzerportal
**Wo:** E-Mails an Besitzer („Wir vermissen Sie“, Übungs-Erinnerung).

**Das Problem:** Besitzer bekamen E-Mails, obwohl es für sie gar keine Aufgaben gab, und teils sehr oft.

**Was geändert wurde:** Erinnerungen gehen nur noch **sonntags** raus, höchstens **einmal pro Woche** und nur an Besitzer, die einen **aktiven Plan mit mindestens einer Aufgabe** haben. Der Wochentag ist in den Einstellungen änderbar (`portal_exercise_reminder_weekday`).

**Hinweis:** Warum einzelne Besitzer täglich Mails bekamen, konnten wir nicht abschließend klären. Bitte melden, falls es weiter vorkommt.

---

## 8. Ausgaben: Beschreibung
**Wo:** Ausgaben → Neue Ausgabe (Beleg hochladen).

**Das Problem:** Beim Auslesen eines Belegs stand als Beschreibung oft die **Absenderadresse** (z. B. „Schwittmerstraße 9B“).

**Was geändert wurde:** Adresse, Kontakt, IBAN, Steuer- und Belegkopf-Zeilen werden übersprungen.

**Bitte beachten:** Bereits gespeicherte Ausgaben bleiben unverändert und müssen bei Bedarf von Hand korrigiert werden (Ausgabe → Bearbeiten).

---

## 9. 3D-Schmerzanalyse: Muskelansicht ausgeschaltet
**Wo:** Patienten → Patient → Tab **Schmerzanalyse**.

**Was geändert wurde:** Die Einzelmuskel-Ansicht ist **vorerst abgeschaltet** (fachlich noch nicht richtig). Die Regionen-Einfärbung bleibt. Gespeicherte Befunde bleiben erhalten. Geplant: 2027, nach fachlicher Abstimmung.

---

## 10. Design: Handy, Tabellen, Rechnungen
**Wo:** fast überall.

- **Kein seitliches Wackeln** mehr am Handy.
- **Tabellen werden am Handy zu Karten** (Tierhalter, Ausgaben, Patienten u. a.), statt abgeschnitten zu sein.
- Dezenter **Menü-Knopf** oben links statt großem lila Knopf.
- **Rechnung erstellen / bearbeiten:** Spaltenüberschriften (Menge, Einzelpreis, MwSt.) stehen jetzt über den Feldern. Am Handy stehen die Positionen untereinander.
- **Dunkelmodus:** Heller Tabellenkopf behoben, weiße Karten mit hellem Text im Steuerexport behoben, Kalender-Beschriftung besser lesbar.
- **Besitzerportal:** Ein technischer Fehler, der auf jeder Portalseite im Hintergrund auftrat, ist behoben.
- Seitenwechsel blenden **weich** über. Beim Speichern zeigt der Knopf einen **Ladekreis** und lässt sich nicht doppelt anklicken (wichtig bei Rechnungen).

---

## Hinweis für die Praxisleitung: Daten nach dem Datenbank-Rücksprung
Anfang Oktober wurde die Datenbank auf einen älteren Stand zurückgesetzt. Dabei gingen neuere Einträge verloren. Betroffen waren Nella Delago und Tierphysio Wenzel (u. a. Besitzer, Patienten, Rechnungen, Hausaufgaben). Ein Reparaturskript wurde erstellt.
- **Rechnung 0143** (Wenzel) steht evtl. noch auf „offen“, obwohl bezahlt.
- **Rechnungsnummer 0145** wurde doppelt vergeben. Die verlorene Rechnung soll als **Rechn.-Nr.-0148** nacherfasst werden. Bitte **mit dem Steuerberater abstimmen**, bevor das eingespielt wird.

---

## Noch nicht geprüft / offen
- Die **Flutter-App** wurde nicht geprüft.
- Kalender-Doppelbelegungen und die Kalender-Synchronisation sind noch nicht bearbeitet.
- Muskelansicht (3D) kommt 2027 nach fachlicher Abstimmung.
- Die Prüfungen liefen mit Testdaten. Echte Daten können sich im Detail anders verhalten – deshalb **bitte kurz selbst durchklicken**.

**Wenn etwas nicht stimmt:** Screenshot, Uhrzeit, Gerät (Handy/Computer) und kurz schreiben, was ihr erwartet habt.

Danke fürs Prüfen!
