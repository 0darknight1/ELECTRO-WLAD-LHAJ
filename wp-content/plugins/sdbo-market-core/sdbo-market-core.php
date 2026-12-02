<?php
/**
 * Plugin Name: SDBO Market Core (v2.7.2 WooCommerce Edition)
 * Description: Reproduit l'ensemble des fonctionnalités SDBO Market v2.7.2 sur WooCommerce : paiement à la livraison (COD) exclusif, commande invité détail, tarifs gros & devis pro, Black Friday, garanties & SAV, comparateur, favoris, recherche intelligente et conseiller.
 * Version: 2.7.2
 * Author: SDBO Market
 * Text Domain: sdbo-market
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SDBO_CORE_VERSION', '2.7.2');
define('SDBO_CORE_DIR', plugin_dir_path(__FILE__));
define('SDBO_CORE_URL', plugin_dir_url(__FILE__));

require_once SDBO_CORE_DIR . 'includes/class-sdbo-cod-guest.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-promotions.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-order-pdf.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-whatsapp-checkout.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-catalog-meta.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-admin.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-custom-admin.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-pages.php';
require_once SDBO_CORE_DIR . 'includes/class-sdbo-seeder.php';

/**
 * Helper to read SDBO Market settings with sensible defaults.
 */
function sdbo_setting(string $key, string $default = ''): string {
    $opts = get_option('sdbo_market_settings', []);
    if (is_array($opts) && array_key_exists($key, $opts) && $opts[$key] !== '') {
        return (string) $opts[$key];
    }
    return $default;
}

/**
 * Format a numeric amount in MAD matching SDBO Market style.
 */
function sdbo_money($amount): string {
    $num = (float) $amount;
    return number_format($num, 0, ',', ' ') . ' MAD';
}

/**
 * Register custom post types for SDBO Market workflows (quotes, warranties, service requests, callbacks).
 */
add_action('init', function () {
    register_post_type('sdbo_quote', [
        'labels' => [
            'name'          => 'Devis grossistes',
            'singular_name' => 'Devis grossiste',
        ],
        'public'       => false,
        'show_ui'      => true,
        'show_in_menu' => 'sdbo-market',
        'supports'     => ['title', 'editor', 'custom-fields'],
        'capability_type' => 'post',
    ]);

    register_post_type('sdbo_warranty', [
        'labels' => [
            'name'          => 'Garanties & SAV',
            'singular_name' => 'Dossier Garantie/SAV',
        ],
        'public'       => false,
        'show_ui'      => true,
        'show_in_menu' => 'sdbo-market',
        'supports'     => ['title', 'editor', 'custom-fields'],
    ]);

    register_post_type('sdbo_service_req', [
        'labels' => [
            'name'          => 'Reprises & Réservations',
            'singular_name' => 'Demande service',
        ],
        'public'       => false,
        'show_ui'      => true,
        'show_in_menu' => 'sdbo-market',
        'supports'     => ['title', 'editor', 'custom-fields'],
    ]);

    register_post_type('sdbo_callback', [
        'labels' => [
            'name'          => 'Rappels clients',
            'singular_name' => 'Demande de rappel',
        ],
        'public'       => false,
        'show_ui'      => true,
        'show_in_menu' => 'sdbo-market',
        'supports'     => ['title', 'editor', 'custom-fields'],
    ]);
});

/**
 * REST API endpoints: smart search (FR + Darija aliases), assistant, and callback requests.
 */
add_action('rest_api_init', function () {
    register_rest_route('sdbo/v1', '/search', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => 'sdbo_rest_smart_search',
    ]);

    register_rest_route('sdbo/v1', '/assistant', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => 'sdbo_rest_assistant',
    ]);

    register_rest_route('sdbo/v1', '/callback', [
        'methods'             => 'POST',
        'permission_callback' => '__return_true',
        'callback'            => 'sdbo_rest_callback',
    ]);

    register_rest_route('sdbo/v1', '/products-by-ids', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => 'sdbo_rest_products_by_ids',
    ]);
});

/**
 * Normalize query and expand Darija/French synonyms matching IntelligentSearch.cs.
 */
function sdbo_expand_search_terms(string $raw): array {
    $q = mb_strtolower(trim($raw));
    $synonyms = [
        'tlaja'   => 'réfrigérateur frigo',
        'tellaja' => 'réfrigérateur frigo',
        'frigo'   => 'réfrigérateur',
        'fridaire'=> 'réfrigérateur',
        'telfaza' => 'tv téléviseur',
        'tele'    => 'tv téléviseur',
        'makina'  => 'lave-linge machine',
        'saboun'  => 'lave-linge',
        'farran'  => 'four',
        'botagaz' => 'plaque cuisson',
        'congel'  => 'congélateur',
        'vaisselle' => 'lave-vaisselle',
    ];
    foreach ($synonyms as $k => $v) {
        if (str_contains($q, $k)) {
            $q .= ' ' . $v;
        }
    }
    $maxPrice = null;
    if (preg_match('/(?:moins\s+de|sous|<|max)\s*(\d[\d\s]{1,6})\s*(?:dh|mad)?/iu', $raw, $m)) {
        $maxPrice = (float) preg_replace('/\s+/', '', $m[1]);
    }
    $clean = preg_replace('/(?:moins\s+de|sous|<|max)\s*\d[\d\s]{1,6}\s*(?:dh|mad)?/iu', '', $q);
    $tokens = array_values(array_filter(preg_split('/[\s,.;:!?]+/u', trim($clean)), fn($t) => mb_strlen($t) >= 2));
    return ['tokens' => $tokens, 'max_price' => $maxPrice];
}

function sdbo_find_matching_products(string $raw, int $limit = 6): array {
    if (!function_exists('wc_get_products')) {
        return [];
    }
    $parsed = sdbo_expand_search_terms($raw);
    $tokens = $parsed['tokens'];
    $maxPrice = $parsed['max_price'];

    $all = wc_get_products([
        'status' => 'publish',
        'limit'  => 100,
    ]);
    $scored = [];
    foreach ($all as $product) {
        $price = (float) $product->get_price();
        if ($maxPrice !== null && $price > $maxPrice) {
            continue;
        }
        $haystack = mb_strtolower(implode(' ', [
            $product->get_name(),
            $product->get_sku(),
            $product->get_short_description(),
            $product->get_description(),
            (string) get_post_meta($product->get_id(), '_sdbo_brand', true),
            (string) get_post_meta($product->get_id(), '_sdbo_model', true),
            (string) get_post_meta($product->get_id(), '_sdbo_capacity', true),
            (string) get_post_meta($product->get_id(), '_sdbo_search_aliases', true),
            implode(' ', wp_get_post_terms($product->get_id(), 'product_cat', ['fields' => 'names']) ?: []),
        ]));

        $score = 0;
        if (empty($tokens)) {
            $score = 1;
        } else {
            foreach ($tokens as $tok) {
                if (str_contains($haystack, $tok)) {
                    $score += str_contains(mb_strtolower($product->get_name()), $tok) ? 4 : 2;
                }
            }
        }
        if ($score > 0) {
            $img = wp_get_attachment_image_url($product->get_image_id(), 'medium');
            if (!$img) {
                $img = get_template_directory_uri() . '/assets/img/product-placeholder.svg';
            }
            $pricing = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_pricing($product) : null;
            $effPrice = $pricing ? (float) $pricing['effective_price'] : $price;
            $scored[] = [
                'score'     => $score,
                'id'        => $product->get_id(),
                'name'      => $product->get_name(),
                'sku'       => $product->get_sku(),
                'price'     => $effPrice,
                'price_fmt' => sdbo_money($effPrice),
                'url'       => get_permalink($product->get_id()),
                'image'     => $img,
                'in_stock'  => $product->is_in_stock(),
                'brand'     => (string) get_post_meta($product->get_id(), '_sdbo_brand', true),
                'capacity'  => (string) get_post_meta($product->get_id(), '_sdbo_capacity', true),
                'wholesale_price' => (float) get_post_meta($product->get_id(), '_sdbo_wholesale_price', true),
                'wholesale_min'   => max(1, (int) get_post_meta($product->get_id(), '_sdbo_wholesale_min', true)),
                'warranty_months' => (int) get_post_meta($product->get_id(), '_sdbo_warranty_months', true),
                'black_friday'    => $pricing ? (bool) $pricing['is_black_friday'] : false,
                'flash_sale'      => $pricing ? (bool) $pricing['is_flash'] : false,
            ];
        }
    }
    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($scored, 0, $limit);
}

function sdbo_rest_smart_search(WP_REST_Request $req) {
    $q = sanitize_text_field((string) $req->get_param('q'));
    if (mb_strlen($q) < 2) {
        return rest_ensure_response(['items' => []]);
    }
    return rest_ensure_response(['items' => sdbo_find_matching_products($q, 6)]);
}

function sdbo_rest_assistant(WP_REST_Request $req) {
    $params = $req->get_json_params();
    $msg = sanitize_text_field((string) ($params['message'] ?? $req->get_param('message') ?? ''));
    $low = mb_strtolower($msg);

    if (str_contains($low, 'garantie') || str_contains($low, 'sav') || str_contains($low, 'panne')) {
        return rest_ensure_response([
            'reply' => 'Pour vérifier un certificat de garantie ou ouvrir un dossier SAV, rendez-vous sur notre espace Garanties & SAV. Vous pouvez également demander un rappel téléphonique ci-dessous.',
            'link'  => ['label' => 'Ouvrir Garanties & SAV →', 'url' => home_url('/garantie/')],
            'items' => [],
        ]);
    }
    if (str_contains($low, 'gros') || str_contains($low, 'devis') || str_contains($low, 'professionnel') || str_contains($low, 'pro')) {
        return rest_ensure_response([
            'reply' => 'Nous proposons des tarifs dégressifs et des devis dédiés aux professionnels. Consultez l’Espace grossiste pour envoyer votre demande de devis.',
            'link'  => ['label' => 'Accéder à l’Espace grossiste →', 'url' => home_url('/gros/')],
            'items' => [],
        ]);
    }
    if (str_contains($low, 'livraison') || str_contains($low, 'paiement') || str_contains($low, 'cod')) {
        return rest_ensure_response([
            'reply' => 'Toutes les commandes détail sont réglées en paiement à la livraison (espèces, sans carte bancaire) et accessibles sans création de compte. Consultez nos zones et délais de livraison :',
            'link'  => ['label' => 'Voir Livraison & services →', 'url' => home_url('/livraison-services/')],
            'items' => [],
        ]);
    }

    $items = sdbo_find_matching_products($msg, 4);
    if (!empty($items)) {
        return rest_ensure_response([
            'reply' => sprintf('Voici %d proposition(s) correspondant à votre recherche :', count($items)),
            'items' => $items,
        ]);
    }

    return rest_ensure_response([
        'reply' => 'Je n’ai pas trouvé de modèle exact pour cette recherche. Essayez un type d’appareil (ex. "frigo", "TV moins de 4000 DH", "lave-linge") ou demandez à être rappelé par un conseiller.',
        'items' => [],
    ]);
}

function sdbo_rest_callback(WP_REST_Request $req) {
    $params = $req->get_json_params();
    $name = sanitize_text_field((string) ($params['name'] ?? ''));
    $phone = sanitize_text_field((string) ($params['phone'] ?? ''));
    $time = sanitize_text_field((string) ($params['preferredTime'] ?? ''));
    $message = sanitize_textarea_field((string) ($params['message'] ?? ''));

    if ($name === '' || $phone === '' || $message === '') {
        return new WP_REST_Response(['ok' => false, 'message' => 'Veuillez renseigner votre nom, téléphone et demande.'], 400);
    }

    $post_id = wp_insert_post([
        'post_type'    => 'sdbo_callback',
        'post_status'  => 'publish',
        'post_title'   => sprintf('Rappel · %s (%s)', $name, $phone),
        'post_content' => $message,
    ]);
    if (!is_wp_error($post_id)) {
        update_post_meta($post_id, '_sdbo_phone', $phone);
        update_post_meta($post_id, '_sdbo_preferred_time', $time);
        update_post_meta($post_id, '_sdbo_status', 'new');
    }

    return rest_ensure_response([
        'ok'      => true,
        'message' => 'Demande enregistrée ! Un conseiller SDBO Market vous rappellera prochainement.',
    ]);
}

function sdbo_rest_products_by_ids(WP_REST_Request $req) {
    if (!function_exists('wc_get_product')) {
        return rest_ensure_response(['items' => []]);
    }
    $rawIds = sanitize_text_field((string) $req->get_param('ids'));
    $ids = array_slice(array_unique(array_filter(array_map('absint', explode(',', $rawIds)))), 0, 12);
    $items = [];
    foreach ($ids as $id) {
        $p = wc_get_product($id);
        if (!$p || $p->get_status() !== 'publish') {
            continue;
        }
        $img = wp_get_attachment_image_url($p->get_image_id(), 'medium')
            ?: get_template_directory_uri() . '/assets/img/product-placeholder.svg';
        $cats = wp_get_post_terms($id, 'product_cat', ['fields' => 'names']);
        $pricing = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_pricing($p) : null;
        $effPrice = $pricing ? (float) $pricing['effective_price'] : (float) $p->get_price();
        $regPrice = $pricing ? (float) $pricing['regular_price'] : (float) $p->get_regular_price();
        $items[] = [
            'id'              => $id,
            'name'            => $p->get_name(),
            'sku'             => $p->get_sku(),
            'category'        => !empty($cats) ? $cats[0] : 'Catalogue',
            'price'           => $effPrice,
            'regular_price'   => $regPrice,
            'price_fmt'       => sdbo_money($effPrice),
            'url'             => get_permalink($id),
            'add_to_cart_url' => $p->add_to_cart_url(),
            'image'           => $img,
            'in_stock'        => $p->is_in_stock(),
            'stock_qty'       => $p->get_stock_quantity(),
            'brand'           => (string) get_post_meta($id, '_sdbo_brand', true),
            'model'           => (string) get_post_meta($id, '_sdbo_model', true),
            'capacity'        => (string) get_post_meta($id, '_sdbo_capacity', true),
            'wholesale_price' => (float) get_post_meta($id, '_sdbo_wholesale_price', true),
            'wholesale_min'   => max(1, (int) get_post_meta($id, '_sdbo_wholesale_min', true)),
            'warranty_months' => (int) get_post_meta($id, '_sdbo_warranty_months', true),
            'warranty_kind'   => (string) get_post_meta($id, '_sdbo_warranty_kind', true),
            'black_friday'    => $pricing ? (bool) $pricing['is_black_friday'] : false,
            'flash_sale'      => $pricing ? (bool) $pricing['is_flash'] : false,
        ];
    }
    return rest_ensure_response(['items' => $items]);
}

// Initialize feature modules
SDBO_COD_Guest::init();
SDBO_Promotions::init();
SDBO_Order_PDF::init();
SDBO_WhatsApp_Checkout::init();
SDBO_Catalog_Meta::init();
SDBO_Admin::init();
SDBO_Custom_Admin::init();
SDBO_Pages::init();
