# Epic: Loginpflicht, Checkout-Vorbefüllung und Kaufzuordnung per WordPress-User-ID

Status: **umgesetzt, Live-Test/Testkauf ausstehend** (geplant 2026-12-09, umgesetzt 2026-12-10)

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

---

## Entscheidungen (2026-12-10)

1. **Loginpflicht = Login-Umweg statt Sperre:** Angebote und Kaufen-Buttons bleiben auch für Gäste sichtbar. Ist der Schalter aktiv, führt „Kaufen“ für Gäste zuerst über den Login der Seite (zentrale Login-URL-Funktion inkl. MemberSystem, analog zum Rücksprung beim abgemeldeten Konsum) und danach zurück zum Kauf.
2. **Vorbefüllung** wie oben beschrieben.
3. **Keine WP-User-ID, sondern eigenes Identitätsmerkmal:** neues Benutzer-Metafeld **`wpCustomerIdentity`** (bewusst global, ohne Plugin-Präfix – abweichend von der Namensregel der Plugin-Richtlinie, damit es plugin- und installationsübergreifend wiederverwendbar ist).
   - Wird **on demand** erzeugt (spätestens beim ersten personalisierten Checkout): UUID v4, **lowercase, ohne `-`** (32 Hex-Zeichen).
   - Grund: Die numerische WP-User-ID kann sich beim Neuaufsetzen der Seite ändern; das Metafeld lässt sich mit den Benutzern migrieren und Käufe so wiederherstellen.
   - Eine vorhandene `wpCustomerIdentity` wird niemals überschrieben.
   - Die Identität ist ein Zufallswert (128 Bit) und nicht erratbar; sie dient **nur** der Kaufzuordnung, niemals der Anmeldung. Eine zusätzliche Signatur ist daher nicht nötig: Wer eine fremde Identität in `custom` einträgt, bezahlt selbst und schaltet nur dem anderen Konto etwas frei – er erhält keinen Zugriff auf fremde Käufe.

## Rechercheergebnisse Digistore24 (Doku, noch per Testkauf zu bestätigen)

- Bestellformular-Vorbefüllung per GET-Parametern `email`, `first_name`, `last_name` ist dokumentiert ([GET parameters](https://help.digistore24.com/hc/en-us/articles/24139827666065-GET-parameters)).
- `custom`: genau **ein** Wert pro Bestellung, per GET-Parameter `custom` an das Bestellformular; wird durchgeschleift und erscheint in **IPN**, **`listPurchases()`** und **`getPurchase()`**. Für mehrere Werte empfiehlt Digistore eine Datenbank-ID ([API basics](https://dev.digistore24.com/en/articles/3)).
- API `createBuyUrl` (POST) unterstützt `buyer[email]`, `buyer[first_name]`, `buyer[last_name]` und `tracking[custom]`. Offen: benötigte API-Key-Rechte (Schreibrecht?), Gültigkeitsdauer der erzeugten URL, Max-Länge von `custom`.
- **Konflikt im Bestand:** `custom` wird heute bereits für den Rücksprung-Kontext genutzt (`kps_<video>_a<0|1>`, `frontend.js` → `HandlePurchaseReturn`). Neues Format muss beides tragen; das alte Format muss weiter gelesen werden (Bestellungen „unterwegs“).

## Entscheidungen, Runde 2 (2026-12-10)

- **Nach dem Login direkt zu Digistore**, aber über einen **Prüfschritt**: Besitzt der Benutzer das Produkt bereits (gültige Freischaltung, ggf. nach kurzem Kauf-Abgleich), wird nicht zum Checkout geleitet.
- **Checkout per GET-Parametern** (`email`, `first_name`, `last_name`, `custom`). `createBuyUrl` nur, falls es nachweislich mehr kann (z. B. E-Mail sperren). Stand: Die Doku-Seite zu `createBuyUrl` war nicht abrufbar (HTTP 500/404); eine Sperrmöglichkeit ist nur in einem Suchergebnis-Auszug erwähnt („customer data … set to read-only“), Parametername unbelegt → vorerst GET-Parameter, Prüfung per Test-API-Aufruf möglich.
- **Ein Release** (keine Etappen).

## Technischer Entwurf

- **Checkout-Endpunkt** `?kornsw_ps_checkout=<Produkt-ID>[&video=<id>&autoplay=0|1]`: alle Kaufen-Buttons (Kauf-Dialog der Mediathek, geschützte Seiten) zeigen hierhin statt direkt auf Digistore. Die Ziel-URL wird ausschließlich aus dem lokal gespeicherten Produkt gebaut (kein offener Redirect). Gast + Loginpflicht → Login (zentrale Login-URL, Rücksprung auf den Endpunkt selbst). Eingeloggt → Prüfschritt → vorbefülltes Bestellformular.
- **`custom`-Format:** Gäste unverändert `kps_<video>_a<0|1>`. Eingeloggte Benutzer: **genau die primäre `wpCustomerIdentity`, ohne Präfix und ohne Kontext** (32 Zeichen, siehe Abschnitt „Zwillings-Epic im CustomerCenter“ und Skill `wp-customer-identity`); der Rücksprung-Kontext (Video/Autoplay) wird dann serverseitig in den bestehenden `kornsw_ps_pending_return_*`-Metadaten gehalten.
- **Zuordnung:** `custom` mit bekannter `wpCustomerIdentity` hat Vorrang (IPN, Kauf-Sync, Dankeseite). Unbekannte/fehlende Identität → bisherige E-Mail-Regel.

## Entscheidungen, Runde 3 (2026-12-10)

- **Bereits gekauft:** Zwischenseite „Sie besitzen dieses Produkt bereits“ mit „Zur Mediathek“ und „Trotzdem erneut kaufen“.
- **Abgleich ohne IPN:** über die Dankeseite (`getPurchase` liefert `custom`), kein Cron-Abgleich, keine neue Tabelle. IPN-Ereignisse (Folgezahlung, Erstattung, Kündigung) tragen `custom` und werden darüber zugeordnet.
- **Konflikt:** Gibt es im System einen Benutzer mit der `wpCustomerIdentity` aus `custom`, bekommt **nur dieser** die Freischaltung. Die E-Mail-Regel greift nur, wenn kein solcher Benutzer existiert (v. a. Gastkäufe ohne Login, bei denen es kein Metafeld gibt).
- **Schalter „Käufe nur für angemeldete Benutzer“: Standard AN** (bewusste Verhaltensänderung nach dem Update; im Admin abschaltbar).

---

## Zwillings-Epic im CustomerCenter (konzeptionell überlagernd, bei jeder Änderung abgleichen)

- CustomerCenter: [Kauf-Einstieg mit Loginpflicht, Kundenidentität und Dankes-Overlay](https://github.com/KornSW/WP-CustomerCenter/blob/master/doc/epics/epic-checkout-identity.md) (lokal: `../WP-CustomerCenter/doc/epics/epic-checkout-identity.md`) – dieselben Konzepte für Lizenzen und Credits, dort bereits umgesetzt (2026-12-10).
- Gemeinsam und verbindlich für beide: Metafeld `wpCustomerIdentity` (Format, on demand, nie überschreiben, nur Zuordnung), `custom`-Format, Vorrang der Identität vor der E-Mail, Login-Umweg inkl. MemberSystem. Abweichungen nur bewusst und in beiden Epics dokumentiert; Abgleichtabelle im CustomerCenter-Epic.
- **Entscheidung 2026-12-10 (ersetzt `kpsi_<identität>` aus dem technischen Entwurf):** Verbindlich ist der Skill [`wp-customer-identity`](../../.agents/skills/wp-customer-identity/SKILL.md), eine identische Kopie der führenden Fassung im CustomerCenter.
  - `custom` ist genau die primäre Identität, ohne Präfix und ohne Kontext; das ist der Fingerabdruck der Benutzeridentität, keine Plugin-„Töpfchen“.
  - `wpCustomerIdentity` darf nach dem Zusammenführen zweier Installationen eine komma-separierte Liste sein (`a,b`, erste = primär); alle gelisteten Identitäten werden abgeglichen.
  - Gastwerte `kps_<video>_a<0|1>` bleiben lesbar.

## Umsetzung (2026-12-10)

- Neue Klassen: `KornSW_PayedStreams_Customer_Identity` (Metafeld `wpCustomerIdentity`, gemeinsame Zuordnungsregel `ResolveBuyerUserId()`), `KornSW_PayedStreams_Checkout` (Endpunkt `?kornsw_ps_checkout=…`).
- Zuordnung über Identität in: IPN, `SyncUserPurchases` (überspringt Käufe, die laut Identität einem anderen Benutzer gehören), Dankeseite/Mediathek-Filter (`getPurchase` liefert `custom`; Dankeseite schaltet gültige Käufe direkt frei).
- Neue Option `kornsw_ps_checkout_requires_login` (Standard `1`).
- Bewusste Abweichung von der Plugin-Richtlinie („GET ändert keinen Zustand“): Der Checkout-Endpunkt legt beim ersten personalisierten Kauf `wpCustomerIdentity` an und speichert den Rücksprung-Kontext – beides idempotent und nur für den angemeldeten Benutzer selbst.
- Nicht umgesetzt (entschieden): Cron-Abgleich, eigene Bestelltabelle, `createBuyUrl`.
