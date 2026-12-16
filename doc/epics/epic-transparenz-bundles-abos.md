# Epic: Transparenz bei Bundles und Abos (Kauf-Dialog und Mediathek)

Status: **umgesetzt, Live-Test ausstehend** (2026-12-15, Wartungsphase – additiv, keine Breaking Changes)

## Problem

Im Kauf-Dialog der Mediathek stehen alle Digistore-Produkte, denen das angeklickte Video zugeordnet ist, gleichrangig untereinander: Name, ein Preis, Beschreibung, „Kaufen“.
Man sieht nicht, ob ein Angebot nur dieses eine Video freischaltet, ein Paket aus mehreren Videos ist oder ein Abo mit laufenden Kosten.
Bei Abos wird nur ein einziger Preis angezeigt (ggf. mit „/ Monat“), ohne Laufzeit oder alternative Zahlungspläne.
Der „ab“-Preis auf einer Kachel ist der Preis des **ersten** zugeordneten Produkts (Reihenfolge des Produkt-Mappings), nicht der günstigste – es kann also „ab 44 €“ stehen, obwohl das Video für 10 € kaufbar ist.
Dass es Bundles und Abos überhaupt gibt, erfährt man nur, wenn man zufällig ein Video anklickt, das darin enthalten ist.

## Ziel

1. Im Kauf-Dialog ist pro Angebot sofort erkennbar, **was** man kauft (nur dieses Video / Bundle / Abo) und **wie** man bezahlt (einmalig / wiederkehrend, Laufzeit).
2. Preise sind konsistent sortiert: der „ab“-Preis ist immer der kleinstmögliche, die Angebotsliste ist nachvollziehbar geordnet.
3. Bundles und Abos sind in der Mediathek als eigene Kacheln sichtbar, nicht nur über einzelne Videos.

## Entscheidungen (2026-12-15)

- Abo-Erkennung **automatisch aus den Digistore-Zahlungsplänen**, kein Admin-Schalter (→ keine Schemaänderung nötig, siehe unten).
- Ein Abo mit nur dem aktuellen Video gibt es praktisch nicht; falls doch: Badge **„via ABO“** (Abo hat Vorrang vor „nur dieses Video“).
- Eigene Kacheln bekommen: **alle Abos** und **alle Einmalkäufe mit ≥ 2 abspielbaren Videos** (Bundles). Einzel-Video-Produkte nicht.
- Klick auf eine Produkt-Kachel **setzt die Filter-Combobox auf dieses Produkt**, sodass man dessen Inhalt sieht.
- Die Filter-Combobox bekommt einen **deutlich sichtbaren Dropdown-Pfeil**.
- Zähler und „Anzahl Videos“ zählen **nur abspielbare Videos** (keine Beiträge „Außerhalb der Mediathek“).
- Zahlungspläne werden aus Transparenzgründen **immer erst im Digistore-Bestellformular gewählt**. Im Dialog werden die Plan-Modalitäten nur informativ angezeigt, „oder“-getrennt; es bleibt ein „Kaufen“-Knopf je Produkt.
- **Keine** zusätzlichen Hinweise auf normalen Video-Kacheln („auch im Abo enthalten“ o. ä.).
- Preis-Sortierung: „ab“-Preis = kleinstmöglicher Preis; Dialog-Liste: zuerst Einzelprodukte, dann Bundles/Abos, jeweils Preis aufsteigend.
- (R1) Maßgeblich ist die **kleinste Zahl** eines Plans (psychologischer Einstiegspreis), z. B. 9,90 €/Monat vor 39 € einmalig; angezeigt mit Intervall („ab 9,90 € / Monat“).
- (R2) In „Alle Inhalte“ stehen die Produkt-Kacheln **vorne**, wie in den gefilterten Ansichten.
- (R3) „Empfehlung“ bestimmt nicht mehr die Position, zieht aber **bei gleichem Preis** nach vorne.
- (R4) Nach Klick auf eine nicht gekaufte Produkt-Kachel erscheint über der gefilterten Liste eine **Kaufleiste** („&lt;Produkt&gt; · Badge · ab … · Kaufen“).
- (R5) **Produktgeschützte Seiten** übernehmen Sortierung, Badges und Planliste des Kauf-Dialogs (gemeinsame Funktion).
- Zusätzlich im Admin: die linken Listen der beiden Mapping-Tabs werden etwas breiter und kompakter (Abschnitt D).

## Ausgangslage (geprüft)

- Kauf-Dialog: `frontend.js` → `buy(card)`, Angebote aus dem JSON `.kornsw-ps-products-json` der Kachel (`Shortcode::PublicProduct()`: `id`, `name`, `description`, `price`, `checkout_url`, `featured`). Der Preis wird beim Öffnen per REST `product/<id>` aktualisiert (siehe Epic Preisaktualisierung).
- Reihenfolge der Angebote: `Repository::GetProductsForVideo()` sortiert nach `featured DESC, sort_order ASC, name ASC`.
- „ab“-Preis der Kachel: `Shortcode::LowestPrice()` nimmt den **ersten** nicht-leeren `price_display` dieser Liste – kein Preisvergleich.
- Produkt → Inhalte: Tabelle `kornsw_ps_mappings` mit `grant_type='product'`; `Repository::GetMappedVideoCountForProduct()` zählt **alle** Inhalte inkl. externer Beiträge.
- Mediathek-Filter (Combobox `.kornsw-ps-filter`): u. a. `all`, `purchased` („Gekaufte Inhalte“), `buyable` („Kaufbare Inhalte“) und `product:<id>` („&lt;Name&gt; (Bundle)“) – Letzteres nur für sichtbare Produkte mit ≥ 2 Kacheln.
- Abo-Erkennung heute nur in `Digistore_Client::ExtractPriceData()` (Suffix „/ Monat“ usw.); Zahlungspläne werden **nicht** abgefragt und nicht gespeichert.

## Anforderungen

### A. Preise und Sortierung

1. **„ab“-Preis auf Video-Kacheln** = kleinster Preis aller dem Video zugeordneten, sichtbaren Produkte. Je Produkt zählt die kleinste Zahl aller Zahlungspläne (Erst- oder Folgebetrag); bei wiederkehrenden Plänen wird das Intervall mit angezeigt („ab 9,90 € / Monat“). Produkte ohne bekannten Betrag werden beim Vergleich ignoriert.
2. **Angebotsliste im Kauf-Dialog:**
   1. zuerst Einzelprodukte („nur dieses Video“), Preis aufsteigend,
   2. danach Bundles und Abos gemeinsam, Preis aufsteigend,
   3. ohne bekannten Preis jeweils ans Ende der Gruppe; bei gleichem Preis zuerst „Empfehlung“ (`featured`), dann die bisherige Reihenfolge (`sort_order`, Name).

### B. Kauf-Dialog

1. **Kleinere Schrift für Beschreibungen**, damit Name/Preis und Beschreibung mehrerer Angebote gleichzeitig gut erfassbar sind (CSS).
2. **Typ-Badge** neben dem Angebotsnamen:

   | Produkt | Badge |
   | --- | --- |
   | Abo (egal wie viele Videos) | „via ABO“ |
   | Einmalkauf, nur das aktuelle Video zugeordnet | „nur dieses Video“ |
   | Einmalkauf, weitere abspielbare Videos zugeordnet | „Bundle (mehrere Videos)“ |

3. **Zahlungspläne** (bei Abos, und bei Einmalkäufen mit mehreren Plänen) als Text, „oder“-getrennt, z. B.
   „9,90 € / Monat **oder** 99,00 € / Jahr **oder** 3 × 39,00 € (Raten)“, inkl. Testzeitraum/abweichender Erstzahlung, soweit Digistore diese liefert.
   Ein „Kaufen“-Knopf je Produkt; die Planwahl erfolgt im Digistore-Bestellformular.

### C. Mediathek: Bundle- und Abo-Kacheln

1. Kacheln für alle sichtbaren Abos und Bundles (≥ 2 abspielbare Videos) – Anzeige je Ansicht:

   | Ansicht (Combobox) | Produkt-Kacheln | Position |
   | --- | --- | --- |
   | „Kaufbare Inhalte“ | nicht gekaufte Produkte | **vor** den Videos |
   | „Gekaufte Inhalte“ | gekaufte Produkte | **vor** den Videos |
   | „Alle Inhalte“ | alle (nicht gekaufte zuerst, dann gekaufte) | **vor** den Videos |
   | alle anderen | keine | – |

2. Kachel-Optik: **Mosaik** aus den Thumbnails der enthaltenen abspielbaren Videos (max. 16, neueste zuerst), mittig darüber der Zähler **„23 Videos“**. Darunter Produktname, Typ-Badge, bei nicht gekauften Produkten der „ab“-Preis.
   Raster nach Anzahl: 2–4 → 2×2, 5–9 → 3×3, ab 10 → 4×4; freie Zellen neutral.
3. **Klick** auf eine Produkt-Kachel setzt die Combobox auf den Eintrag `product:<id>` dieses Produkts und wendet den Filter an (scrollt zur Liste). Den Eintrag gibt es künftig für **jedes** Produkt mit eigener Kachel (bisher nur bei ≥ 2 sichtbaren Kacheln; Bezeichnung „&lt;Name&gt; (Bundle)“ bzw. „&lt;Name&gt; (ABO)“).
4. Ist ein nicht gekauftes Produkt im Filter gewählt (per Kachel-Klick oder direkt in der Combobox), erscheint über der Liste eine Kaufleiste: Produktname, Badge, „ab“-Preis, Planliste, „Kaufen“.
5. **Combobox** mit deutlich sichtbarem Dropdown-Pfeil (eigener Pfeil per CSS, unabhängig vom Theme).

### D. Admin: Listen in den Mapping-Tabs

Betrifft die linke Liste (`.kornsw-ps-mapping-nav`) in „Mapping nach Inhalt“ (Videos) und „Mapping nach Produkt/Rolle“ (Produkte/Rollen).

1. Etwas breiter: 280 px → ca. 320 px.
2. Kleinere Schrift (ca. 12 px), Titel auf **max. 2 Zeilen** gekürzt (mit „…“), **feste Zeilenhöhe** für jeden Eintrag (Inhalt-Tab: Quellen-Zeile + 2 Titelzeilen; Produkt-Tab: 2 Titelzeilen).
3. Der vollständige Titel erscheint als Tooltip (`title`-Attribut).
4. Nur CSS plus Tooltip-Attribut; Links, Parameter und Formulare bleiben unverändert.

## Technisches Konzept (Vorschlag)

### Zahlungspläne und Produkttyp

- Zahlungspläne je Produkt über die Digistore-API abrufen (Plan-Felder wie Erstbetrag, Folgebeträge, Anzahl Zahlungen, Intervalle, Testzeitraum). API-Funktion und Felder werden vor der Umsetzung gegen ein echtes Abo-Produkt verifiziert.
- Produkt gilt als **Abo**, wenn mindestens ein aktiver Plan unbegrenzt wiederkehrend ist; Ratenzahlung (begrenzte Anzahl) ist **kein** Abo.
- Abruf zusammen mit der bestehenden Produkt-Synchronisation und der automatischen Preisaktualisierung (Cron 4 h / Dialog > 15 min, gedrosselt). Keine zusätzlichen API-Aufrufe beim Seitenaufbau.
- **Speicherung ohne Schemaänderung:** normalisierte Pläne (`kind`, `plans` mit Betrag/Währung/Intervall/Anzahl/Testzeitraum, kleinster Betrag) als zusätzlicher Schlüssel im vorhandenen `raw_json` des Produkts bzw. als eigene Option je Produkt. Fehlt die Information (API nicht erreichbar, noch nicht synchronisiert), gilt das Produkt als Einmalkauf mit dem bisherigen Preis.

### Daten für das Frontend (additiv)

- `PublicProduct()` erhält zusätzliche Felder: `kind` (`once`/`subscription`), `video_count` (abspielbare Videos), `min_amount`, `plans` (anzeigefertige Texte). Bestehende Felder bleiben.
- REST `product/<id>` liefert dieselben Zusatzfelder (Antwortformat nur erweitert).
- Sortierung der Angebote und Berechnung des „ab“-Preises serverseitig (eine Funktion für Kachel, Dialog und Produkt-Kachel); der Dialog sortiert nach einer Live-Preisaktualisierung nicht neu (kein Springen der Angebote).

### Produkt-Kacheln

- Serverseitig gerendert im selben Grid: `<article class="kornsw-ps-card kornsw-ps-product-card" data-product-card="<id>" data-owned="0|1">`; Video-Kacheln unverändert.
- `matchesView()` / `applyFilters()` werden um Produkt-Kacheln erweitert (Sichtbarkeit und Reihenfolge je Ansicht per CSS `order` bzw. DOM-Position), Video-Kacheln verhalten sich wie bisher.
- Mosaik über `Repository::GetVideosForProducts()` (ohne `source_type='post'`), max. 16, `loading="lazy"`.

## Nicht-Ziele

- Keine Änderung an Kaufzuordnung, IPN, Freischaltung, Checkout-Identität (`wpCustomerIdentity`), Checkout-Link oder bestehenden Shortcodes/Query-Parametern.
- Keine Planvorauswahl im Checkout.
- Keine Hinweise auf normalen Video-Kacheln.
- Keine Schemaänderung.

## Akzeptanzkriterien

- [ ] Der „ab“-Preis einer Video-Kachel ist der kleinste Preis aller zugeordneten Produkte, unabhängig von der Mapping-Reihenfolge.
- [ ] Kauf-Dialog: Einzelprodukte zuerst, dann Bundles/Abos, je Gruppe Preis aufsteigend.
- [ ] Jedes Angebot trägt das passende Badge („nur dieses Video“, „Bundle (mehrere Videos)“, „via ABO“).
- [ ] Mehrere Zahlungspläne werden „oder“-getrennt mit Laufzeitdetails angezeigt; es gibt einen „Kaufen“-Knopf je Produkt.
- [ ] Beschreibungen im Dialog sind kleiner dargestellt.
- [ ] Produkt-Kacheln mit Mosaik und Zähler („n Videos“, nur abspielbare) erscheinen gemäß Tabelle C.1 an der richtigen Position.
- [ ] Klick auf eine Produkt-Kachel stellt die Combobox auf dieses Produkt und zeigt dessen Videos.
- [ ] Die Combobox hat einen deutlich sichtbaren Dropdown-Pfeil.
- [ ] Admin: linke Mapping-Listen breiter, kleine Schrift, max. 2 Zeilen, einheitliche Zeilenhöhe, voller Titel als Tooltip.
- [ ] Ohne erreichbare Digistore-API bleiben Dialog und Mediathek funktionsfähig (gecachte Daten, ggf. ohne Planliste).

## Umsetzung (2026-12-15)

- Neue Klasse `KornSW_PayedStreams_Offers` (`includes/class-kornsw-payedstreams-offers.php`): Typ, Badge, kleinster Preis, Plantexte, Sortierung, öffentliche Produktdarstellung – gemeinsam für Kauf-Dialog, REST `product/<id>`, Produkt-Kacheln, produktgeschützte Seiten und Admin.
- `Digistore_Client::ListPaymentPlans()` ruft `listPaymentPlans` auf und normalisiert tolerant. Die offizielle Doku nennt für die Liste nur `id`, `name`, Zeitstempel; Beträge/Intervalle sind nur für create/update dokumentiert. Liefert die Liste keine Beträge, wird im Diagnose-Log „Zahlungspläne … ohne Beträge geliefert (Felder: …)“ protokolliert und die Anzeige nutzt wie bisher den Produktpreis.
- Pläne werden je Produkt in der Option `kornsw_ps_payment_plans_<Produkt-ID>` (nicht autoload) gecacht; eine leere oder betragslose Antwort überschreibt bekannte Pläne nie; Abruf bei der Produkt-Synchronisation (Admin), beim gedrosselten Live-Preis (Dialog > 15 min) und im Cron (4 h). Keine Schemaänderung.
- Admin → Produkte zeigt je Produkt „Typ im Kaufdialog“ und die erkannten Zahlungspläne (zur Kontrolle beim Live-Test).
- Filtereinträge `product:<id>` heißen bei Abos jetzt „&lt;Name&gt; (ABO)“ statt „(Bundle)“.

### Live-Test

1. Admin → Produkte → „Digistore-Produkte synchronisieren“; danach bei einem Abo-Produkt „Typ im Kaufdialog: ABO“ und Zahlungspläne prüfen. Falls „keine mit Beträgen bekannt“: Diagnose-Log auf die Meldung mit der Feldliste prüfen.
2. Mediathek: „ab“-Preis einer Video-Kachel mit mehreren Produkten = kleinster Preis.
3. Kauf-Dialog: Reihenfolge, Badges, Planliste, kleinere Beschreibung.
4. Produkt-Kacheln in „Alle Inhalte“, „Kaufbare Inhalte“, „Gekaufte Inhalte“; Klick → Filter springt auf das Produkt, Kaufleiste bei nicht gekauften.
5. Produktgeschützte Seite: Sortierung, Badges, Pläne.
6. Admin-Mapping-Tabs: Listenbreite, 2 Zeilen, feste Zeilenhöhe, Tooltip.

## Nachtrag 2026-12-16: Preis auf den Karten (Video-Kacheln und Bundle/Abo-Kacheln)

Abos werden sprachlich strikt von „ab“-Aussagen getrennt, damit kein Preisvergleich zwischen Einmalkauf und Abo suggeriert wird. Der Kauf-Dialog bleibt unverändert.

| Situation (unbefristet = Einmalkauf, jeder Zahlungsplan zählt als eine Option) | Anzeige |
| --- | --- |
| genau eine unbefristete Option | „&lt;Preis&gt;“ (ohne „ab“) |
| mehrere unbefristete Optionen (z. B. zusätzlich ein Bundle) | „ab &lt;günstigster unbefristeter Preis&gt;“ |
| zusätzlich ein Abo | weitere Zeile „oder via ABO“ |
| nur Abo(s) | „via ABO“, darunter je Plan eine Zeile „&lt;Preis&gt; / &lt;Zeit&gt;“ |

Umsetzung: `Offers::GetCardPriceLines()`, ausgegeben über `Shortcode::GetCardPriceMarkup()`. Ein einzelner Ratenplan wird mit Details gezeigt („3 Raten à 39,00 € (je Monat)“), nie als nackte Rate.

**Kaufleiste** (über der gefilterten Produktansicht) nutzt dieselben Regeln (Feld `price_lines` in `PublicProduct()`). Hat ein Produkt sowohl unbefristete Pläne als auch Abo-Pläne, beginnt die erste Zeile mit „Entweder als Einmalkauf …“, gefolgt von „oder via ABO“. Die Unterscheidung erfolgt pro Zahlungsplan (`number_of_installments = 0` = Abo).

## Nachtrag 2026-12-16: Schnellauswahl neben der Filter-Combobox

- „nur Kostenlose anzeigen“ (setzt `free`): nur in „Alle Inhalte“ und nur, wenn es kostenlose Inhalte gibt.
- „Meine gekauften“ (setzt `purchased`): nur in „Alle Inhalte“ und nur, wenn der Benutzer gekaufte Inhalte hat.
- „← zurück“: in jeder anderen Ansicht; springt immer auf „Alle Inhalte“ (oberster Eintrag der Combobox).
- Die Knöpfe setzen die Combobox direkt.

## Nachtrag 2026-12-16: Feinschliff

- Schnellauswahl-Knöpfe direkt rechts neben der Combobox (nicht mehr an der Suche).
- Typ-Bubbles heißen „nur dieses Video“, „Bundle (mehrere Videos)“, „ABO“ und erscheinen nur noch im Kauf-Dialog (und in den Angeboten produktgeschützter Seiten), nicht mehr auf Kacheln oder in der Kaufleiste. Die Preiszeilen „via ABO“ / „oder via ABO“ bleiben.
- Karten: Titel etwas kleiner, Spieldauer mit Präfix „Länge: “.
- Schließen-Knopf des Dialogs: „×“ zentriert.

## Nachtrag 2026-12-16: Kostenlose Inhalte und Gesamtwert im Bundle

- Filter „Kostenlose Inhalte“ / „nur Kostenlose anzeigen“: öffentliche Inhalte, Inhalte über eine eigene WordPress-Rolle und manuelle Benutzerfreigaben – auch wenn zusätzlich gekauft.
- Kaufleiste eines nicht gekauften Bundles: „Dafür erhalten Sie Zugriff auf Videos im Gesamtwert von &lt;Summe&gt;“; bei Abos „… im **aktuellen** Gesamtwert von &lt;Summe&gt;“ (der Wert ändert sich mit neuen Videos).
  - Summe = je abspielbarem Video der günstigste sichtbare Einzelkauf (Einmalkauf nur dieses Videos), voller Preis (bei Raten die Summe aller Raten, Abo-Pläne zählen nicht).
  - Nur wenn **jedes** Video einen Einzelkaufpreis hat und alle Preise dieselbe Währung haben; sonst entfällt der Satz.
  - Umsetzung: `Offers::GetFullOneTimePrice()`, `Offers::GetBundleSingleValueText()`, Feld `bundle_value` im JSON der Bundle-Kachel.
