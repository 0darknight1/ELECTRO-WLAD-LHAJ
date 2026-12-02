<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Product metadata (brand, model, capacity, wholesale, warranty, search aliases)
 * + Single-product specs box + live Vente flash / Black Friday status banner (no Compare/Favorites).
 */
class SDBO_Catalog_Meta {
    public static function init(): void {
        add_action('woocommerce_product_options_general_product_data', [__CLASS__, 'render_admin_fields']);
        add_action('woocommerce_process_product_meta', [__CLASS__, 'save_admin_fields']);
        add_action('woocommerce_single_product_summary', [__CLASS__, 'render_single_promo_banner'], 8);
        add_action('woocommerce_single_product_summary', [__CLASS__, 'render_single_product_specs'], 25);
    }

    public static function render_admin_fields(): void {
        echo '<div class="options_group">';
        echo '<p class="form-field"><strong>Paramètres boutique (Gros, Garantie &amp; Recherche)</strong></p>';

        woocommerce_wp_text_input([
            'id'          => '_sdbo_brand',
            'label'       => 'Marque',
            'placeholder' => 'LG, Samsung, Beko, Jata...',
        ]);
        woocommerce_wp_text_input([
            'id'          => '_sdbo_model',
            'label'       => 'Référence / Modèle',
            'placeholder' => 'OLED77C46LA',
        ]);
        woocommerce_wp_text_input([
            'id'          => '_sdbo_capacity',
            'label'       => 'Capacité / Taille',
            'placeholder' => '9 kg, 350 L, 55 pouces...',
        ]);
        woocommerce_wp_text_input([
            'id'                => '_sdbo_wholesale_price',
            'label'             => 'Prix grossiste (MAD)',
            'type'              => 'number',
            'custom_attributes' => ['step' => '0.01', 'min' => '0'],
        ]);
        woocommerce_wp_text_input([
            'id'                => '_sdbo_wholesale_min',
            'label'             => 'Quantité min. gros',
            'type'              => 'number',
            'custom_attributes' => ['step' => '1', 'min' => '1'],
        ]);
        woocommerce_wp_select([
            'id'      => '_sdbo_warranty_kind',
            'label'   => 'Type de garantie',
            'options' => [
                'none'         => 'Aucune / SAV standard',
                'manufacturer' => 'Garantie fabricant',
                'store'        => 'Garantie magasin',
            ],
        ]);
        woocommerce_wp_text_input([
            'id'                => '_sdbo_warranty_months',
            'label'             => 'Durée garantie (mois)',
            'type'              => 'number',
            'custom_attributes' => ['step' => '1', 'min' => '0'],
        ]);
        woocommerce_wp_text_input([
            'id'          => '_sdbo_search_aliases',
            'label'       => 'Synonymes de recherche',
            'placeholder' => 'frigo tlaja refrigerateur...',
        ]);

        echo '</div>';
    }

    public static function save_admin_fields(int $post_id): void {
        $text_keys = ['_sdbo_brand', '_sdbo_model', '_sdbo_capacity', '_sdbo_warranty_kind', '_sdbo_search_aliases'];
        foreach ($text_keys as $k) {
            if (isset($_POST[$k])) {
                update_post_meta($post_id, $k, sanitize_text_field(wp_unslash($_POST[$k])));
            }
        }
        if (isset($_POST['_sdbo_wholesale_price'])) {
            update_post_meta($post_id, '_sdbo_wholesale_price', (float) $_POST['_sdbo_wholesale_price']);
        }
        if (isset($_POST['_sdbo_wholesale_min'])) {
            update_post_meta($post_id, '_sdbo_wholesale_min', max(1, (int) $_POST['_sdbo_wholesale_min']));
        }
        if (isset($_POST['_sdbo_warranty_months'])) {
            update_post_meta($post_id, '_sdbo_warranty_months', max(0, (int) $_POST['_sdbo_warranty_months']));
        }
    }

    /**
     * Render live Vente flash countdown or Black Friday badge on the single product page.
     */
    public static function render_single_promo_banner(): void {
        global $product;
        if (!$product instanceof WC_Product || !class_exists('SDBO_Promotions')) {
            return;
        }
        $info = SDBO_Promotions::get_pricing($product);
        if ($info['is_flash'] && $info['flash_ends_at'] > time()) {
            echo '<div class="sdbo-single-flash-bar" data-flash-product-id="' . esc_attr((string) $product->get_id()) . '" data-flash-ends-at="' . esc_attr((string) $info['flash_ends_at']) . '" data-flash-server-now="' . esc_attr((string) $info['server_now']) . '" data-flash-single="1">';
            echo '<span class="sdbo-flash-pill">⚡ VENTE FLASH −' . esc_html((string) $info['discount_pct']) . '%</span>';
            echo '<span class="sdbo-flash-timer-wrap">Se termine dans <strong class="sdbo-flash-countdown" data-flash-countdown>--:--:--</strong></span>';
            echo '</div>';
        } elseif ($info['is_black_friday']) {
            echo '<div class="sdbo-single-bf-bar"><span class="bf-product-tag">✦ BLACK FRIDAY −' . esc_html((string) $info['discount_pct']) . '%</span></div>';
        }
    }

    public static function render_single_product_specs(): void {
        global $product;
        if (!$product instanceof WC_Product) {
            return;
        }
        $id = $product->get_id();
        $brand = get_post_meta($id, '_sdbo_brand', true);
        $model = get_post_meta($id, '_sdbo_model', true);
        $capacity = get_post_meta($id, '_sdbo_capacity', true);
        $wsPrice = (float) get_post_meta($id, '_sdbo_wholesale_price', true);
        $wsMin = max(1, (int) get_post_meta($id, '_sdbo_wholesale_min', true));
        $wKind = get_post_meta($id, '_sdbo_warranty_kind', true);
        $wMonths = (int) get_post_meta($id, '_sdbo_warranty_months', true);

        echo '<div class="product-quick-specs sdbo-single-specs">';
        echo '<ul>';
        if ($brand) {
            echo '<li><strong>Marque :</strong> ' . esc_html($brand) . '</li>';
        }
        if ($model) {
            echo '<li><strong>Référence :</strong> ' . esc_html($model) . '</li>';
        }
        if ($capacity) {
            echo '<li><strong>Capacité / Format :</strong> ' . esc_html($capacity) . '</li>';
        }
        if ($wsPrice > 0) {
            echo '<li><strong>Tarif professionnel (gros) :</strong> ' . esc_html(sdbo_money($wsPrice)) . ' <small>(dès ' . esc_html((string) $wsMin) . ' unités — <a href="' . esc_url(home_url('/gros/?product=' . $id)) . '">Demander un devis ↗</a>)</small></li>';
        }
        if ($wMonths > 0 && $wKind !== 'none') {
            $storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ';
            $label = $wKind === 'manufacturer' ? 'Garantie fabricant' : 'Garantie magasin ' . $storeName;
            echo '<li><strong>◈ ' . esc_html($label) . ' :</strong> ' . esc_html((string) $wMonths) . ' mois avec suivi SAV numérique</li>';
        }
        echo '<li><strong>Commande &amp; Paiement :</strong> Paiement à la livraison (espèces) · Sans création de compte</li>';
        echo '</ul>';
        echo '</div>';
    }
}
