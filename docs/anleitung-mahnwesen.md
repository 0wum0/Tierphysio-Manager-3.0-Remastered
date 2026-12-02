# Mahnwesen in TheraPano – Schritt für Schritt

Für Rechnungen, die noch nicht bezahlt wurden. Es gibt zwei Stufen: die freundliche **Zahlungserinnerung** und die **Mahnung**.

## 0. Wenn der Menüpunkt „Mahnwesen" fehlt
Mahnwesen und Erinnerungen sind **Zusatzfunktionen, die pro Praxis freigeschaltet werden** (standardmäßig: Erinnerungen ab Tarif „Pro", Mahnwesen ab Tarif „Ultra"). Ist die Funktion für die Praxis nicht freigeschaltet, fehlt der Menüpunkt – und auch die Knöpfe „Erinnerung/Mahnung senden" bei den Rechnungen funktionieren nicht. Die Freischaltung nimmt der Betreiber im SaaS-Admin vor (Bereich **Features**, Überschreibung für die Praxis).

## 1. Wo finde ich das?
- **Neu im Menü links: „Mahnwesen"** (unter „Rechnungen"). Dort siehst du alle bisher erstellten Erinnerungen und Mahnungen.
- **Erstellen** kannst du sie bei der Rechnung selbst: Menü **Rechnungen** → Karte der Rechnung → Bereich **„Mahnwesen"** mit den Knöpfen **„Erinnerung senden"** und **„Mahnung senden"**.
- Dieser Bereich erscheint nur bei Rechnungen mit dem Status **Offen** oder **Überfällig**. Bezahlte Rechnungen und Entwürfe haben ihn nicht.

## 2. Zahlungserinnerung (freundlich, ohne Gebühr)
1. Bei der offenen Rechnung auf **„Erinnerung senden"** tippen.
2. Es öffnet sich ein kleines Fenster: **Zahlungsziel** (vorausgefüllt: 7 Tage ab heute) und optional eine **Notiz**.
3. Bestätigen. Die Erinnerung wird erstellt und **sofort per E-Mail mit PDF** an den Tierhalter geschickt.
4. Oben erscheint eine grüne Meldung: „Zahlungserinnerung erstellt und per E-Mail gesendet an …". Rot bedeutet: Der Versand hat nicht geklappt, der Grund steht dabei.

## 3. Mahnung (mit Mahngebühr)
1. Bei der Rechnung auf **„Mahnung senden"** tippen.
2. Im Fenster stehen **Zahlungsziel** (vorausgefüllt: 14 Tage) und **Mahngebühr** (vorausgefüllt: 5,00 €). Beides kannst du ändern.
3. Bestätigen. Die Mahnung wird erstellt und sofort per E-Mail mit PDF verschickt.
4. Die Stufe zählt TheraPano automatisch hoch: **1. Mahnung → 2. Mahnung → Letzte Mahnung**. Danach gibt es keine weitere Stufe.

## 4. Was passiert, wenn der Tierhalter keine E-Mail-Adresse hat?
Die Erinnerung/Mahnung wird trotzdem erstellt, aber nicht verschickt. Die Meldung sagt: „keine Adresse hinterlegt". Unter **Mahnwesen** kannst du das **PDF herunterladen** und per Post schicken – oder die E-Mail-Adresse beim Tierhalter ergänzen und dort auf **Senden** tippen.

## 5. Kontrolle: Wurde etwas verschickt?
Menü **Mahnwesen** → Liste **Erinnerungen** bzw. **Mahnungen**.
- Filter oben: **Gesendet** / **Noch nicht gesendet**, dazu eine Suche nach Rechnungsnummer oder Tierhalter.
- Pro Eintrag: **PDF ansehen**, **erneut senden**, **löschen**.
- Bei der Rechnung selbst zeigt „Verlauf" alle bisherigen Schritte zu dieser Rechnung.

## 6. Gut zu wissen
- **Bezahlte Rechnungen erscheinen nicht im Mahnwesen** – weder in den Listen, noch kann man für sie eine Erinnerung oder Mahnung erstellen oder verschicken. Sobald eine Rechnung auf „Bezahlt" steht, verschwinden ihre Einträge aus „Mahnwesen" (sie werden nicht gelöscht; wird die Rechnung wieder auf „Offen" gesetzt, sind sie wieder da). Dasselbe gilt für stornierte Rechnungen und Entwürfe.
- **Nichts wird automatisch verschickt.** Jede Erinnerung und jede Mahnung löst du selbst aus.
- **E-Mail-Text:** Den Text der **Zahlungserinnerung** kannst du unter *Einstellungen → E-Mail-Vorlagen* ändern. Der Text der **Mahnung** ist aktuell fest vorgegeben und dort nicht änderbar. Die Standard-Gebühr (5,00 €) und die Fristen stellst du pro Mahnung im Fenster ein, nicht in den Einstellungen.
- Damit E-Mails rausgehen, muss der E-Mail-Versand (Absender/SMTP) in den Einstellungen eingerichtet sein. Ob das bei dir funktioniert, sieht man am besten mit einer ersten Test-Erinnerung an dich selbst.

## 7. Neu: „Wurde meine Nachricht an TheraPano gesendet?"
Der Chat-Knopf unten rechts zeigt nach dem Absenden jetzt eine **grüne Bestätigung „Nachricht gesendet"** mit Datum und Uhrzeit und eine kurze Meldung „Gesendet". Unter **„Meine Anfragen"** siehst du alles, was du geschickt hast. Neben jeder eigenen Nachricht steht **✓ = gesendet** und **✓✓ = gelesen** (sobald TheraPano sie geöffnet hat), dazu die Antworten. Dort kannst du auch direkt antworten und Bilder/Dateien anhängen.
