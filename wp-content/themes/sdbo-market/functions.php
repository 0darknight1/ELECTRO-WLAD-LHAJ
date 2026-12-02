<?php
if (!defined('ABSPATH')) {
    exit;
}

add_action('after_setup_theme', function () {
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support('html5', ['search-form', 'comment-form', 'comment-list', 'gallery', 'caption']);
    add_theme_support('woocommerce');
    add_theme_support('wc-product-gallery-zoom');
    add_theme_support('wc-product-gallery-lightbox');
    add_theme_support('wc-product-gallery-slider');
});

/**
 * Enqueue the exact SDBO Market v2.7.2 CSS stack + WooCommerce bridge CSS & JS.
 */
add_action('wp_enqueue_scripts', function () {
    $uri = get_template_directory_uri();
    $ver = '3.0.1';

    $css_files = [
        'sdbo-site'           => 'site.css',
        'sdbo-intelligent'    => 'intelligent.css',
        'sdbo-v2'             => 'v2.css',
        'sdbo-market'         => 'sdbo-market.css',
        'sdbo-sky-v25'        => 'sky-market-v2.5.css',
        'sdbo-polish-v26'     => 'sdbo-polish-v2.6.css',
        'sdbo-bf-v261'        => 'black-friday-prices-v2.6.1.css',
        'sdbo-social-v263'    => 'social-bar-v2.6.3.css',
        'sdbo-actions-v264'   => 'catalog-actions-v2.6.4.css',
        'sdbo-redwhite-v27'   => 'red-white-v2.7.css',
        'sdbo-redwhite-v271'  => 'red-white-v2.7.1-final.css',
        'sdbo-guest-v272'     => 'guest-checkout-v2.7.2.css',
        'sdbo-woo-bridge'     => 'woocommerce-sdbo.css',
    ];

    $deps = [];
    foreach ($css_files as $handle => $file) {
        wp_enqueue_style($handle, $uri . '/assets/css/' . $file, $deps, $ver);
        $deps = [$handle];
    }

    wp_enqueue_script('sdbo-woo-js', $uri . '/assets/js/sdbo-woo.js', [], $ver, true);
    wp_localize_script('sdbo-woo-js', 'SDBO_CONFIG', [
        'ajaxUrl'    => admin_url('admin-ajax.php'),
        'restUrl'    => esc_url_raw(rest_url('sdbo/v1')),
        'nonce'      => wp_create_nonce('sdbo_woo_nonce'),
        'cartUrl'    => function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/panier/'),
        'checkoutUrl'=> function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/commande/'),
        'shopUrl'    => function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/boutique/'),
    ]);
});

/**
 * Display "MAD" instead of RTL Arabic "د.م." so French WooCommerce prices match SDBO Market cleanly.
 */
add_filter('woocommerce_currency_symbol', function (string $symbol, string $currency): string {
    if ($currency === 'MAD') {
        return 'MAD';
    }
    return $symbol;
}, 10, 2);

/**
 * Add shop-page or admin-page body class matching SDBO Market v2.7.2.1.
 */
add_filter('body_class', function (array $classes): array {
    if (is_page('administration') && class_exists('SDBO_Custom_Admin') && SDBO_Custom_Admin::can_access()) {
        $classes[] = 'admin-page';
    } else {
        $classes[] = 'shop-page';
    }
    return $classes;
});

/**
 * Redirect store admins straight to the custom SDBO Market /administration/ panel on login.
 */
add_filter('login_redirect', function ($redirect_to, $requested_redirect_to, $user) {
    if ($user instanceof WP_User && (user_can($user, 'manage_woocommerce') || user_can($user, 'manage_options'))) {
        return home_url('/administration/');
    }
    return $redirect_to;
}, 10, 3);

/**
 * Render HTML inside the slide-out Cart Drawer.
 */
function sdbo_render_cart_drawer_html(): string {
    if (!function_exists('WC') || !WC()->cart) {
        return '<p class="cart-panel-empty">Votre panier est vide.</p>';
    }
    $items = WC()->cart->get_cart();
    ob_start();
    if (empty($items)) {
        ?>
        <div class="cart-panel-empty" style="padding:28px 10px;text-align:center;">
            <p>Votre panier est actuellement vide.</p>
            <a class="btn small" href="<?php echo esc_url(wc_get_page_permalink('shop')); ?>">Explorer le catalogue →</a>
        </div>
        <?php
    } else {
        echo '<div class="sdbo-drawer-items">';
        foreach ($items as $cart_key => $item) {
            $product = $item['data'] ?? null;
            if (!$product instanceof WC_Product) {
                continue;
            }
            $qty = (int) $item['quantity'];
            $imgId = (int) $product->get_image_id();
            if ($imgId <= 0 && !empty($item['product_id'])) {
                $parentP = wc_get_product((int) $item['product_id']);
                $imgId = $parentP ? (int) $parentP->get_image_id() : 0;
            }
            $img = ($imgId > 0 ? wp_get_attachment_image_url($imgId, 'thumbnail') : '')
                ?: get_template_directory_uri() . '/assets/img/product-placeholder.svg';
            $unitPrice = (float) $product->get_price();
            $lineTotal = round($unitPrice * $qty, 2);
            $varParts = [];
            if (!empty($item['variation']) && is_array($item['variation'])) {
                foreach ($item['variation'] as $vk => $vv) {
                    if ($vv !== '') {
                        $varParts[] = ucfirst(wc_attribute_label(str_replace('attribute_', '', $vk), $product)) . ' : ' . $vv;
                    }
                }
            }
            ?>
            <div class="sdbo-drawer-item" data-cart-key="<?php echo esc_attr($cart_key); ?>">
                <img src="<?php echo esc_url($img); ?>" alt="<?php echo esc_attr($product->get_name()); ?>">
                <div class="sdbo-drawer-info">
                    <a href="<?php echo esc_url(get_permalink($product->get_parent_id() ?: $product->get_id())); ?>"><?php echo esc_html($product->get_name()); ?></a>
                    <?php if (!empty($varParts)): ?>
                        <small class="sdbo-drawer-variant"><?php echo esc_html(implode(' · ', $varParts)); ?></small>
                    <?php endif; ?>
                    <div class="sdbo-drawer-price">
                        <?php echo esc_html(function_exists('sdbo_money') ? sdbo_money($lineTotal) : wc_price($lineTotal)); ?>
                        <?php if ($qty > 1): ?>
                            <small class="sdbo-drawer-unit">(<?php echo esc_html(function_exists('sdbo_money') ? sdbo_money($unitPrice) : wc_price($unitPrice)); ?> / u.)</small>
                        <?php endif; ?>
                    </div>
                    <div class="sdbo-drawer-qty">
                        <button type="button" data-cart-qty-delta="-1" data-cart-key="<?php echo esc_attr($cart_key); ?>" data-current-qty="<?php echo esc_attr((string) $qty); ?>" aria-label="Diminuer">−</button>
                        <span><?php echo esc_html((string) $qty); ?></span>
                        <button type="button" data-cart-qty-delta="1" data-cart-key="<?php echo esc_attr($cart_key); ?>" data-current-qty="<?php echo esc_attr((string) $qty); ?>" aria-label="Augmenter">+</button>
                        <button type="button" class="sdbo-drawer-remove" data-cart-remove="<?php echo esc_attr($cart_key); ?>" aria-label="Retirer">Supprimer</button>
                    </div>
                </div>
            </div>
            <?php
        }
        echo '</div>';
        WC()->cart->calculate_totals();
        $subtotal = (float) WC()->cart->get_subtotal();
        ?>
        <div class="sdbo-drawer-footer">
            <div class="sdbo-drawer-total">
                <span>Sous-total</span>
                <strong><?php echo esc_html(function_exists('sdbo_money') ? sdbo_money($subtotal) : wc_price($subtotal)); ?></strong>
            </div>
            <p class="sdbo-drawer-cod-note">Paiement à la livraison (espèces) · Sans création de compte</p>
            <div class="sdbo-drawer-actions">
                <a class="btn outline small" href="<?php echo esc_url(wc_get_cart_url()); ?>">Voir le panier</a>
                <a class="btn small" href="<?php echo esc_url(wc_get_checkout_url()); ?>">Commander</a>
            </div>
        </div>
        <?php
    }
    return (string) ob_get_clean();
}

function sdbo_ajax_cart_response(string $message = ''): void {
    $count = (function_exists('WC') && WC()->cart) ? (int) WC()->cart->get_cart_contents_count() : 0;
    $subtotal = (function_exists('WC') && WC()->cart) ? (float) WC()->cart->get_subtotal() : 0.0;
    wp_send_json_success([
        'count'        => $count,
        'subtotal_fmt' => function_exists('sdbo_money') ? sdbo_money($subtotal) : ($subtotal . ' MAD'),
        'html'         => sdbo_render_cart_drawer_html(),
        'message'      => $message,
    ]);
}

add_action('wp_ajax_sdbo_cart_drawer', 'sdbo_handle_cart_drawer');
add_action('wp_ajax_nopriv_sdbo_cart_drawer', 'sdbo_handle_cart_drawer');
function sdbo_handle_cart_drawer(): void {
    sdbo_ajax_cart_response();
}

add_action('wp_ajax_sdbo_cart_add', 'sdbo_handle_cart_add');
add_action('wp_ajax_nopriv_sdbo_cart_add', 'sdbo_handle_cart_add');
function sdbo_handle_cart_add(): void {
    check_ajax_referer('sdbo_woo_nonce', 'nonce');
    if (!function_exists('WC') || !WC()->cart) {
        wp_send_json_error(['message' => 'Panier indisponible.']);
    }
    $product_id = absint($_POST['product_id'] ?? 0);
    $qty = max(1, absint($_POST['quantity'] ?? 1));
    $added = WC()->cart->add_to_cart($product_id, $qty);
    if (!$added) {
        wp_send_json_error(['message' => 'Impossible d’ajouter ce produit (vérifiez le stock).']);
    }
    sdbo_ajax_cart_response('Produit ajouté au panier !');
}

add_action('wp_ajax_sdbo_cart_update', 'sdbo_handle_cart_update');
add_action('wp_ajax_nopriv_sdbo_cart_update', 'sdbo_handle_cart_update');
function sdbo_handle_cart_update(): void {
    check_ajax_referer('sdbo_woo_nonce', 'nonce');
    if (!function_exists('WC') || !WC()->cart) {
        wp_send_json_error(['message' => 'Panier indisponible.']);
    }
    $key = sanitize_text_field(wp_unslash($_POST['cart_key'] ?? ''));
    $qty = (int) ($_POST['quantity'] ?? 0);
    if ($qty <= 0) {
        WC()->cart->remove_cart_item($key);
        sdbo_ajax_cart_response('Produit retiré du panier.');
    } else {
        WC()->cart->set_quantity($key, $qty, true);
        sdbo_ajax_cart_response('Panier mis à jour.');
    }
}

/**
 * Resolve uploaded company logo / store photo URLs using the active request host & scheme.
 */
function sdbo_get_brand_media_url(string $key, string $size = 'medium'): string {
    $opts = get_option('sdbo_market_settings', []);
    $attachId = is_array($opts) ? (int) ($opts[$key] ?? 0) : 0;
    if ($attachId <= 0) {
        return '';
    }
    $url = wp_get_attachment_image_url($attachId, $size);
    return $url ? (string) $url : '';
}

/**
 * Build a safe Google Maps link URL and embed iframe URL from SDBO Market settings.
 */
function sdbo_get_google_maps_link_url(): string {
    $mapsUrl = function_exists('sdbo_setting') ? trim(sdbo_setting('maps_url', '')) : '';
    if ($mapsUrl !== '' && preg_match('#^https?://#i', $mapsUrl)) {
        return $mapsUrl;
    }
    $embed = function_exists('sdbo_setting') ? trim(sdbo_setting('maps_embed', '')) : '';
    if ($embed !== '' && !preg_match('#^https?://#i', $embed)) {
        return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($embed);
    }
    $address = function_exists('sdbo_setting') ? trim(sdbo_setting('address', 'Casablanca, Maroc')) : 'Casablanca, Maroc';
    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address);
}

function sdbo_get_google_maps_embed_url(): string {
    $embed = function_exists('sdbo_setting') ? trim(sdbo_setting('maps_embed', '')) : '';
    $mapsUrl = function_exists('sdbo_setting') ? trim(sdbo_setting('maps_url', '')) : '';
    $address = function_exists('sdbo_setting') ? trim(sdbo_setting('address', 'Casablanca, Maroc')) : 'Casablanca, Maroc';

    // 1. Direct official Google Maps embed URL
    if ($embed !== '' && preg_match('#^https://(www\.)?google\.[a-z.]+/maps/embed#i', $embed)) {
        return $embed;
    }
    // 2. Coordinates embedded in maps_embed or maps_url (e.g. @33.5731,-7.5898)
    foreach ([$embed, $mapsUrl] as $candidate) {
        if ($candidate !== '' && preg_match('/@?(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/', $candidate, $m)) {
            return 'https://maps.google.com/maps?q=' . rawurlencode($m[1] . ',' . $m[2]) . '&z=15&output=embed';
        }
    }
    // 3. Plain text query in maps_embed
    if ($embed !== '' && !preg_match('#^https?://#i', $embed)) {
        return 'https://maps.google.com/maps?q=' . rawurlencode($embed) . '&z=15&output=embed';
    }
    // 4. Fallback to store address (strip slogan after middle dot if present)
    $cleanAddr = trim(explode('·', $address)[0]);
    if ($cleanAddr === '') {
        $cleanAddr = 'Casablanca, Maroc';
    }
    return 'https://maps.google.com/maps?q=' . rawurlencode($cleanAddr) . '&z=14&output=embed';
}

/**
 * Helper to fetch distinct SDBO brands across published products.
 */
function sdbo_get_all_brands(): array {
    global $wpdb;
    $rows = $wpdb->get_col(
        "SELECT DISTINCT pm.meta_value
         FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE pm.meta_key = '_sdbo_brand' AND pm.meta_value <> '' AND p.post_type = 'product' AND p.post_status = 'publish'
         ORDER BY pm.meta_value ASC"
    );
    return array_values(array_filter(array_map('trim', (array) $rows)));
}
