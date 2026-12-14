/**
 * DT Woohoo – Chatwoot
 * Übergibt dem Chatwoot-Widget die Identität angemeldeter Kunden (HMAC-
 * verifiziertes setUser) und den Warenkorb (Kontakt-Attribut "warenkorb").
 * Bindet das Widget optional selbst ein, sonst hängt es sich an ein extern
 * eingebundenes Widget.
 *
 * Cache-sicher: Die localized data (window.woohooChatwoot) enthält nur
 * statische Werte. Identität und Warenkorb holt sich der Browser selbst –
 * anonyme Besucher lösen keinen Identitäts-Request aus.
 *
 * Fehler werden still behandelt (console.warn) – der Shop darf nie blockieren.
 * Vanilla JS, jQuery nur optional für die klassischen WooCommerce-Events.
 */
(function () {
  "use strict";

  var C = window.woohooChatwoot;
  if (!C) return;

  var UID_KEY = "woohoo_cw_uid";          // localStorage: zuletzt per setUser gesetzte User-ID
  var CART_KEY = "woohoo_cw_cart";        // sessionStorage: zuletzt gesendeter Warenkorb-Text
  var CART_DEBOUNCE_MS = 1000;
  var CART_MAX_LENGTH = 1000;             // Zeichen; längere Warenkörbe werden gekürzt
  var SET_USER_SETTLE_MS = 2000;          // Wartezeit nach setUser, bis der Kontakt-Merge durch ist

  var storeApiBase = String(C.storeApiUrl || "/wp-json/wc/store/v1").replace(/\/$/, "");

  function warn() {
    if (window.console && console.warn) {
      var args = Array.prototype.slice.call(arguments);
      args.unshift("[DT Woohoo Chatwoot]");
      console.warn.apply(console, args);
    }
  }

  /* ── Storage-Helfer (Safari Private Mode, gesperrter Storage …) ── */

  function storageGet(store, key) {
    try { return window[store].getItem(key); } catch (e) { return null; }
  }
  function storageSet(store, key, value) {
    try { window[store].setItem(key, value); } catch (e) {}
  }
  function storageRemove(store, key) {
    try { window[store].removeItem(key); } catch (e) {}
  }

  function isLoggedIn() {
    return !!(document.body && document.body.classList.contains("logged-in"));
  }

  function chatwootApi() {
    var cw = window.$chatwoot;
    return cw && cw.hasLoaded ? cw : null;
  }

  /* ── Widget selbst einbinden (optional) ─────────── */

  // Ein bereits vorhandenes Widget erkennen – auch eines, das (noch) nicht
  // geladen ist: WP Rocket "Delay JS" schreibt das externe Snippet als
  // <script type="text/rocketlazyloadscript"> ins HTML und führt es erst nach
  // der ersten Interaktion aus; Consent-Tools machen es ähnlich (type="text/plain").
  function externalWidgetPresent() {
    if (window.$chatwoot || window.chatwootSDK) return true;
    var scripts = document.getElementsByTagName("script");
    for (var i = 0; i < scripts.length; i++) {
      var s = scripts[i];
      var src = s.getAttribute("src") || s.getAttribute("data-rocket-src") || s.getAttribute("data-src") || "";
      if (src.indexOf("/packs/js/sdk.js") !== -1) return true;
      // Nur das typische Snippet ("chatwootSDK.run(" + "websiteToken"), nie unser
      // eigener Code – falls ein Optimizer chatwoot.js inline einbettet.
      var text = !src && s.text ? s.text : "";
      if (text && text.indexOf("chatwootSDK.run(") !== -1 && text.indexOf("websiteToken") !== -1 &&
          text.indexOf("woohooChatwoot") === -1) return true;
    }
    return false;
  }

  function embedWidget() {
    if (externalWidgetPresent()) {
      warn("Chatwoot-Widget ist bereits eingebunden (Theme/Plugin/Snippet) – DT Woohoo lädt es nicht ein zweites Mal. Checkbox „Chatwoot-Widget über DT Woohoo einbinden“ ausschalten oder die externe Einbindung entfernen.");
      return;
    }

    var baseUrl = String(C.baseUrl || "").replace(/\/+$/, "");
    window.chatwootSettings = window.chatwootSettings || { locale: "de" };

    var g = document.createElement("script");
    g.src = baseUrl + "/packs/js/sdk.js";
    g.defer = true;
    g.async = true;
    g.onload = function () {
      try {
        window.chatwootSDK.run({ websiteToken: C.websiteToken, baseUrl: baseUrl });
      } catch (e) {
        warn("chatwootSDK.run fehlgeschlagen", e);
      }
    };
    g.onerror = function () { warn("Chatwoot-SDK konnte nicht geladen werden:", g.src); };
    (document.head || document.documentElement).appendChild(g);
  }

  /* ── Identität ──────────────────────────────────── */

  var identityPromise = null; // pro Seitenaufruf höchstens ein Request

  function fetchIdentity() {
    if (identityPromise) return identityPromise;
    var body = new URLSearchParams();
    body.append("action", C.action || "woohoo_chatwoot_identity");
    identityPromise = fetch(C.ajaxUrl, {
      method: "POST",
      credentials: "same-origin",
      cache: "no-store",
      headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
      body: body.toString()
    }).then(function (r) {
      if (!r.ok) throw new Error("HTTP " + r.status);
      return r.json();
    });
    identityPromise.catch(function () { identityPromise = null; });
    return identityPromise;
  }

  // Setzt die Konversation zurück, damit der nächste Besucher am selben Gerät
  // nicht die Konversation des vorherigen Kunden sieht. Chatwoot lädt danach
  // das Widget-iframe neu und feuert erneut "chatwoot:ready".
  function resetChatwoot(cw) {
    storageRemove("localStorage", UID_KEY);
    storageRemove("sessionStorage", CART_KEY);
    try { cw.reset(); } catch (e) { warn("reset fehlgeschlagen", e); }
  }

  /* ── Warenkorb ──────────────────────────────────── */

  function decodeEntities(str) {
    // DOMParser führt keine Scripts aus – sicher zum Entschlüsseln von &amp; etc.
    try {
      return new DOMParser().parseFromString(String(str), "text/html").documentElement.textContent || "";
    } catch (e) {
      return String(str);
    }
  }

  // Mengen können Dezimalzahlen sein (Ware nach Gewicht) – nicht abschneiden.
  function formatQuantity(q) {
    var n = Number(q);
    if (!isFinite(n) || n <= 0) return "1";
    try {
      return n.toLocaleString("de-DE", { maximumFractionDigits: 3 });
    } catch (e) {
      return String(Math.round(n * 1000) / 1000).replace(".", ",");
    }
  }

  function formatCart(cart) {
    if (!cart || !Array.isArray(cart.items) || !cart.items.length) return "leer";
    var parts = cart.items.map(function (item) {
      var name = decodeEntities(item.name || "").trim();
      if (Array.isArray(item.variation) && item.variation.length) {
        var v = item.variation.map(function (x) { return decodeEntities(x.value || "").trim(); })
          .filter(Boolean).join(", ");
        if (v) name += " (" + v + ")";
      }
      return formatQuantity(item.quantity) + "\u00d7 " + name; // "2× Name", "0,5× Name"
    });
    var text = parts.join(", ");
    if (text.length > CART_MAX_LENGTH) text = text.slice(0, CART_MAX_LENGTH - 1) + "\u2026";
    return text;
  }

  // WooCommerce setzt woocommerce_items_in_cart=1, solange der Warenkorb nicht
  // leer ist. Ohne das Cookie ist der Warenkorb leer – dann kein Store-API-
  // Request, damit für anonyme Besucher keine WC-Session entsteht (Cache!).
  function cartIsKnownNonEmpty() {
    return document.cookie.indexOf("woocommerce_items_in_cart=1") !== -1;
  }

  function fetchCartText() {
    if (!cartIsKnownNonEmpty()) return Promise.resolve("leer");
    return fetch(storeApiBase + "/cart", {
      credentials: "same-origin",
      cache: "no-store",
      headers: { Accept: "application/json" }
    }).then(function (r) {
      if (!r.ok) throw new Error("HTTP " + r.status);
      return r.json();
    }).then(formatCart);
  }

  var cartTimer = null;

  function syncCart(force) {
    if (!C.sendCart) return;
    var cw = chatwootApi();
    if (!cw) return;
    fetchCartText().then(function (text) {
      if (!force && storageGet("sessionStorage", CART_KEY) === text) return;
      cw.setCustomAttributes({ warenkorb: text });
      storageSet("sessionStorage", CART_KEY, text);
    }).catch(function (e) { warn("Warenkorb konnte nicht übertragen werden", e); });
  }

  function scheduleCartSync() {
    if (cartTimer) clearTimeout(cartTimer);
    cartTimer = setTimeout(function () { cartTimer = null; syncCart(false); }, CART_DEBOUNCE_MS);
  }

  var cartEventsBound = false;
  var jqueryBound = false;
  var jqueryPoll = null;

  function tryBindJquery() {
    if (jqueryBound || !window.jQuery) return jqueryBound;
    jqueryBound = true;
    if (jqueryPoll) { clearInterval(jqueryPoll); jqueryPoll = null; }
    window.jQuery(document.body).on(
      "added_to_cart removed_from_cart updated_cart_totals wc_fragments_refreshed",
      scheduleCartSync
    );
    return true;
  }

  // WP Rocket "Delay JS" lädt jQuery erst nach der ersten Interaktion – das kann
  // beliebig spät sein (z. B. wenn DT Woohoo das Widget selbst und damit
  // unverzögert einbindet). Darum ohne Zeitlimit nachfassen, bis jQuery da ist:
  // ein Property-Check pro Sekunde, plus sofort nach Rockets Nachladen.
  function bindJqueryEvents() {
    if (tryBindJquery()) return;
    jqueryPoll = setInterval(tryBindJquery, 1000);
    window.addEventListener("load", tryBindJquery);
    window.addEventListener("rocket-allScriptsLoaded", tryBindJquery);
    document.addEventListener("rocket-allScriptsLoaded", tryBindJquery);
  }

  function bindCartEvents() {
    if (cartEventsBound || !C.sendCart) return;
    cartEventsBound = true;

    bindJqueryEvents();

    // WC Blocks (wie im Cart-Indicator)
    document.addEventListener("wc-blocks_added_to_cart", scheduleCartSync);
    document.addEventListener("wc-blocks_removed_from_cart", scheduleCartSync);

    // Custom-Shop-Grid (fgf-Plugin): button.ptocart feuert keine WC-Events –
    // nach dem Klick etwas warten, bis der Server den Warenkorb gespeichert hat.
    document.addEventListener("click", function (e) {
      if (e.target && e.target.closest && e.target.closest("button.ptocart")) {
        setTimeout(scheduleCartSync, 500);
      }
    });

    // bfcache: nach Zurück-Navigation neu abgleichen
    window.addEventListener("pageshow", function (e) {
      if (e.persisted) scheduleCartSync();
    });
  }

  /* ── Start, sobald das Widget bereit ist ─────────── */

  var busy = false;

  // Läuft bei jedem "chatwoot:ready" (auch nach reset(), das das Widget neu lädt).
  function onReady() {
    var cw = chatwootApi();
    if (!cw || busy) return;

    var storedUid = storageGet("localStorage", UID_KEY);

    if (!isLoggedIn()) {
      if (storedUid) { resetChatwoot(cw); return; } // erneutes "chatwoot:ready" folgt
      syncCart(false);
      bindCartEvents();
      return;
    }

    if (!C.identityEnabled) {
      syncCart(false);
      bindCartEvents();
      return;
    }

    busy = true;
    fetchIdentity().then(function (data) {
      busy = false;
      if (!data || !data.logged_in) {
        // Body-Klasse sagt eingeloggt, Server nicht (z. B. Sitzung abgelaufen).
        if (storedUid) { resetChatwoot(cw); return; }
      } else if (data.identity && data.identifier && data.identifier_hash) {
        if (storedUid && storedUid !== String(data.identifier)) {
          // Anderer Kunde am selben Gerät: erst zurücksetzen, setUser beim nächsten "chatwoot:ready".
          resetChatwoot(cw);
          return;
        }
        cw.setUser(String(data.identifier), {
          email: data.email || undefined,
          name: data.name || undefined,
          identifier_hash: data.identifier_hash
        });
        storageSet("localStorage", UID_KEY, String(data.identifier));
        if (storedUid) {
          syncCart(false);
        } else {
          // Neues setUser: Chatwoot identifiziert/merged den Kontakt asynchron.
          // Den Warenkorb erst danach senden, sonst landet er ggf. am alten,
          // anonymen Kontakt. Dann immer senden (force), auch wenn unverändert.
          setTimeout(function () { syncCart(true); }, SET_USER_SETTLE_MS);
        }
        bindCartEvents();
        return;
      }
      syncCart(false);
      bindCartEvents();
    }).catch(function (e) {
      busy = false;
      warn("Identität konnte nicht geladen werden", e);
      syncCart(false);
      bindCartEvents();
    });
  }

  function safeOnReady() {
    try { onReady(); } catch (e) { busy = false; warn(e); }
  }

  function init() {
    window.addEventListener("chatwoot:ready", safeOnReady);

    if (C.embedWidget && C.baseUrl && C.websiteToken) {
      try { embedWidget(); } catch (e) { warn("Einbinden fehlgeschlagen", e); }
    }

    // Widget schon fertig (z. B. früher eingebunden): sofort starten. Lädt es
    // nie (fehlender Consent o. Ä.), passiert schlicht nichts.
    if (window.$chatwoot && window.$chatwoot.hasLoaded) safeOnReady();
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
