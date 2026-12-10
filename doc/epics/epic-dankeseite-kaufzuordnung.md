# Epic: Dankeseite mit Kaufzuordnung (Shortcode `[kornsw_payedstreams_order]`)

Status: **umgesetzt, Live-Test ausstehend** (Wartungsphase – additiv, keine Breaking Changes)

## Entscheidungen (2026-12-09)

- Zuordnung per Digistore-API `getPurchase` (live), nicht über lokal gespeicherte Daten.
- Kein Link zum Kontaktformular – nur der Hinweistext (Benutzer finden das Formular selbst).
- Hinweis „gleiche E-Mail-Adresse“ vor dem Kauf wird ergänzt (ohne Vorbefüllung im Bestellformular).
- Sonderfälle mit neutralen Meldungen (siehe unten).

## Ausgangslage

- Digistore24 leitet Käufer nach dem Kauf auf eine reguläre WordPress-Seite („Dankeseite“) zurück, mit dem Query-Parameter `?digistoreorder=<Bestell-ID>`.
- Die Dankeseite kann auch Tage später aus der Digistore-Bestätigungsmail heraus aufgerufen werden – dann ist ggf. niemand (oder ein anderer Benutzer) eingeloggt.
- Die Zuordnung Kauf → WordPress-Benutzer erfolgt heute über die **E-Mail-Adresse** (IPN `buyer_email` bzw. `listPurchasesOfEmail(user_email)`), siehe `KornSW_PayedStreams_Plugin::HandleDigistoreIpn()` und `KornSW_PayedStreams_Digistore_Client::SyncUserPurchases()`.
- Der vorhandene Rücksprung `?kornsw_ps_return=1` (Redirect in die Mediathek) bleibt unverändert bestehen.

## Ziel

Ein neuer Shortcode, der auf einer beliebigen Seite eingebettet wird, den Parameter `digistoreorder` ausliest und dem Käufer den passenden nächsten Schritt anbietet.

## Szenarien

| # | Situation | Anzeige | Aktion |
| --- | --- | --- | --- |
| 0 | Kein `digistoreorder`-Parameter | nichts (Shortcode rendert leer) | – |
| 1 | Kein Benutzer eingeloggt | Hinweis: zum Ansehen bitte erneut anmelden | Link **„Jetzt einloggen“** (Rücksprung auf die aktuelle Dankeseite inkl. Parameter) |
| 2A | Eingeloggt, Kauf gehört zum Benutzer, Kauf enthält **genau ein** Video | Thumbnail + Titel | Link **„Jetzt in Mediathek abspielen“** → Mediathek `?video=<id>&autoplay=1` |
| 2B | Eingeloggt, Kauf gehört zum Benutzer, Kauf enthält **mehrere** Videos | „Stapel“-Optik, oben das Thumbnail des ersten Videos | Link **„Enthaltene Videos anzeigen“** → Mediathek mit vorgewähltem dynamischem Filtereintrag **„Kauf &lt;Bestell-ID&gt;“** (nur die enthaltenen Videos) |
| 3 | Eingeloggt, Kauf kann dem Benutzer **nicht** zugeordnet werden | Hinweis: Kauf konnte nicht zugeordnet werden – bitte prüfen, ob mit derselben E-Mail-Adresse gekauft wurde; sonst/bei Fragen über das Kontaktformular schreiben (ohne Link) | Link **„Jetzt als anderer Benutzer einloggen“** (Logout → Login → Rücksprung auf die Dankeseite) |
| 2-pending | Zugeordnet, aber noch keine Freischaltung | „Ihr Kauf wird noch verarbeitet – bitte in einigen Minuten neu laden“ | Link „Seite neu laden“ |
| 2-empty | Zugeordnet, Produkt ohne zugeordnete Videos | „Ihr Kauf ist freigeschaltet.“ | Link „Zur Mediathek“ |
| API | Digistore-API nicht erreichbar | „Ihr Kauf kann gerade nicht geprüft werden …“ | „Seite neu laden“, „Zur Mediathek“ |

## Technisches Konzept (Vorschlag)

### Bestellung auflösen (neu, additiv)

1. Neue Methode `KornSW_PayedStreams_Digistore_Client::GetPurchase($OrderId)` → Digistore-API `getPurchase` (`purchase_id`).
   Liefert normalisiert: Käufer-E-Mail, Käufer-ID, enthaltene Produkt-IDs (Hauptprodukt + Positionen/Order-Bumps).
2. **Zuordnung** gilt als erfolgreich, wenn
   die Käufer-E-Mail (case-insensitive) der E-Mail des eingeloggten Benutzers entspricht – dieselbe Regel wie bei IPN und Kauf-Sync.
   (Eine Zuordnung über `kornsw_ps_buyer_links` wurde verworfen: abweichende E-Mails würden zwar zugeordnet, aber nie freigeschaltet.)
3. Bei Erfolg und noch fehlender Freischaltung: Käufe des Benutzers sofort synchronisieren (`SyncUserPurchases`), gedrosselt auf 1×/Minute.
   API-Fehler „Bestellung unbekannt“ (`result=error`) wird als eigene Exception-Unterklasse `KornSW_PayedStreams_Digistore_Api_Error` von Verbindungsfehlern unterschieden.
4. Ergebnis wird pro Benutzer + Bestellung per Transient gecacht (positiv lange, negativ kurz), damit Neuladen / Mediathek keine wiederholten API-Aufrufe auslösen.
5. **Datenschutz:** Ohne erfolgreiche Zuordnung werden keinerlei Bestelldetails (Produkte, E-Mail) angezeigt. Bestell-IDs sind ratebar, daher gilt die Zuordnungsprüfung auch für den Mediathek-Filter.

### Inhalte eines Kaufs

- Videos = Vereinigung aller Inhalte, die per Mapping (`grant_type='product'`) einem Produkt der Bestellung zugeordnet sind.
- Reihenfolge wie in der Mediathek (neueste zuerst); das „oberste“ Thumbnail ist das erste Video.

### Mediathek-Erweiterung (additiv)

- Neuer optionaler Query-Parameter für die Mediathek-Seite (`kornsw_ps_order=<Bestell-ID>`; bewusst präfixiert, da `order` eine reservierte WordPress-Query-Variable ist).
- Ist der Parameter gesetzt **und** der Kauf dem Benutzer zugeordnet, erscheint im Filter ein zusätzlicher, vorausgewählter Eintrag „Kauf &lt;Bestell-ID&gt;“. Ohne Parameter ändert sich nichts.

### Hinweis „gleiche E-Mail-Adresse“ vor dem Kauf

Ist-Zustand (geprüft): **Es gibt aktuell keinen solchen Hinweis** – weder im Kauf-Dialog der Mediathek (`frontend.js`, `buy()`) noch auf produktgeschützten Seiten (`Content_Access::FilterProtectedContent()`).
Ergänzung: In beiden Kauf-Ansichten wird oberhalb der Angebote ein Hinweis eingeblendet (eingeloggt: inkl. der E-Mail-Adresse des Kontos).

### Asset-Versionierung

`KORNSW_PAYEDSTREAMS_VERSION` steht fest auf `1.0.6`; CSS/JS werden daher zusätzlich mit dem Datei-Änderungszeitpunkt versioniert, damit Browser die geänderten Dateien laden.

### Caching

Bei gesetztem `digistoreorder`-Parameter sendet die Seite `nocache`-Header / `DONOTCACHEPAGE`, damit Page-Caches keine benutzerspezifische Ausgabe ausliefern.

## Nicht-Ziele

- Keine Änderung an IPN-Verarbeitung, Zuordnungslogik per E-Mail, Datenbankschema oder bestehenden Shortcodes/Parametern.
- Keine automatische Verknüpfung abweichender Käufer-E-Mails mit dem WordPress-Konto (bleibt Support-Fall über das Kontaktformular).

## Akzeptanzkriterien

- [ ] Alle Szenarien 0–3 verhalten sich wie in der Tabelle beschrieben.
- [ ] Login-Links führen nach dem Login zurück auf die Dankeseite inkl. `digistoreorder`.
- [ ] Szenario 3 zeigt keine Bestelldetails.
- [ ] Mediathek ohne neuen Parameter verhält sich exakt wie vorher.
- [ ] Hinweis „gleiche E-Mail-Adresse“ erscheint vor jedem Kauf-Button.
- [ ] Fällt die Digistore-API aus, erscheint eine neutrale Meldung statt eines Fehlers.

## Einbindung

Auf der Dankeseite (URL in Digistore24: `…/danke/?digistoreorder=<Bestell-ID>`):

```text
[kornsw_payedstreams_order]
```

**Wichtig:** Der Platzhalter in der Digistore-Dankeseiten-URL muss die **Bestellnummer** liefern (alphanumerisch, z. B. `KX7P2M9Q`), nicht die Produkt-ID (rein numerisch, z. B. `728542`). Bei falschem Platzhalter meldet die Seite dauerhaft „Ihr Kauf kann gerade nicht geprüft werden“; im Diagnose-Log steht dann `getPurchase() - falscher Paramtertyp … erwarteter Typ: purchase_id_list`.

Voraussetzung: Einstellung „Mediathek-Seiten-URL“ ist gepflegt (Ziel der Links „Jetzt in Mediathek abspielen“ / „Enthaltene Videos anzeigen“).

---

## Erweiterung 1: Login über das KornSW-Membersystem (Status: umgesetzt, Live-Test ausstehend)

Entscheidungen (2026-12-09): neue Admin-Einstellung „Login-Seite“ (`kornsw_ps_login_target`: `auto` = Membersystem falls aktiv, sonst WordPress / `wordpress` = immer wp-login); gilt für **alle** sichtbaren Login-Links von PayedStreams (Dankeseite, „Schon gekauft? Einloggen“ auf geschützten Seiten, `[mystreampurchases]`, „hier anmelden“ in der Mediathek, sofern keine eigene Anmelde-/Registrierungs-URL gepflegt und die WordPress-Registrierung aus ist). Zentrale Funktion: `KornSW_PayedStreams_Shortcode::GetLoginUrl($ReturnUrl)`.

### Problem

Alle Login-Links des Shortcodes („Jetzt einloggen“, „Jetzt als anderer Benutzer einloggen“) führen auf `wp-login.php`. Ist das Plugin **KornSW MemberSystem** (`kmembers`) installiert, gibt es eine eigene Anmeldeseite (Standard `/member-login/`, Pfad dort konfigurierbar), die auch die passwortlose Anmeldung per E-Mail-Link anbietet.

### Lösung (Vorschlag)

- Login-URL über die öffentliche Funktion des Membersystems erzeugen: `kmembers()->auth->login_url($ReturnUrl, '', '', true)`.
  Das liefert den im Membersystem konfigurierten Login-Pfad mit `return_to=<Dankeseite inkl. digistoreorder>` und `defer_onboarding=1` (Onboarding überspringen).
- Ohne Membersystem (oder bei Auswahl „WordPress“) bleibt es bei `wp_login_url()`. Standardverhalten ohne Membersystem ändert sich nicht.

### Verworfen: automatische Anmeldung über die Digistore-Signatur (`sha_sign`)

Die signierte Dankeseiten-URL beweist nur, dass Digistore die URL erzeugt hat – nicht, wer sie gerade aufruft. Als Login-Schlüssel wäre sie ein dauerhaft gültiger Generalschlüssel zum Konto:

- kein Ablauf: wer den Link hat (weitergeleitete Bestätigungsmail, Browserverlauf am geteilten PC, Screenshot, Support-Anfrage), ist als Käufer angemeldet;
- die URL kann über den Referer an eingebundene Drittanbieter (z. B. Player-Skripte) abfließen;
- gehört die Käufer-E-Mail zu einem Admin-/Redakteurskonto, öffnet der Link den Admin-Bereich;
- direktes Setzen der Anmelde-Cookies umgeht 2FA-/Lockout-Plugins (widerspricht der Plugin-Richtlinie, Abschnitt 8).

Der sichere Weg mit fast gleichem Komfort ist die passwortlose Anmeldung per E-Mail-Link, die das Membersystem bereits anbietet.

---

## Zwillings-Epic im CustomerCenter (konzeptionell überlagernd, bei jeder Änderung abgleichen)

- CustomerCenter: [Kauf-Einstieg, Kundenidentität und Dankes-Overlay](https://github.com/KornSW/WP-CustomerCenter/blob/master/doc/epics/epic-checkout-identity.md) (lokal: `../WP-CustomerCenter/doc/epics/epic-checkout-identity.md`) – dieselben Konzepte für Lizenzen und Credits, dort bereits umgesetzt (2026-12-10).
- Gemeinsam und verbindlich für beide: Metafeld `wpCustomerIdentity` (Format, on demand, nie überschreiben, nur Zuordnung), `custom`-Format, Vorrang der Identität vor der E-Mail, Login-Umweg inkl. MemberSystem. Abweichungen nur bewusst und in beiden Epics dokumentiert; Abgleichtabelle im CustomerCenter-Epic.
- Gegenstück zu diesem Shortcode: Das CustomerCenter zeigt auf jeder Seite mit `?digistoreorder=` ein Overlay, aber nur für Bestellungen mit CustomerCenter-Produkten (Lizenzen, Credits); bei reinen PayedStreams-Bestellungen bleibt es unsichtbar.
