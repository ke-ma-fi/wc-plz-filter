<?php
defined( 'ABSPATH' ) || exit;

/**
 * "Chatwoot" tab: settings of Woohoo_Chatwoot. Renders the form only - the
 * enqueue, AJAX and sanitize logic stays in Woohoo_Chatwoot.
 *
 * Never outputs the HMAC token or the pasted widget code (only whether a
 * token is stored).
 */
final class Woohoo_Module_Chatwoot implements Woohoo_Module_Interface {

    private Woohoo_Chatwoot $chatwoot;

    public function __construct( Woohoo_Chatwoot $chatwoot ) {
        $this->chatwoot = $chatwoot;
    }

    public function get_tab_slug(): string {
        return 'chatwoot';
    }

    public function get_tab_label(): string {
        return 'Chatwoot';
    }

    public function is_visible(): bool {
        return true;
    }

    public function render_tab(): void {
        if ( ! current_user_can( WC_PLZ_Filter::MANAGE_CAP ) ) {
            return;
        }

        // admin.php?page=woohoo is not an options-general.php page, so WordPress
        // does not print the notices from options.php (incl. "Widget-Code nicht
        // erkannt") by itself.
        settings_errors();

        $s         = $this->chatwoot->get_settings();
        $opt       = Woohoo_Chatwoot::OPTION;
        $has_token = $this->chatwoot->has_hmac_token();
        ?>
        <p>Übergibt dem Chatwoot-Live-Chat, wer schreibt (bei angemeldeten Kunden: Name, E-Mail, Kunden-ID – per HMAC verifiziert) und was im Warenkorb liegt (Kontakt-Attribut <code>warenkorb</code>). Die Seiten bleiben dabei cachebar: Die Daten holt sich der Browser erst nach dem Laden des Widgets.</p>

        <div class="notice notice-info inline" style="margin:12px 0;">
            <p><strong>Einrichtung in Chatwoot</strong></p>
            <ul style="list-style:disc;margin-left:20px;">
                <li><strong>HMAC-Token</strong> und <strong>Website-Token</strong> stehen in Chatwoot unter <em>Einstellungen → Posteingänge → (Website-Posteingang) → Konfiguration</em>. Dort gibt es auch den Widget-Code zum Einfügen.</li>
                <li>„<strong>Enforce User Identity Validation</strong>“ erst aktivieren, nachdem der Test erfolgreich war (angemeldet chatten → Kontakt hat Name und E-Mail). Sonst nimmt Chatwoot bei einem Fehler keine Nachrichten angemeldeter Kunden mehr an.</li>
                <li>Das Kontakt-Attribut <code>warenkorb</code> muss in Chatwoot unter <em>Einstellungen → Benutzerdefinierte Attribute</em> angelegt sein (Typ: Kontakt, Text), sonst wird es nicht angezeigt.</li>
                <li>Wenn das Widget bereits über Theme/Plugin/Snippet eingebunden ist, Checkbox „Chatwoot-Widget über DT Woohoo einbinden“ aus lassen – sonst erscheint es doppelt.</li>
            </ul>
        </div>

        <form method="post" action="options.php">
            <?php settings_fields( Woohoo_Chatwoot::SETTINGS_GROUP ); ?>
            <table class="form-table">
                <tr>
                    <th>Modul</th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[enabled]" value="1" <?php checked( (int) $s['enabled'], 1 ); ?> />
                            Chatwoot-Integration aktivieren
                        </label>
                    </td>
                </tr>
                <tr>
                    <th>HMAC-Token</th>
                    <td>
                        <input type="password" name="<?php echo esc_attr( $opt ); ?>[hmac_token]" value="" class="regular-text" autocomplete="new-password" spellcheck="false" />
                        <p class="description">
                            Status:
                            <?php if ( $has_token ) : ?>
                                <span style="color:#00a32a;font-weight:600;">gespeichert</span> – leer lassen, um ihn zu behalten.
                            <?php else : ?>
                                <span style="color:#d63638;font-weight:600;">nicht gesetzt</span> – ohne Token wird keine Identität übertragen (nur der Warenkorb).
                            <?php endif; ?>
                        </p>
                        <?php if ( $has_token ) : ?>
                            <label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[hmac_token_clear]" value="1" /> Gespeicherten Token entfernen</label>
                            <p class="description">Wird oben ein neuer Token eingetragen, ersetzt er den alten; die Checkbox wird dann ignoriert.</p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>Warenkorb</th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[send_cart]" value="1" <?php checked( (int) $s['send_cart'], 1 ); ?> />
                            Warenkorb als Kontakt-Attribut <code>warenkorb</code> übertragen
                        </label>
                        <p class="description">Format „2× Produktname, 1× …“, leerer Warenkorb = „leer“. Wird bei Änderungen am Warenkorb aktualisiert.</p>
                    </td>
                </tr>
                <tr>
                    <th>Widget einbinden</th>
                    <td>
                        <label>
                            <input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[embed_widget]" value="1" <?php checked( (int) $s['embed_widget'], 1 ); ?> />
                            Chatwoot-Widget über DT Woohoo einbinden
                        </label>
                        <p class="description">Wenn das Widget bereits über Theme/Plugin/Snippet eingebunden ist, Checkbox aus lassen – sonst erscheint es doppelt. Ist die Checkbox aus, hängt sich DT Woohoo an das vorhandene Widget.</p>
                    </td>
                </tr>
                <tr>
                    <th>Basis-URL</th>
                    <td>
                        <input type="url" name="<?php echo esc_attr( $opt ); ?>[base_url]" value="<?php echo esc_attr( (string) $s['base_url'] ); ?>" class="regular-text" placeholder="https://cs.example.com" />
                        <p class="description">Adresse der Chatwoot-Installation, nur <code>https</code>. Nur nötig, wenn DT Woohoo das Widget einbindet.</p>
                    </td>
                </tr>
                <tr>
                    <th>Website-Token</th>
                    <td>
                        <input type="text" name="<?php echo esc_attr( $opt ); ?>[website_token]" value="<?php echo esc_attr( (string) $s['website_token'] ); ?>" class="regular-text" spellcheck="false" />
                        <p class="description">Öffentlicher Token des Website-Posteingangs (steht ohnehin im Widget-Code jeder Seite). Nur nötig, wenn DT Woohoo das Widget einbindet.</p>
                    </td>
                </tr>
                <tr>
                    <th>Widget-Code einfügen</th>
                    <td>
                        <textarea name="<?php echo esc_attr( $opt ); ?>[widget_code]" rows="6" class="large-text code" spellcheck="false" placeholder="&lt;script&gt; (function(d,t) { var BASE_URL=&quot;https://…&quot;; … websiteToken: '…' … &lt;/script&gt;"></textarea>
                        <p class="description">Optional: den Widget-Code aus Chatwoot hier einfügen. Beim Speichern werden Basis-URL und Website-Token daraus übernommen. Der Code selbst wird nicht gespeichert.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button( 'Speichern' ); ?>
        </form>

        <?php if ( function_exists( 'rocket_clean_domain' ) ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px;">
            <?php wp_nonce_field( 'wc_plz_bust_rocket_cache' ); ?>
            <input type="hidden" name="action" value="wc_plz_bust_rocket_cache" />
            <input type="hidden" name="return_tab" value="chatwoot" />
            <?php submit_button( 'WP Rocket-Cache leeren', 'secondary', 'submit', false ); ?>
            <p class="description">Nach dem Aktivieren/Deaktivieren oder Ändern der Einbindung hier klicken, sonst liefern zwischengespeicherte Seiten noch den alten Stand aus.</p>
        </form>
        <?php endif; ?>
        <?php
    }
}
