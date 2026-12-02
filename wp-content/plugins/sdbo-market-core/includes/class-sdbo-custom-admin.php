<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Custom SDBO Market v2.7.2.1-style Store Admin Panel (replaces wp-admin for daily management).
 * Mounted at /administration/ via page-administration.php.
 */
class SDBO_Custom_Admin {
    public static ?string $notice = null;
    public static bool $is_error = false;

    public static function init(): void {
        add_action('template_redirect', [__CLASS__, 'handle_requests']);
        // Hide the black WordPress top admin bar on the storefront for a clean SDBO Market look
        add_filter('show_admin_bar', '__return_false');
    }

    public static function url(string $tab = 'dashboard', array $extra = []): string {
        $args = array_merge(['tab' => $tab], $extra);
        return add_query_arg($args, home_url('/administration/'));
    }

    public static function can_access(): bool {
        return is_user_logged_in() && (current_user_can('manage_woocommerce') || current_user_can('manage_options'));
    }

    /**
     * Process login, CSV export, and all admin POST actions before headers are sent.
     */
    public static function handle_requests(): void {
        if (!is_page('administration')) {
            return;
        }

        // Handle branded SDBO Admin Login form
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sdbo_admin_login'])) {
            if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'sdbo_admin_login')) {
                self::$notice = 'Session expirée, veuillez réessayer.';
                self::$is_error = true;
                return;
            }
            $creds = [
                'user_login'    => sanitize_text_field(wp_unslash($_POST['log'] ?? '')),
                'user_password' => (string) wp_unslash($_POST['pwd'] ?? ''),
                'remember'      => !empty($_POST['rememberme']),
            ];
            $user = wp_signon($creds, is_ssl());
            if (is_wp_error($user)) {
                self::$notice = 'Identifiant ou mot de passe incorrect.';
                self::$is_error = true;
                return;
            }
            if (!user_can($user, 'manage_woocommerce') && !user_can($user, 'manage_options')) {
                wp_logout();
                self::$notice = 'Ce compte ne dispose pas des droits administrateur.';
                self::$is_error = true;
                return;
            }
            wp_safe_redirect(self::url('dashboard'));
            exit;
        }

        // Logout action
        if (isset($_GET['sdbo_logout']) && wp_verify_nonce((string) $_GET['sdbo_logout'], 'sdbo_logout')) {
            wp_logout();
            wp_safe_redirect(home_url('/administration/'));
            exit;
        }

        if (!self::can_access()) {
            return;
        }

        // Handle CSV export before any HTML output
        if (isset($_GET['sdbo_export']) && wp_verify_nonce((string) ($_GET['_wpnonce'] ?? ''), 'sdbo_export_csv')) {
            self::export_products_csv();
            exit;
        }

        // Handle POST actions
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['sdbo_action'])) {
            return;
        }

        $action = sanitize_key((string) $_POST['sdbo_action']);
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'sdbo_admin_' . $action)) {
            self::$notice = 'Jeton de sécurité invalide. Veuillez réessayer.';
            self::$is_error = true;
            return;
        }

        try {
            switch ($action) {
                case 'save_product':
                    self::action_save_product();
                    break;
                case 'toggle_product':
                    self::action_toggle_product();
                    break;
                case 'delete_product':
                    self::action_delete_product();
                    break;
                case 'save_category':
                    self::action_save_category();
                    break;
                case 'delete_category':
                    self::action_delete_category();
                    break;
                case 'update_order':
                    self::action_update_order();
                    break;
                case 'save_settings':
                    self::action_save_settings();
                    break;
                case 'update_cpt_status':
                    self::action_update_cpt_status();
                    break;
                case 'create_warranty':
                    self::action_create_warranty();
                    break;
                case 'save_shipping':
                    self::action_save_shipping();
                    break;
                case 'create_user':
                    self::action_create_user();
                    break;
                case 'change_password':
                    self::action_change_password();
                    break;
                case 'reset_customer_password':
                    self::action_reset_customer_password();
                    break;
                case 'dismiss_pw_reset':
                    self::action_dismiss_pw_reset();
                    break;
                case 'bf_toggle':
                    self::action_bf_toggle();
                    break;
                case 'bf_save_item':
                    self::action_bf_save_item();
                    break;
                case 'bf_remove_item':
                    self::action_bf_remove_item();
                    break;
                case 'flash_toggle_visibility':
                    self::action_flash_toggle_visibility();
                    break;
                case 'flash_add_draft':
                    self::action_flash_add_draft();
                    break;
                case 'flash_launch_all':
                    self::action_flash_launch_all();
                    break;
                case 'flash_activate_one':
                    self::action_flash_activate_one();
                    break;
                case 'flash_update_offer':
                    self::action_flash_update_offer();
                    break;
                case 'flash_cancel_offer':
                    self::action_flash_cancel_offer();
                    break;
                case 'flash_delete_offer':
                    self::action_flash_delete_offer();
                    break;
            }
        } catch (Throwable $e) {
            self::$notice = 'Erreur : ' . $e->getMessage();
            self::$is_error = true;
        }
    }

    private static function redirect_with_notice(string $tab, string $msg, array $extra = []): void {
        set_transient('sdbo_admin_notice_' . get_current_user_id(), $msg, 60);
        wp_safe_redirect(self::url($tab, $extra));
        exit;
    }

    public static function pop_notice(): ?string {
        if (self::$notice !== null) {
            return self::$notice;
        }
        $key = 'sdbo_admin_notice_' . get_current_user_id();
        $msg = get_transient($key);
        if ($msg) {
            delete_transient($key);
            return (string) $msg;
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // POST ACTIONS
    // -------------------------------------------------------------------------
    private static function action_save_product(): void {
        $id = absint($_POST['id'] ?? 0);
        $product = $id > 0 ? wc_get_product($id) : new WC_Product_Simple();
        if (!$product) {
            $product = new WC_Product_Simple();
        }

        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $sku = sanitize_text_field(wp_unslash($_POST['sku'] ?? ''));
        if ($name === '' || $sku === '') {
            throw new RuntimeException('Le nom et la référence (SKU) sont obligatoires.');
        }

        $retail = max(0, (float) ($_POST['retail_price'] ?? 0));
        $wsPrice = max(0, (float) ($_POST['wholesale_price'] ?? 0));
        $wsMin = max(1, absint($_POST['wholesale_min'] ?? 3));
        $stock = max(0, (int) ($_POST['stock'] ?? 0));
        $isBf = !empty($_POST['black_friday']);
        $bfPrice = isset($_POST['black_friday_price']) && $_POST['black_friday_price'] !== '' ? (float) $_POST['black_friday_price'] : null;

        $product->set_name($name);
        $product->set_sku($sku);
        $product->set_description(wp_kses_post(wp_unslash($_POST['description'] ?? '')));
        $product->set_short_description(sanitize_textarea_field(wp_unslash($_POST['short_description'] ?? wp_strip_all_tags((string) ($_POST['description'] ?? '')))));
        $product->set_regular_price((string) $retail);
        $product->set_sale_price('');

        $product->set_manage_stock(true);
        $product->set_stock_quantity($stock);
        $product->set_stock_status($stock > 0 ? 'instock' : 'outofstock');
        $product->set_featured(!empty($_POST['featured']));
        $product->set_status(!empty($_POST['active']) ? 'publish' : 'draft');

        $catId = absint($_POST['category_id'] ?? 0);
        if ($catId > 0) {
            $product->set_category_ids([$catId]);
        }

        // Handle main image upload
        if (!empty($_FILES['image']['name']) && empty($_FILES['image']['error'])) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attachId = media_handle_upload('image', 0);
            if (!is_wp_error($attachId)) {
                $product->set_image_id($attachId);
            }
        }

        $savedId = $product->save();
        update_post_meta($savedId, '_sdbo_brand', sanitize_text_field(wp_unslash($_POST['brand'] ?? '')));
        update_post_meta($savedId, '_sdbo_model', sanitize_text_field(wp_unslash($_POST['model_name'] ?? '')));
        update_post_meta($savedId, '_sdbo_capacity', sanitize_text_field(wp_unslash($_POST['capacity'] ?? '')));
        update_post_meta($savedId, '_sdbo_wholesale_price', $wsPrice);
        update_post_meta($savedId, '_sdbo_wholesale_min', $wsMin);
        update_post_meta($savedId, '_sdbo_warranty_kind', sanitize_text_field(wp_unslash($_POST['warranty_kind'] ?? 'none')));
        update_post_meta($savedId, '_sdbo_warranty_months', max(0, (int) ($_POST['warranty_months'] ?? 0)));
        update_post_meta($savedId, '_sdbo_search_aliases', sanitize_text_field(wp_unslash($_POST['search_aliases'] ?? '')));

        if (class_exists('SDBO_Promotions')) {
            if ($isBf && $bfPrice !== null && $bfPrice > 0 && $bfPrice < $retail) {
                SDBO_Promotions::save_bf_item((int) $savedId, $bfPrice);
            } elseif (!$isBf) {
                SDBO_Promotions::remove_bf_item((int) $savedId);
            }
        } else {
            update_post_meta($savedId, '_sdbo_black_friday', $isBf ? 'yes' : 'no');
        }

        self::redirect_with_notice('products', $id > 0 ? 'Produit mis à jour avec succès.' : 'Nouveau produit créé avec succès.');
    }

    private static function action_toggle_product(): void {
        $id = absint($_POST['id'] ?? 0);
        $p = wc_get_product($id);
        if ($p) {
            $next = $p->get_status() === 'publish' ? 'draft' : 'publish';
            $p->set_status($next);
            $p->save();
            self::redirect_with_notice('products', $next === 'publish' ? 'Produit rendu visible dans la boutique.' : 'Produit masqué de la boutique.');
        }
    }

    private static function action_delete_product(): void {
        $id = absint($_POST['id'] ?? 0);
        if ($id > 0) {
            wp_trash_post($id);
            self::redirect_with_notice('products', 'Produit déplacé vers la corbeille.');
        }
    }

    private static function action_save_category(): void {
        $id = absint($_POST['id'] ?? 0);
        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Le nom de la catégorie est requis.');
        }
        if ($id > 0) {
            wp_update_term($id, 'product_cat', ['name' => $name]);
            self::redirect_with_notice('categories', 'Catégorie renommée.');
        } else {
            $res = wp_insert_term($name, 'product_cat');
            if (is_wp_error($res)) {
                throw new RuntimeException($res->get_error_message());
            }
            self::redirect_with_notice('categories', 'Nouvelle catégorie ajoutée.');
        }
    }

    private static function action_delete_category(): void {
        $id = absint($_POST['id'] ?? 0);
        if ($id > 0) {
            wp_delete_term($id, 'product_cat');
            self::redirect_with_notice('categories', 'Catégorie supprimée.');
        }
    }

    private static function action_update_order(): void {
        $id = absint($_POST['id'] ?? 0);
        $order = wc_get_order($id);
        if (!$order) {
            throw new RuntimeException('Commande introuvable.');
        }
        $status = sanitize_key((string) ($_POST['status'] ?? 'processing'));
        $allowed = ['pending', 'processing', 'on-hold', 'completed', 'cancelled'];
        if (in_array($status, $allowed, true)) {
            $order->set_status($status, 'Statut mis à jour depuis SDBO Market Admin.');
        }
        $payment = sanitize_key((string) ($_POST['payment'] ?? 'unpaid'));
        $order->update_meta_data('_sdbo_cod_paid', $payment === 'paid' ? 'paid' : 'unpaid');
        if ($payment === 'paid' && !$order->get_date_paid()) {
            $order->set_date_paid(time());
        }
        $order->save();
        self::redirect_with_notice('orders', "Commande #{$id} mise à jour.");
    }

    private static function action_save_settings(): void {
        $existing = get_option('sdbo_market_settings', []);
        if (!is_array($existing)) {
            $existing = [];
        }
        $fields = [
            'store_name', 'hero_title', 'hero_subtitle',
            'announcement_visible', 'announcement_text',
            'phone', 'whatsapp', 'support_email', 'address',
            'store_hours', 'maps_url', 'maps_embed',
            'facebook', 'instagram', 'tiktok', 'youtube',
            'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'smtp_from',
        ];
        $clean = $existing;
        foreach ($fields as $f) {
            if ($f === 'maps_embed') {
                $raw = trim((string) wp_unslash($_POST[$f] ?? ''));
                // If user pastes a full Google Maps <iframe> snippet, extract only the src URL safely
                if (preg_match('/src=["\']([^"\']+)["\']/i', $raw, $m)) {
                    $raw = $m[1];
                }
                $clean[$f] = sanitize_text_field($raw);
            } else {
                $clean[$f] = sanitize_text_field(wp_unslash($_POST[$f] ?? ''));
            }
        }
        // Only overwrite SMTP password if a new one was entered
        if (isset($_POST['smtp_pass']) && (string) $_POST['smtp_pass'] !== '') {
            $clean['smtp_pass'] = (string) wp_unslash($_POST['smtp_pass']);
        }

        // Handle logo & store photo removals
        if (!empty($_POST['remove_store_logo'])) {
            $clean['store_logo_id'] = 0;
            update_option('site_icon', 0);
        }
        if (!empty($_POST['remove_store_photo'])) {
            $clean['store_photo_id'] = 0;
        }

        // Handle logo & store photo uploads into WordPress Media Library
        $hasUpload = (!empty($_FILES['store_logo_file']['name']) && empty($_FILES['store_logo_file']['error']))
            || (!empty($_FILES['store_photo_file']['name']) && empty($_FILES['store_photo_file']['error']));

        if ($hasUpload) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            if (!empty($_FILES['store_logo_file']['name']) && empty($_FILES['store_logo_file']['error'])) {
                $logoId = media_handle_upload('store_logo_file', 0);
                if (is_wp_error($logoId)) {
                    throw new RuntimeException('Logo : ' . $logoId->get_error_message());
                }
                $clean['store_logo_id'] = (int) $logoId;
                // Also set WordPress native Site Icon so favicon updates across the entire site
                update_option('site_icon', (int) $logoId);
            }

            if (!empty($_FILES['store_photo_file']['name']) && empty($_FILES['store_photo_file']['error'])) {
                $photoId = media_handle_upload('store_photo_file', 0);
                if (is_wp_error($photoId)) {
                    throw new RuntimeException('Photo magasin : ' . $photoId->get_error_message());
                }
                $clean['store_photo_id'] = (int) $photoId;
            }
        }

        update_option('sdbo_market_settings', $clean);
        if (!empty($clean['store_name'])) {
            $sn = $clean['store_name'];
            update_option('blogname', $sn);
            // Sync local_pickup shipping method title & COD thank-you instructions with new store name
            if (class_exists('WC_Shipping_Zones')) {
                foreach (WC_Shipping_Zones::get_zones() as $z) {
                    foreach ($z['shipping_methods'] as $method) {
                        if ($method->id === 'local_pickup') {
                            $optKey = "woocommerce_local_pickup_{$method->instance_id}_settings";
                            $cur = get_option($optKey, []);
                            $cur['title'] = 'Retrait en magasin ' . $sn . ' (Gratuit)';
                            update_option($optKey, $cur);
                        }
                    }
                }
            }
            $cod = get_option('woocommerce_cod_settings', []);
            if (is_array($cod)) {
                $cod['instructions'] = "Merci pour votre commande chez {$sn} ! Préparez le règlement en espèces lors de la livraison.";
                update_option('woocommerce_cod_settings', $cod);
            }
        }
        self::redirect_with_notice('settings', 'Paramètres, logo et photo du magasin enregistrés avec succès.');
    }

    private static function action_update_cpt_status(): void {
        $id = absint($_POST['id'] ?? 0);
        $tab = sanitize_key((string) ($_POST['return_tab'] ?? 'dashboard'));
        $status = sanitize_key((string) ($_POST['status'] ?? 'new'));
        $note = sanitize_textarea_field(wp_unslash($_POST['admin_note'] ?? ''));
        if ($id > 0) {
            update_post_meta($id, '_sdbo_status', $status);
            update_post_meta($id, '_sdbo_quote_status', $status);
            update_post_meta($id, '_sdbo_admin_note', $note);
            self::redirect_with_notice($tab, 'Dossier mis à jour.');
        }
    }

    private static function action_create_warranty(): void {
        $name = sanitize_text_field(wp_unslash($_POST['customer_name'] ?? ''));
        $phone = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
        $productName = sanitize_text_field(wp_unslash($_POST['product_name'] ?? ''));
        $months = max(1, absint($_POST['months'] ?? 12));
        if ($name === '' || $productName === '') {
            throw new RuntimeException('Nom client et produit requis.');
        }
        $code = 'GAR-' . strtoupper(wp_generate_password(8, false, false));
        $pid = wp_insert_post([
            'post_type'    => 'sdbo_warranty',
            'post_status'  => 'publish',
            'post_title'   => sprintf('%s · %s (%s)', $code, $productName, $name),
            'post_content' => sprintf("Client: %s\nTéléphone: %s\nProduit: %s\nDurée: %d mois\nÉmis le: %s", $name, $phone, $productName, $months, date('d/m/Y')),
        ]);
        if (!is_wp_error($pid)) {
            update_post_meta($pid, '_sdbo_certificate_code', $code);
            update_post_meta($pid, '_sdbo_status', 'active');
        }
        self::redirect_with_notice('warranties', "Certificat de garantie {$code} créé.");
    }

    private static function action_save_shipping(): void {
        $stdCost = max(0, (float) ($_POST['flat_rate_cost'] ?? 45));
        $stdTitle = sanitize_text_field(wp_unslash($_POST['flat_rate_title'] ?? 'Livraison standard Maroc (Paiement à la livraison)'));
        foreach (WC_Shipping_Zones::get_zones() as $z) {
            foreach ($z['shipping_methods'] as $method) {
                if ($method->id === 'flat_rate') {
                    $optKey = "woocommerce_flat_rate_{$method->instance_id}_settings";
                    $cur = get_option($optKey, []);
                    $cur['cost'] = (string) $stdCost;
                    $cur['title'] = $stdTitle;
                    update_option($optKey, $cur);
                }
            }
        }

        // Save Installation & Paiement à la livraison (COD) settings
        $opts = get_option('sdbo_market_settings', []);
        if (!is_array($opts)) {
            $opts = [];
        }
        $opts['installation_enabled'] = !empty($_POST['installation_enabled']) ? '1' : '0';
        $opts['installation_label'] = sanitize_text_field(wp_unslash($_POST['installation_label'] ?? 'Installation à domicile par un technicien'));
        $opts['installation_fee'] = (string) max(0, (float) ($_POST['installation_fee'] ?? 0));
        $opts['installation_note'] = sanitize_text_field(wp_unslash($_POST['installation_note'] ?? ''));

        $codTitle = sanitize_text_field(wp_unslash($_POST['cod_title'] ?? 'Paiement à la livraison (espèces)'));
        $codDesc = sanitize_textarea_field(wp_unslash($_POST['cod_description'] ?? ''));
        $codNote = sanitize_text_field(wp_unslash($_POST['cod_note'] ?? ''));
        $codInstr = sanitize_textarea_field(wp_unslash($_POST['cod_instructions'] ?? ''));
        $codFee = max(0, (float) ($_POST['cod_fee'] ?? 0));

        $opts['cod_title'] = $codTitle;
        $opts['cod_description'] = $codDesc;
        $opts['cod_note'] = $codNote;
        $opts['cod_fee'] = (string) $codFee;
        update_option('sdbo_market_settings', $opts);

        // Sync directly with WooCommerce COD gateway settings
        $cod = get_option('woocommerce_cod_settings', []);
        if (!is_array($cod)) {
            $cod = ['enabled' => 'yes'];
        }
        $cod['enabled'] = 'yes';
        $cod['title'] = $codTitle;
        $cod['description'] = $codDesc;
        if ($codInstr !== '') {
            $cod['instructions'] = $codInstr;
        }
        update_option('woocommerce_cod_settings', $cod);

        if (class_exists('WC_Cache_Helper')) {
            WC_Cache_Helper::get_transient_version('shipping', true);
        }

        self::redirect_with_notice('shipping', 'Tarifs de livraison, frais d’installation et paramètres Paiement à la livraison enregistrés.');
    }

    private static function action_create_user(): void {
        if (!current_user_can('manage_options')) {
            throw new RuntimeException('Seul un administrateur peut créer des utilisateurs.');
        }
        $login = sanitize_user(wp_unslash($_POST['user_login'] ?? ''));
        $email = sanitize_email(wp_unslash($_POST['user_email'] ?? ''));
        $pass = (string) wp_unslash($_POST['user_pass'] ?? '');
        $role = sanitize_key((string) ($_POST['role'] ?? 'shop_manager'));
        if (!in_array($role, ['shop_manager', 'administrator'], true)) {
            $role = 'shop_manager';
        }
        if ($login === '' || !is_email($email) || strlen($pass) < 8) {
            throw new RuntimeException('Identifiant, email valide et mot de passe (8 caractères min.) requis.');
        }
        $uid = wp_create_user($login, $pass, $email);
        if (is_wp_error($uid)) {
            throw new RuntimeException($uid->get_error_message());
        }
        $u = new WP_User($uid);
        $u->set_role($role);
        self::redirect_with_notice('users', "Compte {$login} créé avec le rôle {$role}.");
    }

    private static function action_change_password(): void {
        $pass = (string) wp_unslash($_POST['new_pass'] ?? '');
        $confirm = (string) wp_unslash($_POST['confirm_pass'] ?? '');
        if (strlen($pass) < 8 || $pass !== $confirm) {
            throw new RuntimeException('Le mot de passe doit contenir au moins 8 caractères et être identique dans les deux champs.');
        }
        wp_set_password($pass, get_current_user_id());
        wp_set_auth_cookie(get_current_user_id(), true, is_ssl());
        self::redirect_with_notice('users', 'Votre mot de passe a été modifié avec succès.');
    }

    private static function action_reset_customer_password(): void {
        $uid = absint($_POST['user_id'] ?? 0);
        $pass = (string) wp_unslash($_POST['new_pass'] ?? '');
        if ($uid <= 0 || strlen($pass) < 8) {
            throw new RuntimeException('Le nouveau mot de passe client doit contenir au moins 8 caractères.');
        }
        $user = get_userdata($uid);
        if (!$user || (!in_array('customer', (array) $user->roles, true) && !in_array('subscriber', (array) $user->roles, true))) {
            throw new RuntimeException('Compte client introuvable ou protégé.');
        }
        wp_set_password($pass, $uid);
        self::redirect_with_notice('customers', sprintf('Nouveau mot de passe enregistré pour %s (%s).', $user->user_login, $user->user_email));
    }

    private static function action_dismiss_pw_reset(): void {
        $reqId = absint($_POST['req_id'] ?? 0);
        if ($reqId > 0 && get_post_type($reqId) === 'sdbo_pw_reset') {
            wp_trash_post($reqId);
            self::redirect_with_notice('customers', 'Demande de réinitialisation marquée comme traitée.');
        }
    }

    // -------------------------------------------------------------------------
    // BLACK FRIDAY & VENTE FLASH POST ACTIONS
    // -------------------------------------------------------------------------
    private static function action_bf_toggle(): void {
        $enabled = !empty($_POST['bf_enabled']) && $_POST['bf_enabled'] === '1';
        SDBO_Promotions::set_bf_enabled($enabled);
        self::redirect_with_notice(
            'black_friday',
            $enabled
                ? 'Black Friday activé sur la boutique (visible dès qu’au moins un produit valide est configuré).'
                : 'Black Friday masqué sur la boutique. Vos produits et prix Black Friday ont été conservés.'
        );
    }

    private static function action_bf_save_item(): void {
        $pid = absint($_POST['product_id'] ?? 0);
        $price = (float) str_replace(',', '.', (string) ($_POST['bf_price'] ?? 0));
        SDBO_Promotions::save_bf_item($pid, $price);
        self::redirect_with_notice('black_friday', 'Produit Black Friday enregistré.');
    }

    private static function action_bf_remove_item(): void {
        $pid = absint($_POST['product_id'] ?? 0);
        if ($pid > 0) {
            SDBO_Promotions::remove_bf_item($pid);
        }
        self::redirect_with_notice('black_friday', 'Produit retiré du Black Friday (conservé dans le catalogue).');
    }

    private static function action_flash_toggle_visibility(): void {
        $visible = !empty($_POST['flash_visible']) && $_POST['flash_visible'] === '1';
        SDBO_Promotions::set_flash_visible($visible);
        self::redirect_with_notice(
            'flash_sales',
            $visible
                ? 'Vente flash affichée sur la boutique (seules les offres en cours non expirées sont visibles).'
                : 'Vente flash masquée sur la boutique. Les compteurs des offres en cours continuent de s’écouler normalement.'
        );
    }

    private static function parse_flash_duration_minutes(): int {
        $preset = sanitize_key((string) ($_POST['duration_preset'] ?? '60'));
        if ($preset === '20') {
            return 20;
        }
        if ($preset === '60') {
            return 60;
        }
        if ($preset === '300') {
            return 300;
        }
        $val = (float) str_replace(',', '.', (string) ($_POST['custom_duration'] ?? 0));
        $unit = sanitize_key((string) ($_POST['custom_unit'] ?? 'minutes'));
        $mins = $unit === 'hours' ? (int) round($val * 60) : (int) round($val);
        if ($mins < 1) {
            throw new RuntimeException('Veuillez saisir une durée personnalisée strictement positive.');
        }
        return $mins;
    }

    private static function action_flash_add_draft(): void {
        $pid = absint($_POST['product_id'] ?? 0);
        $price = (float) str_replace(',', '.', (string) ($_POST['flash_price'] ?? 0));
        $mins = self::parse_flash_duration_minutes();
        SDBO_Promotions::add_flash_draft($pid, $price, $mins);
        self::redirect_with_notice('flash_sales', 'Produit ajouté en brouillon Vente flash. Cliquez sur « Lancer la vente flash » pour démarrer.');
    }

    private static function action_flash_launch_all(): void {
        $count = SDBO_Promotions::launch_all_drafts();
        if ($count <= 0) {
            throw new RuntimeException('Aucun brouillon valide à lancer.');
        }
        self::redirect_with_notice('flash_sales', sprintf('%d offre(s) Vente flash lancée(s) simultanément !', $count));
    }

    private static function action_flash_activate_one(): void {
        $offerId = absint($_POST['offer_id'] ?? 0);
        SDBO_Promotions::activate_single_offer($offerId);
        self::redirect_with_notice('flash_sales', 'Offre Vente flash activée individuellement sans modifier les autres compteurs.');
    }

    private static function action_flash_update_offer(): void {
        $offerId = absint($_POST['offer_id'] ?? 0);
        $price = (float) str_replace(',', '.', (string) ($_POST['flash_price'] ?? 0));
        $newDuration = null;
        if (isset($_POST['duration_minutes']) && $_POST['duration_minutes'] !== '') {
            $newDuration = max(1, absint($_POST['duration_minutes']));
        }
        $explicitEndsAt = null;
        $rawEnd = trim((string) wp_unslash($_POST['explicit_ends_at'] ?? ''));
        $origEnd = trim((string) wp_unslash($_POST['original_ends_at'] ?? ''));
        // Only change ends_at when the admin explicitly altered the datetime field!
        if ($rawEnd !== '' && $rawEnd !== $origEnd) {
            $tz = wp_timezone();
            $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $rawEnd, $tz);
            if (!$dt) {
                $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $rawEnd, $tz);
            }
            if (!$dt) {
                throw new RuntimeException('Format de date/heure de fin invalide.');
            }
            $explicitEndsAt = $dt->getTimestamp();
        }
        SDBO_Promotions::update_flash_offer($offerId, $price, $newDuration, $explicitEndsAt);
        self::redirect_with_notice('flash_sales', $explicitEndsAt !== null
            ? 'Prix et date de fin Vente flash mis à jour.'
            : 'Prix Vente flash mis à jour (date de fin inchangée).');
    }

    private static function action_flash_cancel_offer(): void {
        $offerId = absint($_POST['offer_id'] ?? 0);
        if ($offerId > 0) {
            SDBO_Promotions::cancel_flash_offer($offerId);
        }
        self::redirect_with_notice('flash_sales', 'Offre Vente flash annulée (produit conservé dans le catalogue).');
    }

    private static function action_flash_delete_offer(): void {
        $offerId = absint($_POST['offer_id'] ?? 0);
        if ($offerId > 0) {
            SDBO_Promotions::delete_flash_offer($offerId);
        }
        self::redirect_with_notice('flash_sales', 'Offre supprimée de la liste Vente flash.');
    }

    private static function export_products_csv(): void {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="sdbo-market-produits-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, ['SKU', 'Nom', 'Catégorie', 'Marque', 'Prix Détail (MAD)', 'Prix Promo / BF (MAD)', 'Prix Gros (MAD)', 'Min Gros', 'Stock', 'Black Friday', 'Statut'], ';');
        foreach (wc_get_products(['status' => ['publish', 'draft'], 'limit' => 500]) as $p) {
            $id = $p->get_id();
            $cats = wp_get_post_terms($id, 'product_cat', ['fields' => 'names']);
            fputcsv($out, [
                $p->get_sku(),
                $p->get_name(),
                $cats[0] ?? '',
                get_post_meta($id, '_sdbo_brand', true),
                $p->get_regular_price(),
                $p->get_sale_price(),
                get_post_meta($id, '_sdbo_wholesale_price', true),
                get_post_meta($id, '_sdbo_wholesale_min', true),
                $p->get_stock_quantity(),
                get_post_meta($id, '_sdbo_black_friday', true) === 'yes' ? 'Oui' : 'Non',
                $p->get_status() === 'publish' ? 'Visible' : 'Masqué',
            ], ';');
        }
        fclose($out);
    }

    // -------------------------------------------------------------------------
    // VIEW RENDERERS
    // -------------------------------------------------------------------------
    public static function render_login_screen(): void {
        $notice = self::pop_notice();
        $storeName = sdbo_setting('store_name', 'SDBO Market');
        ?>
        <section class="section" style="max-width:460px;margin:40px auto;">
            <div class="panel" style="padding:32px;border-radius:20px;border:1px solid #f1cbd4;">
                <span class="eyebrow">ESPACE ADMINISTRATION</span>
                <h2 style="margin-top:8px;">Connexion <?php echo esc_html($storeName); ?></h2>
                <p>Connectez-vous avec votre compte administrateur pour gérer les produits, commandes, Black Friday et paramètres.</p>
                <?php if ($notice): ?>
                    <div class="notice" role="status"><?php echo esc_html($notice); ?></div>
                <?php endif; ?>
                <form method="post" class="sdbo-form-stack">
                    <?php wp_nonce_field('sdbo_admin_login'); ?>
                    <label>Identifiant ou e-mail
                        <input name="log" required autocomplete="username" placeholder="sdbo_admin">
                    </label>
                    <label>Mot de passe
                        <input name="pwd" type="password" required autocomplete="current-password">
                    </label>
                    <label class="sdbo-check-label">
                        <input type="checkbox" name="rememberme" value="1" checked>
                        <span>Rester connecté</span>
                    </label>
                    <button type="submit" name="sdbo_admin_login" value="1" class="btn">Accéder au tableau de bord →</button>
                </form>
            </div>
        </section>
        <?php
    }

    public static function render_admin_shell(): void {
        $tab = sanitize_key((string) ($_GET['tab'] ?? 'dashboard'));
        $notice = self::pop_notice();
        $logoutUrl = add_query_arg('sdbo_logout', wp_create_nonce('sdbo_logout'), home_url('/administration/'));

        $navItems = [
            'dashboard'    => 'Vue d’ensemble',
            'orders'       => 'Commandes',
            'flash_sales'  => 'Vente flash',
            'black_friday' => 'Black Friday',
            'products'     => 'Produits',
            'categories'   => 'Catégories',
            'customers'    => 'Clients (historique)',
            'settings'     => 'Paramètres boutique',
            'quotes'       => 'Devis grossistes',
            'warranties'   => 'Garanties & SAV',
            'callbacks'    => 'Rappels clients',
            'services'     => 'Reprises / réservations',
            'shipping'     => 'Livraison, Installation & COD',
            'users'        => 'Utilisateurs & mot de passe',
        ];
        ?>
        <div class="page-shell sdbo-custom-admin-shell">
            <aside class="sidebar">
                <div class="sidebar-title">GESTION DE LA BOUTIQUE</div>
                <?php foreach ($navItems as $k => $label):
                    $isActive = ($tab === $k) || ($k === 'products' && $tab === 'product');
                ?>
                    <a class="<?php echo $isActive ? 'active' : ''; ?>" href="<?php echo esc_url(self::url($k)); ?>">
                        <?php echo esc_html($label); ?> <span>›</span>
                    </a>
                <?php endforeach; ?>
                <hr style="border:0;border-top:1px solid rgba(255,255,255,.15);margin:14px 0;">
                <a href="<?php echo esc_url(home_url('/')); ?>">Voir la boutique ↗</a>
                <a href="<?php echo esc_url($logoutUrl); ?>">Déconnexion ⎋</a>
                <a href="<?php echo esc_url(admin_url()); ?>" style="opacity:.65;font-size:11px;">Réglages WordPress avancés ⚙</a>
            </aside>

            <main class="admin-main">
                <?php if ($notice): ?>
                    <div class="notice<?php echo self::$is_error ? ' sdbo-notice-error' : ''; ?>" role="status"><?php echo esc_html($notice); ?></div>
                <?php endif; ?>

                <?php
                switch ($tab) {
                    case 'products':     self::view_products(); break;
                    case 'product':      self::view_product_edit(); break;
                    case 'categories':   self::view_categories(); break;
                    case 'orders':       self::view_orders(); break;
                    case 'black_friday': self::view_black_friday(); break;
                    case 'flash_sales':  self::view_flash_sales(); break;
                    case 'customers':    self::view_customers(); break;
                    case 'settings':     self::view_settings(); break;
                    case 'quotes':       self::view_cpt_list('sdbo_quote', 'Devis grossistes', 'quotes'); break;
                    case 'warranties':   self::view_warranties(); break;
                    case 'callbacks':    self::view_cpt_list('sdbo_callback', 'Rappels clients', 'callbacks'); break;
                    case 'services':     self::view_cpt_list('sdbo_service_req', 'Reprises & réservations', 'services'); break;
                    case 'shipping':     self::view_shipping(); break;
                    case 'users':        self::view_users(); break;
                    default:             self::view_dashboard(); break;
                }
                ?>
            </main>
        </div>
        <?php
    }

    private static function view_dashboard(): void {
        $orders = wc_get_orders(['limit' => 200, 'status' => ['pending', 'processing', 'on-hold', 'completed', 'cancelled']]);
        $totalOrders = count($orders);
        $revenue = 0.0;
        $newOrders = 0;
        foreach ($orders as $o) {
            if ($o->get_status() !== 'cancelled') {
                $revenue += (float) $o->get_total();
            }
            if (in_array($o->get_status(), ['pending', 'processing', 'on-hold'], true)) {
                $newOrders++;
            }
        }

        $allProducts = wc_get_products(['status' => ['publish', 'draft'], 'limit' => 300]);
        $lowStock = [];
        foreach ($allProducts as $p) {
            $qty = $p->get_stock_quantity();
            if ($p->get_status() === 'publish' && $qty !== null && $qty <= 5) {
                $lowStock[] = $p;
            }
        }

        $bfCfg = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_bf_config() : ['enabled' => false, 'items' => []];
        $bfCount = count($bfCfg['items']);
        $bfStateText = $bfCfg['enabled'] ? 'Actif' : 'Masqué';
        $flashActiveCount = class_exists('SDBO_Promotions') ? count(SDBO_Promotions::get_live_flash_map()) : 0;
        $flashVisibleText = (class_exists('SDBO_Promotions') && SDBO_Promotions::is_flash_visible()) ? 'Affichée' : 'Masquée';

        $countCpt = fn($type) => (int) (wp_count_posts($type)->publish ?? 0);
        ?>
        <section class="section">
            <span class="eyebrow">ADMINISTRATION · <?php echo esc_html(sdbo_setting('store_name', 'ELECTRO WLAD LHAJ')); ?></span>
            <h2>Votre boutique, en un regard.</h2>

            <div class="stats">
                <div><span>Commandes</span><strong><?php echo esc_html((string) $totalOrders); ?></strong></div>
                <div><span>Montant commandé hors annulations</span><strong><?php echo esc_html(sdbo_money($revenue)); ?></strong></div>
                <div><span>Commandes à confirmer / traiter</span><strong><?php echo esc_html((string) $newOrders); ?></strong></div>
                <div><span>Produits au catalogue</span><strong><?php echo esc_html((string) count($allProducts)); ?></strong></div>
            </div>

            <div class="v2-admin-kpis">
                <a href="<?php echo esc_url(self::url('orders')); ?>"><strong><?php echo $newOrders; ?></strong><span>Commandes à traiter</span></a>
                <a href="<?php echo esc_url(self::url('flash_sales')); ?>"><strong><?php echo $flashActiveCount; ?></strong><span>⚡ Vente flash (<?php echo esc_html($flashVisibleText); ?>)</span></a>
                <a href="<?php echo esc_url(self::url('black_friday')); ?>"><strong><?php echo $bfCount; ?></strong><span>✦ Black Friday (<?php echo esc_html($bfStateText); ?>)</span></a>
                <a href="<?php echo esc_url(self::url('quotes')); ?>"><strong><?php echo $countCpt('sdbo_quote'); ?></strong><span>Devis grossistes</span></a>
                <a href="<?php echo esc_url(self::url('callbacks')); ?>"><strong><?php echo $countCpt('sdbo_callback'); ?></strong><span>Clients à rappeler</span></a>
                <a href="<?php echo esc_url(self::url('warranties')); ?>"><strong><?php echo $countCpt('sdbo_warranty'); ?></strong><span>Garanties & SAV</span></a>
            </div>

            <div class="title-row" style="margin-top:26px;">
                <h3>Stock faible (≤ 5 unités)</h3>
                <a href="<?php echo esc_url(self::url('products')); ?>">Voir tous les produits →</a>
            </div>

            <?php if (empty($lowStock)): ?>
                <p>Aucun produit actif avec un stock inférieur ou égal à 5.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Produit</th><th>SKU</th><th>Stock</th><th>Action</th></tr></thead>
                        <tbody>
                            <?php foreach ($lowStock as $p): ?>
                                <tr>
                                    <td><?php echo esc_html($p->get_name()); ?></td>
                                    <td><small><?php echo esc_html($p->get_sku()); ?></small></td>
                                    <td><strong><?php echo esc_html((string) $p->get_stock_quantity()); ?></strong></td>
                                    <td><a href="<?php echo esc_url(self::url('product', ['id' => $p->get_id()])); ?>">Modifier →</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function view_products(): void {
        $search = sanitize_text_field((string) ($_GET['search'] ?? ''));
        $bfOnly = !empty($_GET['bf']);
        $all = wc_get_products(['status' => ['publish', 'draft'], 'limit' => 300, 'orderby' => 'date', 'order' => 'DESC']);
        $items = [];
        foreach ($all as $p) {
            if ($bfOnly && get_post_meta($p->get_id(), '_sdbo_black_friday', true) !== 'yes') {
                continue;
            }
            if ($search !== '') {
                $hay = mb_strtolower($p->get_name() . ' ' . $p->get_sku() . ' ' . get_post_meta($p->get_id(), '_sdbo_brand', true));
                if (!str_contains($hay, mb_strtolower($search))) {
                    continue;
                }
            }
            $items[] = $p;
        }
        $exportUrl = add_query_arg(['sdbo_export' => '1', '_wpnonce' => wp_create_nonce('sdbo_export_csv')], home_url('/administration/'));
        ?>
        <section class="section">
            <div class="title-row">
                <div class="catalog-page-heading">
                    <span class="catalog-kicker">CATALOGUE · PRODUITS</span>
                    <h2>Produits.</h2>
                    <p>Ajoutez vos articles, gérez les stocks, les tarifs détail/gros et la sélection Black Friday.</p>
                </div>
                <div class="admin-quick-actions catalog-action-buttons" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                    <a class="btn outline" href="<?php echo esc_url($exportUrl); ?>">↓ Exporter CSV</a>
                    <a class="btn" href="<?php echo esc_url(self::url('product')); ?>">Nouveau produit +</a>
                </div>
            </div>

            <form method="get" action="<?php echo esc_url(home_url('/administration/')); ?>" class="filters">
                <input type="hidden" name="tab" value="products">
                <input name="search" placeholder="Rechercher par nom, marque ou référence..." value="<?php echo esc_attr($search); ?>">
                <label class="availability-check"><input type="checkbox" name="bf" value="1" <?php checked($bfOnly); ?>> Black Friday uniquement</label>
                <button class="btn outline">Rechercher</button>
                <a href="<?php echo esc_url(self::url('products')); ?>">Tout afficher</a>
            </form>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr><th>Produit</th><th>Catégorie</th><th>Détail / Gros</th><th>Stock</th><th>Visible</th><th>Actions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $p):
                        $id = $p->get_id();
                        $img = wp_get_attachment_image_url($p->get_image_id(), 'thumbnail') ?: get_template_directory_uri() . '/assets/img/product-placeholder.svg';
                        $cats = wp_get_post_terms($id, 'product_cat', ['fields' => 'names']);
                        $ws = (float) get_post_meta($id, '_sdbo_wholesale_price', true);
                        $pricing = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_pricing($p) : null;
                        $bfCfg = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_bf_config() : ['enabled' => false, 'items' => []];
                        $bfConfigured = isset($bfCfg['items'][$id]);
                        $visible = $p->get_status() === 'publish';
                    ?>
                        <tr>
                            <td>
                                <div class="row-product">
                                    <img src="<?php echo esc_url($img); ?>" alt="">
                                    <div>
                                        <strong><?php echo esc_html($p->get_name()); ?></strong>
                                        <small><?php echo esc_html($p->get_sku() ?: ('#' . $id)); ?></small>
                                    </div>
                                </div>
                            </td>
                            <td><?php echo esc_html($cats[0] ?? '—'); ?></td>
                            <td>
                                <?php echo esc_html(sdbo_money($pricing ? $pricing['regular_price'] : $p->get_regular_price())); ?>
                                <?php if ($ws > 0): ?><br><small>Gros : <?php echo esc_html(sdbo_money($ws)); ?></small><?php endif; ?>
                                <?php if ($pricing && $pricing['is_flash']): ?>
                                    <br><strong style="color:#c81e3a;">⚡ Vente flash : <?php echo esc_html(sdbo_money($pricing['effective_price'])); ?></strong>
                                <?php elseif ($pricing && $pricing['is_black_friday']): ?>
                                    <br><strong class="bf-new-price">✦ Black Friday : <?php echo esc_html(sdbo_money($pricing['effective_price'])); ?></strong>
                                <?php elseif ($bfConfigured): ?>
                                    <br><small class="muted">✦ BF configuré (<?php echo esc_html(sdbo_money($bfCfg['items'][$id]['price'])); ?> · masqué)</small>
                                <?php endif; ?>
                            </td>
                            <td><?php echo esc_html((string) ($p->get_stock_quantity() ?? 0)); ?></td>
                            <td><?php echo $visible ? 'Oui' : 'Non'; ?></td>
                            <td>
                                <a href="<?php echo esc_url(self::url('product', ['id' => $id])); ?>"><strong>Modifier</strong></a>
                                <form method="post" style="margin-top:4px;">
                                    <?php wp_nonce_field('sdbo_admin_toggle_product'); ?>
                                    <input type="hidden" name="sdbo_action" value="toggle_product">
                                    <input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
                                    <button class="text-button" type="submit"><?php echo $visible ? 'Masquer' : 'Afficher'; ?></button>
                                </form>
                                <form method="post" style="margin-top:2px;" onsubmit="return confirm('Supprimer ce produit ?');">
                                    <?php wp_nonce_field('sdbo_admin_delete_product'); ?>
                                    <input type="hidden" name="sdbo_action" value="delete_product">
                                    <input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">
                                    <button class="text-button delete-product" type="submit">Supprimer</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
    }

    private static function view_product_edit(): void {
        $id = absint($_GET['id'] ?? 0);
        $p = $id > 0 ? wc_get_product($id) : null;
        $cats = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'exclude' => [get_option('default_product_cat')]]);
        if (is_wp_error($cats)) $cats = [];

        $curCat = 0;
        if ($p) {
            $cids = $p->get_category_ids();
            $curCat = $cids[0] ?? 0;
        }
        $img = ($p && $p->get_image_id()) ? wp_get_attachment_image_url($p->get_image_id(), 'medium') : get_template_directory_uri() . '/assets/img/product-placeholder.svg';
        $bfCfg = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_bf_config() : ['enabled' => false, 'items' => []];
        $isBf = $p ? isset($bfCfg['items'][$id]) : false;
        $bfSavedPrice = ($p && isset($bfCfg['items'][$id]['price'])) ? (string) $bfCfg['items'][$id]['price'] : '';
        ?>
        <section class="section">
            <span class="eyebrow">CATALOGUE · FICHE PRODUIT</span>
            <h2><?php echo $p ? 'Modifier le produit' : 'Nouveau produit'; ?></h2>

            <form method="post" enctype="multipart/form-data" class="panel" style="padding:26px;border-radius:18px;">
                <?php wp_nonce_field('sdbo_admin_save_product'); ?>
                <input type="hidden" name="sdbo_action" value="save_product">
                <input type="hidden" name="id" value="<?php echo esc_attr((string) $id); ?>">

                <div class="columns">
                    <div class="sdbo-form-stack">
                        <label>Nom du produit *<input name="name" required maxlength="180" value="<?php echo esc_attr($p ? $p->get_name() : ''); ?>"></label>
                        <label>Référence unique (SKU) *<input name="sku" required maxlength="60" value="<?php echo esc_attr($p ? $p->get_sku() : 'SDBO-' . strtoupper(wp_generate_password(6, false, false))); ?>"></label>
                        <label>Catégorie *
                            <select name="category_id" required>
                                <option value="">Choisir une catégorie</option>
                                <?php foreach ($cats as $c): ?>
                                    <option value="<?php echo esc_attr((string) $c->term_id); ?>" <?php selected($curCat, $c->term_id); ?>><?php echo esc_html($c->name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Description<textarea name="description" rows="5"><?php echo esc_textarea($p ? $p->get_description() : ''); ?></textarea></label>
                        <label>Synonymes de recherche (FR, Darija, Arabe)<input name="search_aliases" placeholder="frigo, tlaja, tele..." value="<?php echo esc_attr($p ? (string) get_post_meta($id, '_sdbo_search_aliases', true) : ''); ?>"></label>
                        <div class="sdbo-form-grid">
                            <label>Marque<input name="brand" placeholder="LG, Samsung, Beko..." value="<?php echo esc_attr($p ? (string) get_post_meta($id, '_sdbo_brand', true) : ''); ?>"></label>
                            <label>Modèle<input name="model_name" value="<?php echo esc_attr($p ? (string) get_post_meta($id, '_sdbo_model', true) : ''); ?>"></label>
                            <label>Capacité / Taille<input name="capacity" placeholder="9 kg, 350 L..." value="<?php echo esc_attr($p ? (string) get_post_meta($id, '_sdbo_capacity', true) : ''); ?>"></label>
                        </div>
                    </div>

                    <div class="sdbo-form-stack">
                        <div class="sdbo-form-grid">
                            <label>Prix détail (MAD) *<input type="number" step="0.01" min="0" name="retail_price" required value="<?php echo esc_attr($p ? $p->get_regular_price() : ''); ?>"></label>
                            <label>Prix gros (MAD)<input type="number" step="0.01" min="0" name="wholesale_price" value="<?php echo esc_attr($p ? (string) get_post_meta($id, '_sdbo_wholesale_price', true) : ''); ?>"></label>
                            <label>Minimum gros<input type="number" min="1" name="wholesale_min" value="<?php echo esc_attr($p ? (string) max(1, (int) get_post_meta($id, '_sdbo_wholesale_min', true)) : '3'); ?>"></label>
                            <label>Stock disponible *<input type="number" min="0" name="stock" required value="<?php echo esc_attr($p ? (string) ($p->get_stock_quantity() ?? 10) : '10'); ?>"></label>
                        </div>

                        <label>Photo du produit (JPG, PNG, WebP)<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
                        <img src="<?php echo esc_url($img); ?>" alt="Aperçu" style="width:120px;height:120px;object-fit:contain;background:#fff8fa;border:1px solid #f1dce1;border-radius:12px;padding:6px;">

                        <label class="sdbo-check-label"><input type="checkbox" name="featured" value="1" <?php checked($p ? $p->get_featured() : false); ?>> <span>Mettre en vedette sur l’accueil</span></label>
                        <label class="sdbo-check-label"><input type="checkbox" id="sdboBfCheck" name="black_friday" value="1" <?php checked($isBf); ?>> <span>Inclure dans la sélection ✦ Black Friday <small class="muted">(pilotée dans l’onglet Black Friday)</small></span></label>
                        <label id="sdboBfPriceWrap" style="<?php echo $isBf ? '' : 'display:none;'; ?>background:#fff0f3;padding:12px;border-radius:12px;border:1px solid #f1beca;">
                            Prix Black Friday (MAD) — inférieur au prix détail
                            <input type="number" step="0.01" min="0" name="black_friday_price" value="<?php echo esc_attr($bfSavedPrice); ?>" placeholder="Ex. 2990">
                        </label>
                        <label class="sdbo-check-label"><input type="checkbox" name="active" value="1" <?php checked(!$p || $p->get_status() === 'publish'); ?>> <span>Visible dans la boutique</span></label>

                        <div class="sdbo-form-grid" style="background:#fff7f8;padding:14px;border-radius:12px;border:1px solid #f2d5dd;">
                            <label>Type de garantie
                                <?php $wk = $p ? (string) get_post_meta($id, '_sdbo_warranty_kind', true) : 'store'; ?>
                                <select name="warranty_kind">
                                    <option value="none" <?php selected($wk, 'none'); ?>>Aucune / SAV standard</option>
                                    <option value="manufacturer" <?php selected($wk, 'manufacturer'); ?>>Garantie fabricant</option>
                                    <option value="store" <?php selected($wk, 'store'); ?>>Garantie magasin SDBO</option>
                                </select>
                            </label>
                            <label>Durée garantie (mois)<input type="number" min="0" max="120" name="warranty_months" value="<?php echo esc_attr($p ? (string) (int) get_post_meta($id, '_sdbo_warranty_months', true) : '12'); ?>"></label>
                        </div>
                    </div>
                </div>

                <div class="hero-actions" style="margin-top:22px;">
                    <button type="submit" class="btn">Enregistrer le produit →</button>
                    <a class="btn outline" href="<?php echo esc_url(self::url('products')); ?>">Retour à la liste</a>
                </div>
            </form>
            <script>
            (function(){
              var c=document.getElementById('sdboBfCheck'), w=document.getElementById('sdboBfPriceWrap');
              if(c&&w){ c.addEventListener('change',function(){ w.style.display=c.checked?'flex':'none'; }); }
            })();
            </script>
        </section>
        <?php
    }

    private static function view_categories(): void {
        $cats = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'exclude' => [get_option('default_product_cat')]]);
        if (is_wp_error($cats)) $cats = [];
        ?>
        <section class="section">
            <span class="eyebrow">CATALOGUE · CATÉGORIES</span>
            <h2>Catégories.</h2>
            <form method="post" class="panel inline" style="padding:18px;border-radius:14px;display:flex;gap:10px;align-items:center;margin-bottom:18px;">
                <?php wp_nonce_field('sdbo_admin_save_category'); ?>
                <input type="hidden" name="sdbo_action" value="save_category">
                <input name="name" placeholder="Nom de la nouvelle catégorie..." required maxlength="100" style="flex:1;padding:10px 12px;border:1px solid #efc5d0;border-radius:10px;">
                <button type="submit" class="btn">Ajouter +</button>
            </form>

            <?php foreach ($cats as $cat): ?>
                <div class="panel inline" style="padding:14px 18px;border-radius:12px;display:flex;gap:12px;align-items:center;justify-content:space-between;margin-bottom:10px;flex-wrap:wrap;">
                    <form method="post" style="display:flex;gap:10px;align-items:center;flex:1;">
                        <?php wp_nonce_field('sdbo_admin_save_category'); ?>
                        <input type="hidden" name="sdbo_action" value="save_category">
                        <input type="hidden" name="id" value="<?php echo esc_attr((string) $cat->term_id); ?>">
                        <input name="name" value="<?php echo esc_attr($cat->name); ?>" required style="flex:1;max-width:340px;padding:8px 12px;border:1px solid #efc5d0;border-radius:8px;">
                        <span class="muted"><?php echo esc_html((string) $cat->count); ?> produits</span>
                        <button type="submit" class="btn outline small">Renommer</button>
                    </form>
                    <form method="post" onsubmit="return confirm('Supprimer cette catégorie ?');">
                        <?php wp_nonce_field('sdbo_admin_delete_category'); ?>
                        <input type="hidden" name="sdbo_action" value="delete_category">
                        <input type="hidden" name="id" value="<?php echo esc_attr((string) $cat->term_id); ?>">
                        <button type="submit" class="text-button delete-product">Supprimer</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </section>
        <?php
    }

    private static function view_orders(): void {
        $filter = sanitize_key((string) ($_GET['status'] ?? ''));
        $search = trim(sanitize_text_field((string) ($_GET['search'] ?? '')));
        $args = ['limit' => 150, 'orderby' => 'date', 'order' => 'DESC'];
        if ($filter !== '') {
            $args['status'] = $filter;
        }
        $allOrders = wc_get_orders($args);
        $orders = [];
        foreach ($allOrders as $o) {
            if ($search !== '') {
                $startsWithHash = str_starts_with($search, '#');
                $q = mb_strtolower(ltrim($search, '#'));
                $ordNum = mb_strtolower((string) $o->get_order_number());
                if ($startsWithHash || (ctype_digit($q) && strlen($q) <= 4)) {
                    if ($ordNum !== $q && (string) $o->get_id() !== $q) {
                        continue;
                    }
                } else {
                    $hay = mb_strtolower(implode(' ', [
                        $ordNum,
                        (string) $o->get_id(),
                        $o->get_billing_first_name(),
                        $o->get_billing_last_name(),
                        $o->get_billing_phone(),
                        $o->get_billing_city(),
                        (string) $o->get_meta('_sdbo_order_channel'),
                    ]));
                    if (!str_contains($hay, $q)) {
                        continue;
                    }
                }
            }
            $orders[] = $o;
        }

        $statusLabels = [
            'on-hold'    => 'En attente de confirmation',
            'pending'    => 'En attente',
            'processing' => 'En cours (Confirmée)',
            'completed'  => 'Livrée & terminée',
            'cancelled'  => 'Annulée',
        ];
        ?>
        <section class="section">
            <span class="eyebrow">VENTES & EXPÉDITIONS</span>
            <h2>Commandes clients.</h2>

            <form method="get" action="<?php echo esc_url(home_url('/administration/')); ?>" class="filters">
                <input type="hidden" name="tab" value="orders">
                <input name="search" placeholder="Rechercher par n° de commande, nom ou téléphone..." value="<?php echo esc_attr($search); ?>">
                <select name="status">
                    <option value="">Tous les statuts</option>
                    <?php foreach ($statusLabels as $k => $lbl): ?>
                        <option value="<?php echo esc_attr($k); ?>" <?php selected($filter, $k); ?>><?php echo esc_html($lbl); ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="btn outline">Filtrer</button>
                <?php if ($search !== '' || $filter !== ''): ?>
                    <a href="<?php echo esc_url(self::url('orders')); ?>">Réinitialiser</a>
                <?php endif; ?>
            </form>

            <?php if (empty($orders)): ?>
                <div class="panel" style="padding:26px;border-radius:16px;"><p>Aucune commande correspondante. Les commandes passées sur la boutique apparaissent ici automatiquement.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Référence / Client</th><th>Articles & Variantes</th><th>Total & PDF</th><th>Traitement & Paiement</th></tr></thead>
                        <tbody>
                        <?php foreach ($orders as $order):
                            $oid = $order->get_id();
                            $isGuest = !$order->get_user_id();
                            $channel = (string) $order->get_meta('_sdbo_order_channel');
                            $deliveryMode = (string) $order->get_meta('_sdbo_delivery_mode');
                            $paidState = $order->get_meta('_sdbo_cod_paid') ?: ($order->is_paid() ? 'paid' : 'unpaid');
                            $snapshot = class_exists('SDBO_Order_PDF') ? SDBO_Order_PDF::get_order_snapshot($order) : null;
                            $pdfUrl = class_exists('SDBO_Order_PDF') ? SDBO_Order_PDF::get_admin_pdf_url($order) : '';
                        ?>
                            <tr data-order-number="<?php echo esc_attr($order->get_order_number()); ?>">
                                <td>
                                    <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-bottom:4px;">
                                        <strong>#<?php echo esc_html($order->get_order_number()); ?></strong>
                                        <?php if ($channel === 'whatsapp'): ?>
                                            <span class="sdbo-promo-pill is-active" style="background:#e7f8ef;color:#12683d;border-color:#9dddb9;">WhatsApp</span>
                                        <?php endif; ?>
                                        <?php if ($isGuest): ?>
                                            <span class="sdbo-promo-pill is-draft">Invité</span>
                                        <?php endif; ?>
                                    </div>
                                    <small>
                                        <strong><?php echo esc_html(trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name())); ?></strong><br>
                                        Tél. : <?php echo esc_html($order->get_billing_phone() ?: '—'); ?><br>
                                        <?php if ($deliveryMode === 'pickup'): ?>
                                            Mode : Retrait en magasin (Gratuit)
                                        <?php else: ?>
                                            <?php echo esc_html(trim($order->get_billing_address_1() . ($order->get_billing_city() ? ', ' . $order->get_billing_city() : ''))); ?>
                                        <?php endif; ?>
                                        <br><?php echo esc_html($order->get_date_created() ? $order->get_date_created()->date_i18n('d/m/Y H:i') : ''); ?>
                                    </small>
                                </td>
                                <td>
                                    <small>
                                    <?php if (is_array($snapshot) && !empty($snapshot['items'])): ?>
                                        <?php foreach ($snapshot['items'] as $sItem):
                                            $vDet = (string) ($sItem['details'] ?? $sItem['variant_details'] ?? '');
                                            $vRef = (string) ($sItem['ref'] ?? $sItem['sku'] ?? '');
                                        ?>
                                            • <strong><?php echo esc_html((string) ($sItem['name'] ?? 'Produit')); ?></strong>
                                            <?php if ($vDet !== ''): ?>
                                                <em>(<?php echo esc_html($vDet); ?>)</em>
                                            <?php endif; ?>
                                            × <?php echo esc_html((string) ($sItem['qty'] ?? 1)); ?>
                                            — <?php echo esc_html(sdbo_money((float) ($sItem['line_total'] ?? 0))); ?>
                                            <?php if ($vRef !== ''): ?>
                                                <span class="muted">[Réf. <?php echo esc_html($vRef); ?>]</span>
                                            <?php endif; ?><br>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <?php foreach ($order->get_items() as $item): ?>
                                            • <?php echo esc_html($item->get_name()); ?> × <?php echo esc_html((string) $item->get_quantity()); ?>
                                            — <?php echo esc_html(sdbo_money((float) $item->get_total())); ?><br>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                    </small>
                                </td>
                                <td>
                                    <strong><?php echo esc_html(sdbo_money($order->get_total())); ?></strong>
                                    <?php if ((float) $order->get_shipping_total() > 0): ?>
                                        <br><small>Livraison : <?php echo esc_html(sdbo_money($order->get_shipping_total())); ?></small>
                                    <?php endif; ?>
                                    <?php if ($order->get_meta('_sdbo_installation_requested') === 'yes'): ?>
                                        <br><small style="color:#a81734;font-weight:700;">⚙ Installation (+<?php echo esc_html(sdbo_money($order->get_meta('_sdbo_installation_fee'))); ?>)</small>
                                    <?php endif; ?>
                                    <?php if ($pdfUrl): ?>
                                        <div style="margin-top:8px;">
                                            <a class="btn outline small" href="<?php echo esc_url($pdfUrl); ?>" target="_blank" rel="noopener">↓ Télécharger le PDF</a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" class="sdbo-form-stack" style="margin:0;gap:6px;">
                                        <?php wp_nonce_field('sdbo_admin_update_order'); ?>
                                        <input type="hidden" name="sdbo_action" value="update_order">
                                        <input type="hidden" name="id" value="<?php echo esc_attr((string) $oid); ?>">
                                        <select name="status">
                                            <?php foreach ($statusLabels as $k => $lbl): ?>
                                                <option value="<?php echo esc_attr($k); ?>" <?php selected($order->get_status(), $k); ?>><?php echo esc_html($lbl); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <select name="payment">
                                            <option value="unpaid" <?php selected($paidState, 'unpaid'); ?>>Non payé</option>
                                            <option value="paid" <?php selected($paidState, 'paid'); ?>>Payé à la livraison ✓</option>
                                        </select>
                                        <button type="submit" class="btn small">Enregistrer</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function view_black_friday(): void {
        $cfg = SDBO_Promotions::get_bf_config();
        $enabled = $cfg['enabled'];
        $items = $cfg['items'];
        $allProducts = wc_get_products(['status' => ['publish', 'draft'], 'limit' => 300, 'orderby' => 'title', 'order' => 'ASC']);
        ?>
        <section class="section">
            <span class="eyebrow">PROMOTIONS · BLACK FRIDAY</span>
            <h2>Gestion du Black Friday.</h2>
            <p class="muted">Le Black Friday est désactivé par défaut. Activez-le uniquement lorsque vous souhaitez afficher la section, les badges et les prix Black Friday sur la boutique. Désactiver l’interrupteur conserve tous vos produits et prix configurés.</p>

            <div class="panel" style="padding:20px 24px;border-radius:16px;margin:18px 0;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;border:1px solid <?php echo $enabled ? '#9dddb9' : '#f1dce1'; ?>;background:<?php echo $enabled ? '#f3fcf6' : '#fff9fa'; ?>;">
                <div>
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                        <strong style="font-size:16px;">Afficher sur la boutique</strong>
                        <span class="sdbo-promo-pill <?php echo $enabled ? 'is-active' : 'is-cancelled'; ?>">
                            <?php echo $enabled ? 'Activé' : 'Désactivé (masqué)'; ?>
                        </span>
                    </div>
                    <small class="muted">
                        <?php if ($enabled && empty($items)): ?>
                            Activé, mais aucun produit Black Friday n’est encore configuré — la section reste masquée sur la boutique jusqu’à l’ajout d’au moins un produit.
                        <?php elseif ($enabled): ?>
                            La section, les badges et les prix Black Friday sont actuellement visibles sur la boutique (<?php echo count($items); ?> produit(s)).
                        <?php else: ?>
                            La section Black Friday, les liens de navigation, les badges et les prix remisés sont totalement masqués.
                        <?php endif; ?>
                    </small>
                </div>
                <form method="post" style="margin:0;">
                    <?php wp_nonce_field('sdbo_admin_bf_toggle'); ?>
                    <input type="hidden" name="sdbo_action" value="bf_toggle">
                    <input type="hidden" name="bf_enabled" value="<?php echo $enabled ? '0' : '1'; ?>">
                    <button type="submit" class="btn <?php echo $enabled ? 'outline' : ''; ?>">
                        <?php echo $enabled ? 'Désactiver Black Friday' : 'Activer Black Friday sur la boutique'; ?>
                    </button>
                </form>
            </div>

            <div class="panel" style="padding:22px 24px;border-radius:16px;margin-bottom:22px;">
                <h3 style="margin-top:0;">Ajouter un produit au Black Friday</h3>
                <form method="post" class="sdbo-form-grid" style="align-items:end;">
                    <?php wp_nonce_field('sdbo_admin_bf_save_item'); ?>
                    <input type="hidden" name="sdbo_action" value="bf_save_item">
                    <label>Rechercher dans le catalogue
                        <input type="text" id="sdboBfFilter" placeholder="Filtrer par nom ou SKU..." autocomplete="off">
                    </label>
                    <label>Produit *
                        <select name="product_id" id="sdboBfProductSelect" required>
                            <option value="">Choisir un produit…</option>
                            <?php foreach ($allProducts as $p):
                                $reg = SDBO_Promotions::get_raw_regular_price($p);
                                if ($reg <= 0) {
                                    continue;
                                }
                            ?>
                                <option value="<?php echo esc_attr((string) $p->get_id()); ?>" data-regular="<?php echo esc_attr((string) $reg); ?>">
                                    <?php echo esc_html(sprintf('%s [%s] — Prix normal : %s', $p->get_name(), $p->get_sku() ?: ('#' . $p->get_id()), sdbo_money($reg))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Prix Black Friday (MAD) *
                        <input type="number" name="bf_price" step="0.01" min="1" required placeholder="Strictement inférieur au prix normal">
                    </label>
                    <div>
                        <button type="submit" class="btn">Ajouter au Black Friday +</button>
                    </div>
                </form>
            </div>

            <h3>Produits configurés pour Black Friday (<?php echo count($items); ?>)</h3>
            <?php if (empty($items)): ?>
                <div class="panel" style="padding:22px;border-radius:16px;"><p>Aucun produit Black Friday configuré pour le moment.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Produit</th><th>Prix normal</th><th>Prix Black Friday</th><th>Économie</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($items as $pid => $row):
                            $p = wc_get_product((int) $pid);
                            if (!$p) {
                                continue;
                            }
                            $reg = SDBO_Promotions::get_raw_regular_price($p);
                            $bfPrice = (float) ($row['price'] ?? 0);
                            $pct = ($reg > 0 && $bfPrice > 0 && $bfPrice < $reg) ? (int) round((($reg - $bfPrice) / $reg) * 100) : 0;
                            $img = wp_get_attachment_image_url($p->get_image_id(), 'thumbnail') ?: get_template_directory_uri() . '/assets/img/product-placeholder.svg';
                        ?>
                            <tr>
                                <td>
                                    <div class="row-product">
                                        <img src="<?php echo esc_url($img); ?>" alt="">
                                        <div>
                                            <strong><?php echo esc_html($p->get_name()); ?></strong>
                                            <small><?php echo esc_html($p->get_sku() ?: ('#' . $pid)); ?></small>
                                        </div>
                                    </div>
                                </td>
                                <td><?php echo esc_html(sdbo_money($reg)); ?></td>
                                <td>
                                    <form method="post" style="display:flex;gap:8px;align-items:center;margin:0;flex-wrap:wrap;">
                                        <?php wp_nonce_field('sdbo_admin_bf_save_item'); ?>
                                        <input type="hidden" name="sdbo_action" value="bf_save_item">
                                        <input type="hidden" name="product_id" value="<?php echo esc_attr((string) $pid); ?>">
                                        <input type="number" name="bf_price" step="0.01" min="1" value="<?php echo esc_attr((string) $bfPrice); ?>" style="width:120px;padding:7px 10px;border:1px solid #efc5d0;border-radius:8px;" required>
                                        <button type="submit" class="btn small">Mettre à jour</button>
                                    </form>
                                </td>
                                <td>
                                    <?php if ($pct > 0): ?>
                                        <strong style="color:#a81734;">-<?php echo esc_html((string) $pct); ?> %</strong>
                                    <?php else: ?>
                                        <span class="muted">Prix invalide</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" style="margin:0;">
                                        <?php wp_nonce_field('sdbo_admin_bf_remove_item'); ?>
                                        <input type="hidden" name="sdbo_action" value="bf_remove_item">
                                        <input type="hidden" name="product_id" value="<?php echo esc_attr((string) $pid); ?>">
                                        <button type="submit" class="text-button delete-product">Retirer du BF</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <script>
            (function(){
              var inp = document.getElementById('sdboBfFilter');
              var sel = document.getElementById('sdboBfProductSelect');
              if (!inp || !sel) return;
              var opts = Array.prototype.slice.call(sel.options);
              inp.addEventListener('input', function(){
                var q = inp.value.trim().toLowerCase();
                opts.forEach(function(o, idx){
                  if (idx === 0) return;
                  o.hidden = q !== '' && o.textContent.toLowerCase().indexOf(q) === -1;
                });
              });
            })();
            </script>
        </section>
        <?php
    }

    private static function view_flash_sales(): void {
        $visible = SDBO_Promotions::is_flash_visible();
        $offers = SDBO_Promotions::get_all_flash_offers();
        $drafts = array_values(array_filter($offers, fn($r) => ($r['status'] ?? '') === 'draft'));
        $activeCount = count(array_filter($offers, fn($r) => ($r['status'] ?? '') === 'active'));
        $allProducts = wc_get_products(['status' => ['publish', 'draft'], 'limit' => 300, 'orderby' => 'title', 'order' => 'ASC']);
        $tz = wp_timezone();
        $now = time();

        $statusLabels = [
            'draft'     => ['label' => 'Brouillon', 'cls' => 'is-draft'],
            'active'    => ['label' => 'En cours',  'cls' => 'is-active'],
            'expired'   => ['label' => 'Expirée',   'cls' => 'is-expired'],
            'cancelled' => ['label' => 'Annulée',   'cls' => 'is-cancelled'],
        ];
        ?>
        <section class="section">
            <span class="eyebrow">PROMOTIONS · VENTE FLASH</span>
            <h2>Gestion de la Vente flash.</h2>
            <p class="muted">Préparez vos offres en brouillon avec un prix flash et une durée propre à chaque produit, puis cliquez sur « Lancer la vente flash » pour démarrer tous les brouillons ensemble depuis l’horloge serveur. Indépendant de Black Friday.</p>

            <div class="panel" style="padding:20px 24px;border-radius:16px;margin:18px 0;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;border:1px solid <?php echo $visible ? '#9dddb9' : '#f1dce1'; ?>;background:<?php echo $visible ? '#f3fcf6' : '#fff9fa'; ?>;">
                <div>
                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                        <strong style="font-size:16px;">Afficher sur la boutique</strong>
                        <span class="sdbo-promo-pill <?php echo $visible ? 'is-active' : 'is-cancelled'; ?>">
                            <?php echo $visible ? 'Affichée' : 'Masquée sur la boutique'; ?>
                        </span>
                    </div>
                    <small class="muted">
                        <?php if ($visible): ?>
                            <?php echo $activeCount; ?> offre(s) en cours. Masquer coupe immédiatement la section, les badges et les prix flash tout en laissant les compteurs s’écouler.
                        <?php else: ?>
                            La section et les prix Vente flash sont masqués. Les offres en cours continuent de s’écouler et seules les offres non expirées réapparaîtront à la réactivation.
                        <?php endif; ?>
                    </small>
                </div>
                <form method="post" style="margin:0;">
                    <?php wp_nonce_field('sdbo_admin_flash_toggle_visibility'); ?>
                    <input type="hidden" name="sdbo_action" value="flash_toggle_visibility">
                    <input type="hidden" name="flash_visible" value="<?php echo $visible ? '0' : '1'; ?>">
                    <button type="submit" class="btn <?php echo $visible ? 'outline' : ''; ?>">
                        <?php echo $visible ? 'Masquer sur la boutique' : 'Réafficher sur la boutique'; ?>
                    </button>
                </form>
            </div>

            <div class="panel" style="padding:22px 24px;border-radius:16px;margin-bottom:22px;">
                <h3 style="margin-top:0;">Préparer une offre Vente flash (Brouillon)</h3>
                <form method="post" class="sdbo-form-grid" style="align-items:end;">
                    <?php wp_nonce_field('sdbo_admin_flash_add_draft'); ?>
                    <input type="hidden" name="sdbo_action" value="flash_add_draft">
                    <label>Rechercher dans le catalogue
                        <input type="text" id="sdboFlashFilter" placeholder="Filtrer par nom ou SKU..." autocomplete="off">
                    </label>
                    <label>Produit *
                        <select name="product_id" id="sdboFlashProductSelect" required>
                            <option value="">Choisir un produit…</option>
                            <?php foreach ($allProducts as $p):
                                $reg = SDBO_Promotions::get_raw_regular_price($p);
                                if ($reg <= 0) {
                                    continue;
                                }
                            ?>
                                <option value="<?php echo esc_attr((string) $p->get_id()); ?>" data-regular="<?php echo esc_attr((string) $reg); ?>">
                                    <?php echo esc_html(sprintf('%s [%s] — Prix normal : %s', $p->get_name(), $p->get_sku() ?: ('#' . $p->get_id()), sdbo_money($reg))); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Prix Vente flash (MAD) *
                        <input type="number" name="flash_price" step="0.01" min="1" required placeholder="Inférieur au prix normal">
                    </label>
                    <label>Durée *
                        <select name="duration_preset" id="sdboFlashPreset">
                            <option value="20">20 minutes</option>
                            <option value="60" selected>1 heure</option>
                            <option value="300">5 heures</option>
                            <option value="custom">Durée personnalisée…</option>
                        </select>
                    </label>
                    <div id="sdboFlashCustomWrap" style="display:none;gap:8px;align-items:end;grid-template-columns:1fr 1fr;">
                        <label>Valeur
                            <input type="number" name="custom_duration" min="1" step="1" value="30">
                        </label>
                        <label>Unité
                            <select name="custom_unit">
                                <option value="minutes">Minutes</option>
                                <option value="hours">Heures</option>
                            </select>
                        </label>
                    </div>
                    <div>
                        <button type="submit" class="btn">Ajouter en brouillon +</button>
                    </div>
                </form>
            </div>

            <?php if (!empty($drafts)): ?>
                <div class="panel" style="padding:20px 24px;border-radius:16px;margin-bottom:22px;background:#fff4f6;border:1px solid #efb8c5;display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;">
                    <div>
                        <strong style="font-size:16px;color:#8e102a;">⚡ <?php echo count($drafts); ?> brouillon(s) prêt(s) à être lancé(s)</strong>
                        <p style="margin:6px 0 0;font-size:13px;color:#55353c;">
                            Si vous lancez maintenant, fins prévues :
                            <?php
                            $previewParts = [];
                            foreach ($drafts as $d) {
                                $dp = wc_get_product((int) $d['product_id']);
                                $dName = $dp ? $dp->get_name() : ('#' . (int) $d['product_id']);
                                $dMins = max(1, (int) $d['duration_minutes']);
                                $endStr = (new DateTimeImmutable('@' . ($now + $dMins * 60)))->setTimezone($tz)->format('d/m H:i');
                                $previewParts[] = sprintf('%s (%d min → %s)', $dName, $dMins, $endStr);
                            }
                            echo esc_html(implode(' · ', $previewParts));
                            ?>
                        </p>
                    </div>
                    <form method="post" style="margin:0;">
                        <?php wp_nonce_field('sdbo_admin_flash_launch_all'); ?>
                        <input type="hidden" name="sdbo_action" value="flash_launch_all">
                        <button type="submit" class="btn">⚡ Lancer la vente flash</button>
                    </form>
                </div>
            <?php endif; ?>

            <h3>Offres Vente flash (<?php echo count($offers); ?>)</h3>
            <?php if (empty($offers)): ?>
                <div class="panel" style="padding:22px;border-radius:16px;"><p>Aucune offre Vente flash pour le moment. Préparez un produit ci-dessus pour commencer.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Produit</th><th>Statut</th><th>Prix normal / Flash</th><th>Durée & Fin</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($offers as $offer):
                            $oid = (int) $offer['id'];
                            $pid = (int) $offer['product_id'];
                            $p = wc_get_product($pid);
                            $reg = $p ? SDBO_Promotions::get_raw_regular_price($p) : 0;
                            $fp = (float) $offer['flash_price'];
                            $mins = (int) $offer['duration_minutes'];
                            $status = (string) $offer['status'];
                            $stInfo = $statusLabels[$status] ?? ['label' => $status, 'cls' => 'is-expired'];
                            $endsAt = !empty($offer['ends_at']) ? (int) $offer['ends_at'] : 0;
                            $img = ($p && $p->get_image_id()) ? wp_get_attachment_image_url($p->get_image_id(), 'thumbnail') : get_template_directory_uri() . '/assets/img/product-placeholder.svg';
                            $endLocalInput = $endsAt > 0 ? (new DateTimeImmutable('@' . $endsAt))->setTimezone($tz)->format('Y-m-d\TH:i') : '';
                            $endDisplay = $endsAt > 0
                                ? (new DateTimeImmutable('@' . $endsAt))->setTimezone($tz)->format('d/m/Y H:i')
                                : ('Si lancé maintenant : ' . (new DateTimeImmutable('@' . ($now + max(1, $mins) * 60)))->setTimezone($tz)->format('d/m/Y H:i'));
                        ?>
                            <tr data-flash-offer-id="<?php echo esc_attr((string) $oid); ?>" data-flash-status="<?php echo esc_attr($status); ?>">
                                <td>
                                    <div class="row-product">
                                        <img src="<?php echo esc_url($img); ?>" alt="">
                                        <div>
                                            <strong><?php echo esc_html($p ? $p->get_name() : ('Produit #' . $pid)); ?></strong>
                                            <small><?php echo esc_html($p ? ($p->get_sku() ?: ('#' . $pid)) : ('#' . $pid)); ?></small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <span class="sdbo-promo-pill <?php echo esc_attr($stInfo['cls']); ?>"><?php echo esc_html($stInfo['label']); ?></span>
                                </td>
                                <td>
                                    <small>Normal : <?php echo esc_html(sdbo_money($reg)); ?></small><br>
                                    <?php if ($status === 'draft' || $status === 'active'): ?>
                                        <form method="post" class="sdbo-form-stack" style="margin:4px 0 0;gap:6px;">
                                            <?php wp_nonce_field('sdbo_admin_flash_update_offer'); ?>
                                            <input type="hidden" name="sdbo_action" value="flash_update_offer">
                                            <input type="hidden" name="offer_id" value="<?php echo esc_attr((string) $oid); ?>">
                                            <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
                                                <input type="number" name="flash_price" step="0.01" min="1" value="<?php echo esc_attr((string) $fp); ?>" style="width:110px;padding:6px 8px;border:1px solid #efc5d0;border-radius:8px;" required>
                                                <?php if ($status === 'draft'): ?>
                                                    <input type="number" name="duration_minutes" min="1" value="<?php echo esc_attr((string) $mins); ?>" style="width:82px;padding:6px 8px;border:1px solid #efc5d0;border-radius:8px;" title="Durée en minutes"> min
                                                <?php elseif ($status === 'active'): ?>
                                                    <input type="hidden" name="original_ends_at" value="<?php echo esc_attr($endLocalInput); ?>">
                                                    <input type="datetime-local" name="explicit_ends_at" value="<?php echo esc_attr($endLocalInput); ?>" style="padding:6px 8px;border:1px solid #efc5d0;border-radius:8px;font-size:12px;" title="Modifier l’heure de fin (laisser inchangé pour conserver le compteur actuel)">
                                                <?php endif; ?>
                                                <button type="submit" class="btn small">Enregistrer</button>
                                            </div>
                                        </form>
                                    <?php else: ?>
                                        <strong><?php echo esc_html(sdbo_money($fp)); ?></strong>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <small>Durée : <?php echo esc_html((string) $mins); ?> min</small><br>
                                    <small><?php echo esc_html($endDisplay); ?></small>
                                    <?php if ($status === 'active' && $endsAt > $now): ?>
                                        <br><span class="sdbo-flash-timer" data-ends-at="<?php echo esc_attr((string) $endsAt); ?>" style="font-size:12px;font-weight:700;color:#b11432;"></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($status === 'draft'): ?>
                                        <form method="post" style="margin:0 0 6px;">
                                            <?php wp_nonce_field('sdbo_admin_flash_activate_one'); ?>
                                            <input type="hidden" name="sdbo_action" value="flash_activate_one">
                                            <input type="hidden" name="offer_id" value="<?php echo esc_attr((string) $oid); ?>">
                                            <button type="submit" class="btn small">Activer</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($status === 'active'): ?>
                                        <form method="post" style="margin:0 0 6px;">
                                            <?php wp_nonce_field('sdbo_admin_flash_cancel_offer'); ?>
                                            <input type="hidden" name="sdbo_action" value="flash_cancel_offer">
                                            <input type="hidden" name="offer_id" value="<?php echo esc_attr((string) $oid); ?>">
                                            <button type="submit" class="text-button delete-product">Annuler l’offre</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" style="margin:0;">
                                            <?php wp_nonce_field('sdbo_admin_flash_delete_offer'); ?>
                                            <input type="hidden" name="sdbo_action" value="flash_delete_offer">
                                            <input type="hidden" name="offer_id" value="<?php echo esc_attr((string) $oid); ?>">
                                            <button type="submit" class="text-button delete-product">Supprimer</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <script>
            (function(){
              var preset = document.getElementById('sdboFlashPreset');
              var customWrap = document.getElementById('sdboFlashCustomWrap');
              if (preset && customWrap) {
                var syncCustom = function(){
                  customWrap.style.display = preset.value === 'custom' ? 'grid' : 'none';
                };
                preset.addEventListener('change', syncCustom);
                syncCustom();
              }
              var inp = document.getElementById('sdboFlashFilter');
              var sel = document.getElementById('sdboFlashProductSelect');
              if (inp && sel) {
                var opts = Array.prototype.slice.call(sel.options);
                inp.addEventListener('input', function(){
                  var q = inp.value.trim().toLowerCase();
                  opts.forEach(function(o, idx){
                    if (idx === 0) return;
                    o.hidden = q !== '' && o.textContent.toLowerCase().indexOf(q) === -1;
                  });
                });
              }
              var timers = document.querySelectorAll('.sdbo-flash-timer[data-ends-at]');
              if (timers.length) {
                var tick = function(){
                  var nowSec = Math.floor(Date.now() / 1000);
                  timers.forEach(function(el){
                    var end = parseInt(el.getAttribute('data-ends-at') || '0', 10);
                    var rem = end - nowSec;
                    if (rem <= 0) {
                      el.textContent = 'Expirée';
                    } else {
                      var h = Math.floor(rem / 3600);
                      var m = Math.floor((rem % 3600) / 60);
                      var s = rem % 60;
                      el.textContent = 'Reste ' + String(h).padStart(2,'0') + ':' + String(m).padStart(2,'0') + ':' + String(s).padStart(2,'0');
                    }
                  });
                };
                tick();
                setInterval(tick, 1000);
              }
            })();
            </script>
        </section>
        <?php
    }

    private static function view_customers(): void {
        $users = get_users(['role__in' => ['customer', 'subscriber'], 'number' => 100]);
        $resetReqs = get_posts(['post_type' => 'sdbo_pw_reset', 'post_status' => 'publish', 'numberposts' => 30]);
        $storeName = sdbo_setting('store_name', 'SDBO Market');
        ?>
        <section class="section">
            <span class="eyebrow">BASE CLIENTS (HISTORIQUE CONSERVÉ)</span>
            <h2>Clients historiques.</h2>
            <p class="muted">La boutique fonctionne désormais en mode commande invité sans compte client. Les fiches clients existantes et leurs commandes historiques restent conservées ici.</p>

            <?php if (!empty($resetReqs)): ?>
                <div class="panel" style="padding:20px;border-radius:16px;border:1px solid #e6a5b4;background:#fff5f7;margin-bottom:24px;">
                    <span class="eyebrow">MOT DE PASSE OUBLIÉ · DEMANDES EN ATTENTE</span>
                    <h3 style="margin:6px 0 12px;">Demandes de réinitialisation client (<?php echo count($resetReqs); ?>)</h3>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Client / Email</th><th>Téléphone</th><th>Statut e-mail</th><th>Lien sécurisé & actions</th></tr></thead>
                            <tbody>
                            <?php foreach ($resetReqs as $req):
                                $rEmail = (string) get_post_meta($req->ID, '_sdbo_email', true);
                                $rPhone = (string) get_post_meta($req->ID, '_sdbo_phone', true);
                                $rUrl = (string) get_post_meta($req->ID, '_sdbo_reset_url', true);
                                $rSent = get_post_meta($req->ID, '_sdbo_email_sent', true) === 'yes';
                                $digits = preg_replace('/[^0-9]/', '', $rPhone);
                                if (str_starts_with($digits, '0') && strlen($digits) === 10) {
                                    $digits = '212' . substr($digits, 1);
                                }
                                $waMsg = "Bonjour, voici votre lien sécurisé pour choisir un nouveau mot de passe sur {$storeName} : {$rUrl}";
                                $waHref = strlen($digits) >= 8 ? ('https://wa.me/' . $digits . '?text=' . rawurlencode($waMsg)) : ('https://wa.me/?text=' . rawurlencode($waMsg));
                            ?>
                                <tr>
                                    <td><strong><?php echo esc_html($req->post_title); ?></strong><br><small><?php echo esc_html(get_the_date('d/m/Y H:i', $req)); ?></small></td>
                                    <td><?php echo esc_html($rPhone ?: '—'); ?></td>
                                    <td><?php echo $rSent ? 'E-mail envoyé ✓' : 'À envoyer (WhatsApp / lien)'; ?></td>
                                    <td>
                                        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                                            <button type="button" class="btn outline small" onclick="navigator.clipboard.writeText(this.dataset.url);this.textContent='Lien copié ✓';" data-url="<?php echo esc_attr($rUrl); ?>">Copier le lien</button>
                                            <a class="btn small" href="<?php echo esc_url($waHref); ?>" target="_blank" rel="noopener noreferrer">Envoyer par WhatsApp ↗</a>
                                            <form method="post" style="margin:0;">
                                                <?php wp_nonce_field('sdbo_admin_dismiss_pw_reset'); ?>
                                                <input type="hidden" name="sdbo_action" value="dismiss_pw_reset">
                                                <input type="hidden" name="req_id" value="<?php echo esc_attr((string) $req->ID); ?>">
                                                <button type="submit" class="text-button">Marquer traité ✓</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
            <?php if (empty($users)): ?>
                <div class="panel" style="padding:24px;border-radius:16px;"><p>Aucun compte client inscrit pour le moment (les clients détail peuvent commander en invité sans compte).</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Nom / Identifiant</th><th>Email</th><th>Téléphone</th><th>Commandes</th><th>Inscription</th><th>Définir un nouveau mot de passe</th></tr></thead>
                        <tbody>
                        <?php foreach ($users as $u):
                            $orderCount = function_exists('wc_get_customer_order_count') ? wc_get_customer_order_count($u->ID) : 0;
                        ?>
                            <tr>
                                <td><strong><?php echo esc_html($u->display_name); ?></strong><br><small><?php echo esc_html($u->user_login); ?></small></td>
                                <td><?php echo esc_html($u->user_email); ?></td>
                                <td><?php echo esc_html((string) get_user_meta($u->ID, 'billing_phone', true) ?: '—'); ?></td>
                                <td><strong><?php echo esc_html((string) $orderCount); ?></strong></td>
                                <td><?php echo esc_html(date_i18n('d/m/Y', strtotime($u->user_registered))); ?></td>
                                <td>
                                    <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0;">
                                        <?php wp_nonce_field('sdbo_admin_reset_customer_password'); ?>
                                        <input type="hidden" name="sdbo_action" value="reset_customer_password">
                                        <input type="hidden" name="user_id" value="<?php echo esc_attr((string) $u->ID); ?>">
                                        <input type="password" name="new_pass" minlength="8" required placeholder="8 caractères min." style="width:165px;padding:7px 10px;border:1px solid #efc5d0;border-radius:8px;">
                                        <button type="submit" class="btn small">Définir</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function view_settings(): void {
        $o = get_option('sdbo_market_settings', []);
        $logoId = (int) ($o['store_logo_id'] ?? 0);
        $photoId = (int) ($o['store_photo_id'] ?? 0);
        $logoUrl = $logoId > 0 ? (string) wp_get_attachment_image_url($logoId, 'medium') : '';
        $photoUrl = $photoId > 0 ? (string) wp_get_attachment_image_url($photoId, 'medium') : '';
        ?>
        <section class="section">
            <span class="eyebrow">IDENTITÉ & CONTACT</span>
            <h2>Paramètres de la boutique.</h2>

            <div class="cod-admin-settings" style="margin-bottom:20px;">
                <strong>Paiement à la livraison (COD) exclusif · Commande invité détail active</strong>
                <p>Le checkout propose uniquement le paiement en espèces à la livraison, sans coordonnées bancaires ni carte en ligne.</p>
            </div>

            <form method="post" enctype="multipart/form-data" class="panel" style="padding:26px;border-radius:18px;">
                <?php wp_nonce_field('sdbo_admin_save_settings'); ?>
                <input type="hidden" name="sdbo_action" value="save_settings">

                <h3 style="margin-top:0;">Identité visuelle (Logo entreprise & Photo du magasin)</h3>
                <div class="sdbo-form-grid" style="margin-bottom:22px;">
                    <div class="sdbo-media-upload-card">
                        <label>Logo de l’entreprise (en-tête + icône URL / favicon)
                            <input type="file" name="store_logo_file" accept="image/png,image/jpeg,image/webp,image/x-icon">
                        </label>
                        <small class="muted">Affiché dans le header à côté du nom de la boutique ET automatiquement utilisé comme icône dans l’onglet du navigateur (favicon).</small>
                        <?php if ($logoUrl): ?>
                            <div class="sdbo-media-preview">
                                <img src="<?php echo esc_url($logoUrl); ?>" alt="Logo actuel" style="width:68px;height:68px;object-fit:contain;border-radius:12px;">
                                <label class="sdbo-check-label">
                                    <input type="checkbox" name="remove_store_logo" value="1">
                                    <span>Supprimer le logo actuel</span>
                                </label>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="sdbo-media-upload-card">
                        <label>Photo du magasin / showroom (Page d’accueil)
                            <input type="file" name="store_photo_file" accept="image/png,image/jpeg,image/webp">
                        </label>
                        <small class="muted">Affichée dans la section « Notre magasin » sur la page d’accueil.</small>
                        <?php if ($photoUrl): ?>
                            <div class="sdbo-media-preview">
                                <img src="<?php echo esc_url($photoUrl); ?>" alt="Photo magasin" style="width:120px;height:76px;object-fit:cover;border-radius:10px;">
                                <label class="sdbo-check-label">
                                    <input type="checkbox" name="remove_store_photo" value="1">
                                    <span>Supprimer la photo du magasin</span>
                                </label>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <h3>Informations générales & réseaux sociaux</h3>
                <div class="sdbo-form-grid">
                    <label>Nom de la boutique<input name="store_name" value="<?php echo esc_attr($o['store_name'] ?? 'SDBO Market'); ?>"></label>
                    <label>Téléphone<input name="phone" value="<?php echo esc_attr($o['phone'] ?? ''); ?>"></label>
                    <label>WhatsApp boutique — format international sans + (ex. 212661308541)<input name="whatsapp" value="<?php echo esc_attr($o['whatsapp'] ?? ''); ?>" placeholder="2126..."></label>
                    <label>Email support<input name="support_email" type="email" value="<?php echo esc_attr($o['support_email'] ?? ''); ?>"></label>
                    <label class="sdbo-full">Titre Hero (un point sépare le texte en italique rouge)<input name="hero_title" value="<?php echo esc_attr($o['hero_title'] ?? 'Votre quotidien. Bien équipé.'); ?>"></label>
                    <label class="sdbo-full">Sous-titre Hero<input name="hero_subtitle" value="<?php echo esc_attr($o['hero_subtitle'] ?? ''); ?>"></label>
                    <label>Barre promotionnelle rouge
                        <select name="announcement_visible">
                            <option value="1" <?php selected($o['announcement_visible'] ?? '1', '1'); ?>>Visible</option>
                            <option value="0" <?php selected($o['announcement_visible'] ?? '1', '0'); ?>>Masquée</option>
                        </select>
                    </label>
                    <label>Horaires d’ouverture<input name="store_hours" value="<?php echo esc_attr($o['store_hours'] ?? 'Lun–Sam · 9h–18h'); ?>"></label>
                    <label class="sdbo-full">Texte de la barre promotionnelle<input name="announcement_text" value="<?php echo esc_attr($o['announcement_text'] ?? ''); ?>"></label>
                    <label class="sdbo-full">Adresse magasin<input name="address" value="<?php echo esc_attr($o['address'] ?? ''); ?>" placeholder="Ex. Boulevard Zerktouni, Casablanca, Maroc"></label>
                    <label class="sdbo-full">Lien Google Maps (bouton « Ouvrir dans Google Maps »)
                        <input name="maps_url" type="url" value="<?php echo esc_attr($o['maps_url'] ?? ''); ?>" placeholder="https://maps.app.goo.gl/... ou https://www.google.com/maps/place/...">
                    </label>
                    <label class="sdbo-full">Carte Google Maps (collez le code iframe Google Maps, des coordonnées GPS ex. 33.5731,-7.5898, ou une adresse précise)
                        <input name="maps_embed" value="<?php echo esc_attr($o['maps_embed'] ?? ''); ?>" placeholder="Ex. 33.5731,-7.5898 ou code <iframe> Partager > Intégrer une carte de Google Maps">
                    </label>
                    <label>Facebook (HTTPS)<input name="facebook" type="url" value="<?php echo esc_attr($o['facebook'] ?? ''); ?>"></label>
                    <label>Instagram (HTTPS)<input name="instagram" type="url" value="<?php echo esc_attr($o['instagram'] ?? ''); ?>"></label>
                    <label>TikTok (HTTPS)<input name="tiktok" type="url" value="<?php echo esc_attr($o['tiktok'] ?? ''); ?>"></label>
                    <label>YouTube (HTTPS)<input name="youtube" type="url" value="<?php echo esc_attr($o['youtube'] ?? ''); ?>"></label>
                </div>

                <hr style="border:0;border-top:1px solid #f2dfe4;margin:24px 0;">
                <h3>Envoi d’e-mails automatique — SMTP (facultatif, pour Mot de passe oublié & commandes)</h3>
                <p class="muted" style="margin-top:-6px;margin-bottom:14px;">Renseignez un compte SMTP (ex. Gmail avec mot de passe d’application, Brevo ou serveur mail) pour envoyer automatiquement les liens de réinitialisation par e-mail. Sans SMTP, les demandes restent gérables en 1 clic par WhatsApp dans l’onglet Clients.</p>
                <div class="sdbo-form-grid">
                    <label>Serveur SMTP<input name="smtp_host" placeholder="Ex. smtp.gmail.com" value="<?php echo esc_attr($o['smtp_host'] ?? ''); ?>"></label>
                    <label>Port SMTP<input name="smtp_port" type="number" placeholder="587" value="<?php echo esc_attr($o['smtp_port'] ?? '587'); ?>"></label>
                    <label>Sécurité
                        <select name="smtp_secure">
                            <option value="tls" <?php selected($o['smtp_secure'] ?? 'tls', 'tls'); ?>>TLS (port 587 — recommandé)</option>
                            <option value="ssl" <?php selected($o['smtp_secure'] ?? 'tls', 'ssl'); ?>>SSL (port 465)</option>
                            <option value="none" <?php selected($o['smtp_secure'] ?? 'tls', 'none'); ?>>Aucune</option>
                        </select>
                    </label>
                    <label>E-mail expéditeur<input name="smtp_from" type="email" placeholder="contact@votredomaine.com" value="<?php echo esc_attr($o['smtp_from'] ?? ''); ?>"></label>
                    <label>Utilisateur SMTP<input name="smtp_user" autocomplete="off" placeholder="votre-email@gmail.com" value="<?php echo esc_attr($o['smtp_user'] ?? ''); ?>"></label>
                    <label>Mot de passe SMTP (laisser vide pour conserver l’actuel)<input name="smtp_pass" type="password" autocomplete="new-password" placeholder="<?php echo !empty($o['smtp_pass']) ? '•••••••• (enregistré)' : 'Mot de passe d’application'; ?>"></label>
                </div>

                <div style="margin-top:20px;"><button type="submit" class="btn">Enregistrer les paramètres →</button></div>
            </form>
        </section>
        <?php
    }

    private static function view_cpt_list(string $postType, string $title, string $tab): void {
        $posts = get_posts(['post_type' => $postType, 'post_status' => 'publish', 'numberposts' => 100]);
        ?>
        <section class="section">
            <span class="eyebrow">SUIVI SDBO MARKET</span>
            <h2><?php echo esc_html($title); ?>.</h2>
            <?php if (empty($posts)): ?>
                <div class="panel" style="padding:24px;border-radius:16px;"><p>Aucune demande enregistrée pour le moment.</p></div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Dossier</th><th>Détails</th><th>Date</th><th>Suivi</th></tr></thead>
                        <tbody>
                        <?php foreach ($posts as $p):
                            $st = get_post_meta($p->ID, '_sdbo_status', true) ?: get_post_meta($p->ID, '_sdbo_quote_status', true) ?: 'new';
                            $note = (string) get_post_meta($p->ID, '_sdbo_admin_note', true);
                        ?>
                            <tr>
                                <td><strong><?php echo esc_html($p->post_title); ?></strong></td>
                                <td><p style="white-space:pre-wrap;margin:0;font-size:12px;"><?php echo esc_html($p->post_content); ?></p></td>
                                <td><small><?php echo esc_html(get_the_date('d/m/Y H:i', $p)); ?></small></td>
                                <td>
                                    <form method="post" class="sdbo-form-stack" style="margin:0;gap:6px;">
                                        <?php wp_nonce_field('sdbo_admin_update_cpt_status'); ?>
                                        <input type="hidden" name="sdbo_action" value="update_cpt_status">
                                        <input type="hidden" name="return_tab" value="<?php echo esc_attr($tab); ?>">
                                        <input type="hidden" name="id" value="<?php echo esc_attr((string) $p->ID); ?>">
                                        <select name="status">
                                            <option value="new" <?php selected($st, 'new'); ?>>Nouveau</option>
                                            <option value="in_progress" <?php selected($st, 'in_progress'); ?>>En cours</option>
                                            <option value="done" <?php selected($st, 'done'); ?>>Traité ✓</option>
                                            <option value="closed" <?php selected($st, 'closed'); ?>>Clôturé</option>
                                        </select>
                                        <input name="admin_note" placeholder="Note interne..." value="<?php echo esc_attr($note); ?>">
                                        <button type="submit" class="btn small">Mettre à jour</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function view_warranties(): void {
        ?>
        <section class="section">
            <span class="eyebrow">GARANTIES & SAV</span>
            <h2>Émettre un certificat de garantie.</h2>
            <form method="post" class="panel sdbo-form-grid" style="padding:20px;border-radius:16px;margin-bottom:24px;">
                <?php wp_nonce_field('sdbo_admin_create_warranty'); ?>
                <input type="hidden" name="sdbo_action" value="create_warranty">
                <label>Nom du client *<input name="customer_name" required></label>
                <label>Téléphone<input name="phone"></label>
                <label>Produit *<input name="product_name" required placeholder="Ex. LG Lave-linge 9 kg"></label>
                <label>Durée (mois)<input type="number" name="months" value="24" min="1"></label>
                <div class="sdbo-full"><button type="submit" class="btn small">Générer le certificat GAR-... +</button></div>
            </form>
        </section>
        <?php
        self::view_cpt_list('sdbo_warranty', 'Certificats & Dossiers SAV', 'warranties');
    }

    private static function view_shipping(): void {
        $cost = '45';
        $title = 'Livraison standard Maroc (Paiement à la livraison)';
        foreach (WC_Shipping_Zones::get_zones() as $z) {
            foreach ($z['shipping_methods'] as $m) {
                if ($m->id === 'flat_rate') {
                    $cost = (string) $m->get_option('cost', '45');
                    $title = (string) $m->get_option('title', $title);
                }
            }
        }
        $storeName = sdbo_setting('store_name', 'SDBO Market');
        $codOpt = get_option('woocommerce_cod_settings', []);
        $codTitle = sdbo_setting('cod_title', $codOpt['title'] ?? 'Paiement à la livraison (espèces)');
        $codDesc = sdbo_setting('cod_description', $codOpt['description'] ?? 'Aucun paiement bancaire en ligne n’est demandé. Vous réglez votre commande en espèces au moment de la réception, après vérification de votre colis.');
        $codNote = sdbo_setting('cod_note', 'Le statut reste « En attente de paiement » jusqu’à confirmation manuelle lors de la livraison.');
        $codInstr = is_array($codOpt) && !empty($codOpt['instructions']) ? (string) $codOpt['instructions'] : "Merci pour votre commande chez {$storeName} ! Préparez le règlement en espèces lors de la livraison.";
        $codFee = sdbo_setting('cod_fee', '0');

        $instEnabled = sdbo_setting('installation_enabled', '1') === '1';
        $instLabel = sdbo_setting('installation_label', 'Installation à domicile par un technicien');
        $instFee = sdbo_setting('installation_fee', '150');
        $instNote = sdbo_setting('installation_note', 'Mise en service et vérification de votre appareil lors de la livraison.');
        ?>
        <section class="section">
            <span class="eyebrow">EXPÉDITION, INSTALLATION & PAIEMENT</span>
            <h2>Livraison, frais d’installation & Paiement à la livraison.</h2>

            <form method="post" class="panel" style="padding:26px;border-radius:18px;max-width:860px;">
                <?php wp_nonce_field('sdbo_admin_save_shipping'); ?>
                <input type="hidden" name="sdbo_action" value="save_shipping">

                <h3 style="margin-top:0;">1. Livraison standard</h3>
                <div class="sdbo-form-grid" style="margin-bottom:24px;">
                    <label>Intitulé livraison standard
                        <input name="flat_rate_title" value="<?php echo esc_attr($title); ?>" required>
                    </label>
                    <label>Frais de livraison standard (MAD)
                        <input type="number" step="1" min="0" name="flat_rate_cost" value="<?php echo esc_attr($cost); ?>" required>
                    </label>
                </div>
                <p class="muted" style="margin-top:-12px;margin-bottom:24px;">L’option <strong>Retrait en magasin <?php echo esc_html($storeName); ?> (Gratuit)</strong> suit automatiquement le nom de votre boutique.</p>

                <hr style="border:0;border-top:1px solid #f2dfe4;margin:20px 0;">

                <h3>2. Frais d’installation à domicile</h3>
                <div class="sdbo-form-stack" style="margin-bottom:24px;">
                    <label class="sdbo-check-label">
                        <input type="checkbox" name="installation_enabled" value="1" <?php checked($instEnabled); ?>>
                        <span>Proposer l’option d’installation à domicile au checkout</span>
                    </label>
                    <div class="sdbo-form-grid">
                        <label>Libellé du service d’installation
                            <input name="installation_label" value="<?php echo esc_attr($instLabel); ?>" placeholder="Ex. Installation à domicile par un technicien">
                        </label>
                        <label>Frais d’installation (MAD — 0 = Gratuit)
                            <input type="number" step="1" min="0" name="installation_fee" value="<?php echo esc_attr($instFee); ?>">
                        </label>
                        <label class="sdbo-full">Note affichée au client (zones / conditions)
                            <input name="installation_note" value="<?php echo esc_attr($instNote); ?>" placeholder="Ex. Disponible sur Casablanca, Rabat et grandes villes.">
                        </label>
                    </div>
                </div>

                <hr style="border:0;border-top:1px solid #f2dfe4;margin:20px 0;">

                <h3>3. Paiement à la livraison (COD)</h3>
                <div class="sdbo-form-grid">
                    <label>Titre affiché au checkout
                        <input name="cod_title" value="<?php echo esc_attr($codTitle); ?>" required>
                    </label>
                    <label>Frais supplémentaires COD (MAD — 0 = Aucun)
                        <input type="number" step="1" min="0" name="cod_fee" value="<?php echo esc_attr($codFee); ?>">
                    </label>
                    <label class="sdbo-full">Description affichée dans la carte paiement
                        <textarea name="cod_description" rows="3"><?php echo esc_textarea($codDesc); ?></textarea>
                    </label>
                    <label class="sdbo-full">Note sous la carte paiement
                        <input name="cod_note" value="<?php echo esc_attr($codNote); ?>">
                    </label>
                    <label class="sdbo-full">Instructions après validation de commande
                        <textarea name="cod_instructions" rows="2"><?php echo esc_textarea($codInstr); ?></textarea>
                    </label>
                </div>

                <div style="margin-top:22px;">
                    <button type="submit" class="btn">Enregistrer livraison, installation & paiement →</button>
                </div>
            </form>
        </section>
        <?php
    }

    private static function view_users(): void {
        $staff = get_users(['role__in' => ['administrator', 'shop_manager']]);
        ?>
        <section class="section">
            <span class="eyebrow">ÉQUIPE & SÉCURITÉ</span>
            <h2>Utilisateurs & mot de passe.</h2>

            <div class="columns" style="gap:24px;margin-bottom:24px;">
                <form method="post" class="panel sdbo-form-stack" style="padding:24px;border-radius:16px;">
                    <?php wp_nonce_field('sdbo_admin_change_password'); ?>
                    <input type="hidden" name="sdbo_action" value="change_password">
                    <h3>Changer mon mot de passe</h3>
                    <label>Nouveau mot de passe (8 caractères min.)<input type="password" name="new_pass" required minlength="8"></label>
                    <label>Confirmer le mot de passe<input type="password" name="confirm_pass" required minlength="8"></label>
                    <div><button type="submit" class="btn small">Mettre à jour mon mot de passe →</button></div>
                </form>

                <?php if (current_user_can('manage_options')): ?>
                <form method="post" class="panel sdbo-form-stack" style="padding:24px;border-radius:16px;">
                    <?php wp_nonce_field('sdbo_admin_create_user'); ?>
                    <input type="hidden" name="sdbo_action" value="create_user">
                    <h3>Ajouter un gestionnaire / admin</h3>
                    <label>Identifiant *<input name="user_login" required></label>
                    <label>Email *<input type="email" name="user_email" required></label>
                    <label>Mot de passe (8 car. min.) *<input type="password" name="user_pass" required minlength="8"></label>
                    <label>Rôle
                        <select name="role">
                            <option value="shop_manager">Gestionnaire de boutique</option>
                            <option value="administrator">Administrateur complet</option>
                        </select>
                    </label>
                    <div><button type="submit" class="btn small">Créer le compte +</button></div>
                </form>
                <?php endif; ?>
            </div>

            <div class="table-wrap">
                <table>
                    <thead><tr><th>Identifiant</th><th>Email</th><th>Rôle</th></tr></thead>
                    <tbody>
                    <?php foreach ($staff as $u): ?>
                        <tr>
                            <td><strong><?php echo esc_html($u->user_login); ?></strong></td>
                            <td><?php echo esc_html($u->user_email); ?></td>
                            <td><?php echo esc_html(in_array('administrator', (array) $u->roles, true) ? 'Administrateur' : 'Gestionnaire boutique'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
    }
}
