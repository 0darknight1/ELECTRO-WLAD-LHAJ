<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Guest-Only Storefront Enforcement + Single "Commander" Checkout + WhatsApp PDF Handoff:
 * - Blocks public storefront access to /mon-compte/, /mot-de-passe-oublie/, /comparer/, /favoris/
 *   while preserving /administration/, /wp-login.php, /wp-admin/, existing customer records & historical orders.
 * - Replaces checkout with a clean guest-first flow ending in ONE button labeled exactly "Commander".
 * - Server-side validation of stock, quantities, live server-clock promotions, and delivery fees;
 *   requires explicit confirmation if totals changed before order creation.
 * - Idempotent checkout token prevents duplicate orders on double-click, refresh, or network retry.
 * - Freezes full order snapshot so later catalog/promo edits never alter saved orders or PDFs.
 * - Confirmation screen handles native PDF Web Share ("Partager le PDF") + fallback ("Télécharger le PDF" + "Ouvrir WhatsApp").
 */
class SDBO_WhatsApp_Checkout {
    public static function init(): void {
        add_action('init', [__CLASS__, 'enforce_guest_options'], 20);
        add_action('template_redirect', [__CLASS__, 'guard_removed_storefront_routes'], 5);
        add_shortcode('sdbo_whatsapp_checkout', [__CLASS__, 'render_checkout_page']);
        add_filter('the_content', [__CLASS__, 'replace_wc_checkout_content'], 99);
        add_filter('woocommerce_checkout_redirect_empty_cart', '__return_false', 99);
        add_filter('woocommerce_checkout_update_order_review_expired', '__return_false', 99);

        add_action('wp_ajax_sdbo_submit_whatsapp_order', [__CLASS__, 'ajax_submit_order']);
        add_action('wp_ajax_nopriv_sdbo_submit_whatsapp_order', [__CLASS__, 'ajax_submit_order']);
        add_action('wp_ajax_sdbo_checkout_quote', [__CLASS__, 'ajax_quote']);
        add_action('wp_ajax_nopriv_sdbo_checkout_quote', [__CLASS__, 'ajax_quote']);
    }

    /**
     * Disable storefront customer registration/login reminders without deleting any existing user accounts.
     */
    public static function enforce_guest_options(): void {
        if (get_option('woocommerce_enable_guest_checkout') !== 'yes') {
            update_option('woocommerce_enable_guest_checkout', 'yes');
        }
        if (get_option('woocommerce_enable_myaccount_registration') !== 'no') {
            update_option('woocommerce_enable_myaccount_registration', 'no');
        }
        if (get_option('woocommerce_enable_signup_and_login_from_checkout') !== 'no') {
            update_option('woocommerce_enable_signup_and_login_from_checkout', 'no');
        }
        if (get_option('woocommerce_enable_checkout_login_reminder') !== 'no') {
            update_option('woocommerce_enable_checkout_login_reminder', 'no');
        }
    }

    /**
     * Remove customer account, password reset, compare, and favorites public routes from storefront.
     * Staff/admin authentication (/administration/, /wp-login.php, /wp-admin/) remains untouched.
     */
    public static function guard_removed_storefront_routes(): void {
        if (is_admin() || is_page('administration')) {
            return;
        }
        if (
            (function_exists('is_account_page') && is_account_page())
            || is_page(['mon-compte', 'mot-de-passe-oublie', 'comparer', 'favoris'])
        ) {
            wp_safe_redirect(home_url('/'));
            exit;
        }
        // Hide Black Friday page when disabled or empty
        if (is_page('black-friday') && class_exists('SDBO_Promotions') && !SDBO_Promotions::should_show_black_friday()) {
            $shop = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/boutique/');
            wp_safe_redirect($shop);
            exit;
        }
    }

    /**
     * Ensure /commande/ renders our single-"Commander" WhatsApp checkout even if the page still holds [woocommerce_checkout].
     */
    public static function replace_wc_checkout_content(string $content): string {
        if (!is_admin() && is_main_query() && (is_page('commande') || (function_exists('is_checkout') && is_checkout()))) {
            return self::render_checkout_page();
        }
        return $content;
    }

    /**
     * Get or generate an idempotency token for the current guest checkout attempt.
     */
    private static function get_checkout_token(): string {
        if (function_exists('WC') && WC()->session) {
            if (!WC()->session->has_session()) {
                WC()->session->set_customer_session_cookie(true);
            }
            $tok = (string) WC()->session->get('sdbo_checkout_token');
            if ($tok === '') {
                $tok = bin2hex(random_bytes(16));
                WC()->session->set('sdbo_checkout_token', $tok);
            }
            return $tok;
        }
        return bin2hex(random_bytes(16));
    }

    private static function rotate_checkout_token(): void {
        if (function_exists('WC') && WC()->session) {
            WC()->session->set('sdbo_checkout_token', bin2hex(random_bytes(16)));
        }
    }

    /**
     * Read current configured standard delivery fee from WooCommerce shipping zone settings.
     */
    public static function get_standard_shipping_cost(): float {
        if (class_exists('WC_Shipping_Zones')) {
            foreach (WC_Shipping_Zones::get_zones() as $z) {
                $zone = new WC_Shipping_Zone($z['id']);
                foreach ($zone->get_shipping_methods(true) as $m) {
                    if ($m->id === 'flat_rate') {
                        return max(0.0, (float) $m->get_option('cost', 45));
                    }
                }
            }
        }
        return 45.0;
    }

    /**
     * Compute authoritative server-side checkout breakdown from live WC()->cart + server clock prices.
     */
    public static function compute_live_summary(string $deliveryMethod = 'standard', bool $wantInstall = false): array {
        if (class_exists('SDBO_Promotions')) {
            SDBO_Promotions::flush_cache();
        }
        $items = [];
        $errors = [];
        $subtotal = 0.0;
        $totalUnits = 0;

        if (!function_exists('WC') || !WC()->cart) {
            return ['items' => [], 'errors' => ['Panier indisponible.'], 'subtotal' => 0, 'total' => 0, 'signature' => ''];
        }

        // Force WC cart to re-read live server-clock prices
        foreach (WC()->cart->get_cart() as $cartKey => $cartItem) {
            $prodId = (int) ($cartItem['product_id'] ?? 0);
            $varId = (int) ($cartItem['variation_id'] ?? 0);
            $qty = max(1, (int) ($cartItem['quantity'] ?? 1));
            $targetId = $varId > 0 ? $varId : $prodId;
            $product = wc_get_product($targetId);

            if (!$product instanceof WC_Product || $product->get_status() !== 'publish') {
                $errors[] = 'Un produit de votre panier n’est plus disponible.';
                continue;
            }
            if (!$product->is_in_stock()) {
                $errors[] = sprintf('« %s » est actuellement en rupture de stock.', $product->get_name());
                continue;
            }
            if ($product->managing_stock()) {
                $avail = (int) $product->get_stock_quantity();
                if ($avail < $qty) {
                    $errors[] = sprintf('Stock insuffisant pour « %s » (%d disponible(s), %d demandé(s)).', $product->get_name(), $avail, $qty);
                    continue;
                }
            }

            $pricing = class_exists('SDBO_Promotions')
                ? SDBO_Promotions::get_pricing($product)
                : [
                    'regular_price'   => (float) $product->get_regular_price(),
                    'effective_price' => (float) $product->get_price(),
                    'is_discounted'   => $product->is_on_sale(),
                    'discount_amount' => max(0.0, (float) $product->get_regular_price() - (float) $product->get_price()),
                    'source'          => 'regular',
                ];

            $unitPrice = (float) $pricing['effective_price'];
            $regularPrice = (float) $pricing['regular_price'];
            $lineTotal = round($unitPrice * $qty, 2);
            $subtotal += $lineTotal;
            $totalUnits += $qty;

            // Variant photo first, then main product photo
            $imgId = (int) $product->get_image_id();
            if ($imgId <= 0 && $varId > 0 && $prodId > 0) {
                $parentProd = wc_get_product($prodId);
                if ($parentProd instanceof WC_Product) {
                    $imgId = (int) $parentProd->get_image_id();
                }
            }
            $thumbUrl = $imgId > 0
                ? ((string) wp_get_attachment_image_url($imgId, 'thumbnail'))
                : (get_template_directory_uri() . '/assets/img/product-placeholder.svg');

            // Selected variant attributes & model metadata
            $details = [];
            if (!empty($cartItem['variation']) && is_array($cartItem['variation'])) {
                foreach ($cartItem['variation'] as $attrKey => $attrVal) {
                    if ($attrVal === '') continue;
                    $cleanKey = str_replace('attribute_', '', $attrKey);
                    $label = wc_attribute_label($cleanKey, $product);
                    $details[] = ucfirst($label) . ' : ' . $attrVal;
                }
            }
            $model = (string) get_post_meta($prodId, '_sdbo_model', true);
            if ($model !== '' && !str_contains(implode(' ', $details), $model)) {
                $details[] = 'Modèle : ' . $model;
            }
            $cap = (string) get_post_meta($prodId, '_sdbo_capacity', true);
            if ($cap !== '' && !str_contains(implode(' ', $details), $cap)) {
                $details[] = $cap;
            }

            $sku = (string) $product->get_sku();
            if ($sku === '' && $prodId > 0) {
                $parentP = wc_get_product($prodId);
                $sku = $parentP ? (string) $parentP->get_sku() : '';
            }
            $ref = $sku !== '' ? $sku : ('#' . $targetId);

            $items[] = [
                'cart_key'      => $cartKey,
                'product_id'    => $prodId,
                'variation_id'  => $varId,
                'variation'     => is_array($cartItem['variation'] ?? null) ? $cartItem['variation'] : [],
                'ref'           => $ref,
                'name'          => $product->get_name(),
                'details'       => implode(' · ', $details),
                'qty'           => $qty,
                'regular_price' => $regularPrice,
                'unit_price'    => $unitPrice,
                'discount_unit' => max(0.0, $regularPrice - $unitPrice),
                'promo_source'  => (string) ($pricing['source'] ?? 'regular'),
                'line_total'    => $lineTotal,
                'image_id'      => $imgId,
                'thumb_url'     => $thumbUrl,
            ];
        }

        $storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ';
        $isPickup = ($deliveryMethod === 'pickup');
        $shippingTotal = $isPickup ? 0.0 : self::get_standard_shipping_cost();
        $deliveryLabel = $isPickup
            ? ('Retrait en magasin ' . $storeName . ' (Gratuit)')
            : 'Livraison standard Maroc (Paiement à la livraison)';

        $fees = [];
        $feesTotal = 0.0;
        $instEnabled = (function_exists('sdbo_setting') ? sdbo_setting('installation_enabled', '1') : '1') === '1';
        if ($instEnabled && $wantInstall) {
            $instFee = max(0.0, (float) (function_exists('sdbo_setting') ? sdbo_setting('installation_fee', '150') : '150'));
            $instLabel = function_exists('sdbo_setting') ? sdbo_setting('installation_label', "Frais d'installation") : "Frais d'installation";
            if ($instFee > 0) {
                $fees[] = ['label' => $instLabel, 'amount' => $instFee];
                $feesTotal += $instFee;
            }
        }
        $codFee = max(0.0, (float) (function_exists('sdbo_setting') ? sdbo_setting('cod_fee', '0') : '0'));
        if ($codFee > 0) {
            $fees[] = ['label' => 'Frais de paiement à la livraison', 'amount' => $codFee];
            $feesTotal += $codFee;
        }

        $total = round($subtotal + $shippingTotal + $feesTotal, 2);

        // Deterministic pricing signature so ANY change in unit price, promo expiry, quantity, or fee is caught
        $sigParts = [$deliveryMethod, $wantInstall ? '1' : '0', number_format($shippingTotal, 2), number_format($feesTotal, 2), number_format($total, 2)];
        foreach ($items as $it) {
            $sigParts[] = $it['product_id'] . ':' . $it['variation_id'] . ':' . $it['qty'] . ':' . number_format($it['unit_price'], 2);
        }
        $signature = hash('sha256', implode('|', $sigParts));

        return [
            'items'           => $items,
            'errors'          => $errors,
            'total_units'     => $totalUnits,
            'subtotal'        => $subtotal,
            'delivery_method' => $deliveryMethod,
            'delivery_label'  => $deliveryLabel,
            'shipping_total'  => $shippingTotal,
            'fees'            => $fees,
            'fees_total'      => $feesTotal,
            'total'           => $total,
            'currency'        => 'MAD',
            'signature'       => $signature,
        ];
    }

    public static function ajax_quote(): void {
        $delivery = sanitize_key((string) ($_POST['delivery_method'] ?? 'standard'));
        $install = !empty($_POST['want_installation']);
        $summary = self::compute_live_summary($delivery, $install);
        wp_send_json_success([
            'summary'      => $summary,
            'summary_html' => self::render_summary_inner_html($summary),
        ]);
    }

    public static function ajax_submit_order(): void {
        check_ajax_referer('sdbo_wa_checkout', 'nonce');

        $checkoutToken = sanitize_text_field(wp_unslash($_POST['checkout_token'] ?? ''));
        $customerName  = sanitize_text_field(wp_unslash($_POST['customer_name'] ?? ''));
        $customerPhone = sanitize_text_field(wp_unslash($_POST['customer_phone'] ?? ''));
        $delivery      = sanitize_key((string) ($_POST['delivery_method'] ?? 'standard'));
        $address       = sanitize_text_field(wp_unslash($_POST['customer_address'] ?? ''));
        $city          = sanitize_text_field(wp_unslash($_POST['customer_city'] ?? ''));
        $region        = sanitize_text_field(wp_unslash($_POST['customer_region'] ?? ''));
        $notes         = sanitize_textarea_field(wp_unslash($_POST['customer_notes'] ?? ''));
        $wantInstall   = !empty($_POST['want_installation']);
        $expectedSig   = sanitize_text_field(wp_unslash($_POST['expected_signature'] ?? ''));
        $expectedTotal = isset($_POST['expected_total']) ? (float) $_POST['expected_total'] : -1.0;

        // 1. Idempotency check FIRST (handles double-clicks, refreshes, retries cleanly!)
        if ($checkoutToken !== '') {
            $existing = self::find_order_by_checkout_token($checkoutToken);
            if ($existing instanceof WC_Order) {
                wp_send_json_success(self::build_confirmation_payload($existing, true));
            }
        }

        // Acquire short lock to prevent race-condition double clicks
        $lockKey = 'sdbo_ck_lock_' . md5($checkoutToken ?: session_id());
        if ($checkoutToken !== '' && get_transient($lockKey)) {
            // Brief wait & re-check if first request just committed
            usleep(350000);
            $existing = self::find_order_by_checkout_token($checkoutToken);
            if ($existing instanceof WC_Order) {
                wp_send_json_success(self::build_confirmation_payload($existing, true));
            }
        }
        if ($checkoutToken !== '') {
            set_transient($lockKey, '1', 15);
        }

        try {
            // 2. Validate customer fields (address required when delivery requires one)
            if ($customerName === '') {
                wp_send_json_error(['message' => 'Veuillez saisir votre nom complet.']);
            }
            $phoneDigits = preg_replace('/[^0-9+]/', '', $customerPhone);
            if (strlen(preg_replace('/[^0-9]/', '', $phoneDigits)) < 8) {
                wp_send_json_error(['message' => 'Veuillez saisir un numéro de téléphone valide.']);
            }
            if ($delivery !== 'pickup') {
                if ($address === '' || $city === '') {
                    wp_send_json_error(['message' => 'Veuillez renseigner votre adresse et votre ville pour la livraison.']);
                }
            }

            // 3. Authoritative server recalculation of stock, quantities, active promotions & fees
            $summary = self::compute_live_summary($delivery, $wantInstall);
            if (empty($summary['items'])) {
                wp_send_json_error(['message' => 'Votre panier est vide. Veuillez ajouter un produit avant de commander.']);
            }
            if (!empty($summary['errors'])) {
                wp_send_json_error([
                    'message'      => implode(' ', $summary['errors']),
                    'summary_html' => self::render_summary_inner_html($summary),
                    'summary'      => $summary,
                ]);
            }

            // 4. Detect price / promotion / delivery fee change since customer viewed checkout
            if (
                $expectedSig !== '' && $expectedSig !== $summary['signature']
                || ($expectedTotal >= 0 && abs($expectedTotal - (float) $summary['total']) > 0.01)
            ) {
                wp_send_json_success([
                    'price_changed' => true,
                    'old_total_fmt' => sdbo_money(max(0, $expectedTotal)),
                    'new_total_fmt' => sdbo_money($summary['total']),
                    'new_total'     => $summary['total'],
                    'new_signature' => $summary['signature'],
                    'summary_html'  => self::render_summary_inner_html($summary),
                    'message'       => sprintf(
                        'Le total de votre commande a changé (%s → %s) suite à une mise à jour de prix ou d’offre. Vérifiez le nouveau récapitulatif puis cliquez sur « Commander » pour confirmer.',
                        sdbo_money(max(0, $expectedTotal)),
                        sdbo_money($summary['total'])
                    ),
                ]);
            }

            // 5. Re-check idempotency right before saving
            if ($checkoutToken !== '') {
                $existing = self::find_order_by_checkout_token($checkoutToken);
                if ($existing instanceof WC_Order) {
                    wp_send_json_success(self::build_confirmation_payload($existing, true));
                }
            }

            // 6. Save WC_Order atomically with frozen prices, snapshot, channel=whatsapp, status=on-hold
            $order = wc_create_order(['customer_id' => 0]);
            if (is_wp_error($order) || !$order instanceof WC_Order) {
                throw new RuntimeException('Impossible de créer la commande pour le moment.');
            }

            $nameParts = preg_split('/\s+/', trim($customerName), 2);
            $firstName = $nameParts[0] ?? $customerName;
            $lastName  = $nameParts[1] ?? '';

            $order->set_currency('MAD');
            $order->set_billing_first_name($firstName);
            $order->set_billing_last_name($lastName);
            $order->set_billing_phone($customerPhone);
            $order->set_billing_country('MA');
            $order->set_billing_address_1($delivery === 'pickup' ? 'Retrait en magasin' : $address);
            $order->set_billing_city($delivery === 'pickup' ? 'Magasin' : $city);
            if ($region !== '') {
                $order->set_billing_state($region);
            }

            if ($notes !== '') {
                $order->set_customer_note($notes);
            }

            // Add every product/variation line with frozen unit price & variant attributes
            foreach ($summary['items'] as $it) {
                $targetId = $it['variation_id'] > 0 ? $it['variation_id'] : $it['product_id'];
                $prod = wc_get_product($targetId);
                if (!$prod instanceof WC_Product) {
                    throw new RuntimeException('Un produit du panier est introuvable.');
                }
                $item = new WC_Order_Item_Product();
                $item->set_product($prod);
                $item->set_quantity($it['qty']);
                $item->set_subtotal($it['regular_price'] > 0 ? ($it['regular_price'] * $it['qty']) : $it['line_total']);
                $item->set_total($it['line_total']);
                if (!empty($it['variation'])) {
                    foreach ($it['variation'] as $attrKey => $attrVal) {
                        if ($attrVal !== '') {
                            $item->add_meta_data(str_replace('attribute_', '', $attrKey), $attrVal, true);
                        }
                    }
                }
                $item->add_meta_data('_sdbo_frozen_ref', $it['ref'], true);
                $item->add_meta_data('_sdbo_frozen_unit_price', $it['unit_price'], true);
                $item->add_meta_data('_sdbo_frozen_regular_price', $it['regular_price'], true);
                $item->add_meta_data('_sdbo_frozen_promo_source', $it['promo_source'], true);
                $item->add_meta_data('_sdbo_frozen_image_id', $it['image_id'], true);
                $order->add_item($item);
            }

            // Add shipping line
            $shipItem = new WC_Order_Item_Shipping();
            $shipItem->set_method_title($summary['delivery_label']);
            $shipItem->set_method_id($delivery === 'pickup' ? 'local_pickup' : 'flat_rate');
            $shipItem->set_total($summary['shipping_total']);
            $order->add_item($shipItem);

            // Add optional fees (installation / COD)
            foreach ($summary['fees'] as $fee) {
                $feeItem = new WC_Order_Item_Fee();
                $feeItem->set_name($fee['label']);
                $feeItem->set_total($fee['amount']);
                $order->add_item($feeItem);
            }

            $order->set_payment_method('cod');
            $order->set_payment_method_title('Paiement à la livraison (espèces) · WhatsApp');
            $order->calculate_totals(false);
            $order->set_total($summary['total']);

            $pdfToken = bin2hex(random_bytes(32));
            $storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ';

            // Save first so order ID / order number exists
            $order->set_status('on-hold', 'Commande invité enregistrée (canal WhatsApp — En attente de confirmation).');
            $order->save();

            $regionsMap = class_exists('SDBO_COD_Guest') ? (SDBO_COD_Guest::register_morocco_regions([])['MA'] ?? []) : [];
            $regionLabel = ($region !== '' && isset($regionsMap[$region])) ? $regionsMap[$region] : $region;
            $fullAddr = $delivery === 'pickup'
                ? ('Retrait en magasin ' . $storeName)
                : trim(implode(', ', array_filter([$address, $city, $regionLabel])));

            $snapshot = [
                'order_number'     => (string) $order->get_order_number(),
                'created_at'       => date_i18n('d/m/Y à H:i'),
                'store_name'       => $storeName,
                'store_phone'      => function_exists('sdbo_setting') ? sdbo_setting('phone', '') : '',
                'store_whatsapp'   => function_exists('sdbo_setting') ? sdbo_setting('whatsapp', '') : '',
                'store_address'    => function_exists('sdbo_setting') ? sdbo_setting('address', '') : '',
                'customer_name'    => $customerName,
                'customer_phone'   => $customerPhone,
                'delivery_method'  => $delivery,
                'delivery_label'   => $summary['delivery_label'],
                'delivery_address' => $fullAddr,
                'currency'         => 'MAD',
                'total_units'      => $summary['total_units'],
                'subtotal'         => $summary['subtotal'],
                'shipping_total'   => $summary['shipping_total'],
                'fees'             => $summary['fees'],
                'total'            => $summary['total'],
                'items'            => $summary['items'],
            ];

            $order->update_meta_data('_sdbo_order_channel', 'whatsapp');
            $order->update_meta_data('_sdbo_delivery_mode', $deliveryMode);
            $order->update_meta_data('_sdbo_checkout_token', $checkoutToken);
            $order->update_meta_data('_sdbo_pdf_token', $pdfToken);
            $order->update_meta_data('_sdbo_cod_paid', 'unpaid');
            $order->update_meta_data('_sdbo_order_snapshot', wp_json_encode($snapshot, JSON_UNESCAPED_UNICODE));
            if ($wantInstall) {
                $order->update_meta_data('_sdbo_installation_requested', 'yes');
                $order->update_meta_data('_sdbo_installation_fee', (float) (function_exists('sdbo_setting') ? sdbo_setting('installation_fee', '150') : '150'));
            }
            $order->save();

            // Store fast token -> order_id index for guaranteed idempotency across retries & refreshes
            if ($checkoutToken !== '') {
                set_transient('sdbo_tok_oid_' . md5($checkoutToken), (int) $order->get_id(), DAY_IN_SECONDS);
            }

            // Reduce stock cleanly
            if (function_exists('wc_reduce_stock_levels')) {
                wc_reduce_stock_levels($order->get_id());
            }

            // Clear cart and rotate idempotency token so a later intentional purchase creates a new order
            if (WC()->cart) {
                WC()->cart->empty_cart();
            }
            self::rotate_checkout_token();

            wp_send_json_success(self::build_confirmation_payload($order, false));
        } catch (Throwable $e) {
            // Preserve cart on failure!
            wp_send_json_error(['message' => 'Erreur lors de l’enregistrement : ' . $e->getMessage() . ' Votre panier a été conservé.']);
        } finally {
            if ($checkoutToken !== '') {
                delete_transient($lockKey);
            }
        }
    }

    private static function find_order_by_checkout_token(string $token): ?WC_Order {
        if ($token === '' || !function_exists('wc_get_order')) {
            return null;
        }
        $cachedOid = (int) get_transient('sdbo_tok_oid_' . md5($token));
        if ($cachedOid > 0) {
            $o = wc_get_order($cachedOid);
            if ($o instanceof WC_Order && hash_equals((string) $o->get_meta('_sdbo_checkout_token'), $token)) {
                return $o;
            }
        }
        if (function_exists('wc_get_orders')) {
            $found = wc_get_orders([
                'limit'      => 1,
                'meta_query' => [
                    [
                        'key'     => '_sdbo_checkout_token',
                        'value'   => $token,
                        'compare' => '=',
                    ],
                ],
                'orderby'    => 'date',
                'order'      => 'DESC',
            ]);
            if (!empty($found) && $found[0] instanceof WC_Order) {
                return $found[0];
            }
        }
        return null;
    }

    public static function build_confirmation_payload(WC_Order $order, bool $deduplicated): array {
        $num = (string) $order->get_order_number();
        $pdfToken = (string) $order->get_meta('_sdbo_pdf_token');
        $pdfUrl = SDBO_Order_PDF::get_guest_pdf_url($order, false);
        $pdfDlUrl = SDBO_Order_PDF::get_guest_pdf_url($order, true);
        $confirmUrl = add_query_arg([
            'order' => $order->get_id(),
            'token' => $pdfToken,
        ], wc_get_checkout_url());

        $waDigits = preg_replace('/[^0-9]/', '', function_exists('sdbo_setting') ? sdbo_setting('whatsapp', '') : '');
        $waText = 'Bonjour, voici ma commande n° ' . $num . '.';
        $waUrl = (strlen($waDigits) >= 8 && strlen($waDigits) <= 15)
            ? ('https://wa.me/' . $waDigits . '?text=' . rawurlencode($waText))
            : ('https://wa.me/?text=' . rawurlencode($waText));

        return [
            'ok'               => true,
            'deduplicated'     => $deduplicated,
            'order_id'         => $order->get_id(),
            'order_number'     => $num,
            'pdf_filename'     => 'Commande-' . preg_replace('/[^A-Za-z0-9_-]/', '', $num) . '.pdf',
            'pdf_url'          => $pdfUrl,
            'pdf_download_url' => $pdfDlUrl,
            'whatsapp_url'     => $waUrl,
            'whatsapp_number'  => $waDigits !== '' ? ('+' . $waDigits) : '',
            'whatsapp_text'    => $waText,
            'confirm_url'      => $confirmUrl,
        ];
    }

    private static function render_summary_inner_html(array $summary): string {
        ob_start();
        ?>
        <div class="sdbo-ck-items">
            <?php foreach ($summary['items'] as $it): ?>
                <div class="sdbo-ck-item">
                    <img src="<?php echo esc_url($it['thumb_url']); ?>" alt="<?php echo esc_attr($it['name']); ?>">
                    <div class="sdbo-ck-item-info">
                        <strong><?php echo esc_html($it['name']); ?></strong>
                        <small class="sdbo-ck-ref">Réf : <?php echo esc_html($it['ref']); ?><?php if ($it['details']): ?> · <?php echo esc_html($it['details']); ?><?php endif; ?></small>
                        <div class="sdbo-ck-item-meta">
                            <span>Qté : <strong><?php echo esc_html((string) $it['qty']); ?></strong></span>
                            <span>
                                <?php if ($it['discount_unit'] > 0): ?>
                                    <del class="muted"><?php echo esc_html(sdbo_money($it['regular_price'])); ?></del>
                                <?php endif; ?>
                                <strong><?php echo esc_html(sdbo_money($it['unit_price'])); ?></strong> / u.
                            </span>
                        </div>
                    </div>
                    <div class="sdbo-ck-item-total"><?php echo esc_html(sdbo_money($it['line_total'])); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="sdbo-ck-totals">
            <div><span>Articles (<?php echo esc_html((string) $summary['total_units']); ?> unité<?php echo $summary['total_units'] > 1 ? 's' : ''; ?>)</span><strong><?php echo esc_html(sdbo_money($summary['subtotal'])); ?></strong></div>
            <div><span><?php echo esc_html($summary['delivery_label']); ?></span><strong><?php echo $summary['shipping_total'] > 0 ? esc_html(sdbo_money($summary['shipping_total'])) : 'Gratuit'; ?></strong></div>
            <?php foreach ($summary['fees'] as $fee): ?>
                <div><span><?php echo esc_html($fee['label']); ?></span><strong>+<?php echo esc_html(sdbo_money($fee['amount'])); ?></strong></div>
            <?php endforeach; ?>
            <div class="sdbo-ck-grand"><span>Total à payer</span><strong><?php echo esc_html(sdbo_money($summary['total'])); ?></strong></div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function render_checkout_page(): string {
        // 1. Confirmation screen if ?order=...&token=... is present (idempotent on refresh!)
        if (!empty($_GET['order']) && !empty($_GET['token'])) {
            $oid = absint($_GET['order']);
            $tok = sanitize_text_field((string) $_GET['token']);
            $order = function_exists('wc_get_order') ? wc_get_order($oid) : null;
            if ($order instanceof WC_Order) {
                $expected = (string) $order->get_meta('_sdbo_pdf_token');
                if ($expected !== '' && hash_equals($expected, $tok)) {
                    return self::render_confirmation_screen($order);
                }
            }
        }

        // 2. Empty cart state
        $summary = self::compute_live_summary('standard', false);
        if (empty($summary['items'])) {
            $shopUrl = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/boutique/');
            return '<div class="panel" style="padding:32px;border-radius:18px;text-align:center;max-width:600px;margin:24px auto;">'
                . '<h2>Votre panier est vide.</h2>'
                . '<p>Ajoutez des produits à votre panier pour passer commande sans créer de compte.</p>'
                . '<a class="btn" href="' . esc_url($shopUrl) . '">Explorer la boutique →</a></div>';
        }

        $storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ';
        $shipCost = self::get_standard_shipping_cost();
        $instEnabled = (function_exists('sdbo_setting') ? sdbo_setting('installation_enabled', '1') : '1') === '1';
        $instLabel = function_exists('sdbo_setting') ? sdbo_setting('installation_label', 'Installation à domicile par un technicien') : 'Installation à domicile';
        $instFee = max(0.0, (float) (function_exists('sdbo_setting') ? sdbo_setting('installation_fee', '150') : '150'));
        $regions = class_exists('SDBO_COD_Guest') ? (SDBO_COD_Guest::register_morocco_regions([])['MA'] ?? []) : [];
        $checkoutToken = self::get_checkout_token();
        $cartUrl = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/panier/');

        ob_start();
        ?>
        <div class="sdbo-wa-checkout" id="sdbo-wa-checkout">
            <div class="notice sdbo-guest-notice" role="status">
                <strong>Commande rapide sans compte :</strong> vérifiez votre panier, renseignez vos coordonnées puis cliquez sur <strong>Commander</strong> pour générer le PDF de commande et le transmettre sur WhatsApp.
            </div>

            <div id="sdbo-ck-alert" class="notice sdbo-ck-alert" role="alert" hidden></div>

            <form id="sdbo-wa-checkout-form" class="sdbo-ck-grid" novalidate>
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce('sdbo_wa_checkout')); ?>">
                <input type="hidden" name="checkout_token" value="<?php echo esc_attr($checkoutToken); ?>">
                <input type="hidden" name="expected_total" id="sdbo-expected-total" value="<?php echo esc_attr((string) $summary['total']); ?>">
                <input type="hidden" name="expected_signature" id="sdbo-expected-signature" value="<?php echo esc_attr($summary['signature']); ?>">

                <div class="panel sdbo-ck-form-panel">
                    <span class="eyebrow">VOS COORDONNÉES</span>
                    <h2>Informations de livraison</h2>

                    <div class="sdbo-form-stack">
                        <label>Nom complet *
                            <input type="text" name="customer_name" required autocomplete="name" placeholder="Ex. Youssef Bennani">
                        </label>
                        <label>Téléphone / WhatsApp *
                            <input type="tel" name="customer_phone" required autocomplete="tel" placeholder="Ex. 06 61 00 00 00">
                        </label>

                        <fieldset class="sdbo-delivery-fieldset">
                            <legend>Mode de réception</legend>
                            <label class="sdbo-radio-card">
                                <input type="radio" name="delivery_method" value="standard" checked>
                                <span>
                                    <strong>Livraison standard Maroc</strong>
                                    <small><?php echo $shipCost > 0 ? esc_html(sdbo_money($shipCost)) : 'Gratuit'; ?> · Paiement à la livraison</small>
                                </span>
                            </label>
                            <label class="sdbo-radio-card">
                                <input type="radio" name="delivery_method" value="pickup">
                                <span>
                                    <strong>Retrait en magasin <?php echo esc_html($storeName); ?></strong>
                                    <small>Gratuit · Aucune adresse de livraison requise</small>
                                </span>
                            </label>
                        </fieldset>

                        <div id="sdbo-address-fields" class="sdbo-form-stack">
                            <label>Adresse de livraison *
                                <input type="text" name="customer_address" id="sdbo-customer-address" required autocomplete="street-address" placeholder="N°, rue, quartier...">
                            </label>
                            <div class="sdbo-form-grid">
                                <label>Ville *
                                    <input type="text" name="customer_city" id="sdbo-customer-city" required autocomplete="address-level2" placeholder="Casablanca, Rabat, Tanger...">
                                </label>
                                <label>Région
                                    <select name="customer_region">
                                        <option value="">Choisir une région</option>
                                        <?php foreach ($regions as $code => $rLabel): ?>
                                            <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($rLabel); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                        </div>

                        <?php if ($instEnabled): ?>
                            <label class="sdbo-check-label sdbo-install-box">
                                <input type="checkbox" name="want_installation" id="sdbo-want-install" value="1">
                                <span><strong><?php echo esc_html($instLabel); ?></strong> (<?php echo $instFee > 0 ? '+' . esc_html(sdbo_money($instFee)) : 'Gratuit'; ?>)</span>
                            </label>
                        <?php endif; ?>

                        <label>Remarque (facultatif)
                            <textarea name="customer_notes" rows="2" placeholder="Étage, créneau souhaité, précision..."></textarea>
                        </label>
                    </div>
                </div>

                <aside class="panel sdbo-ck-summary-panel">
                    <div class="title-row" style="margin-bottom:14px;">
                        <div>
                            <span class="eyebrow">RÉCAPITULATIF</span>
                            <h2 style="margin:0;">Votre commande</h2>
                        </div>
                        <a href="<?php echo esc_url($cartUrl); ?>" style="font-size:13px;">Modifier le panier</a>
                    </div>

                    <div id="sdbo-ck-summary-body">
                        <?php echo self::render_summary_inner_html($summary); ?>
                    </div>

                    <p class="sdbo-ck-cod-hint">Paiement en espèces à la livraison · Validation finale sur WhatsApp avec le PDF de commande.</p>

                    <button type="submit" id="sdbo-commander-btn" class="btn sdbo-commander-btn">Commander</button>
                </aside>
            </form>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function render_confirmation_screen(WC_Order $order): string {
        $payload = self::build_confirmation_payload($order, false);
        $snap = SDBO_Order_PDF::get_order_snapshot($order);
        $shopUrl = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/boutique/');

        ob_start();
        ?>
        <section class="sdbo-order-confirm panel" id="sdbo-order-confirm"
                 data-pdf-url="<?php echo esc_url($payload['pdf_url']); ?>"
                 data-pdf-filename="<?php echo esc_attr($payload['pdf_filename']); ?>"
                 data-wa-text="<?php echo esc_attr($payload['whatsapp_text']); ?>">
            <span class="eyebrow">COMMANDE ENREGISTRÉE · EN ATTENTE DE CONFIRMATION</span>
            <h1>Commande n° #<?php echo esc_html($payload['order_number']); ?></h1>
            <p class="sdbo-confirm-lead">
                Votre commande est bien enregistrée en attente de confirmation. Transmettez maintenant le document PDF ci-dessous sur le WhatsApp de la boutique
                <?php if ($payload['whatsapp_number']): ?>
                    (<strong><?php echo esc_html($payload['whatsapp_number']); ?></strong>)
                <?php endif; ?>.
            </p>

            <div id="sdbo-share-status" class="notice" role="status" hidden></div>

            <div class="sdbo-confirm-actions">
                <button type="button" id="sdbo-share-pdf-btn" class="btn" hidden>Partager le PDF</button>
                <a class="btn" id="sdbo-download-pdf-btn" href="<?php echo esc_url($payload['pdf_download_url']); ?>" download="<?php echo esc_attr($payload['pdf_filename']); ?>">Télécharger le PDF</a>
                <a class="btn outline" id="sdbo-open-whatsapp-btn" href="<?php echo esc_url($payload['whatsapp_url']); ?>" target="_blank" rel="noopener noreferrer">Ouvrir WhatsApp</a>
            </div>

            <p class="sdbo-confirm-hint">
                Téléchargez le PDF de votre commande puis joignez-le dans la conversation WhatsApp de la boutique<?php if ($payload['whatsapp_number']): ?> (<strong><?php echo esc_html($payload['whatsapp_number']); ?></strong>)<?php endif; ?>.
            </p>

            <div class="sdbo-confirm-recap">
                <div class="sdbo-confirm-meta">
                    <div><strong>Client :</strong> <?php echo esc_html($snap['customer_name']); ?> · <?php echo esc_html($snap['customer_phone']); ?></div>
                    <div><strong>Réception :</strong> <?php echo esc_html($snap['delivery_label']); ?> — <?php echo esc_html($snap['delivery_address']); ?></div>
                    <div><strong>Statut :</strong> En attente de confirmation (Paiement à la livraison)</div>
                </div>
                <div class="sdbo-ck-totals" style="margin-top:14px;">
                    <div><span>Nombre d’unités</span><strong><?php echo esc_html((string) $snap['total_units']); ?></strong></div>
                    <div><span>Sous-total</span><strong><?php echo esc_html(sdbo_money($snap['subtotal'])); ?></strong></div>
                    <div><span>Livraison</span><strong><?php echo $snap['shipping_total'] > 0 ? esc_html(sdbo_money($snap['shipping_total'])) : 'Gratuit'; ?></strong></div>
                    <?php foreach (($snap['fees'] ?? []) as $fee): ?>
                        <div><span><?php echo esc_html($fee['label']); ?></span><strong>+<?php echo esc_html(sdbo_money($fee['amount'])); ?></strong></div>
                    <?php endforeach; ?>
                    <div class="sdbo-ck-grand"><span>Total final</span><strong><?php echo esc_html(sdbo_money($snap['total'])); ?></strong></div>
                </div>
            </div>

            <p style="margin-top:20px;"><a href="<?php echo esc_url($shopUrl); ?>">← Continuer mes achats</a></p>
        </section>
        <?php
        return (string) ob_get_clean();
    }
}
