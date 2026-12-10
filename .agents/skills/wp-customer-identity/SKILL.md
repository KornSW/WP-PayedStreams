---
name: wp-customer-identity
description: Normative, cross-plugin definition of the WordPress user meta wpCustomerIdentity (the fingerprint of a customer identity) and of the Digistore24 "custom" value that carries it - format, creation, merge of installations, purchase assignment rule. Load before touching checkout links, Digistore24 custom values, IPN/API purchase assignment or user migration in any KornSW WordPress plugin (CustomerCenter, PayedStreams, later plugins).
metadata:
  version: "2026-12-10"
  leading-copy: "KornSW/WP-CustomerCenter .agents/skills/wp-customer-identity/SKILL.md"
---

# wpCustomerIdentity – one customer identity for all KornSW plugins

The goal is ONE fingerprint of a customer's identity, shared by every plugin and every installation. There are no plugin-specific "pots": no prefixes, no suffixes, no plugin context inside the identity or inside `custom`.

## 1. User meta `wpCustomerIdentity`

- Key `wpCustomerIdentity`, deliberately without plugin prefix (an approved exception from the WordPress plugin naming rule). It is one meta row per user.
- **Value:** a comma-separated list of one or more identities, without spaces, e.g. `3f2b…a91c` or `3f2b…a91c,77d0…04be`.
  - **Identity:** UUID v4, lower case, without `-`, exactly 32 hex characters (`^[0-9a-f]{32}$`).
  - The **first** entry is the **primary identity**.
  - When reading, trim entries, compare case-insensitively, skip malformed entries and drop duplicates.
- **Creation:** on demand only, at the latest at the first personalized checkout, and only when the user has no valid identity. It then holds exactly one new random identity. Use `add_user_meta(..., true)` so that concurrent requests cannot create two values.
- **Never overwrite, never remove** an identity. Uninstalling a plugin keeps the meta.
- **Merging two WordPress installations or two accounts of one person:** append the identities of the other side to the list (`a` + `b` → `a,b`). The primary identity stays first, order is kept, duplicates are dropped. Afterwards purchases made under any listed identity are assigned to this user.
- **Purpose:** assigning purchases only. It is never a login credential and never shown as one. It is random and not guessable. Whoever writes a foreign identity into `custom` pays himself and only unlocks something for the other account, so no signature is needed.

## 2. Digistore24 `custom`

- A checkout of a logged-in user sends **exactly the primary identity** as `custom`, nothing else.
  - Never a prefix (`kpsi_…`), never a suffix or plugin context (`…_kps_12_a1`), never a list.
  - Plugin context, e.g. where to return after the purchase, is kept server-side (user meta or transient), never in `custom`.
- A `custom` value carries an identity if and only if, after trimming and lower-casing, it is exactly 32 hex characters. Any other value carries no identity, e.g. older guest values like `kps_<video>_a1`; plugins may still read their own legacy formats.
- Prefill the order form with `email`, `first_name` and `last_name` from the profile. All values come from the server-side profile, never from browser input.

## 3. Assignment of a purchase to a user (every plugin, every path: IPN, API sync, thank-you page)

1. `custom` carries an identity that is contained in the identity list of **exactly one** user → the purchase belongs to that user only, regardless of the buyer e-mail.
2. The identity belongs to **another** user → it is never the current user's purchase, even if the e-mail matches.
3. No identity, an identity unknown on this site (another installation), or an identity listed for several users (log the conflict) → fall back to the previous rule: the buyer e-mail equals the user e-mail, case-insensitive. A plugin may add stricter checks; the CustomerCenter additionally checks the buyer binding for credits.
4. Never assign twice. On a conflict, park the purchase or skip it neutrally, and never show order details to anybody but the owner.

Lookup: `get_users` with `meta_value` LIKE the identity, then an exact check against the parsed list, because a list value never equals a single identity.

## 4. Implementations (keep identical in behaviour)

- CustomerCenter: `src/CustomerIdentity.php`, `src/PurchaseOwnership.php`, `src/PurchaseClaims.php`; tests `tests/checkout-identity.php`; epic `doc/epics/epic-checkout-identity.md`.
- PayedStreams: `includes/class-kornsw-payedstreams-customer-identity.php`; epic `doc/epics/epic-authenticated-checkout-custom-user-id.md`.

## 5. Copies

The leading copy is the one named in `metadata.leading-copy`. Every other plugin repository holds an identical copy at `.agents/skills/wp-customer-identity/SKILL.md`. Change the definition only in the leading copy, raise `metadata.version`, and copy it to every plugin repository in the same change, together with the code that implements it.
