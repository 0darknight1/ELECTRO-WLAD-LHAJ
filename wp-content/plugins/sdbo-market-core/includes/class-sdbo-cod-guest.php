<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * SDBO Market v2.7.1 / v2.7.2 Checkout Rules:
 * - Only Cash on Delivery (COD / Paiement à la livraison) is permitted.
 * - Guest retail checkout is enabled without requiring an account.
 */
class SDBO_COD_Guest {
    public static function init(): void {
        add_filter('woocommerce_available_payment_gateways', [__CLASS__, 'enforce_cod_only'], 99);
        add_filter('woocommerce_package_rates', [__CLASS__, 'dynamic_pickup_label'], 20, 2);
        add_filter('woocommerce_states', [__CLASS__, 'register_morocco_regions']);
        add_filter('woocommerce_default_address_fields', [__CLASS__, 'customize_address_fields']);
        add_filter('woocommerce_shipping_calculator_enable_postcode', '__return_false');
        add_action('woocommerce_review_order_before_payment', [__CLASS__, 'render_installation_option'], 5);
        add_action('woocommerce_review_order_before_payment', [__CLASS__, 'render_cod_notice'], 10);
        add_action('woocommerce_cart_calculate_fees', [__CLASS__, 'apply_checkout_fees']);
        add_action('woocommerce_checkout_create_order', [__CLASS__, 'save_installation_meta'], 10, 2);
        add_action('woocommerce_before_checkout_form', [__CLASS__, 'render_guest_banner'], 5);
        add_filter('woocommerce_checkout_fields', [__CLASS__, 'customize_checkout_fields']);
        add_filter('woocommerce_order_button_text', fn() => 'Commander');
    }

    /**
     * Register the 12 official Moroccan regions so the Région / Département dropdown works cleanly.
     */
    public static function register_morocco_regions(array $states): array {
        $states['MA'] = [
            'MA-01' => 'Tanger-Tétouan-Al Hoceïma',
            'MA-02' => "L'Oriental",
            'MA-03' => 'Fès-Meknès',
            'MA-04' => 'Rabat-Salé-Kénitra',
            'MA-05' => 'Béni Mellal-Khénifra',
            'MA-06' => 'Casablanca-Settat',
            'MA-07' => 'Marrakech-Safi',
            'MA-08' => 'Drâa-Tafilalet',
            'MA-09' => 'Souss-Massa',
            'MA-10' => 'Guelmim-Oued Noun',
            'MA-11' => 'Laâyoune-Sakia El Hamra',
            'MA-12' => 'Dakhla-Oued Ed-Dahab',
        ];
        return $states;
    }

    /**
     * Make postcode optional and label state cleanly as Région.
     */
    public static function customize_address_fields(array $fields): array {
        if (isset($fields['state'])) {
            $fields['state']['label'] = 'Région';
            $fields['state']['required'] = false;
        }
        if (isset($fields['postcode'])) {
            $fields['postcode']['required'] = false;
        }
        return $fields;
    }

    /**
     * Dynamically reflect the configured store name in the local_pickup shipping label.
     */
    public static function dynamic_pickup_label(array $rates, array $package): array {
        $storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', 'SDBO Market') : 'SDBO Market';
        foreach ($rates as $rate) {
            if ($rate instanceof WC_Shipping_Rate && $rate->get_method_id() === 'local_pickup') {
                $rate->set_label('Retrait en magasin ' . $storeName . ' (Gratuit)');
            }
        }
        return $rates;
    }

    /**
     * Strictly keep COD only — matching SDBO Market v2.7.1 COD-only policy.
     */
    public static function enforce_cod_only(array $gateways): array {
        if (isset($gateways['cod'])) {
            return ['cod' => $gateways['cod']];
        }
        return $gateways;
    }

    /**
     * Guest retail checkout banner matching v2.7.2.
     */
    public static function render_guest_banner(): void {
        echo '<div class="notice sdbo-guest-notice" role="status">';
        echo '<strong>Commande invité activée :</strong> commandez directement sans créer de compte. ';
        echo 'Le règlement s’effectue uniquement <strong>à la livraison</strong>.';
        echo '</div>';
    }

    /**
     * Optional home installation selector at Checkout (configured from /administration/?tab=shipping).
     */
    public static function render_installation_option(): void {
        $enabled = function_exists('sdbo_setting') ? sdbo_setting('installation_enabled', '1') : '1';
        if ($enabled !== '1') {
            return;
        }
        $label = function_exists('sdbo_setting') ? sdbo_setting('installation_label', 'Installation à domicile par un technicien') : 'Installation à domicile';
        $fee = (float) (function_exists('sdbo_setting') ? sdbo_setting('installation_fee', '150') : '150');
        $note = function_exists('sdbo_setting') ? sdbo_setting('installation_note', 'Mise en service et vérification de votre appareil lors de la livraison.') : '';
        $checked = self::is_installation_requested();
        $feeText = $fee > 0 ? ('+' . sdbo_money($fee)) : 'Gratuit';
        ?>
        <div class="sdbo-install-box">
            <label class="sdbo-check-label sdbo-install-toggle">
                <input type="checkbox" name="sdbo_installation" id="sdbo_installation_cb" value="1" <?php checked($checked); ?>>
                <span><strong><?php echo esc_html($label); ?></strong> <em class="sdbo-install-price">(<?php echo esc_html($feeText); ?>)</em></span>
            </label>
            <?php if ($note): ?>
                <p class="sdbo-install-note"><?php echo esc_html($note); ?></p>
            <?php endif; ?>
        </div>
        <script>
        (function(){
          var cb = document.getElementById('sdbo_installation_cb');
          if (cb && !cb.dataset.bound) {
            cb.dataset.bound = '1';
            cb.addEventListener('change', function(){
              if (window.jQuery) { window.jQuery(document.body).trigger('update_checkout'); }
            });
          }
        })();
        </script>
        <?php
    }

    private static function is_installation_requested(): bool {
        if (!empty($_POST['sdbo_installation'])) {
            return true;
        }
        if (!empty($_POST['post_data'])) {
            parse_str((string) wp_unslash($_POST['post_data']), $parsed);
            return !empty($parsed['sdbo_installation']);
        }
        return false;
    }

    /**
     * Add optional installation fee and optional COD fee to cart/checkout totals.
     */
    public static function apply_checkout_fees(WC_Cart $cart): void {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }
        // 1. Optional installation fee
        $instEnabled = function_exists('sdbo_setting') ? sdbo_setting('installation_enabled', '1') : '1';
        if ($instEnabled === '1' && self::is_installation_requested()) {
            $instFee = max(0.0, (float) (function_exists('sdbo_setting') ? sdbo_setting('installation_fee', '150') : '150'));
            $instLabel = function_exists('sdbo_setting') ? sdbo_setting('installation_label', "Frais d'installation") : "Frais d'installation";
            if ($instFee > 0) {
                $cart->add_fee($instLabel, $instFee, false);
            }
        }
        // 2. Optional COD fee configured in admin
        $codFee = max(0.0, (float) (function_exists('sdbo_setting') ? sdbo_setting('cod_fee', '0') : '0'));
        if ($codFee > 0) {
            $cart->add_fee('Frais de paiement à la livraison', $codFee, false);
        }
    }

    public static function save_installation_meta(WC_Order $order, array $data): void {
        if (self::is_installation_requested()) {
            $fee = max(0.0, (float) (function_exists('sdbo_setting') ? sdbo_setting('installation_fee', '150') : '150'));
            $order->update_meta_data('_sdbo_installation_requested', 'yes');
            $order->update_meta_data('_sdbo_installation_fee', $fee);
        }
    }

    /**
     * Styled COD-only payment card matching red-white-v2.7.1-final.css (editable from Admin).
     */
    public static function render_cod_notice(): void {
        $codTitle = function_exists('sdbo_setting') ? sdbo_setting('cod_title', 'Paiement à la livraison (espèces)') : 'Paiement à la livraison (espèces)';
        $codDesc = function_exists('sdbo_setting') ? sdbo_setting('cod_description', 'Aucun paiement bancaire en ligne n’est demandé. Vous réglez votre commande en espèces au moment de la réception, après vérification de votre colis.') : '';
        $codNote = function_exists('sdbo_setting') ? sdbo_setting('cod_note', 'Le statut reste « En attente de paiement » jusqu’à confirmation manuelle lors de la livraison.') : '';
        $codFee = max(0.0, (float) (function_exists('sdbo_setting') ? sdbo_setting('cod_fee', '0') : '0'));
        ?>
        <fieldset class="payment-cod-only">
            <legend>Mode de paiement</legend>
            <div class="cod-payment-card">
                <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="2" y="6" width="20" height="12" rx="2"/>
                    <circle cx="12" cy="12" r="3"/>
                    <path d="M6 12h.01M18 12h.01"/>
                </svg>
                <div>
                    <strong><?php echo esc_html($codTitle); ?><?php if ($codFee > 0): ?> (+<?php echo esc_html(sdbo_money($codFee)); ?>)<?php endif; ?></strong>
                    <p><?php echo esc_html($codDesc); ?></p>
                </div>
                <span class="cod-selected" aria-label="Sélectionné">✓</span>
            </div>
            <?php if ($codNote): ?>
                <p class="cod-payment-note"><?php echo esc_html($codNote); ?></p>
            <?php endif; ?>
        </fieldset>
        <?php
    }

    /**
     * Simplify checkout for Moroccan retail guest buyers (phone required, country defaults to MA).
     */
    public static function customize_checkout_fields(array $fields): array {
        if (isset($fields['billing']['billing_phone'])) {
            $fields['billing']['billing_phone']['required'] = true;
            $fields['billing']['billing_phone']['placeholder'] = 'Ex. 06 00 00 00 00';
        }
        if (isset($fields['billing']['billing_city'])) {
            $fields['billing']['billing_city']['placeholder'] = 'Ex. Casablanca, Rabat, Tanger...';
        }
        if (isset($fields['billing']['billing_postcode'])) {
            $fields['billing']['billing_postcode']['required'] = false;
        }
        if (isset($fields['billing']['billing_state'])) {
            $fields['billing']['billing_state']['required'] = false;
        }
        return $fields;
    }
}
