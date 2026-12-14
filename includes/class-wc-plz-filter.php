<?php
defined( 'ABSPATH' ) || exit;

final class WC_PLZ_Filter {

    use WC_PLZ_Singleton;

    const VERSION         = '2.14.0';
    const COOKIE          = 'wc_delivery_mode';
    const OPT             = 'wc_plz_filter_v2';
    const CACHE           = 'wc_plz_local_codes';
    const HIDDEN_VERSION  = 'wc_plz_hidden_version';
    const MANAGE_CAP      = 'manage_plz_filter';

    /** Roles that get MANAGE_CAP on activation and lose it on deactivation. */
    const MANAGE_CAP_ROLES = [ 'administrator', 'shop_manager' ];

    /** Plugin VERSION for which upgrade() last ran via maybe_upgrade(). */
    const OPT_UPGRADED_VERSION = 'wc_plz_upgraded_version';

    private ?array $settings_cache = null;
    private ?WC_PLZ_Stats   $stats   = null;
    private ?WC_PLZ_Updater $updater = null;

    private function __construct() {
        add_action( 'plugins_loaded', [ $this, 'init' ] );
    }

    private function maybe_bust_rocket_cache(): void {
        if ( get_option( 'wc_plz_rocket_busted', '' ) === self::VERSION ) {
            return;
        }
        update_option( 'wc_plz_rocket_busted', self::VERSION, false );
        self::bust_rocket_cache();
    }

    /**
     * Purges WP Rocket's page + minify cache. Called above once per plugin
     * VERSION bump, but that guard never fires for a settings toggle (the
     * version doesn't change) - so a stale cached page can keep serving
     * pre-toggle HTML (e.g. after flipping Merkliste/Cart-Indicator on)
     * until the cache naturally expires. handle_bust_rocket_cache() below
     * exposes this as a manual "Cache leeren" button on the Zusatz-Features
     * tab instead of trying to auto-detect which option changes matter.
     */
    public static function bust_rocket_cache(): void {
        if ( function_exists( 'rocket_clean_minify' ) ) {
            rocket_clean_minify();
        }
        if ( function_exists( 'rocket_clean_domain' ) ) {
            rocket_clean_domain();
        }
    }

    /**
     * Sets up everything the plugin expects to exist: stats table, cron
     * events and capabilities. Idempotent - safe to run any number of times.
     *
     * Called from the activation hook only. Webhook updates never re-fire
     * register_activation_hook; their per-version counterpart is the more
     * conservative upgrade() below.
     */
    public static function install(): void {
        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-stats.php';
        WC_PLZ_Stats::activate();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-reminder.php';
        WC_PLZ_Reminder::activate();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-updater.php';

        // Capability an Rollen vergeben, die standardmäßig Zugriff haben sollen.
        // Einzelne Benutzer können zusätzlich über "Benutzer > Bearbeiten" berechtigt werden.
        foreach ( self::MANAGE_CAP_ROLES as $role_name ) {
            $role = get_role( $role_name );
            if ( $role ) {
                $role->add_cap( self::MANAGE_CAP );
            }
        }

        // Auto-Update-Verwaltung ist strenger als die allgemeine Plugin-Verwaltung:
        // nur Administratoren, kein shop_manager (siehe manage_woohoo_updates).
        $admin_role = get_role( 'administrator' );
        if ( $admin_role ) {
            $admin_role->add_cap( WC_PLZ_Updater::MANAGE_UPDATE_CAP );
        }
    }

    /**
     * Runs upgrade() once per plugin VERSION. Hooked on every request
     * (frontend included - the shop has no regular admin logins), so the
     * common path is a single autoloaded option read.
     *
     * The version is recorded before upgrade() runs, mirroring
     * maybe_bust_rocket_cache(): right after a deploy many requests arrive
     * at once, and this keeps most of them from running it in parallel.
     * Everything in upgrade() is idempotent, so a parallel or interrupted
     * run is harmless.
     */
    public function maybe_upgrade(): void {
        if ( get_option( self::OPT_UPGRADED_VERSION, '' ) === self::VERSION ) {
            return;
        }
        update_option( self::OPT_UPGRADED_VERSION, self::VERSION, true );
        self::upgrade();
    }

    /**
     * Per-version counterpart of install(), deliberately more conservative
     * because it runs unattended on a live-shop request right after a deploy:
     *
     * - Stats table: dbDelta() only when the schema version changed - an
     *   unconditional dbDelta() issues ALTER TABLE on every version bump.
     * - Payment reminder: never newly schedules the cron. A live-mode cron
     *   that was never registered would otherwise start mailing every old
     *   pending order the moment a deploy lands; switching to live mode
     *   stays an explicit settings save. Only removes a stray cron in dev mode.
     * - Role capabilities: left alone, so a deliberate removal by the
     *   operator survives updates (the updater keeps its own per-version
     *   grant of MANAGE_UPDATE_CAP, see WC_PLZ_Updater).
     */
    private static function upgrade(): void {
        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-stats.php';
        WC_PLZ_Stats::ensure_installed();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-reminder.php';
        WC_PLZ_Reminder::remove_stray_cron();
    }

    public function init(): void {
        $this->maybe_bust_rocket_cache();

        if ( ! class_exists( 'WooCommerce' ) ) {
            add_action( 'admin_notices', function() {
                echo '<div class="notice notice-error"><p><strong>DT Woohoo:</strong> WooCommerce muss aktiv sein.</p></div>';
            });

            return;
        }

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-stats.php';
        $this->stats = WC_PLZ_Stats::instance();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-updater.php';
        $this->updater = WC_PLZ_Updater::instance();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-woohoo-mailer.php';
        $mailer = Woohoo_Mailer::instance();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-reminder.php';
        $reminder = WC_PLZ_Reminder::instance();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-merkliste.php';
        WC_PLZ_Merkliste::instance();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-wc-plz-cart-indicator.php';
        WC_PLZ_Cart_Indicator::instance();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-woohoo-po-aggregator.php';
        require_once WC_PLZ_FILTER_DIR . 'includes/class-woohoo-product-overview.php';
        Woohoo_Product_Overview::instance();

        require_once WC_PLZ_FILTER_DIR . 'includes/class-woohoo-chatwoot.php';
        $chatwoot = Woohoo_Chatwoot::instance();

        if ( is_admin() && ! wp_doing_ajax() ) {
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/interface-woohoo-module.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-admin-page.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-module-delivery.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-module-stats.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-module-updater.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-module-reminder.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-module-mailer.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-module-widgets.php';
            require_once WC_PLZ_FILTER_DIR . 'includes/admin/class-woohoo-module-chatwoot.php';

            $admin_page = Woohoo_Admin_Page::instance();
            $admin_page->register_module( new Woohoo_Module_Delivery( $this ) );
            $admin_page->register_module( new Woohoo_Module_Stats( $this->stats ) );
            $admin_page->register_module( new Woohoo_Module_Updater( $this->updater ) );
            $admin_page->register_module( new Woohoo_Module_Reminder( $reminder ) );
            $admin_page->register_module( new Woohoo_Module_Mailer( $mailer ) );
            $admin_page->register_module( new Woohoo_Module_Widgets() );
            $admin_page->register_module( new Woohoo_Module_Chatwoot( $chatwoot ) );
        }

        // Priority 5: before anything on init that might rely on the table,
        // crons or capabilities (same slot WooCommerce uses for its own
        // version check).
        add_action( 'init', [ $this, 'maybe_upgrade' ], 5 );

        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'admin_init', [ $this, 'register_settings_capabilities' ] );
        add_action( 'admin_init', [ $this, 'handle_admin_reset' ] );
        add_action( 'admin_post_wc_plz_bust_rocket_cache', [ $this, 'handle_bust_rocket_cache' ] );
        add_action( 'admin_notices', [ $this, 'show_rocket_cache_notice' ] );

        add_action( 'woocommerce_after_shipping_zone_object_save', fn() => delete_transient( self::CACHE ) );
        add_action( 'woocommerce_delete_shipping_zone', fn() => delete_transient( self::CACHE ) );

        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
        add_filter( 'script_loader_tag',  [ $this, 'add_nowprocket_attr' ], 10, 2 );
        add_action( 'wp_footer',          [ $this, 'render_popup' ] );
        add_action( 'rest_api_init',      [ $this, 'register_rest_routes' ] );


        add_action( 'woocommerce_product_query',      [ $this, 'filter_products' ] );
        add_filter( 'woocommerce_checkout_get_value', [ $this, 'prefill_checkout' ], 10, 2 );

        // fgf-Hardening: Server-side enforcement (cookie ist client-controlled)
        add_action( 'woocommerce_cart_loaded_from_session',  [ $this, 'remove_excluded_cart_items' ] );
        add_action( 'woocommerce_check_cart_items',          [ $this, 'validate_cart_items' ] );
        add_action( 'woocommerce_before_checkout_form',      [ $this, 'checkout_min_order_notice' ] );
        add_action( 'woocommerce_checkout_update_order_review', [ $this, 'checkout_shipping_notice_live' ] );
        add_action( 'template_redirect',                    [ $this, 'redirect_excluded_single' ] );
        add_action( 'wp_footer',                            [ $this, 'maybe_show_blocked_alert' ] );

        // FOUC-Schutz: Inline-Script im <head> versteckt synchron via localStorage-Cache
        add_action( 'wp_head', [ $this, 'print_head_hide_script' ], 1 );

        // Cache-Invalidation für Hidden-IDs (versioniertes Cache-Key-Schema, kein wp_options-LIKE-Scan)
        add_action( 'edited_product_shipping_class',  [ $this, 'invalidate_hidden_ids_cache' ] );
        add_action( 'created_product_shipping_class', [ $this, 'invalidate_hidden_ids_cache' ] );
        add_action( 'delete_product_shipping_class',  [ $this, 'invalidate_hidden_ids_cache' ] );
        add_action( 'set_object_terms',               [ $this, 'maybe_invalidate_hidden_ids' ], 10, 4 );

        foreach ( [ 'wp_ajax_', 'wp_ajax_nopriv_' ] as $p ) {
            add_action( $p . 'wc_plz_check',       [ $this, 'ajax_check' ] );
            add_action( $p . 'wc_plz_save',        [ $this, 'ajax_save' ] );
            add_action( $p . 'wc_plz_hidden_ids',  [ $this, 'ajax_hidden_ids' ] );
        }
    }

    /* --- Cookie / State --- */

    private function get_state(): array {
        $raw = isset( $_COOKIE[ self::COOKIE ] )
            ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) )
            : '';
        if ( empty( $raw ) ) {
            return [ 'mode' => '', 'plz' => '' ];
        }
        $parts = explode( ':', $raw, 2 );
        return [
            'mode' => $parts[0] ?? '',
            'plz'  => preg_replace( '/\D/', '', $parts[1] ?? '' ),
        ];
    }

    private function set_cookie( string $value, int $days ): void {
        setcookie( self::COOKIE, $value, [
            'expires'  => time() + ( $days * DAY_IN_SECONDS ),
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly'  => false,
            'samesite' => 'Lax',
        ] );
    }

    /* --- Settings --- */

    private function get_settings(): array {
        if ( $this->settings_cache !== null ) {
            return $this->settings_cache;
        }

        $this->settings_cache = wp_parse_args( get_option( self::OPT, [] ), [
            'excluded_classes'       => [],
            'cookie_days'            => 180,
            'popup_title'            => 'Wie möchten Sie bestellen?',
            'popup_text'             => 'Geben Sie Ihre Postleitzahl ein, um zu prüfen ob wir zu Ihnen liefern, oder wählen Sie Abholung in unserer Filiale.',
            'post_msg'               => 'Für Ihre PLZ ist Postversand verfügbar. Einige Frischeprodukte sind bei Versand nicht erhältlich.',
            'min_order_local'        => 30,
            'min_order_post'         => 30,
            'popup_color'            => '#cc0000',
            'badge_position'         => 'bottom-right',
            'badge_rotate'           => 0,
            'badge_offset_x'         => 0,
            'badge_offset_y'         => 0,
            'badge_tooltip_abholung' => 'Mit dieser Auswahl bestellen Sie zur Abholung in einem unserer Ladengeschäfte. Zum Ändern klicken.',
            'badge_tooltip_local'    => 'Für Ihre PLZ ist lokale Auslieferung verfügbar. Das Team der Metzgerei Fischer beliefert Sie persönlich. Zum Ändern klicken.',
            'badge_tooltip_post'     => 'Für Ihre PLZ ist Postversand verfügbar. Einige Frischeprodukte sind bei Versand nicht erhältlich und werden Ihnen nicht angezeigt. Zum Ändern bitte klicken.',
            'badge_tooltip_skipped'  => 'Noch keine Lieferoption gewählt – klicken Sie hier, um Ihre PLZ einzugeben und die passenden Produkte zu sehen.',
            'popup_trigger'          => 'cart',
        ] );

        return $this->settings_cache;
    }

    /* --- Dynamische Zonen-Erkennung --- */

    public function get_local_postcodes(): array {
        $cached = get_transient( self::CACHE );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        $codes = [];
        foreach ( WC_Shipping_Zones::get_zones() as $zone_data ) {
            $zone = new WC_Shipping_Zone( $zone_data['id'] );
            foreach ( $zone->get_zone_locations() as $loc ) {
                if ( $loc->type === 'postcode' ) {
                    $codes[] = trim( (string) $loc->code );
                }
            }
        }

        set_transient( self::CACHE, $codes, 12 * HOUR_IN_SECONDS );
        return $codes;
    }

    public function is_local( string $plz ): bool {
        $plz = preg_replace( '/\D/', '', $plz );
        if ( strlen( $plz ) !== 5 ) {
            return false;
        }

        $plz_int = (int) $plz;

        foreach ( $this->get_local_postcodes() as $pattern ) {
            $pattern = trim( (string) $pattern );
            if ( $pattern === '' ) {
                continue;
            }

            $separator = str_contains( $pattern, '...' ) ? '...' : ( str_contains( $pattern, '-' ) ? '-' : '' );
            if ( $separator !== '' ) {
                [ $from, $to ] = array_map( 'trim', explode( $separator, $pattern, 2 ) );
                if ( ctype_digit( $from ) && ctype_digit( $to )
                     && strlen( $from ) === 5 && strlen( $to ) === 5
                     && $plz_int >= (int) $from && $plz_int <= (int) $to ) {
                    return true;
                }
                continue;
            }

            if ( str_ends_with( $pattern, '*' ) ) {
                $prefix = rtrim( $pattern, '*' );
                if ( $prefix !== '' && ctype_digit( $prefix ) && str_starts_with( $plz, $prefix ) ) {
                    return true;
                }
                continue;
            }

            if ( $pattern === $plz ) {
                return true;
            }
        }

        return false;
    }

    /* --- Produktfilterung --- */

    /**
     * Liefert die Slugs der ausgeschlossenen Versandklassen.
     * Slugs statt term_ids, weil term_id ≠ term_taxonomy_id je nach DB-Historie.
     */
    private function get_excluded_slugs(): array {
        $settings     = $this->get_settings();
        $excluded_ids = array_filter( array_map( 'intval', (array) $settings['excluded_classes'] ) );
        if ( empty( $excluded_ids ) ) {
            return [];
        }

        $slugs = get_terms( [
            'taxonomy'   => 'product_shipping_class',
            'include'    => $excluded_ids,
            'fields'     => 'slugs',
            'hide_empty' => false,
        ] );

        return ( ! is_wp_error( $slugs ) && is_array( $slugs ) ) ? $slugs : [];
    }

    /**
     * Liefert alle Produkt-IDs deren Versandklasse ausgeschlossen ist.
     * Transient-cached (12h); invalidiert bei Settings-Save oder Term-Zuweisung.
     */
    private function get_hidden_product_slugs(): array {
        return array_values( array_filter( array_map( function( int $id ): ?string {
            $slug = get_post_field( 'post_name', $id );
            return ( is_string( $slug ) && $slug !== '' ) ? $slug : null;
        }, $this->get_hidden_product_ids() ) ) );
    }

    /**
     * Cache key for the hidden IDs at a given version. Returns null when no
     * shipping classes are excluded - there is no entry in that case.
     *
     * Deliberately kept in one place: get_hidden_product_ids() writes under
     * this key and invalidate_hidden_ids_cache() deletes it. Were the two
     * calculations ever to drift apart, the delete would miss, the stale
     * entries would pile up again, and nothing would surface the problem.
     */
    private function hidden_cache_key( int $version ): ?string {
        $settings     = $this->get_settings();
        $excluded_ids = array_filter( array_map( 'intval', (array) $settings['excluded_classes'] ) );
        if ( empty( $excluded_ids ) ) {
            return null;
        }

        sort( $excluded_ids );
        return 'wc_plz_hidden_v' . $version . '_' . md5( implode( ',', $excluded_ids ) );
    }

    public function get_hidden_product_ids(): array {
        $version   = (int) get_option( self::HIDDEN_VERSION, 1 );
        $cache_key = $this->hidden_cache_key( $version );
        if ( $cache_key === null ) {
            return [];
        }

        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        $excluded_slugs = $this->get_excluded_slugs();
        if ( empty( $excluded_slugs ) ) {
            set_transient( $cache_key, [], 12 * HOUR_IN_SECONDS );
            return [];
        }

        global $wpdb;
        $placeholders = implode( ', ', array_fill( 0, count( $excluded_slugs ), '%s' ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $hidden_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT tr.object_id
                 FROM {$wpdb->term_relationships} tr
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
                 WHERE tt.taxonomy = 'product_shipping_class'
                 AND t.slug IN ($placeholders)",
                ...$excluded_slugs
            )
        );

        $hidden_ids = array_map( 'intval', (array) $hidden_ids );
        set_transient( $cache_key, $hidden_ids, 12 * HOUR_IN_SECONDS );
        return $hidden_ids;
    }

    /**
     * Bump the hidden-IDs version, removing the entry of the outgoing version
     * along the way. No wp_options LIKE scan needed: the key is known at this
     * point, and exactly one is live.
     *
     * Without this delete_transient() the entry would linger until its TTL
     * expires - and it is never read again, because the counter has moved on.
     * The lazy expiry inside get_transient() therefore never fires, leaving
     * the daily wp_scheduled_delete cron as the only thing that could clean it
     * up. With cron stalled the leftovers accumulate in wp_options unbounded.
     *
     * Costs up to four point lookups on the UNIQUE index over option_name.
     * Acceptable even during an import with many bumps, measured against what
     * WooCommerce already spends per product save.
     */
    public function invalidate_hidden_ids_cache(): void {
        $current   = (int) get_option( self::HIDDEN_VERSION, 1 );
        $cache_key = $this->hidden_cache_key( $current );

        if ( $cache_key !== null ) {
            delete_transient( $cache_key );
        }

        update_option( self::HIDDEN_VERSION, $current + 1, false );
    }

    /**
     * Hook für set_object_terms — invalidiert bei product_shipping_class Änderungen.
     */
    public function maybe_invalidate_hidden_ids( $object_id, $terms, $tt_ids, $taxonomy ): void {
        if ( $taxonomy === 'product_shipping_class' ) {
            $this->invalidate_hidden_ids_cache();
        }
    }

    public function filter_products( \WP_Query $q ): void {
        if ( is_admin() ) {
            return;
        }

        $post_type = $q->get( 'post_type' );
        $is_product = ( $post_type === 'product' || ( is_array( $post_type ) && in_array( 'product', $post_type, true ) ) );
        $is_valid = ( $q->is_main_query() || $q->get( 'wc_query' ) === 'product_query' || $is_product );

        if ( ! $is_valid ) {
            return;
        }

        $state = $this->get_state();
        if ( empty( $state['mode'] ) || $state['mode'] !== 'post' ) {
            return;
        }

        $excluded_slugs = $this->get_excluded_slugs();
        if ( empty( $excluded_slugs ) ) {
            return;
        }

        $tax   = (array) $q->get( 'tax_query' );
        $tax[] = [
            'relation' => 'OR',
            [
                'taxonomy' => 'product_shipping_class',
                'operator' => 'NOT EXISTS',
            ],
            [
                'taxonomy' => 'product_shipping_class',
                'field'    => 'slug',
                'terms'    => $excluded_slugs,
                'operator' => 'NOT IN',
            ],
        ];
        $q->set( 'tax_query', $tax );

        // The product list is now specific to this visitor's cookie. WP Rocket
        // decides what to cache from the request alone (it does not know about
        // wc_delivery_mode), so without this the filtered page could land in the
        // full-page cache and be served to every visitor - including pickup and
        // local-delivery customers, who would then miss products. Only this
        // response is excluded; post-mode visitors may still get cached
        // (unfiltered) pages, where the client-side hiding (head script +
        // plz-popup.js) removes the excluded products.
        self::do_not_cache_page();
    }

    /**
     * Tells WP Rocket (and other page caches honouring the de-facto standard
     * constant) not to store the current response, because it depends on the
     * visitor's wc_delivery_mode cookie.
     */
    private static function do_not_cache_page(): void {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
    }

    /* --- fgf-Hardening: Server-Side Enforcement --- */

    /**
     * Cart-Items deren Produkt-ID in $hidden_ids liegt, keyed by Cart-Item-Key.
     */
    private function find_hidden_cart_items( array $hidden_ids ): array {
        $hidden_lookup = array_flip( $hidden_ids );
        $matches       = [];

        foreach ( WC()->cart->get_cart() as $key => $item ) {
            if ( isset( $hidden_lookup[ (int) $item['product_id'] ] ) ) {
                $matches[ $key ] = $item;
            }
        }

        return $matches;
    }

    /**
     * Brutto-Warenkorbwert (inkl. Steuer) für den Mindestbestellwert-Vergleich,
     * null wenn gar kein Cart existiert (z. B. REST/Cron — dann kein Hinweis).
     * get_subtotal() liefert netto — der Mindestbestellwert ist im Admin als
     * Brutto-Betrag gepflegt, so wie der Kunde ihn im Warenkorb sieht. Identische
     * Summe wie WooCommerce' eigenes get_displayed_subtotal() im Brutto-Modus.
     */
    private function get_cart_gross_subtotal(): ?float {
        $cart = WC()->cart;
        if ( ! $cart ) {
            return null;
        }

        return (float) $cart->get_subtotal() + (float) $cart->get_subtotal_tax();
    }

    /**
     * Mindestbestellwert-Hinweis für den übergebenen Liefermodus,
     * '' wenn erreicht, nicht konfiguriert oder Modus irrelevant (z. B. Abholung).
     */
    private function get_min_order_notice( string $mode ): string {
        if ( ! in_array( $mode, [ 'local', 'post' ], true ) ) {
            return '';
        }

        $settings = $this->get_settings();
        $min      = (int) ( $mode === 'local' ? $settings['min_order_local'] : $settings['min_order_post'] );
        if ( $min <= 0 ) {
            return '';
        }

        $subtotal = $this->get_cart_gross_subtotal();
        if ( $subtotal === null || $subtotal >= $min ) {
            return '';
        }

        return sprintf(
            'Für %s gilt ein Mindestbestellwert von %s. Es fehlen noch %s.',
            $mode === 'local' ? 'Lokallieferung' : 'Postversand',
            wc_price( $min ),
            wc_price( $min - $subtotal )
        );
    }

    /**
     * Cart-Validation: Postversand-Modus + Produkt mit ausgeschlossener Klasse → Notice.
     */
    public function remove_excluded_cart_items(): void {
        $state = $this->get_state();
        if ( $state['mode'] !== 'post' ) {
            return;
        }

        $hidden_ids = $this->get_hidden_product_ids();
        if ( empty( $hidden_ids ) ) {
            return;
        }

        $removed = [];

        foreach ( $this->find_hidden_cart_items( $hidden_ids ) as $key => $item ) {
            $removed[] = $item['data']->get_name();
            WC()->cart->remove_cart_item( $key );
        }

        if ( ! empty( $removed ) ) {
            wc_add_notice(
                sprintf(
                    'Folgende Produkte sind im Postversand nicht verfügbar und wurden entfernt: %s.',
                    implode( ', ', array_map( 'esc_html', $removed ) )
                ),
                'notice'
            );
        }
    }

    public function validate_cart_items(): void {
        $state = $this->get_state();

        // Mindestbestellwert gilt für beide Liefermodi, nicht nur Postversand.
        // Am Checkout übernimmt checkout_min_order_notice() den Hinweis — sonst doppelt.
        if ( ! is_checkout() ) {
            $notice = $this->get_min_order_notice( $state['mode'] );
            if ( $notice !== '' ) {
                wc_add_notice( $notice, 'notice' );
            }
        }

        if ( $state['mode'] !== 'post' ) {
            return;
        }

        $hidden_ids = $this->get_hidden_product_ids();
        if ( empty( $hidden_ids ) ) {
            return;
        }

        foreach ( $this->find_hidden_cart_items( $hidden_ids ) as $item ) {
            wc_add_notice(
                sprintf(
                    '%s ist im Postversand nicht verfügbar. Bitte aus dem Warenkorb entfernen oder die Lieferart ändern.',
                    esc_html( $item['data']->get_name() )
                ),
                'error'
            );
        }
    }

    /**
     * Checkout: Hinweis wenn der Warenkorb unter dem Mindestbestellwert liegt.
     */
    public function checkout_min_order_notice(): void {
        $notice = $this->get_min_order_notice( $this->get_state()['mode'] );
        if ( $notice !== '' ) {
            wc_print_notice( $notice, 'notice' );
        }
    }

    /**
     * Reale Checkout-PLZ (aus WC()->customer, von WooCommerce bereits aus den geposteten
     * Checkout-Feldern synchronisiert) statt unserem Popup-Cookie — Fallback für Kunden,
     * die das PLZ-Popup nie geöffnet haben.
     */
    private function get_checkout_postcode(): string {
        $plz = (string) WC()->customer->get_shipping_postcode();
        if ( $plz === '' ) {
            $plz = (string) WC()->customer->get_billing_postcode();
        }
        return preg_replace( '/\D/', '', $plz );
    }

    /**
     * Ermittelt den Hinweistext (leer = kein Hinweis): Radius entscheidet, nicht die
     * gewählte Versandart-ID. Grund: "Lokale Lieferung" ist in WooCommerce oft nur eine
     * ganz normale Flat-Rate-Instanz in einer Zone — von der Postversand-Flat-Rate anhand
     * der Methoden-ID nicht unterscheidbar. Einzige Ausnahme ist Abholung (Pickup), da dort
     * der Radius irrelevant ist. Rein informativ — löscht nichts, blockiert nichts.
     * Nur ein Fallback für Kunden ohne Popup-Interaktion: Sobald unser Cookie eine
     * PLZ (mode local/post) oder Abholung liefert, ist die Auswahl bereits bekannt und
     * verlässlich (dort greift die harte Durchsetzung bzw. ist Pickup ohnehin unkritisch)
     * — dann bleibt dieser Check komplett aus.
     */
    private function get_incompatible_shipping_notice(): string {
        $state = $this->get_state();
        if ( ! in_array( $state['mode'], [ '', 'skipped' ], true ) ) {
            return '';
        }

        $hidden_ids = $this->get_hidden_product_ids();
        if ( empty( $hidden_ids ) || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->customer ) {
            return '';
        }

        if ( WC()->session ) {
            $chosen = (array) WC()->session->get( 'chosen_shipping_methods', [] );
            if ( ! empty( $chosen ) ) {
                $pickup_types = apply_filters( 'wc_plz_native_pickup_method_types', [ 'local_pickup' ] );
                $chosen_types = array_map( function ( $method_id ) {
                    return strtok( (string) $method_id, ':' );
                }, $chosen );

                if ( ! array_diff( $chosen_types, $pickup_types ) ) {
                    return ''; // ausschließlich Pickup-Methoden gewählt — Radius irrelevant
                }
            }
        }

        $plz = $this->get_checkout_postcode();
        if ( $plz === '' || $this->is_local( $plz ) ) {
            return ''; // keine PLZ bekannt, oder innerhalb Lieferradius -> kein Postversand-Konflikt
        }

        $blocked = array_map(
            fn( array $item ) => $item['data']->get_name(),
            $this->find_hidden_cart_items( $hidden_ids )
        );

        if ( empty( $blocked ) ) {
            return '';
        }

        return sprintf(
            'Für den Postversand nicht verfügbar: %s. Bestellung nur zur Abholung möglich. Möchten Sie stattdessen mit Postversand bestellen und die Produkte entfernen? <a href="#" class="wc-plz-force-post" style="text-decoration:underline;font-weight:700;">Hier klicken.</a>',
            implode( ', ', array_map( 'esc_html', $blocked ) )
        );
    }

    /**
     * Live-Update während Checkout-AJAX-Refresh (z.B. Versandart-Wechsel).
     * wc_add_notice(), NICHT wc_print_notice() — WC_AJAX::update_order_review()
     * sammelt per wc_get_notices() ein und rendert sie als "messages"-Fragment.
     * checkout.js triggert diesen Refresh auch automatisch direkt nach dem initialen
     * Laden, daher genügt dieser eine Pfad — ein zusätzlicher Initial-Print (wie bei
     * checkout_min_order_notice()) würde beim Wechsel auf Abholung nicht mit entfernt,
     * da er außerhalb des von checkout.js verwalteten Notice-Bereichs liegt.
     */
    public function checkout_shipping_notice_live(): void {
        $notice = $this->get_incompatible_shipping_notice();
        if ( $notice !== '' ) {
            wc_add_notice( $notice, 'notice' );
        }
    }

    public function redirect_excluded_single(): void {
        if ( ! is_product() ) {
            return;
        }
        $state = $this->get_state();
        if ( $state['mode'] !== 'post' ) {
            return;
        }

        $product = wc_get_product( get_queried_object_id() );
        if ( ! $product instanceof \WC_Product ) {
            return;
        }

        $hidden_ids = $this->get_hidden_product_ids();
        if ( ! in_array( (int) $product->get_id(), $hidden_ids, true ) ) {
            return;
        }

        // Cookie-dependent response (redirect for post-mode visitors, the
        // product page for everyone else). WP Rocket only caches 200
        // responses, so this is defence in depth rather than a known leak.
        self::do_not_cache_page();

        $back = add_query_arg( 'plz_blocked', '1', wp_get_referer() ?: home_url( '/' ) );
        wp_safe_redirect( $back );
        exit;
    }

    public function maybe_show_blocked_alert(): void {
        if ( empty( $_GET['plz_blocked'] ) ) {
            return;
        }
        echo '<script>alert(' . wp_json_encode( __( 'Dieses Produkt ist im Postversand nicht verfügbar. Bitte wählen Sie eine andere Lieferart oder ändern Sie Ihre PLZ.', 'wc-plz-filter' ) ) . ');</script>';
    }

    /* --- Checkout Prefill --- */

    public function prefill_checkout( $value, string $input ) {
        if ( $input !== 'billing_postcode' || ! empty( $value ) ) {
            return $value;
        }
        $state = $this->get_state();
        return ! empty( $state['plz'] ) ? $state['plz'] : $value;
    }

    /* --- AJAX: PLZ prüfen --- */

    public function ajax_check(): void {
        check_ajax_referer( 'wc_plz_nonce', 'nonce' );

        $plz = preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['plz'] ?? '' ) ) );

        if ( strlen( $plz ) !== 5 ) {
            wp_send_json_error( [ 'message' => 'Bitte eine gültige 5-stellige PLZ eingeben.' ] );
        }

        $local    = $this->is_local( $plz );
        $settings = $this->get_settings();

        $mode     = $local ? 'local' : 'post';

        wp_send_json_success( [
            'plz'        => $plz,
            'is_local'   => $local,
            'mode'       => $mode,
            'message'    => $local
                ? 'Wir liefern in Ihre PLZ ' . $plz . '! Alle Produkte verfügbar.'
                : $settings['post_msg'],
            'hidden_ids' => ( $mode === 'post' ) ? $this->get_hidden_product_ids() : [],
        ] );
    }

    /* --- AJAX: Hidden Product IDs (cache-friendly, browser-cacheable) --- */

    public function ajax_hidden_ids(): void {
        // Kein Nonce-Check: Liste ist nicht sensitiv (gleiche Info via Shop-Source einsehbar),
        // aber Antwort hängt nur von Settings ab → identisch für alle User → Browser-/Edge-Cache OK.
        // WP setzt via send_headers() / nocache_headers() früher Pragma + Expires + Cache-Control.
        // Wir strippen die alle und setzen Cache-Control sauber neu, sonst bleiben konfliktäre Header.
        header_remove( 'Pragma' );
        header_remove( 'Expires' );
        header_remove( 'Cache-Control' );
        header( 'Cache-Control: public, max-age=300' );

        wp_send_json_success( [
            'ids'   => $this->get_hidden_product_ids(),
            'slugs' => $this->get_hidden_product_slugs(),
        ] );
    }

    /* --- REST: Frischer Nonce (Cache-Bypass für WP Rocket & Co.) --- */

    /**
     * Page-Caches (WP Rocket, Cloudflare APO, …) backen den Nonce in HTML mit ein.
     * Nach > 12 h läuft der Nonce-Tick ab und alle AJAX-Calls scheitern mit "-1".
     * Dieser Endpoint liefert immer einen frischen Nonce, no-cache, anonym.
     */
    public function register_rest_routes(): void {
        register_rest_route( 'wc-plz/v1', '/nonce', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => function () {
                $response = new \WP_REST_Response( [
                    'nonce' => wp_create_nonce( 'wc_plz_nonce' ),
                ] );
                $response->header( 'Cache-Control', 'no-store, max-age=0' );
                return $response;
            },
        ] );
    }

    /* --- AJAX: Modus speichern --- */

    public function ajax_save(): void {
        check_ajax_referer( 'wc_plz_nonce', 'nonce' );

        $mode = sanitize_text_field( wp_unslash( $_POST['mode'] ?? '' ) );
        $plz  = preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['plz'] ?? '' ) ) );

        if ( ! in_array( $mode, [ 'abholung', 'local', 'post', 'skipped' ], true ) ) {
            wp_send_json_error( [ 'message' => 'Ungültiger Modus.' ] );
        }

        $settings = $this->get_settings();
        $days     = max( 1, (int) $settings['cookie_days'] );

        $this->set_cookie( $mode . ':' . $plz, $days );

        // Sync PLZ into WooCommerce customer session (cart & checkout)
        $wc_plz = in_array( $mode, [ 'abholung', 'skipped' ], true ) ? '' : $plz;
        if ( function_exists( 'WC' ) && WC()->customer ) {
            WC()->customer->set_billing_postcode( $wc_plz );
            WC()->customer->set_shipping_postcode( $wc_plz );
            WC()->customer->save();
        }

        if ( $this->stats ) {
            $this->stats->log_event( $wc_plz, $mode );
        }

        wp_send_json_success( [
            'mode' => $mode,
            'plz'  => $plz,
            'hidden_ids' => ( $mode === 'post' ) ? $this->get_hidden_product_ids() : [],
        ] );
    }

    /* --- Frontend: Scripts & Styles --- */

    public function enqueue(): void {
        if ( is_admin() ) {
            return;
        }

        $url      = WC_PLZ_FILTER_URL;
        $settings = $this->get_settings();

        wp_enqueue_style( 'wc-plz-filter', $url . 'assets/css/plz-popup.css', [], self::VERSION );
        wp_enqueue_script( 'wc-plz-filter', $url . 'assets/js/plz-popup.js', [], self::VERSION, [
            'in_footer' => true,
            'strategy'  => 'defer',
        ] );

        // Cache-friendly: KEINE user-spezifischen Daten (kein state, kein PLZ).
        // JS liest Cookie selbst und holt hidden_ids per AJAX (browser-cacheable).
        wp_localize_script( 'wc-plz-filter', 'wcPlz', [
            'ajaxUrl'              => admin_url( 'admin-ajax.php' ),
            'nonce'                => wp_create_nonce( 'wc_plz_nonce' ),
            'nonceUrl'             => rest_url( 'wc-plz/v1/nonce' ),
            'version'              => self::VERSION,
            'cookieName'           => self::COOKIE,
            'cookieDays'           => (int) $settings['cookie_days'],
            'isCheckout'           => is_checkout() ? 1 : 0,
            'badgePosition'        => $settings['badge_position'],
            'badgeTooltipAbholung' => $settings['badge_tooltip_abholung'],
            'badgeTooltipLocal'    => $settings['badge_tooltip_local'],
            'badgeTooltipPost'     => $settings['badge_tooltip_post'],
            'badgeTooltipSkipped'  => $settings['badge_tooltip_skipped'],
            'badgeCtaText'         => 'PLZ eingeben',
            'popupTrigger'         => $settings['popup_trigger'],
        ] );
    }

    /**
     * Volles Rocket/Cloudflare-Ausschluss-Set (analog zu print_head_hide_script()):
     * data-nowprocket allein schützt nur vor Minify/Combine, nicht vor
     * "Delay JavaScript Execution" — dafür braucht es data-no-defer zusätzlich.
     */
    public function add_nowprocket_attr( string $tag, string $handle ): string {
        /**
         * Other plugin scripts (Merkliste, Cart-Indicator, ...) hook this to
         * add their own handle without WC_PLZ_Filter needing to know about them.
         */
        $our_handles = apply_filters( 'wc_plz_nowprocket_handles', [ 'wc-plz-filter' ] );
        if ( ! in_array( $handle, $our_handles, true ) ) {
            return $tag;
        }
        return str_replace( '<script ', '<script data-no-optimize="1" data-no-minify="1" data-no-defer="1" data-nowprocket data-cfasync="false" ', $tag );
    }

    /**
     * Inline-Script im <head>: liest Cookie + localStorage synchron und injiziert
     * vor Body-Parse einen <style>-Block der ausgeschlossene Produkte versteckt.
     * Cache-friendly weil rein client-seitig (statisches HTML für alle User).
     * Verhindert FOUC für returning visitors.
     */
    public function print_head_hide_script(): void {
        if ( is_admin() ) {
            return;
        }
        ?>
        <script id="wc-plz-head-hide" data-no-optimize="1" data-no-minify="1" data-no-defer="1" data-nowprocket data-cfasync="false">
        (function(){
            try {
                var m = document.cookie.match(/(?:^|; )<?php echo esc_js( self::COOKIE ); ?>=([^;]*)/);
                if (!m) return;
                var raw = decodeURIComponent(m[1]);
                if (raw.indexOf('post:') !== 0) return;
                var ids = JSON.parse(localStorage.getItem('wc_plz_hidden_ids') || '[]');
                var slugs = JSON.parse(localStorage.getItem('wc_plz_hidden_slugs') || '[]');
                if (!ids.length && !slugs.length) return;
                // Zwei getrennte Regeln: Browser ohne :has()-Support verwerfen sonst
                // die komplette Selektorliste – und damit auch die ID-Selektoren.
                var css = '';
                // .pdb{ID} = fgf-Custom-Grid; .products .post-{ID} = WC-Standard-Loops
                // (Cross-Sells / Up-Sells / Related / Shop). Niemals body.post-{ID} oder
                // article.post-{ID} matchen, sonst verschwindet die Single-Product-Page.
                if (ids.length) {
                    css += ids.map(function(id){ return '.pdb' + id + ', .products .post-' + id; }).join(',') + '{display:none!important}';
                }
                if (slugs.length) {
                    css += slugs.map(function(s){ return '.jet-woo-products__inner-box:has(a[href*="/' + s + '/"])'; }).join(',') + '{display:none!important}';
                }
                if (!css) return;
                var s = document.createElement('style');
                s.id = 'wc-plz-hide-style';
                s.textContent = css;
                (document.head || document.documentElement).appendChild(s);
            } catch (e) {}
        })();
        </script>
        <?php
    }

    /* --- Frontend: Popup HTML --- */

    public function render_popup(): void {
        if ( is_admin() ) {
            return;
        }

        $s = $this->get_settings();
        $color     = esc_attr( $s['popup_color'] );
        $badge_pos = esc_attr( $s['badge_position'] );
        $rotate    = ! empty( $s['badge_rotate'] );
        $offset_x  = (int) $s['badge_offset_x'];
        $offset_y  = (int) $s['badge_offset_y'];

        // Build group CSS classes (the fixed-positioned wrapper)
        $group_classes = 'wc-plz-widget-group wc-plz-widget-group--' . $badge_pos;
        if ( $rotate && in_array( $badge_pos, [ 'left-center', 'right-center' ], true ) ) {
            $group_classes .= ' wc-plz-widget-group--rotated';
        }

        // Build inline style for offsets (on the group, not the badge).
        // display:none by default - same role the badge's own inline style
        // used to play before it moved onto this wrapper - so the group
        // (and whatever's in its unpopulated initial markup) never paints
        // before plz-popup.js's updateBadge()/fadeIn() has actually run.
        $group_style = 'display:none;';
        if ( $offset_x !== 0 ) {
            $group_style .= '--wc-plz-offset-x:' . $offset_x . 'px;';
        }
        if ( $offset_y !== 0 ) {
            $group_style .= '--wc-plz-offset-y:' . $offset_y . 'px;';
        }
        ?>
        <style>:root{--wc-plz-color:<?php echo esc_html( $color ); ?>;}</style>
        <div id="wc-plz-overlay" class="wc-plz-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="wc-plz-title">
            <div class="wc-plz-modal">
                <div class="wc-plz-modal__header">
                    <h2 class="wc-plz-modal__title" id="wc-plz-title"><?php echo esc_html( $s['popup_title'] ); ?></h2>
                </div>
                <div class="wc-plz-modal__body">
                    <p class="wc-plz-modal__text"><?php echo esc_html( $s['popup_text'] ); ?></p>
                    <div class="wc-plz-section">
                        <label class="wc-plz-label" for="wc-plz-input">Postleitzahl für Lieferung / Versand</label>
                        <div class="wc-plz-input-row">
                            <input type="text" id="wc-plz-input" class="wc-plz-input" inputmode="numeric" pattern="[0-9]{5}" placeholder="z. B. 63667" autocomplete="postal-code" />
                            <button id="wc-plz-submit" class="wc-plz-btn wc-plz-btn--primary">Prüfen</button>
                        </div>
                        <div id="wc-plz-feedback" class="wc-plz-feedback" aria-live="polite"></div>
                    </div>
                    <div class="wc-plz-divider"><span>oder</span></div>
                    <button id="wc-plz-pickup" class="wc-plz-btn wc-plz-btn--pickup">Ich möchte abholen</button>
                </div>
                <div class="wc-plz-modal__footer">
                    <button id="wc-plz-skip" class="wc-plz-btn wc-plz-btn--ghost">Überspringen</button>
                </div>
            </div>
        </div>
        <div id="wc-plz-widget-group" class="<?php echo esc_attr( $group_classes ); ?>" style="<?php echo esc_attr( $group_style ); ?>">
            <button id="wc-plz-badge" class="wc-plz-badge" aria-label="Bestellmodus ändern">
                <span class="wc-plz-badge__pill">
                    <span class="wc-plz-badge__dot"></span>
                    <span id="wc-plz-badge-icon" class="wc-plz-badge__icon"></span>
                    <span id="wc-plz-badge-info" class="wc-plz-badge__info"></span>
                    <span class="wc-plz-badge__edit">ändern</span>
                </span>
                <span id="wc-plz-badge-tooltip" class="wc-plz-badge__tooltip" role="tooltip"></span>
            </button>
            <?php
            /**
             * Lets other widgets (Merkliste, ...) render their own button into
             * the same fixed-position group without this class knowing about them.
             */
            do_action( 'wc_plz_widget_group_extra' );
            ?>
        </div>
        <?php
    }

    /* --- Admin --- */

    public function handle_admin_reset(): void {
        if ( ! isset( $_POST['wc_plz_reset'] ) ) {
            return;
        }
        if ( ! current_user_can( self::MANAGE_CAP ) ) {
            return;
        }
        check_admin_referer( 'wc_plz_reset' );

        setcookie( self::COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ] );


        wp_safe_redirect( add_query_arg( 'wc_plz_reset_done', '1', Woohoo_Admin_Page::tab_url( 'delivery' ) ) );
        exit;
    }

    /** Manual "Cache leeren" button on the Zusatz-Features tab - see bust_rocket_cache(). */
    public function handle_bust_rocket_cache(): void {
        if ( ! current_user_can( self::MANAGE_CAP ) ) {
            wp_die( 'Insufficient permissions.', 403 );
        }

        check_admin_referer( 'wc_plz_bust_rocket_cache' );
        self::bust_rocket_cache();

        // Back to the tab the button sits on (Zusatz-Features or Chatwoot).
        $tab = sanitize_key( wp_unslash( $_POST['return_tab'] ?? '' ) );
        $tab = in_array( $tab, [ 'widgets', 'chatwoot' ], true ) ? $tab : 'widgets';

        wp_safe_redirect( add_query_arg( 'wc_plz_cache_busted', '1', Woohoo_Admin_Page::tab_url( $tab ) ) );
        exit;
    }

    public function show_rocket_cache_notice(): void {
        $screen = get_current_screen();
        if ( ! $screen || $screen->id !== 'woocommerce_page_woohoo' ) {
            return;
        }

        if ( isset( $_GET['wc_plz_cache_busted'] ) ) {
            echo '<div class="notice notice-success is-dismissible"><p>WP Rocket-Cache geleert.</p></div>';
        }
    }

    public function register_settings(): void {
        // Save capability for this group: see settings_group_caps().
        register_setting( 'wc_plz_filter_group', self::OPT, [
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
        ] );
    }

    /**
     * Central registry: settings group => capability options.php requires
     * to save it. EVERY register_setting() group of this plugin must be
     * listed here - without an option_page_capability_{group} filter,
     * options.php falls back to manage_options and accounts holding only
     * MANAGE_CAP (shop_manager) get "Sorry, you are not allowed to modify
     * this page." on save. See docs/notes/settings-capability-filter.md.
     *
     * Groups mapped to MANAGE_CAP are saveable by manage_options OR
     * MANAGE_CAP (admins whose role lost MANAGE_CAP aren't locked out).
     * Any other capability is applied strictly, without that shortcut.
     *
     * A method rather than a class constant on purpose: a constant
     * referencing WC_PLZ_Updater::MANAGE_UPDATE_CAP would be resolved when
     * WC_PLZ_Filter is instantiated at plugin load - before
     * class-wc-plz-updater.php is required - and fatal. This is only
     * called on admin_init, after init() has loaded every module class.
     */
    private static function settings_group_caps(): array {
        return [
            'wc_plz_filter_group'           => self::MANAGE_CAP,
            'wc_plz_widgets_group'          => self::MANAGE_CAP, // Merkliste + Cart-Indicator
            'wc_plz_reminder_group'         => self::MANAGE_CAP,
            'woohoo_product_overview_group' => self::MANAGE_CAP,
            'woohoo_chatwoot_group'         => self::MANAGE_CAP,
            // Strict: admins + explicitly granted users only, no manage_options shortcut.
            'wc_plz_updater_group'          => WC_PLZ_Updater::MANAGE_UPDATE_CAP,
        ];
    }

    /**
     * Applies settings_group_caps(). Hooked on admin_init, which runs on
     * every wp-admin request - including the options.php POST that saves a
     * settings form - before options.php reads the filter.
     */
    public function register_settings_capabilities(): void {
        foreach ( self::settings_group_caps() as $group => $cap ) {
            add_filter( "option_page_capability_{$group}", static function () use ( $cap ) {
                if ( $cap === self::MANAGE_CAP && current_user_can( 'manage_options' ) ) {
                    return 'manage_options';
                }
                return $cap;
            } );
        }
    }

    public function sanitize_settings( array $input ): array {
        delete_transient( self::CACHE );

        $valid_pos = [ 'bottom-right', 'bottom-left', 'top-right', 'top-left', 'bottom-center', 'left-center', 'right-center' ];
        $pos = $input['badge_position'] ?? 'bottom-right';

        return [
            'excluded_classes'       => array_map( 'intval', (array) ( $input['excluded_classes'] ?? [] ) ),
            'cookie_days'            => max( 1, (int) ( $input['cookie_days'] ?? 180 ) ),
            'popup_title'            => sanitize_text_field( $input['popup_title'] ?? '' ),
            'popup_text'             => sanitize_textarea_field( $input['popup_text'] ?? '' ),
            'post_msg'               => sanitize_textarea_field( $input['post_msg'] ?? '' ),
            'popup_color'            => sanitize_hex_color( $input['popup_color'] ?? '#cc0000' ) ?: '#cc0000',
            'badge_position'         => in_array( $pos, $valid_pos, true ) ? $pos : 'bottom-right',
            'badge_rotate'           => ! empty( $input['badge_rotate'] ) ? 1 : 0,
            'badge_offset_x'         => (int) ( $input['badge_offset_x'] ?? 0 ),
            'badge_offset_y'         => (int) ( $input['badge_offset_y'] ?? 0 ),
            'badge_tooltip_abholung' => sanitize_textarea_field( $input['badge_tooltip_abholung'] ?? '' ),
            'badge_tooltip_local'    => sanitize_textarea_field( $input['badge_tooltip_local'] ?? '' ),
            'badge_tooltip_post'     => sanitize_textarea_field( $input['badge_tooltip_post'] ?? '' ),
            'badge_tooltip_skipped'  => sanitize_textarea_field( $input['badge_tooltip_skipped'] ?? '' ),
            'min_order_local'        => max( 0, (int) ( $input['min_order_local'] ?? 30 ) ),
            'min_order_post'         => max( 0, (int) ( $input['min_order_post'] ?? 30 ) ),
            'popup_trigger'          => in_array( $input['popup_trigger'] ?? '', [ 'immediate', 'cart' ], true ) ? $input['popup_trigger'] : 'cart',
        ];
    }

    /**
     * Tab-Inhalt für Woohoo_Module_Delivery. Rendert nur den Inhalt (kein
     * <div class="wrap">/<h1> - das übernimmt Woohoo_Admin_Page), damit die
     * bestehende Logik unverändert innerhalb der gemeinsamen Tab-Seite läuft.
     */
    public function render_delivery_tab(): void {
        if ( ! current_user_can( self::MANAGE_CAP ) ) {
            return;
        }

        $settings    = $this->get_settings();
        $classes     = WC()->shipping()->get_shipping_classes();
        $local_codes = $this->get_local_postcodes();

        $reset_done = isset( $_GET['wc_plz_reset_done'] );

        $test_html = '';
        if ( isset( $_POST['test_plz'] ) && check_admin_referer( 'wc_plz_test' ) ) {
            $plz = preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['test_plz'] ) ) );
            $ok  = $this->is_local( $plz );
            $test_html = '<div class="notice notice-' . ( $ok ? 'success' : 'info' ) . ' inline" style="margin:12px 0"><p>PLZ <strong>' . esc_html( $plz ) . '</strong>: ' . ( $ok ? 'Im lokalen Liefergebiet' : 'Postversand (nicht im lokalen Gebiet)' ) . '</p></div>';
        }

        $opt = self::OPT;
        ?>
            <?php if ( $reset_done ) : ?>
                <div class="notice notice-success is-dismissible"><p>Cookie &amp; Session wurden zurückgesetzt.</p></div>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields( 'wc_plz_filter_group' ); ?>
                <table class="form-table">
                    <tr>
                        <th>Vom Postversand ausgeschlossen</th>
                        <td>
                            <?php if ( empty( $classes ) ) : ?>
                                <p class="description">Keine Versandklassen in WooCommerce angelegt.</p>
                            <?php else : ?>
                                <fieldset>
                                <?php foreach ( $classes as $cls ) : ?>
                                    <label style="display:block;margin-bottom:6px;">
                                        <input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[excluded_classes][]" value="<?php echo esc_attr( $cls->term_id ); ?>" <?php checked( in_array( $cls->term_id, $settings['excluded_classes'], true ) ); ?> />
                                        <?php echo esc_html( $cls->name ); ?>
                                        <span style="color:#888;">(<?php echo (int) $cls->count; ?> Produkte)</span>
                                    </label>
                                <?php endforeach; ?>
                                </fieldset>
                                <p class="description">Produkte mit diesen Versandklassen werden im Postversand-Modus ausgeblendet.</p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>Cookie-Laufzeit (Tage)</th>
                        <td><input type="number" name="<?php echo esc_attr( $opt ); ?>[cookie_days]" value="<?php echo esc_attr( $settings['cookie_days'] ); ?>" min="1" max="365" class="small-text" /></td>
                    </tr>
                    <tr>
                        <th>Popup-Auslöser</th>
                        <td>
                            <select name="<?php echo esc_attr( $opt ); ?>[popup_trigger]">
                                <option value="cart" <?php selected( $settings['popup_trigger'], 'cart' ); ?>>Erst nach erstem Artikel im Warenkorb</option>
                                <option value="immediate" <?php selected( $settings['popup_trigger'], 'immediate' ); ?>>Sofort beim ersten Besuch</option>
                            </select>
                            <p class="description">Wann das Popup automatisch öffnet, wenn noch kein PLZ-Cookie gesetzt ist.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Mindestbestellwert</th>
                        <td>
                            <label style="display:block;margin-bottom:6px;">
                                Lokallieferung:
                                <input type="number" name="<?php echo esc_attr( $opt ); ?>[min_order_local]" value="<?php echo esc_attr( $settings['min_order_local'] ); ?>" min="0" step="1" class="small-text" /> €
                            </label>
                            <label style="display:block;">
                                Postversand:
                                <input type="number" name="<?php echo esc_attr( $opt ); ?>[min_order_post]" value="<?php echo esc_attr( $settings['min_order_post'] ); ?>" min="0" step="1" class="small-text" /> €
                            </label>
                            <p class="description">0 = kein Mindestbestellwert. Wird im Warenkorb und beim Checkout geprüft.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Popup-Titel</th>
                        <td><input type="text" name="<?php echo esc_attr( $opt ); ?>[popup_title]" value="<?php echo esc_attr( $settings['popup_title'] ); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Popup-Text</th>
                        <td><textarea name="<?php echo esc_attr( $opt ); ?>[popup_text]" rows="3" class="large-text"><?php echo esc_textarea( $settings['popup_text'] ); ?></textarea></td>
                    </tr>
                    <tr>
                        <th>Hinweis bei Postversand</th>
                        <td>
                            <textarea name="<?php echo esc_attr( $opt ); ?>[post_msg]" rows="3" class="large-text"><?php echo esc_textarea( $settings['post_msg'] ); ?></textarea>
                            <p class="description">Wird im Popup angezeigt, wenn die PLZ nicht im lokalen Liefergebiet liegt.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Popup-Farbe</th>
                        <td>
                            <input type="color" name="<?php echo esc_attr( $opt ); ?>[popup_color]" value="<?php echo esc_attr( $settings['popup_color'] ); ?>" />
                            <code style="margin-left:8px;vertical-align:middle;"><?php echo esc_html( $settings['popup_color'] ); ?></code>
                            <p class="description">Farbe des Popup-Headers, der Buttons und der Badge.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Badge-Position</th>
                        <td>
                            <select name="<?php echo esc_attr( $opt ); ?>[badge_position]">
                            <?php
                            $positions = [ 'bottom-right' => 'Unten rechts', 'bottom-left' => 'Unten links', 'top-right' => 'Oben rechts', 'top-left' => 'Oben links', 'bottom-center' => 'Unten mittig', 'left-center' => 'Links mittig', 'right-center' => 'Rechts mittig' ];
                            foreach ( $positions as $val => $label ) :
                            ?>
                                <option value="<?php echo esc_attr( $val ); ?>" <?php selected( $settings['badge_position'], $val ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                            </select>
                            <p class="description">Position der Status-Bubble im Shop.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Badge vertikal drehen</th>
                        <td>
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[badge_rotate]" value="1" <?php checked( $settings['badge_rotate'], 1 ); ?> />
                                Text vertikal anzeigen (nur bei <em>Links mittig</em> / <em>Rechts mittig</em>)
                            </label>
                            <p class="description">Wenn aktiviert, wird die Badge bei seitlicher Platzierung um 90° gedreht.</p>
                        </td>
                    </tr>
                    <tr>
                        <th>Badge-Offset</th>
                        <td>
                            <label style="margin-right:16px;">
                                Horizontal: <input type="number" name="<?php echo esc_attr( $opt ); ?>[badge_offset_x]" value="<?php echo esc_attr( $settings['badge_offset_x'] ); ?>" class="small-text" style="width:70px;" /> px
                            </label>
                            <label>
                                Vertikal: <input type="number" name="<?php echo esc_attr( $opt ); ?>[badge_offset_y]" value="<?php echo esc_attr( $settings['badge_offset_y'] ); ?>" class="small-text" style="width:70px;" /> px
                            </label>
                            <p class="description">Feinkorrektur der Badge-Position. Positiv = nach rechts/unten, Negativ = nach links/oben.</p>
                        </td>
                    </tr>
                </table>

                <h2 class="title">Badge-Tooltip Texte</h2>
                <p>Diese Texte werden als Info-Sprechblase beim Hover über die Badge angezeigt.</p>
                <table class="form-table">
                    <tr>
                        <th>Tooltip: Abholung</th>
                        <td>
                            <textarea name="<?php echo esc_attr( $opt ); ?>[badge_tooltip_abholung]" rows="2" class="large-text"><?php echo esc_textarea( $settings['badge_tooltip_abholung'] ); ?></textarea>
                        </td>
                    </tr>
                    <tr>
                        <th>Tooltip: Lokale Lieferung</th>
                        <td>
                            <textarea name="<?php echo esc_attr( $opt ); ?>[badge_tooltip_local]" rows="2" class="large-text"><?php echo esc_textarea( $settings['badge_tooltip_local'] ); ?></textarea>
                        </td>
                    </tr>
                    <tr>
                        <th>Tooltip: Postversand</th>
                        <td>
                            <textarea name="<?php echo esc_attr( $opt ); ?>[badge_tooltip_post]" rows="2" class="large-text"><?php echo esc_textarea( $settings['badge_tooltip_post'] ); ?></textarea>
                        </td>
                    </tr>
                    <tr>
                        <th>Tooltip: Kein Filter</th>
                        <td>
                            <textarea name="<?php echo esc_attr( $opt ); ?>[badge_tooltip_skipped]" rows="2" class="large-text"><?php echo esc_textarea( $settings['badge_tooltip_skipped'] ); ?></textarea>
                            <p class="description">Wird angezeigt, wenn der Kunde das Popup übersprungen hat.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button( 'Speichern' ); ?>
            </form>
            <hr />
            <h2>Erkannte lokale PLZ-Gebiete</h2>
            <?php if ( empty( $local_codes ) ) : ?>
                <p><em>Keine Postleitzahlen in den WooCommerce-Versandzonen gefunden.</em></p>
            <?php else : ?>
                <p>Aus euren Versandzonen erkannt: <code><?php echo esc_html( implode( ', ', $local_codes ) ); ?></code></p>
            <?php endif; ?>
            <hr />
            <h2>PLZ testen</h2>
            <?php echo wp_kses_post( $test_html ); ?>
            <form method="post">
                <?php wp_nonce_field( 'wc_plz_test' ); ?>
                <p>
                    <input type="text" name="test_plz" maxlength="5" placeholder="z. B. 63667" style="width:120px;" />
                    <?php submit_button( 'Prüfen', 'secondary', 'submit', false ); ?>
                </p>
            </form>
            <hr />
            <h2>Entwickler-Reset</h2>
            <p>Setzt den gespeicherten Auswahlstatus (Cookie &amp; WooCommerce-Session) für Ihren Browser zurück, sodass das Popup beim nächsten Seitenaufruf wieder erscheint. Nützlich für Tests.</p>
            <form method="post">
                <?php wp_nonce_field( 'wc_plz_reset' ); ?>
                <input type="hidden" name="wc_plz_reset" value="1" />
                <?php submit_button( 'Cookie &amp; Session zurücksetzen', 'delete', 'submit', false ); ?>
            </form>
        <?php
    }
}
