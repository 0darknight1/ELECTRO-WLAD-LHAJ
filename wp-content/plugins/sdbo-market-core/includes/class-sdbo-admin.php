<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * SDBO Market Settings Admin Page in WordPress Dashboard.
 */
class SDBO_Admin {
    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'register_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
    }

    public static function register_menu(): void {
        add_menu_page(
            'SDBO Market',
            'SDBO Market',
            'manage_options',
            'sdbo-market',
            [__CLASS__, 'render_settings_page'],
            'dashicons-store',
            56
        );
        add_submenu_page(
            'sdbo-market',
            'Paramètres boutique',
            'Paramètres boutique',
            'manage_options',
            'sdbo-market',
            [__CLASS__, 'render_settings_page']
        );
    }

    public static function register_settings(): void {
        register_setting('sdbo_market_group', 'sdbo_market_settings', [
            'sanitize_callback' => [__CLASS__, 'sanitize_settings'],
        ]);
    }

    public static function sanitize_settings($input): array {
        $clean = [];
        $fields = [
            'store_name', 'hero_title', 'hero_subtitle',
            'announcement_visible', 'announcement_text',
            'phone', 'whatsapp', 'support_email', 'address',
            'store_hours', 'maps_url',
            'facebook', 'instagram', 'tiktok', 'youtube',
        ];
        foreach ($fields as $f) {
            $clean[$f] = isset($input[$f]) ? sanitize_text_field((string) $input[$f]) : '';
        }
        return $clean;
    }

    public static function render_settings_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $notice = '';
        if (isset($_POST['sdbo_reseed']) && check_admin_referer('sdbo_reseed_action')) {
            SDBO_Seeder::run();
            $notice = 'Catalogue, pages et paramètres SDBO Market v2.7.2 synchronisés avec succès (aucun produit existant supprimé).';
        }

        $opts = get_option('sdbo_market_settings', []);
        ?>
        <div class="wrap">
            <h1>SDBO Market v2.7.2 — Paramètres boutique (WooCommerce)</h1>
            <?php if ($notice): ?>
                <div class="notice notice-success"><p><?php echo esc_html($notice); ?></p></div>
            <?php endif; ?>

            <div class="cod-admin-settings" style="background:#fff5f7;border:1px solid #efc6d0;border-radius:12px;padding:16px 20px;margin:16px 0;max-width:840px;">
                <strong style="color:#9a1735;">Mode paiement à la livraison (COD) actif · Commande invité détail active</strong>
                <p style="margin:6px 0 0;color:#554148;">Conformément à SDBO Market v2.7.2, seul le paiement à la livraison est proposé au checkout et les clients détail peuvent commander sans créer de compte.</p>
            </div>

            <form method="post" action="options.php" style="max-width:840px;">
                <?php settings_fields('sdbo_market_group'); ?>
                <table class="form-table" role="presentation">
                    <tr><th>Nom de la boutique</th><td><input class="regular-text" name="sdbo_market_settings[store_name]" value="<?php echo esc_attr($opts['store_name'] ?? 'SDBO Market'); ?>"></td></tr>
                    <tr><th>Titre Hero (utiliser un point pour l'accent)</th><td><input class="large-text" name="sdbo_market_settings[hero_title]" value="<?php echo esc_attr($opts['hero_title'] ?? 'Votre quotidien. Bien équipé.'); ?>"></td></tr>
                    <tr><th>Sous-titre Hero</th><td><input class="large-text" name="sdbo_market_settings[hero_subtitle]" value="<?php echo esc_attr($opts['hero_subtitle'] ?? 'L’électroménager et les essentiels de la maison, en gros et au détail.'); ?>"></td></tr>
                    <tr><th>Barre promotionnelle</th><td>
                        <select name="sdbo_market_settings[announcement_visible]">
                            <option value="1" <?php selected($opts['announcement_visible'] ?? '1', '1'); ?>>Visible</option>
                            <option value="0" <?php selected($opts['announcement_visible'] ?? '1', '0'); ?>>Masquée</option>
                        </select>
                        <input class="large-text" style="margin-top:8px;" name="sdbo_market_settings[announcement_text]" value="<?php echo esc_attr($opts['announcement_text'] ?? 'Bienvenue chez SDBO Market · Électroménager, maison & multimédia · Paiement à la livraison'); ?>">
                    </td></tr>
                    <tr><th>Téléphone</th><td><input class="regular-text" name="sdbo_market_settings[phone]" value="<?php echo esc_attr($opts['phone'] ?? ''); ?>" placeholder="+212 6 00 00 00 00"></td></tr>
                    <tr><th>WhatsApp (chiffres uniquement)</th><td><input class="regular-text" name="sdbo_market_settings[whatsapp]" value="<?php echo esc_attr($opts['whatsapp'] ?? ''); ?>" placeholder="212600000000"></td></tr>
                    <tr><th>Email support</th><td><input class="regular-text" type="email" name="sdbo_market_settings[support_email]" value="<?php echo esc_attr($opts['support_email'] ?? ''); ?>"></td></tr>
                    <tr><th>Adresse magasin</th><td><input class="large-text" name="sdbo_market_settings[address]" value="<?php echo esc_attr($opts['address'] ?? 'Maroc · Vente en gros et au détail'); ?>"></td></tr>
                    <tr><th>Horaires</th><td><input class="regular-text" name="sdbo_market_settings[store_hours]" value="<?php echo esc_attr($opts['store_hours'] ?? 'Lun–Sam · 9h–18h'); ?>"></td></tr>
                    <tr><th>Lien Google Maps</th><td><input class="large-text" type="url" name="sdbo_market_settings[maps_url]" value="<?php echo esc_attr($opts['maps_url'] ?? ''); ?>"></td></tr>
                    <tr><th>Réseaux sociaux (HTTPS)</th><td>
                        <p><input class="large-text" type="url" name="sdbo_market_settings[facebook]" placeholder="https://facebook.com/..." value="<?php echo esc_attr($opts['facebook'] ?? ''); ?>"></p>
                        <p><input class="large-text" type="url" name="sdbo_market_settings[instagram]" placeholder="https://instagram.com/..." value="<?php echo esc_attr($opts['instagram'] ?? ''); ?>"></p>
                        <p><input class="large-text" type="url" name="sdbo_market_settings[tiktok]" placeholder="https://tiktok.com/@..." value="<?php echo esc_attr($opts['tiktok'] ?? ''); ?>"></p>
                        <p><input class="large-text" type="url" name="sdbo_market_settings[youtube]" placeholder="https://youtube.com/..." value="<?php echo esc_attr($opts['youtube'] ?? ''); ?>"></p>
                    </td></tr>
                </table>
                <?php submit_button('Enregistrer les paramètres'); ?>
            </form>

            <hr>
            <h2>Catalogue de démonstration SDBO Market v2.7.2</h2>
            <p>Importer ou compléter les 9 catégories et 34 produits SDBO Market v2.7.2 (sans écraser vos produits existants).</p>
            <form method="post">
                <?php wp_nonce_field('sdbo_reseed_action'); ?>
                <button type="submit" name="sdbo_reseed" value="1" class="button button-secondary">Synchroniser le catalogue & pages SDBO</button>
            </form>
        </div>
        <?php
    }
}
