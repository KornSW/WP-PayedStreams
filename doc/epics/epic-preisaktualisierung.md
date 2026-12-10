# Epic: Preisaktualisierung automatisch statt per Knopf

Status: **umgesetzt, Live-Test ausstehend** (2026-12-10, Wartungsphase – additiv, keine Breaking Changes)

Entscheidungen: beide Mechanismen (Dialog > 15 min **und** Cron alle 4 h); „vor einem Kauf“ = beim Öffnen des Kauf-Dialogs.

## Ausgangslage

- Im Kauf-Dialog der Mediathek hat jedes Angebot einen Knopf „Preis aktualisieren“ – für **alle** Besucher sichtbar.
- Der Knopf ruft `GET /wp-json/kornsw-payedstreams/v1/product/<id>` auf. Diese Route ist öffentlich (`permission_callback = __return_true`) und fragt bei **jedem** Aufruf live `getProduct` bei Digistore24 ab – **ohne Drosselung**. Jeder kann damit beliebig viele Digistore-API-Aufrufe auslösen (API-Kontingent, Last).
- Preise kommen sonst nur aus der manuellen Produkt-Synchronisation im Admin.

## Ziel

1. Der Knopf „Preis aktualisieren“ ist nur noch ein Zusatz für Administratoren (Capability `manage_kornsw_payedstreams`); andere Benutzer sehen ihn nicht.
2. Stattdessen werden Preise automatisch aktuell gehalten:
   - **on demand vor einem Kauf:** beim Öffnen des Kauf-Dialogs, wenn die letzte Aktualisierung des Produkts (`synced_at`) mehr als **15 Minuten** zurückliegt;
   - **zyklisch alle 4 Stunden** (WP-Cron) für alle sichtbaren Produkte.
3. Die öffentliche Route wird serverseitig gedrosselt: Live-Abfrage nur, wenn der Cache älter als 15 Minuten ist; sonst Cache. Administratoren können die Live-Abfrage erzwingen.

## Technisches Konzept (Vorschlag)

- REST `product/<id>`: Route und Antwortformat bleiben unverändert (kompatibel). Neu: live nur bei `synced_at` älter 15 min oder Admin mit `force=1`.
- Kauf-Dialog (`frontend.js`): beim Öffnen pro Angebot im Hintergrund `product/<id>` abrufen und den angezeigten Preis ersetzen (der Server entscheidet über Cache/Live). Knopf nur bei `canManage`.
- Cron-Hook `kornsw_ps_refresh_prices` (4 h): `getProduct` für alle sichtbaren Produkte; Fehler werden geloggt, der Cache bleibt erhalten. Registrierung beim Boot (falls nicht geplant), Abmeldung bei Deaktivierung.
- Geschützte Seiten (`Content_Access`) zeigen weiterhin den Cache (keine API-Aufrufe beim Seitenaufbau); aktuell gehalten durch Cron.

## Akzeptanzkriterien

- [ ] Nicht-Admins sehen keinen „Preis aktualisieren“-Knopf; Admins schon.
- [ ] Kauf-Dialog zeigt nach dem Öffnen einen höchstens 15 min alten Preis.
- [ ] Beliebig viele Aufrufe der öffentlichen Route lösen höchstens einen Digistore-Aufruf pro Produkt und 15 min aus.
- [ ] Cron aktualisiert alle 4 h; API-Ausfall lässt vorhandene Preise unverändert.
