<?php
defined( 'ABSPATH' ) || exit;

/**
 * Chatwoot integration: tells the Chatwoot live-chat widget who is writing
 * (HMAC-verified setUser for logged-in customers) and what is in their cart
 * (contact attribute "warenkorb"). Optionally embeds the widget itself.
 *
 * Caching (WP Rocket full-page cache): nothing visitor-specific goes into the
 * HTML or the localized script data. The browser fetches the identity via
 * the AJAX action below (logged-in visitors only) and the cart via the
 * WooCommerce Store API. See docs/chatwoot.md.
 *
 * Self-contained like WC_PLZ_Cart_Indicator: WC_PLZ_Filter::init() only
 * bootstraps it (require_once + instance()). The admin tab lives in
 * Woohoo_Module_Chatwoot; this class never references admin classes.
 */
final class Woohoo_Chatwoot {

    use WC_PLZ_Singleton;

    const OPTION         = 'woohoo_chatwoot';
    const SETTINGS_GROUP = 'woohoo_chatwoot_group';
    const HANDLE         = 'woohoo-chatwoot';
    const AJAX_ACTION    = 'woohoo_chatwoot_identity';

    private ?array $settings_cache = null;

    private function __construct() {
        add_action( 'admin_init', [ $this, 'register_settings' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
        add_filter( 'wc_plz_nowprocket_handles', [ $this, 'add_nowprocket_handle' ] );

        add_action( 'wp_ajax_' . self::AJAX_ACTION, [ $this, 'ajax_identity' ] );
        add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, [ $this, 'ajax_identity_anonymous' ] );

        // Keep the per-request cache in sync when the option is saved.
        add_action( 'update_option_' . self::OPTION, [ $this, 'flush_settings_cache' ] );
        add_action( 'add_option_' . self::OPTION, [ $this, 'flush_settings_cache' ] );
    }

    /* --- Settings --- */

    public static function defaults(): array {
        return [
            'enabled'       => 0,
            'hmac_token'    => '',
            'send_cart'     => 1,
            'embed_widget'  => 0,
            'base_url'      => '',
            'website_token' => '',
        ];
    }

    public function get_settings(): array {
        if ( $this->settings_cache === null ) {
            $stored               = get_option( self::OPTION, [] );
            $this->settings_cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : [] );
        }
        return $this->settings_cache;
    }

    public function flush_settings_cache(): void {
        $this->settings_cache = null;
    }

    public function is_enabled(): bool {
        return ! empty( $this->get_settings()['enabled'] );
    }

    public function has_hmac_token(): bool {
        return (string) $this->get_settings()['hmac_token'] !== '';
    }

    /**
     * Save capability for this group: see WC_PLZ_Filter::settings_group_caps().
     */
    public function register_settings(): void {
        register_setting( self::SETTINGS_GROUP, self::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => [ $this, 'sanitize_settings' ],
            'default'           => self::defaults(),
        ] );
    }

    /**
     * Idempotent on purpose: WordPress runs the sanitize callback twice when
     * the option does not exist yet (update_option() -> add_option()), the
     * second time with this method's own output. Stored keys equal the form
     * field names, and the transient form-only keys (widget_code,
     * hmac_token_clear) are never part of the output, so the second pass
     * yields the same array.
     *
     * The pasted widget code is only scanned for baseUrl/websiteToken here -
     * it is never stored or echoed (shop managers lack unfiltered_html).
     *
     * @param mixed $input
     */
    public function sanitize_settings( $input ): array {
        $input   = is_array( $input ) ? $input : [];
        $current = get_option( self::OPTION, [] );
        $current = array_merge( self::defaults(), is_array( $current ) ? $current : [] );

        // HMAC token: blank keeps the stored value, the checkbox removes it.
        // A newly typed token wins over the checkbox (token rotation).
        $hmac_token = (string) $current['hmac_token'];
        $raw_token  = trim( (string) ( $input['hmac_token'] ?? '' ) );
        if ( $raw_token !== '' ) {
            // Chatwoot tokens are alphanumeric; drop anything else.
            $hmac_token = (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', $raw_token );
        } elseif ( ! empty( $input['hmac_token_clear'] ) ) {
            $hmac_token = '';
        }

        $raw_base_url = trim( (string) ( $input['base_url'] ?? '' ) );
        $base_url     = self::sanitize_base_url( $raw_base_url );
        $base_url_bad = $raw_base_url !== '' && $base_url === '';

        $website_token = self::sanitize_website_token( (string) ( $input['website_token'] ?? '' ) );

        $widget_code = trim( (string) ( $input['widget_code'] ?? '' ) );
        if ( $widget_code !== '' ) {
            $parsed = self::parse_widget_code( $widget_code );

            if ( $parsed['base_url'] !== '' ) {
                $base_url     = $parsed['base_url'];
                $base_url_bad = false; // the pasted code supplied a valid one
            }
            if ( $parsed['website_token'] !== '' ) {
                $website_token = $parsed['website_token'];
            }

            if ( $parsed['base_url'] === '' && $parsed['website_token'] === '' ) {
                add_settings_error( self::OPTION, 'widget_code_unknown', 'Widget-Code nicht erkannt. Basis-URL und Website-Token wurden nicht daraus übernommen.', 'error' );
            } elseif ( $parsed['base_url'] === '' || $parsed['website_token'] === '' ) {
                add_settings_error(
                    self::OPTION,
                    'widget_code_partial',
                    $parsed['base_url'] === ''
                        ? 'Widget-Code nur teilweise erkannt: Website-Token übernommen, keine (https-)Basis-URL gefunden.'
                        : 'Widget-Code nur teilweise erkannt: Basis-URL übernommen, kein Website-Token gefunden.',
                    'warning'
                );
            } else {
                add_settings_error( self::OPTION, 'widget_code_ok', 'Widget-Code erkannt: Basis-URL und Website-Token wurden übernommen.', 'success' );
            }
        }

        // Invalid URL (no scheme, http://, ...): keep the stored value and say so,
        // instead of silently emptying the field. An empty field clears it.
        if ( $base_url_bad ) {
            $base_url = (string) $current['base_url'];
            add_settings_error( self::OPTION, 'base_url_invalid', 'Basis-URL ungültig – nur vollständige https://-Adressen sind erlaubt. Der bisherige Wert bleibt erhalten.', 'error' );
        }

        return [
            'enabled'       => ! empty( $input['enabled'] ) ? 1 : 0,
            'hmac_token'    => $hmac_token,
            'send_cart'     => ! empty( $input['send_cart'] ) ? 1 : 0,
            'embed_widget'  => ! empty( $input['embed_widget'] ) ? 1 : 0,
            'base_url'      => $base_url,
            'website_token' => $website_token,
        ];
    }

    /** https only, no trailing slash; anything else becomes ''. */
    public static function sanitize_base_url( string $url ): string {
        $url = esc_url_raw( trim( $url ), [ 'https' ] );
        if ( $url === '' ) {
            return '';
        }
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) ) {
            return '';
        }
        return untrailingslashit( $url );
    }

    public static function sanitize_website_token( string $token ): string {
        return (string) preg_replace( '/[^A-Za-z0-9]/', '', $token );
    }

    /**
     * Pulls baseUrl and websiteToken out of a pasted Chatwoot widget snippet.
     * Covers the stock snippet (var BASE_URL="..."; websiteToken: '...') and
     * variants that pass baseUrl directly or only reference .../packs/js/sdk.js.
     *
     * @return array{base_url: string, website_token: string}
     */
    public static function parse_widget_code( string $code ): array {
        $base_url = '';
        $patterns = [
            '/BASE_URL\s*=\s*["\']([^"\']+)["\']/i',
            '/baseUrl\s*:\s*["\']([^"\']+)["\']/',
            '#["\'](https://[^"\'\s]+?)/packs/js/sdk\.js#i',
        ];
        foreach ( $patterns as $pattern ) {
            if ( preg_match( $pattern, $code, $m ) ) {
                $base_url = self::sanitize_base_url( $m[1] );
                if ( $base_url !== '' ) {
                    break;
                }
            }
        }

        $website_token = '';
        if ( preg_match( '/websiteToken\s*:\s*["\']([A-Za-z0-9]+)["\']/', $code, $m ) ) {
            $website_token = self::sanitize_website_token( $m[1] );
        }

        return [
            'base_url'      => $base_url,
            'website_token' => $website_token,
        ];
    }

    /* --- Frontend --- */

    public function enqueue(): void {
        if ( is_admin() || ! $this->is_enabled() ) {
            return;
        }

        /**
         * Lets a consent tool (or anything else) keep the script off the page.
         * Note: pages are served from the WP Rocket cache, so the result must
         * not depend on the individual visitor.
         *
         * @param bool $should_load Default true.
         */
        if ( ! apply_filters( 'woohoo_chatwoot_should_load', true ) ) {
            return;
        }

        $s             = $this->get_settings();
        $base_url      = (string) $s['base_url'];
        $website_token = (string) $s['website_token'];

        wp_enqueue_script( self::HANDLE, WC_PLZ_FILTER_URL . 'assets/js/chatwoot.js', [], WC_PLZ_Filter::VERSION, [
            'in_footer' => true,
            'strategy'  => 'defer',
        ] );

        // Static values only - identical for every visitor (page cache!).
        // Never the HMAC token, never any user data.
        wp_localize_script( self::HANDLE, 'woohooChatwoot', [
            'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
            'action'          => self::AJAX_ACTION,
            'sendCart'        => ! empty( $s['send_cart'] ) ? 1 : 0,
            'storeApiUrl'     => rest_url( 'wc/store/v1' ),
            'embedWidget'     => ( ! empty( $s['embed_widget'] ) && $base_url !== '' && $website_token !== '' ) ? 1 : 0,
            'baseUrl'         => $base_url,
            'websiteToken'    => $website_token,
            'identityEnabled' => $this->has_hmac_token() ? 1 : 0,
        ] );
    }

    /** @param string[] $handles */
    public function add_nowprocket_handle( array $handles ): array {
        $handles[] = self::HANDLE;
        return $handles;
    }

    /* --- AJAX --- */

    /**
     * Logged-in visitors: identity for Chatwoot's setUser(). No nonce on
     * purpose: the response only contains the caller's own data, it is
     * read-only, and admin-ajax sends no CORS headers, so other origins
     * cannot read it. A nonce would have to be per-user and break caching.
     */
    public function ajax_identity(): void {
        self::send_no_store_headers();

        $user = wp_get_current_user();
        if ( ! $user || ! $user->exists() ) {
            wp_send_json( [ 'logged_in' => false ] );
        }

        $token = (string) $this->get_settings()['hmac_token'];
        if ( ! $this->is_enabled() || $token === '' ) {
            wp_send_json( [ 'logged_in' => true, 'identity' => false ] );
        }

        $identifier = (string) $user->ID;

        // Phone number deliberately omitted: Chatwoot rejects anything that
        // is not E.164, and billing phones in the shop are free text.
        wp_send_json( [
            'logged_in'       => true,
            'identity'        => true,
            'identifier'      => $identifier,
            'identifier_hash' => hash_hmac( 'sha256', $identifier, $token ),
            'email'           => (string) $user->user_email,
            'name'            => self::customer_name( $user ),
        ] );
    }

    public function ajax_identity_anonymous(): void {
        self::send_no_store_headers();
        wp_send_json( [ 'logged_in' => false ] );
    }

    private static function send_no_store_headers(): void {
        nocache_headers();
        if ( ! headers_sent() ) {
            header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
        }
    }

    /** Billing first + last name, falling back to the WP display name. */
    private static function customer_name( WP_User $user ): string {
        $first = '';
        $last  = '';
        try {
            $customer = new WC_Customer( $user->ID );
            $first    = (string) $customer->get_billing_first_name();
            $last     = (string) $customer->get_billing_last_name();
        } catch ( Exception $e ) {
            // Fall through to display_name.
        }

        $name = trim( $first . ' ' . $last );
        return $name !== '' ? $name : (string) $user->display_name;
    }
}
