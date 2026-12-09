# Epic: Loginpflicht, Checkout-Vorbefüllung und Kaufzuordnung per WordPress-User-ID

Status: **geplant** (2026-12-09)

## Ziel

Käufe aus PayedStreams optional nur für angemeldete WordPress-Benutzer initiieren, vorhandene Profildaten an Digistore24 übergeben und Käufe zusätzlich zur bisherigen E-Mail-Zuordnung anhand der WordPress-User-ID erkennen.

## Anforderungen

### 1. Optionale Loginpflicht
- Neuer globaler Admin-Schalter „Käufe nur für angemeldete Benutzer initiieren“ (standardmäßig aus, um bestehende Installationen nicht zu verändern).
- Gilt für sämtliche PayedStreams-Kaufeinstiege, insbesondere Mediathek/Kaufdialog und produktgeschützte Seiten.
- Bei aktivem Schalter dürfen Gäste keinen Checkout über PayedStreams starten. Stattdessen Login anbieten, mit Rücksprung zum ursprünglichen Angebot; vorhandene zentrale Login-URL-Funktion einschließlich KornSW MemberSystem nutzen.
- Anmeldung serverseitig beim Erzeugen/Weiterleiten des Checkout-Links prüfen; reine JS/UI-Sperre genügt nicht.
- Externe, direkt aufgerufene Digistore-Bestellformulare liegen außerhalb dieser Sperre.

### 2. Checkout mit WordPress-Profildaten
- Für angemeldete Benutzer E-Mail-Adresse, Vorname und Nachname aus dem aktuellen WordPress-Benutzerprofil serverseitig übernehmen.
- Digistore-Checkout mit den dokumentierten Vorbefüllungsparametern `email`, `first_name`, `last_name` erzeugen; fehlende optionale Namen weglassen und Werte korrekt kodieren.
- Zusätzlich die WordPress-User-ID (`WP_User::ID`) als `custom` übergeben. Site-spezifischen Namespace berücksichtigen, falls mehrere WordPress-Installationen dasselbe Digistore-Konto nutzen.
- Daten niemals aus frei manipulierbaren Browser-Eingaben übernehmen. Personalisierte URLs nicht öffentlich cachen oder unnötig protokollieren.
- Bevorzugt serverseitige Digistore-API `createBuyUrl` prüfen und einsetzen, sofern sie die benötigten Felder und eine manipulationsgeschützte Custom-Übergabe unterstützt. Feldnamen, Speicherung, Rückgabe und Schutz gegen Überschreiben mittels Testkauf verifizieren. Eine Sperre des E-Mail-Feldes ist nicht vorausgesetzt.
- Bei deaktivierter Loginpflicht bleibt der bisherige Gast-Checkout ohne WP-Identitätsparameter möglich.

### 3. Kaufzuordnung (Custom-ID zusätzlich zur E-Mail)
- Gemeinsame Zuordnungslogik für IPN, API-Synchronisierung, Dankeseite (`getPurchase`), Mediathek-Bestellfilter und Berechtigungsprüfung.
- Vertrauenswürdig bestätigte Custom-ID des eigenen Systems hat Vorrang, auch wenn die Käufer-E-Mail von der WordPress-E-Mail abweicht.
- Ohne verwertbare Custom-ID weiterhin bisheriges case-insensitives E-Mail-Matching für Altbestellungen und externe Käufe.
- Bei ungültiger, fremder oder widersprüchlicher Identität keine doppelte Freischaltung; Konflikte neutral behandeln bzw. zur Prüfung markieren. Custom-ID niemals allein aus URL/Browser oder ungeprüftem Callback als Berechtigungsnachweis akzeptieren.
- Falls Digistore die Custom-Übergabe nicht manipulationssicher bindet, serverseitig validierbare signierte Referenz mit WP-User-ID (und ggf. Site-ID/Produktbindung) verwenden; nackte numerische IDs nicht als alleinigen Vertrauensnachweis verwenden.
- `custom` aus authentifizierter IPN sowie API-Antworten normalisieren und mit der Bestellung lokal persistieren; Bestell-ID als dauerhaften Anker für Folgezahlungen, Rückerstattungen und Kündigungen nutzen.
- Bestehendes `listPurchasesOfEmail` allein genügt nicht für Käufe mit abweichender E-Mail. Prüfen, ob Digistore serverseitig nach Custom-ID suchen kann; andernfalls paginierten, inkrementellen Kaufabgleich mit lokaler Custom-Zuordnung vorsehen. Keine undokumentierten API-Filter voraussetzen.
- Wiederholte IPNs und Synchronisierungen idempotent verarbeiten; bestehende Entitlements und Käuferverknüpfungen erhalten.
- Hinweise auf die notwendige identische E-Mail aus dem bisherigen Dankeseiten-Epic anpassen: Vorbefüllung und Custom-Zuordnung reduzieren diese Abhängigkeit; bei nicht zuordenbaren Käufen weiterhin neutrale Hinweise ohne Bestelldetails.

## Akzeptanzkriterien

- [ ] Schalter aus: Gäste können unverändert kaufen; angemeldete Benutzer erhalten personalisierte Checkout-Links.
- [ ] Schalter an: Gäste können über keinen PayedStreams-Kaufeinstieg einen Checkout starten, auch nicht per direktem Aufruf des internen Endpunkts.
- [ ] Login inklusive MemberSystem führt zum ursprünglichen Angebot zurück.
- [ ] Digistore übernimmt E-Mail, Vor- und Nachname sowie Custom-Referenz des angemeldeten Benutzers; Sonderzeichen und fehlende Namen funktionieren.
- [ ] Testkauf bestätigt Speicherung und Rückgabe von Custom über IPN und API; Manipulationsversuche führen nicht zu fremden Berechtigungen.
- [ ] Kauf mit gültiger Custom-Referenz und abweichender E-Mail wird dem richtigen WP-Benutzer zugeordnet; auch nach E-Mail-Änderung.
- [ ] Kauf ohne Custom bleibt über die bisherige E-Mail-Regel zuordenbar.
- [ ] Bei widersprüchlicher Zuordnung entstehen keine doppelten Berechtigungen; andere Benutzer sehen keine Bestelldetails.
- [ ] API-Abgleich findet auch Käufe mit abweichender E-Mail ohne vorausgegangene IPN.
- [ ] Dankeseite, Mediathek, IPN, Folgezahlungen und Rückerstattungen verwenden konsistente Zuordnung.
- [ ] Keine personenbezogenen Checkout-Links im gemeinsamen Page-Cache; keine Regression bestehender Kaufabläufe.

## Abgrenzung

Dieses Epic erweitert die Zuordnungsregeln aus [Epic Dankeseite](epic-dankeseite-kaufzuordnung.md). Dessen bisherige Beschränkung auf E-Mail-Matching wird bei Umsetzung dieses Epics abgelöst. Keine automatische Kontoanmeldung über Bestellnummer oder Custom-ID. Keine Änderungen am Digistore-Checkout selbst vorausgesetzt.
