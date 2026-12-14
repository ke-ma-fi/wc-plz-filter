# Chatwoot-Anbindung

Modul `Woohoo_Chatwoot` (`includes/class-woohoo-chatwoot.php`), Admin-Tab
**WooCommerce → DT Woohoo → Chatwoot** (`Woohoo_Module_Chatwoot`), Frontend-Script
`assets/js/chatwoot.js` (Handle `woohoo-chatwoot`). Seit Version 2.14.0.

Ziel: Das Team sieht in Chatwoot, **wer** schreibt (angemeldete Kunden mit Name,
E-Mail und WP-User-ID, per HMAC verifiziert) und **was im Warenkorb** liegt
(Kontakt-Attribut `warenkorb`). Die Bestellhistorie zum Kontakt liefert die
bestehende Chatwoot Dashboard App (n8n). Sie gehört nicht zu diesem Plugin, nutzt
aber den Identifier (= WP-User-ID) bzw. die E-Mail-Adresse, die dieses Modul setzt.

## Einrichtung in Chatwoot

1. **Posteingang → Konfiguration** (Einstellungen → Posteingänge → Website-Posteingang):
   - **HMAC-Token** kopieren → im Tab „Chatwoot“ ins Feld *HMAC-Token* eintragen.
   - **Website-Token** und **Widget-Code** stehen dort ebenfalls. Beides wird nur
     gebraucht, wenn DT Woohoo das Widget selbst einbindet (siehe unten).
   - „**Enforce User Identity Validation**“ zunächst **aus** lassen und erst
     einschalten, wenn der Test (Testplan unten, Punkt 4) erfolgreich war. Ist
     der Schalter an und stimmt etwas mit dem Token nicht, weist Chatwoot die
     Nachrichten angemeldeter Kunden ab.
2. **Benutzerdefiniertes Attribut anlegen** (Einstellungen → Benutzerdefinierte
   Attribute): Typ *Kontakt*, Anzeigename z. B. „Warenkorb“, Schlüssel **`warenkorb`**,
   Attributtyp *Text*. Ohne das Attribut zeigt Chatwoot den Wert nicht an.
3. In DT Woohoo: Modul aktivieren, HMAC-Token eintragen, Speichern. Danach
   „WP Rocket-Cache leeren“ klicken, damit gecachte Seiten das Script bekommen.

## Einstellungen (Option `woohoo_chatwoot`)

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `enabled` | aus | Modul aktiv. Aus → kein Script im Frontend. |
| `hmac_token` | – | Passwortfeld. Leer speichern behält den gespeicherten Wert, „Gespeicherten Token entfernen“ löscht ihn (ein neu eingetragener Token hat Vorrang vor der Checkbox). Wird nie ausgegeben, der Tab zeigt nur „gespeichert“ / „nicht gesetzt“. Ohne Token wird keine Identität übertragen. |
| `send_cart` | an | Warenkorb als Attribut `warenkorb` übertragen. |
| `embed_widget` | aus | „Chatwoot-Widget über DT Woohoo einbinden“. |
| `base_url` | – | Adresse der Chatwoot-Installation, nur `https`, ohne abschließenden Slash. Eine ungültige Eingabe (ohne Schema, `http://`) wird abgelehnt: Fehlermeldung, der bisherige Wert bleibt. |
| `website_token` | – | Website-Token, nur `[A-Za-z0-9]`. |

**Komfortfeld „Widget-Code einfügen“:** Wird beim Speichern nach `BASE_URL = "…"` /
`baseUrl: "…"` / `…/packs/js/sdk.js` und `websiteToken: '…'` durchsucht, die Treffer
landen in *Basis-URL* und *Website-Token*. Der eingefügte Code selbst wird **nie
gespeichert oder ausgegeben**. Shop-Manager haben kein `unfiltered_html`, gespeicherter
Roh-Code wäre eine XSS-Lücke. Wird nichts erkannt, erscheint „Widget-Code nicht erkannt“.

Settings-Gruppe `woohoo_chatwoot_group`, Speicherrecht `manage_plz_filter`
(Registry `WC_PLZ_Filter::settings_group_caps()`).

## Zwei Einbindungsvarianten

### A) Widget extern eingebunden (Checkbox aus) – aktueller Stand

DT Woohoo lädt kein SDK, sondern hängt sich an das vorhandene Widget: Ist
`window.$chatwoot.hasLoaded` schon gesetzt, startet es sofort, sonst wartet es auf
das Event `chatwoot:ready`. Lädt das Widget nie (z. B. fehlender Consent), passiert nichts.

**Wo das externe Widget aktuell eingebunden ist** (Stand 14.12.2026, ermittelt aus dem
ausgelieferten HTML der Startseite, im Repo nicht vorhanden):

- Ein Inline-`<script>` mit dem Standard-Chatwoot-Snippet
  (`var BASE_URL="https://cs.metzgerei-fischer.com"; … chatwootSDK.run({ websiteToken: … })`)
  sitzt am Seitenende im `wp_footer`, nach dem Elementor-Footer, vor dem Popup-Markup von
  DT Woohoo und direkt nach weiteren handgeschriebenen Snippets (jQuery-Anpassungen für
  Mailpoet, Suche, XT-Punkte, Tidio-Reste, Laufschrift).
- WP Rocket „Delay JavaScript Execution“ hat es in `type="text/rocketlazyloadscript"`
  umgeschrieben. Das Widget lädt also erst nach der ersten Interaktion (Scrollen,
  Klick, Tastendruck).
- Es setzt kein `window.chatwootSettings` (Sprache = Browser-/Chatwoot-Standard).
- **Quelle offen:** in Frage kommen ein Snippet-Plugin (Code Snippets, WPCode o. Ä.), ein
  MU-Plugin, Elementor Pro → Custom Code oder das Child-Theme `storefront-child-theme-master`.
  Hinweis aus der Reihenfolge: Das Snippet steht nach den WordPress-Speculation-Rules und
  *vor* der `wp_footer`-Ausgabe von DT Woohoo (Priorität 10, registriert auf `plugins_loaded`).
  Das spricht für einen `wp_footer`-Hook, der vor DT Woohoo registriert wurde (Plugin/MU-Plugin),
  oder für eine Priorität < 10. Eine `functions.php` mit Standardpriorität würde erst
  *nach* DT Woohoo ausgeben. Klären lässt sich das nur im wp-admin bzw. per FTP (Betreiber).

### B) Widget über DT Woohoo (Checkbox an)

Voraussetzung: *Basis-URL* und *Website-Token* gesetzt (sonst bleibt `embedWidget` aus).

1. **Doppel-Schutz:** Existiert `window.$chatwoot` oder `window.chatwootSDK`, steckt ein
   Script mit `/packs/js/sdk.js` im DOM, oder enthält ein Inline-Script `chatwootSDK.run(` und `websiteToken`
   (auch als verzögertes `text/rocketlazyloadscript` bzw. von einem Consent-Tool
   blockiert), lädt DT Woohoo **nichts** nach und schreibt eine Warnung in die Konsole.
   Den letzten Fall gibt es wegen WP Rocket: Das externe Snippet ist beim Start unseres
   Scripts noch nicht ausgeführt, nur ein Blick in den Script-Text findet es.
2. Sonst: `window.chatwootSettings = { locale: 'de' }`, `{baseUrl}/packs/js/sdk.js` laden,
   `window.chatwootSDK.run({ websiteToken, baseUrl })`.

Wechsel von A nach B: erst die externe Einbindung entfernen, dann die Checkbox setzen,
dann den Rocket-Cache leeren. Sind beide aktiv, bleibt es bei einem Widget (Doppel-Schutz).

Der Filter `woohoo_chatwoot_should_load` (Standard `true`) kann das Script komplett
unterdrücken, z. B. um es später an ein Consent-Tool zu koppeln. Seiten kommen aus dem
WP-Rocket-Cache, deshalb darf das Ergebnis **nicht vom einzelnen Besucher abhängen**.
Eine Consent-Entscheidung pro Besucher muss clientseitig fallen: Lädt das Widget nicht,
tut `chatwoot.js` ohnehin nichts.

## Datenfluss

```
Seite (aus Rocket-Cache, für alle gleich)
  └─ chatwoot.js + woohooChatwoot { ajaxUrl, action, sendCart, storeApiUrl,
                                    embedWidget, baseUrl, websiteToken, identityEnabled }
       │  (nur statische Werte, kein Token, keine Nutzerdaten)
       ▼
  chatwoot:ready / $chatwoot.hasLoaded
       │
       ├─ <body class="logged-in"> && identityEnabled
       │     POST admin-ajax.php?action=woohoo_chatwoot_identity   (no-store)
       │       → { logged_in, identity, identifier: "<User-ID>",
       │           identifier_hash: HMAC-SHA256(identifier, hmac_token), email, name }
       │     $chatwoot.setUser(identifier, { email, name, identifier_hash })
       │     localStorage.woohoo_cw_uid = identifier
       │
       ├─ nicht eingeloggt, aber woohoo_cw_uid gesetzt
       │     $chatwoot.reset(), woohoo_cw_uid löschen   (Logout am selben Gerät)
       │
       └─ sendCart
             Cookie woocommerce_items_in_cart=1 ? GET {storeApiUrl}/cart : „leer“
             $chatwoot.setCustomAttributes({ warenkorb: "2× Bratwurst (500 g), 1× …" })
             erneut bei added_to_cart, removed_from_cart, updated_cart_totals,
             wc_fragments_refreshed (jQuery), wc-blocks_*_cart, Klick auf button.ptocart
             – mit ca. 1 s Debounce. jQuery ist im Shop von WP Rocket bis zur ersten
             Interaktion verzögert; die jQuery-Events werden gebunden, sobald es da ist.
```

Einzelheiten:

- **Identität:** `identifier` = WP-User-ID als String, `name` = Rechnungs-Vor- und
  Nachname (über `WC_Customer`), sonst `display_name`. **Keine Telefonnummer**, denn
  Chatwoot verlangt E.164 und die Rechnungstelefonnummern im Shop sind Freitext.
  Ohne HMAC-Token (oder bei deaktiviertem Modul) liefert der Endpoint
  `{ logged_in: true, identity: false }`, anonym immer `{ logged_in: false }`.
- **Kein Nonce** am Identity-Endpoint: Er liest nur die eigenen Daten des Aufrufers, und
  `admin-ajax.php` sendet keine CORS-Header, fremde Seiten können die Antwort also nicht
  lesen. Ein Nonce wäre benutzerspezifisch und damit nicht cachebar.
- **Kundenwechsel am selben Gerät:** Ist ein anderer Kunde eingeloggt als in
  `woohoo_cw_uid` gespeichert, wird zuerst `reset()` aufgerufen und `setUser` beim
  nächsten `chatwoot:ready` gesetzt (Chatwoot lädt das Widget nach `reset()` neu).
- **Warenkorb:** Menge (auch Dezimalmengen, z. B. „0,5×“), Produktname plus Variantenwerte in Klammern, max. 1000 Zeichen.
  Direkt nach einem neuen `setUser` wird der Warenkorb erst nach ca. 2 s gesendet: Chatwoot
  identifiziert bzw. merged den Kontakt asynchron, ein sofort gesendetes Attribut könnte sonst
  am alten, anonymen Kontakt landen.
  Unveränderte Werte werden pro Browser-Tab nicht erneut gesendet (`sessionStorage`
  `woohoo_cw_cart`). Auch anonyme Besucher bekommen das Attribut. Die Store API wird
  dabei nur abgefragt, wenn WooCommerce den Warenkorb per Cookie als nicht leer
  markiert hat; dann existiert die Session ohnehin (gleiche Regel wie beim Cart-Indicator).
- **Fehler** (Netzwerk, Chatwoot-API, gesperrter Storage) landen nur als
  `console.warn` in der Konsole und blockieren den Shop nie.

## Warum so (Caching)

WP Rocket liefert allen anonymen Besuchern dieselbe gecachte HTML-Seite aus. Daraus folgt:

- Nutzerdaten oder ein HMAC-Hash im HTML bzw. in `wp_localize_script` würden für den
  nächsten Besucher sichtbar oder schlicht falsch sein. Deshalb holt der Browser die
  Identität per AJAX (`no-store`). Eingeloggte bekommen von Rocket ohnehin keine
  geteilte Cache-Seite, die Body-Klasse `logged-in` ist also verlässlich.
- Anonyme Besucher lösen **keinen** Identitäts-Request aus, und für sie entsteht keine
  WooCommerce-Session (Store API nur bei vorhandenem Warenkorb-Cookie). Sonst würden
  Session-Cookies gesetzt, die das Caching aushebeln.
- Das Script ist über `wc_plz_nowprocket_handles` von Rockets Minify/Delay ausgenommen,
  damit der `chatwoot:ready`-Listener steht, bevor das (verzögerte) Widget lädt.
- Nach dem (De-)Aktivieren oder Umschalten der Einbindung den Rocket-Cache leeren
  (Button im Tab), sonst liefern gecachte Seiten noch den alten Stand.

## Testplan (live, es gibt keine Staging-Seite)

Vorher: Attribut `warenkorb` angelegt, Identity Validation in Chatwoot **aus**. Nach jeder
Änderung im Tab den Rocket-Cache leeren. Browser-Konsole und Netzwerk-Tab offen.

1. **Checkbox aus:** Genau ein Widget (das externe). Konsole ohne Warnung von DT Woohoo.
2. **Checkbox an, externes Widget entfernt:** Widget kommt aus DT Woohoo (Netzwerk:
   `sdk.js` wird nach dem Laden von `chatwoot.js` angefordert), Oberfläche auf Deutsch.
3. **Beides aktiv:** Kein zweites Widget, Konsole zeigt
   „[DT Woohoo Chatwoot] Chatwoot-Widget ist bereits eingebunden …“.
4. **Eingeloggt chatten:** Testkunde einloggen, Seite neu laden, mit der Seite
   interagieren (das Widget ist verzögert), Nachricht schreiben. In Chatwoot hat der Kontakt
   Name und E-Mail, der Identifier ist die WP-User-ID. Danach „Enforce User Identity
   Validation“ einschalten und erneut prüfen.
5. **Warenkorb:** Produkt hinzufügen/entfernen, Menge im Warenkorb ändern → nach ca. 1 s
   ändert sich `warenkorb` am Kontakt. Leerer Warenkorb → „leer“.
6. **Logout:** Ausloggen, eine Seite laden → Widget zeigt eine neue, leere Konversation
   (`woohoo_cw_uid` im localStorage ist weg).
7. **Ausgeloggt:** Im Netzwerk-Tab kein Request an `admin-ajax.php?action=woohoo_chatwoot_identity`.
   Mit leerem Warenkorb auch kein `wc/store/v1/cart`.
8. **Cache:** Seite ausgeloggt im privaten Fenster laden und den Quelltext prüfen
   (Rocket-Kommentar `cached@…` am Ende): `woohooChatwoot` enthält nur statische Werte, kein
   Token, keinen Namen und keine E-Mail.
