<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Idempotent SDBO Market v2.7.2 Seeder for WooCommerce:
 * - Configures MAD currency, Morocco country, Guest Checkout, COD-only payment, Shipping zones
 * - Uploads crisp SDBO product PNGs to Media Library
 * - Creates all 9 categories and all 34 SDBO Market v2.7.2 products (12 starter + 22 expanded demo)
 * - Creates SDBO Market pages and sets static front page
 */
class SDBO_Seeder {
    public static function run(): void {
        if (!class_exists('WooCommerce') || !function_exists('wc_get_product_id_by_sku')) {
            return;
        }

        self::configure_woocommerce();
        self::configure_sdbo_defaults();
        self::configure_shipping_zones();
        self::create_pages();
        self::seed_catalog();
    }

    private static function configure_woocommerce(): void {
        update_option('woocommerce_default_country', 'MA');
        update_option('woocommerce_currency', 'MAD');
        update_option('woocommerce_currency_pos', 'right_space');
        update_option('woocommerce_price_thousand_sep', ' ');
        update_option('woocommerce_price_decimal_sep', ',');
        update_option('woocommerce_price_num_decimals', 0);

        // Guest retail checkout enabled (matching SDBO Market v2.7.2)
        update_option('woocommerce_enable_guest_checkout', 'yes');
        update_option('woocommerce_enable_checkout_login_reminder', 'yes');
        update_option('woocommerce_enable_signup_and_login_from_checkout', 'yes');
        update_option('woocommerce_enable_myaccount_registration', 'yes');
        update_option('woocommerce_registration_generate_username', 'yes');
        update_option('woocommerce_registration_generate_password', 'no');

        // COD-only payment gateway enabled; disable other default gateways
        update_option('woocommerce_cod_settings', [
            'enabled'            => 'yes',
            'title'              => 'Paiement à la livraison (espèces)',
            'description'        => 'Réglez votre commande directement au livreur à la réception. Aucune carte bancaire requise.',
            'instructions'       => 'Merci pour votre commande chez SDBO Market ! Préparez le règlement en espèces lors de la livraison.',
            'enable_for_methods' => [],
            'enable_for_virtual' => 'yes',
        ]);
        update_option('woocommerce_bacs_settings', ['enabled' => 'no']);
        update_option('woocommerce_cheque_settings', ['enabled' => 'no']);

        // Skip onboarding wizard nag and disable WooCommerce "Coming Soon" mode so shop is live immediately
        update_option('woocommerce_onboarding_profile', ['completed' => true]);
        update_option('woocommerce_task_list_hidden', 'yes');
        update_option('woocommerce_coming_soon', 'no');
        update_option('woocommerce_store_pages_only', 'no');
    }

    private static function configure_sdbo_defaults(): void {
        $existing = get_option('sdbo_market_settings', []);
        if (!is_array($existing) || empty($existing)) {
            update_option('sdbo_market_settings', [
                'store_name'           => 'SDBO Market',
                'hero_title'           => 'Votre quotidien. Bien équipé.',
                'hero_subtitle'        => 'L’électroménager et les essentiels de la maison, en gros et au détail.',
                'announcement_visible' => '1',
                'announcement_text'    => 'Bienvenue chez SDBO Market · Électroménager, maison & multimédia · Paiement à la livraison',
                'phone'                => '+212 5 22 00 00 00',
                'whatsapp'             => '212600000000',
                'support_email'        => 'contact@sdbomarket.local',
                'address'              => 'Casablanca, Maroc · Vente en gros et au détail',
                'store_hours'          => 'Lun–Sam · 9h–18h',
                'maps_url'             => '',
                'facebook'             => '',
                'instagram'            => '',
                'tiktok'               => '',
                'youtube'              => '',
            ]);
        }
    }

    private static function configure_shipping_zones(): void {
        if (!class_exists('WC_Shipping_Zones')) {
            return;
        }
        $zones = WC_Shipping_Zones::get_zones();
        foreach ($zones as $z) {
            if (($z['zone_name'] ?? '') === 'Maroc — Livraison SDBO') {
                return; // already seeded
            }
        }
        $zone = new WC_Shipping_Zone();
        $zone->set_zone_name('Maroc — Livraison SDBO');
        $zone->add_location('MA', 'country');
        $zone->save();

        $flat_id = $zone->add_shipping_method('flat_rate');
        update_option("woocommerce_flat_rate_{$flat_id}_settings", [
            'title'      => 'Livraison standard Maroc (Paiement à la livraison)',
            'tax_status' => 'none',
            'cost'       => '45',
        ]);

        $pickup_id = $zone->add_shipping_method('local_pickup');
        update_option("woocommerce_local_pickup_{$pickup_id}_settings", [
            'title'      => 'Retrait en magasin SDBO (Gratuit)',
            'tax_status' => 'none',
            'cost'       => '0',
        ]);
    }

    private static function ensure_page(string $slug, string $title, string $content): int {
        $existing = get_page_by_path($slug);
        if ($existing instanceof WP_Post) {
            return $existing->ID;
        }
        $id = wp_insert_post([
            'post_type'    => 'page',
            'post_status'  => 'publish',
            'post_title'   => $title,
            'post_name'    => $slug,
            'post_content' => $content,
        ]);
        return is_wp_error($id) ? 0 : (int) $id;
    }

    private static function create_pages(): void {
        $homeId = self::ensure_page('accueil', 'Accueil', '');
        if ($homeId) {
            update_option('show_on_front', 'page');
            update_option('page_on_front', $homeId);
        }

        // Standard WooCommerce pages (use classic shortcodes so SDBO Red & White styling applies cleanly!)
        $shopId = self::ensure_page('boutique', 'Tous les produits', '');
        $cartId = self::ensure_page('panier', 'Mon panier', '[woocommerce_cart]');
        $checkoutId = self::ensure_page('commande', 'Validation de commande', '[woocommerce_checkout]');
        $accountId = self::ensure_page('mon-compte', 'Mon compte', '[woocommerce_my_account]');

        if ($shopId) update_option('woocommerce_shop_page_id', $shopId);
        if ($cartId) {
            update_option('woocommerce_cart_page_id', $cartId);
            wp_update_post(['ID' => $cartId, 'post_content' => '[woocommerce_cart]']);
        }
        if ($checkoutId) {
            update_option('woocommerce_checkout_page_id', $checkoutId);
            wp_update_post(['ID' => $checkoutId, 'post_content' => '[woocommerce_checkout]']);
        }
        if ($accountId) {
            update_option('woocommerce_myaccount_page_id', $accountId);
            wp_update_post(['ID' => $accountId, 'post_content' => '[woocommerce_my_account]']);
        }

        // SDBO Market custom pages
        self::ensure_page('administration', 'Administration', '');
        self::ensure_page('mot-de-passe-oublie', 'Mot de passe oublié', '[sdbo_forgot_password]');
        self::ensure_page('black-friday', 'Black Friday', '[sdbo_black_friday]');
        self::ensure_page('gros', 'Espace grossiste', '[sdbo_wholesale]');
        self::ensure_page('comparer', 'Comparer les produits', '[sdbo_compare]');
        self::ensure_page('favoris', 'Mes favoris', '[sdbo_favorites]');
        self::ensure_page('garantie', 'Garanties & SAV', '[sdbo_warranty]');
        self::ensure_page('livraison-services', 'Livraison & services', '[sdbo_policies]');
        self::ensure_page('reprise-reservation', 'Reprise & Réservation', '[sdbo_service_request]');
    }

    private static function get_or_upload_image(string $filename): int {
        $existing = get_posts([
            'post_type'   => 'attachment',
            'meta_key'    => '_sdbo_seed_image',
            'meta_value'  => $filename,
            'numberposts' => 1,
            'fields'      => 'ids',
        ]);
        if (!empty($existing)) {
            return (int) $existing[0];
        }

        $src = SDBO_CORE_DIR . 'assets/images/' . $filename;
        if (!file_exists($src)) {
            return 0;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $upload = wp_upload_bits($filename, null, file_get_contents($src));
        if (!empty($upload['error'])) {
            return 0;
        }

        $filetype = wp_check_filetype($upload['file'], null);
        $attach_id = wp_insert_attachment([
            'post_mime_type' => $filetype['type'] ?: 'image/png',
            'post_title'     => pathinfo($filename, PATHINFO_FILENAME),
            'post_content'   => '',
            'post_status'    => 'inherit',
        ], $upload['file']);

        if (is_wp_error($attach_id)) {
            return 0;
        }
        $meta = wp_generate_attachment_metadata($attach_id, $upload['file']);
        wp_update_attachment_metadata($attach_id, $meta);
        update_post_meta($attach_id, '_sdbo_seed_image', $filename);
        return (int) $attach_id;
    }

    private static function ensure_category(string $name): int {
        $term = term_exists($name, 'product_cat');
        if ($term) {
            return (int) (is_array($term) ? $term['term_id'] : $term);
        }
        $created = wp_insert_term($name, 'product_cat');
        return is_wp_error($created) ? 0 : (int) $created['term_id'];
    }

    private static function seed_catalog(): void {
        $categories = [
            'TV & Multimédia',
            'Réfrigérateurs',
            'Lavage & Entretien',
            'Lave-vaisselle',
            'Congélateurs',
            'Cuisine',
            'Petit déjeuner',
            'Préparation culinaire',
            'Électroménager',
        ];
        $catIds = [];
        foreach ($categories as $cat) {
            $catIds[$cat] = self::ensure_category($cat);
        }

        // Exact 34 products from SDBO-Market-v2.7.2 (04-starter-catalog.sql + 05-expanded-test-catalog.sql)
        $items = [
            // 12 verified starter models (given demo stock so user can test Cart & Checkout immediately)
            ['TV & Multimédia','SEED26-OLED77C46LA','LG · TV OLED evo C4 77 pouces','LG','OLED77C46LA','77 pouces','awani-tv.png',19990,17990,17991,3,5,true,true,'manufacturer',24,'TV OLED evo C4 77 pouces LG, référence OLED77C46LA. 4K · webOS24 · Dolby Vision.','LG OLED77C46LA TV OLED evo C4 77 pouces telfaza tele'],
            ['TV & Multimédia','SEED26-UE55DU7100UXTK','Samsung · TV Crystal UHD 55 pouces','Samsung','UE55DU7100UXTK','55 pouces','awani-tv.png',4990,4490,4491,3,12,true,true,'manufacturer',24,'TV Crystal UHD 55 pouces Samsung, référence UE55DU7100UXTK. 4K · Smart TV · série DU7100.','Samsung UE55DU7100UXTK TV Crystal UHD 55 pouces telfaza tele'],
            ['Réfrigérateurs','SEED26-GR-B499NQLM','LG · Réfrigérateur combiné','LG','GR-B499NQLM','333 L','awani-fridge.png',6390,5890,5751,3,8,true,true,'manufacturer',24,'Réfrigérateur combiné LG, référence GR-B499NQLM. Door Cooling+.','LG GR-B499NQLM Réfrigérateur combiné frigo tlaja'],
            ['Réfrigérateurs','SEED26-GR-B48FPLAM','LG · Réfrigérateur 4 portes','LG','GR-B48FPLAM','468 L nets','awani-fridge.png',12490,null,11241,3,6,true,false,'manufacturer',24,'Réfrigérateur 4 portes LG, référence GR-B48FPLAM. Compresseur Inverter.','LG GR-B48FPLAM Réfrigérateur 4 portes frigo tlaja'],
            ['Réfrigérateurs','SEED26-RB34C600ES9/MA','Samsung · Réfrigérateur combiné','Samsung','RB34C600ES9/MA','340 L nets','awani-fridge.png',6990,null,6291,3,9,true,false,'manufacturer',24,'Réfrigérateur combiné Samsung, référence RB34C600ES9/MA. Référence Maroc.','Samsung RB34C600ES9/MA Réfrigérateur combiné frigo tlaja'],
            ['Lavage & Entretien','SEED26-F2X5FYN26','LG · Lave-linge frontal AI DD','LG','F2X5FYN26','9 kg','awani-washer.png',5990,5490,5391,3,10,true,true,'manufacturer',24,'Lave-linge frontal AI DD LG, référence F2X5FYN26. Vapeur · ThinQ Wi-Fi.','LG F2X5FYN26 Lave-linge frontal AI DD machine a laver'],
            ['Cuisine','SEED26-MS-2083ALB','LG · Micro-ondes pose libre','LG','MS-2083ALB','20 L','awani-microwave.png',1190,null,1071,3,15,false,false,'store',12,'Micro-ondes pose libre LG, référence MS-2083ALB. 800 W · décongélation rapide.','LG MS-2083ALB Micro-ondes pose libre'],
            ['Petit déjeuner','SEED26-TT579','Jata · Grille-pain à fente large','Jata','TT579','900 W','awani-toaster.png',349,null,314,3,20,false,false,'store',12,'Grille-pain à fente large Jata, référence TT579. 900 W maximum · 6 positions.','Jata TT579 Grille-pain à fente large'],
            ['Préparation culinaire','SEED26-JEBT1243','Jata · Blender à bol en verre','Jata','JEBT1243','1300 W','awani-blender.png',699,599,629,3,18,false,true,'store',12,'Blender à bol en verre Jata, référence JEBT1243. 1300 W · 4 vitesses + pulse.','Jata JEBT1243 Blender à bol en verre'],
            ['Petit déjeuner','SEED26-JEHA1808','Jata · Bouilloire électrique compacte','Jata','JEHA1808','0,8 L','awani-kettle.png',299,null,269,3,22,false,false,'store',12,'Bouilloire électrique compacte Jata, référence JEHA1808. 1000 W.','Jata JEHA1808 Bouilloire électrique compacte'],
            ['Petit déjeuner','SEED26-JEHA1723','Jata · Bouilloire inox','Jata','JEHA1723','2 L','awani-kettle.png',399,null,359,3,16,false,false,'store',12,'Bouilloire inox Jata, référence JEHA1723. 1500 W.','Jata JEHA1723 Bouilloire inox'],
            ['Petit déjeuner','SEED26-CL819','Jata · Chauffe-lait','Jata','CL819','1 L','awani-milk-warmer.png',599,null,539,3,12,false,false,'store',12,'Chauffe-lait Jata, référence CL819. Maintien de température à 80 °C.','Jata CL819 Chauffe-lait'],

            // 22 expanded demo catalog items (05-expanded-test-catalog.sql)
            ['TV & Multimédia','DEMO26-TV-32','Samsung · TV LED 32 pouces (démo)','Samsung','','32 pouces','awani-tv.png',1590,null,1430,2,12,false,false,'store',12,'Téléviseur LED 32 pouces de démonstration SDBO Market.','tele television samsung led 32'],
            ['TV & Multimédia','DEMO26-TV-43','LG · Smart TV 43 pouces (démo)','LG','','43 pouces','awani-tv.png',2890,2590,2590,2,9,true,true,'store',12,'Smart TV 43 pouces de démonstration SDBO Market.','tele television lg smart 43'],
            ['TV & Multimédia','DEMO26-TV-50','Hisense · Smart TV 50 pouces (démo)','Hisense','','50 pouces','awani-tv.png',3590,null,3190,2,8,false,false,'store',12,'Smart TV 50 pouces Hisense de démonstration SDBO Market.','tele television hisense 50'],
            ['TV & Multimédia','DEMO26-TV-65','Samsung · TV 65 pouces (démo)','Samsung','','65 pouces','awani-tv.png',7990,null,7190,2,6,true,false,'manufacturer',24,'Téléviseur 65 pouces Samsung de démonstration SDBO Market.','tele television samsung 65'],
            ['TV & Multimédia','DEMO26-TV-75','LG · TV 75 pouces (démo)','LG','','75 pouces','awani-tv.png',11990,null,10790,2,4,false,false,'manufacturer',24,'Téléviseur grand format 75 pouces LG de démonstration SDBO Market.','tele television lg 75'],
            ['Réfrigérateurs','DEMO26-FR-200','Beko · Réfrigérateur 1 porte 200 L (démo)','Beko','','200 L','awani-fridge.png',2990,null,2690,2,10,false,false,'store',12,'Réfrigérateur 1 porte 200 L Beko (fiche de test).','frigo fridaire refrigerateur beko tlaja'],
            ['Réfrigérateurs','DEMO26-FR-350','LG · Réfrigérateur combiné 350 L (démo)','LG','','350 L','awani-fridge.png',5990,null,5390,2,7,true,false,'manufacturer',24,'Réfrigérateur combiné 350 L LG (fiche de test).','frigo refrigerateur combine lg tlaja'],
            ['Réfrigérateurs','DEMO26-FR-500','Samsung · Réfrigérateur américain 500 L (démo)','Samsung','','500 L','awani-fridge.png',13490,12490,12140,2,5,true,true,'manufacturer',24,'Réfrigérateur américain side-by-side 500 L Samsung (fiche de test).','frigo americain side by side samsung tlaja'],
            ['Réfrigérateurs','DEMO26-FR-90','Whirlpool · Mini-réfrigérateur 90 L (démo)','Whirlpool','','90 L','awani-fridge.png',1790,null,1590,3,14,false,false,'store',12,'Mini-réfrigérateur 90 L Whirlpool idéal bureau ou studio.','mini frigo refrigerateur whirlpool'],
            ['Congélateurs','DEMO26-FZ-210','Beko · Congélateur coffre 210 L (démo)','Beko','','210 L','awani-freezer.png',3290,null,2950,2,8,false,false,'store',12,'Congélateur coffre 210 L Beko (fiche de test).','congelateur bahut coffre beko'],
            ['Lavage & Entretien','DEMO26-WM-7','Beko · Lave-linge frontal 7 kg (démo)','Beko','','7 kg','awani-washer.png',3390,null,3050,2,10,false,false,'store',12,'Lave-linge frontal 7 kg Beko (fiche de test).','machine a laver linge beko 7kg'],
            ['Lavage & Entretien','DEMO26-WM-8','Samsung · Lave-linge frontal 8 kg (démo)','Samsung','','8 kg','awani-washer.png',4790,null,4290,2,8,true,false,'manufacturer',24,'Lave-linge frontal 8 kg Samsung (fiche de test).','machine a laver linge samsung 8kg'],
            ['Lavage & Entretien','DEMO26-WM-10','LG · Lave-linge frontal 10 kg (démo)','LG','','10 kg','awani-washer.png',6890,null,6190,2,6,true,false,'manufacturer',24,'Lave-linge frontal 10 kg LG (fiche de test).','machine a laver linge lg 10kg'],
            ['Lavage & Entretien','DEMO26-WM-TOP','Whirlpool · Lave-linge top 6 kg (démo)','Whirlpool','','6 kg','awani-washer.png',3990,null,3590,2,7,false,false,'store',12,'Lave-linge ouverture dessus 6 kg Whirlpool (fiche de test).','machine a laver linge ouverture dessus top'],
            ['Lavage & Entretien','DEMO26-DR-9','Candy · Sèche-linge 9 kg (démo)','Candy','','9 kg','awani-dryer.png',5490,null,4940,2,6,false,false,'store',12,'Sèche-linge 9 kg Candy (fiche de test).','seche linge dryer candy'],
            ['Lave-vaisselle','DEMO26-DW-45','Beko · Lave-vaisselle compact 45 cm (démo)','Beko','','10 couverts','awani-dishwasher.png',3690,null,3300,2,9,false,false,'store',12,'Lave-vaisselle compact 45 cm 10 couverts Beko.','machine laver vaisselle lave vaisselle 45cm'],
            ['Lave-vaisselle','DEMO26-DW-12','Whirlpool · Lave-vaisselle 60 cm (démo)','Whirlpool','','12 couverts','awani-dishwasher.png',4490,null,4050,2,8,true,false,'manufacturer',24,'Lave-vaisselle 60 cm 12 couverts Whirlpool.','machine laver vaisselle lave vaisselle 12'],
            ['Lave-vaisselle','DEMO26-DW-14','Samsung · Lave-vaisselle 60 cm (démo)','Samsung','','14 couverts','awani-dishwasher.png',5990,5390,5390,2,7,true,true,'manufacturer',24,'Lave-vaisselle 60 cm 14 couverts Samsung.','machine laver vaisselle lave vaisselle samsung'],
            ['Lave-vaisselle','DEMO26-DW-IN','Bosch · Lave-vaisselle encastrable (démo)','Bosch','','14 couverts','awani-dishwasher.png',7490,null,6740,2,5,false,false,'manufacturer',24,'Lave-vaisselle encastrable 14 couverts Bosch.','machine laver vaisselle encastrable integrable'],
            ['Cuisine','DEMO26-OV-70','Beko · Four encastrable 70 L (démo)','Beko','','70 L','awani-oven.png',3490,null,3140,2,8,false,false,'store',12,'Four encastrable 70 L Beko (fiche de test).','four electrique cuisine encastrable'],
            ['Cuisine','DEMO26-HOB-4','Whirlpool · Plaque de cuisson 4 feux (démo)','Whirlpool','','4 feux','awani-hob.png',2290,null,2050,2,11,false,false,'store',12,'Plaque de cuisson 4 feux Whirlpool (fiche de test).','plaque cuisson gaz quatre feux'],
            ['Cuisine','DEMO26-HOOD-60','Beko · Hotte aspirante 60 cm (démo)','Beko','','60 cm','awani-hood.png',1490,null,1330,3,12,false,false,'store',12,'Hotte aspirante 60 cm Beko (fiche de test).','hotte aspiration cuisine'],
        ];

        $imgCache = [];
        foreach ($items as $item) {
            list($cat, $sku, $name, $brand, $model, $cap, $imgFile, $retail, $sale, $wsPrice, $wsMin, $stock, $featured, $bf, $wKind, $wMonths, $desc, $aliases) = $item;

            if (wc_get_product_id_by_sku($sku)) {
                continue; // idempotent: never overwrite existing product
            }

            if (!isset($imgCache[$imgFile])) {
                $imgCache[$imgFile] = self::get_or_upload_image($imgFile);
            }

            $product = new WC_Product_Simple();
            $product->set_name($name);
            $product->set_sku($sku);
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_description($desc);
            $product->set_short_description($desc);
            $product->set_regular_price((string) $retail);
            if ($sale !== null && $sale > 0 && $sale < $retail) {
                $product->set_sale_price((string) $sale);
            }
            $product->set_manage_stock(true);
            $product->set_stock_quantity($stock);
            $product->set_stock_status($stock > 0 ? 'instock' : 'outofstock');
            $product->set_featured($featured);
            if (!empty($catIds[$cat])) {
                $product->set_category_ids([$catIds[$cat]]);
            }
            if (!empty($imgCache[$imgFile])) {
                $product->set_image_id($imgCache[$imgFile]);
            }

            $pid = $product->save();
            if ($pid) {
                update_post_meta($pid, '_sdbo_brand', $brand);
                update_post_meta($pid, '_sdbo_model', $model);
                update_post_meta($pid, '_sdbo_capacity', $cap);
                update_post_meta($pid, '_sdbo_wholesale_price', $wsPrice);
                update_post_meta($pid, '_sdbo_wholesale_min', $wsMin);
                update_post_meta($pid, '_sdbo_warranty_kind', $wKind);
                update_post_meta($pid, '_sdbo_warranty_months', $wMonths);
                update_post_meta($pid, '_sdbo_black_friday', $bf ? 'yes' : 'no');
                update_post_meta($pid, '_sdbo_search_aliases', $aliases);
            }
        }
    }
}
