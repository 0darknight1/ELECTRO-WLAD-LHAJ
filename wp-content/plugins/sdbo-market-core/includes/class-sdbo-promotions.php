<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Unified Server-Clock Promotions Engine for Electro Wlad Lhaj:
 * - Black Friday: owner-controlled switch (OFF by default), product selection + promo prices,
 *   preserved when disabled, hidden everywhere when disabled or empty.
 * - Vente flash: independent draft -> launch workflow with per-product durations (20m/1h/5h/custom),
 *   shared server launch timestamp, individual activation/editing/cancellation, hide/show switch
 *   that keeps timers ticking, and server-clock auto-expiry even with no page open.
 * - One single pricing rule across homepage, catalog, detail, cart, and checkout:
 *   always applies the lowest eligible active price without stacking discounts.
 */
class SDBO_Promotions {
    private static bool $in_price_hook = false;
    private static ?array $active_flash_cache = null;

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'sdbo_flash_offers';
    }

    public static function init(): void {
        add_action('init', [__CLASS__, 'maybe_migrate'], 5);
        add_action('rest_api_init', [__CLASS__, 'register_rest_routes']);

        // Unified WooCommerce pricing hooks (simple products + variations)
        add_filter('woocommerce_product_get_price', [__CLASS__, 'filter_price'], 99, 2);
        add_filter('woocommerce_product_get_sale_price', [__CLASS__, 'filter_sale_price'], 99, 2);
        add_filter('woocommerce_product_is_on_sale', [__CLASS__, 'filter_is_on_sale'], 99, 2);
        add_filter('woocommerce_product_variation_get_price', [__CLASS__, 'filter_price'], 99, 2);
        add_filter('woocommerce_product_variation_get_sale_price', [__CLASS__, 'filter_sale_price'], 99, 2);
        add_filter('woocommerce_variation_prices_price', [__CLASS__, 'filter_variation_price'], 99, 3);
        add_filter('woocommerce_variation_prices_sale_price', [__CLASS__, 'filter_variation_sale_price'], 99, 3);
        add_filter('woocommerce_get_variation_prices_hash', [__CLASS__, 'variation_prices_hash'], 99, 1);
    }

    /**
     * Safe, idempotent migration preserving all existing products, customer records, and orders.
     */
    public static function maybe_migrate(): void {
        $ver = (string) get_option('sdbo_promos_db_version', '');
        if ($ver === '1.0.1') {
            return;
        }
        self::migrate();
    }

    public static function migrate(): void {
        global $wpdb;
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_id BIGINT UNSIGNED NOT NULL,
            flash_price DECIMAL(12,2) NOT NULL,
            duration_minutes INT UNSIGNED NOT NULL DEFAULT 60,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            started_at BIGINT UNSIGNED NULL DEFAULT NULL,
            ends_at BIGINT UNSIGNED NULL DEFAULT NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            updated_at BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            KEY idx_product_status (product_id, status),
            KEY idx_status_ends (status, ends_at)
        ) {$charset};";
        dbDelta($sql);

        // Initialize Black Friday config OFF by default, importing existing BF products without losing them
        $existingCfg = get_option('sdbo_bf_config', null);
        if ($existingCfg === null || (is_array($existingCfg) && empty($existingCfg['items']) && ($existingCfg['enabled'] ?? '0') === '0')) {
            $items = is_array($existingCfg['items'] ?? null) ? $existingCfg['items'] : [];
            if (function_exists('wc_get_product')) {
                $bfPostIds = get_posts([
                    'post_type'      => 'product',
                    'post_status'    => ['publish', 'draft'],
                    'posts_per_page' => 200,
                    'fields'         => 'ids',
                    'meta_key'       => '_sdbo_black_friday',
                    'meta_value'     => 'yes',
                ]);
                foreach ($bfPostIds as $bfPid) {
                    $p = wc_get_product((int) $bfPid);
                    if (!$p instanceof WC_Product) {
                        continue;
                    }
                    $reg = (float) $p->get_regular_price('edit');
                    $sale = (float) $p->get_sale_price('edit');
                    if ($reg > 0 && $sale > 0 && $sale < $reg) {
                        $items[(int) $p->get_id()] = ['price' => $sale];
                        // Clear static WC sale price so BF prices only apply when owner turns BF switch ON
                        $p->set_sale_price('');
                        $p->save();
                    }
                }
            }
            update_option('sdbo_bf_config', [
                'enabled' => '0', // Off by default as required
                'items'   => $items,
            ]);
        }

        if (get_option('sdbo_flash_config', null) === null) {
            update_option('sdbo_flash_config', [
                'visible' => '1',
            ]);
        }

        update_option('sdbo_promos_db_version', '1.0.1');
    }

    public static function flush_cache(): void {
        self::$active_flash_cache = null;
    }

    // =========================================================================
    // BLACK FRIDAY STATE & MUTATIONS
    // =========================================================================
    public static function get_bf_config(): array {
        $cfg = get_option('sdbo_bf_config', []);
        if (!is_array($cfg)) {
            $cfg = [];
        }
        return [
            'enabled' => (($cfg['enabled'] ?? '0') === '1'),
            'items'   => is_array($cfg['items'] ?? null) ? $cfg['items'] : [],
        ];
    }

    public static function set_bf_enabled(bool $enabled): void {
        $cfg = self::get_bf_config();
        update_option('sdbo_bf_config', [
            'enabled' => $enabled ? '1' : '0',
            'items'   => $cfg['items'],
        ]);
        self::flush_cache();
    }

    public static function save_bf_item(int $productId, float $price): void {
        $product = wc_get_product($productId);
        if (!$product instanceof WC_Product) {
            throw new RuntimeException('Produit introuvable.');
        }
        $reg = self::get_raw_regular_price($product);
        if ($price <= 0 || ($reg > 0 && $price >= $reg)) {
            throw new RuntimeException(sprintf(
                'Le prix Black Friday (%s) doit être positif et strictement inférieur au prix normal (%s).',
                sdbo_money($price),
                sdbo_money($reg)
            ));
        }
        $cfg = self::get_bf_config();
        $cfg['items'][$productId] = ['price' => round($price, 2)];
        update_option('sdbo_bf_config', [
            'enabled' => $cfg['enabled'] ? '1' : '0',
            'items'   => $cfg['items'],
        ]);
        update_post_meta($productId, '_sdbo_black_friday', 'yes');
        // Ensure static sale price doesn't bypass the Black Friday master switch
        if ((float) $product->get_sale_price('edit') > 0) {
            $product->set_sale_price('');
            $product->save();
        }
        self::flush_cache();
    }

    public static function remove_bf_item(int $productId): void {
        $cfg = self::get_bf_config();
        unset($cfg['items'][$productId]);
        update_option('sdbo_bf_config', [
            'enabled' => $cfg['enabled'] ? '1' : '0',
            'items'   => $cfg['items'],
        ]);
        update_post_meta($productId, '_sdbo_black_friday', 'no');
        self::flush_cache();
    }

    public static function get_eligible_bf_products(): array {
        $cfg = self::get_bf_config();
        if (!$cfg['enabled'] || empty($cfg['items'])) {
            return [];
        }
        $result = [];
        foreach ($cfg['items'] as $pid => $row) {
            $p = wc_get_product((int) $pid);
            if (!$p instanceof WC_Product || $p->get_status() !== 'publish') {
                continue;
            }
            $reg = self::get_raw_regular_price($p);
            $bfPrice = (float) ($row['price'] ?? 0);
            if ($bfPrice > 0 && $reg > 0 && $bfPrice < $reg) {
                $result[] = $p;
            }
        }
        return $result;
    }

    public static function should_show_black_friday(): bool {
        return !empty(self::get_eligible_bf_products());
    }

    // =========================================================================
    // VENTE FLASH STATE & MUTATIONS (SERVER CLOCK AUTHORITATIVE)
    // =========================================================================
    public static function is_flash_visible(): bool {
        $cfg = get_option('sdbo_flash_config', ['visible' => '1']);
        return is_array($cfg) ? (($cfg['visible'] ?? '1') === '1') : true;
    }

    public static function set_flash_visible(bool $visible): void {
        update_option('sdbo_flash_config', ['visible' => $visible ? '1' : '0']);
        self::flush_cache();
    }

    /**
     * Lazily transition any active offers whose ends_at <= server time() to 'expired'.
     */
    public static function sync_expired_flash_offers(): void {
        global $wpdb;
        $table = self::table_name();
        $now = time();
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'expired', updated_at = %d WHERE status = 'active' AND ends_at IS NOT NULL AND ends_at <= %d",
            $now,
            $now
        ));
    }

    public static function get_all_flash_offers(): array {
        global $wpdb;
        self::sync_expired_flash_offers();
        $table = self::table_name();
        $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY FIELD(status,'active','draft','expired','cancelled'), id DESC", ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    /**
     * Map of product_id => active unexpired flash offer row (ignores visibility flag; caller checks visibility).
     */
    public static function get_live_flash_map(): array {
        if (self::$active_flash_cache !== null) {
            return self::$active_flash_cache;
        }
        global $wpdb;
        self::sync_expired_flash_offers();
        $table = self::table_name();
        $now = time();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE status = 'active' AND ends_at IS NOT NULL AND ends_at > %d ORDER BY flash_price ASC",
            $now
        ), ARRAY_A);
        $map = [];
        foreach ((array) $rows as $r) {
            $pid = (int) $r['product_id'];
            if (!isset($map[$pid])) {
                $map[$pid] = [
                    'id'               => (int) $r['id'],
                    'product_id'       => $pid,
                    'flash_price'      => (float) $r['flash_price'],
                    'duration_minutes' => (int) $r['duration_minutes'],
                    'started_at'       => (int) $r['started_at'],
                    'ends_at'          => (int) $r['ends_at'],
                    'status'           => 'active',
                ];
            }
        }
        self::$active_flash_cache = $map;
        return $map;
    }

    public static function get_visible_flash_products(): array {
        if (!self::is_flash_visible()) {
            return [];
        }
        $map = self::get_live_flash_map();
        if (empty($map)) {
            return [];
        }
        $products = [];
        foreach ($map as $pid => $offer) {
            $p = wc_get_product($pid);
            if (!$p instanceof WC_Product || $p->get_status() !== 'publish') {
                continue;
            }
            $reg = self::get_raw_regular_price($p);
            if ($offer['flash_price'] > 0 && $reg > 0 && $offer['flash_price'] < $reg) {
                $products[] = $p;
            }
        }
        return $products;
    }

    public static function should_show_flash_sale(): bool {
        return !empty(self::get_visible_flash_products());
    }

    public static function add_flash_draft(int $productId, float $flashPrice, int $durationMinutes): int {
        global $wpdb;
        $product = wc_get_product($productId);
        if (!$product instanceof WC_Product) {
            throw new RuntimeException('Produit introuvable.');
        }
        $reg = self::get_raw_regular_price($product);
        if ($flashPrice <= 0 || ($reg > 0 && $flashPrice >= $reg)) {
            throw new RuntimeException(sprintf(
                'Le prix Vente flash (%s) doit être positif et inférieur au prix normal (%s).',
                sdbo_money($flashPrice),
                sdbo_money($reg)
            ));
        }
        if ($durationMinutes < 1) {
            throw new RuntimeException('La durée de la vente flash doit être supérieure à 0 minute.');
        }

        $table = self::table_name();
        $now = time();
        // If there is already a draft for this product, update it cleanly
        $existingDraftId = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE product_id = %d AND status = 'draft' LIMIT 1",
            $productId
        ));
        if ($existingDraftId > 0) {
            $wpdb->update($table, [
                'flash_price'      => round($flashPrice, 2),
                'duration_minutes' => $durationMinutes,
                'updated_at'       => $now,
            ], ['id' => $existingDraftId]);
            self::flush_cache();
            return $existingDraftId;
        }

        $wpdb->insert($table, [
            'product_id'       => $productId,
            'flash_price'      => round($flashPrice, 2),
            'duration_minutes' => $durationMinutes,
            'status'           => 'draft',
            'started_at'       => null,
            'ends_at'          => null,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
        self::flush_cache();
        return (int) $wpdb->insert_id;
    }

    /**
     * Launch all prepared draft offers simultaneously from one shared server timestamp.
     */
    public static function launch_all_drafts(): int {
        global $wpdb;
        $table = self::table_name();
        $drafts = $wpdb->get_results("SELECT * FROM {$table} WHERE status = 'draft'", ARRAY_A);
        if (empty($drafts)) {
            return 0;
        }
        $now = time();
        $launched = 0;
        foreach ($drafts as $d) {
            $pid = (int) $d['product_id'];
            $p = wc_get_product($pid);
            $reg = $p ? self::get_raw_regular_price($p) : 0;
            $fp = (float) $d['flash_price'];
            if (!$p || $fp <= 0 || ($reg > 0 && $fp >= $reg)) {
                continue;
            }
            // Cancel any older active offer for the same product before starting the new one
            $wpdb->update($table, ['status' => 'cancelled', 'updated_at' => $now], [
                'product_id' => $pid,
                'status'     => 'active',
            ]);
            $mins = max(1, (int) $d['duration_minutes']);
            $wpdb->update($table, [
                'status'     => 'active',
                'started_at' => $now,
                'ends_at'    => $now + ($mins * 60),
                'updated_at' => $now,
            ], ['id' => (int) $d['id']]);
            $launched++;
        }
        if ($launched > 0) {
            self::set_flash_visible(true);
        }
        self::flush_cache();
        return $launched;
    }

    /**
     * Activate a single draft offer independently without affecting other running timers.
     */
    public static function activate_single_offer(int $offerId): void {
        global $wpdb;
        $table = self::table_name();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $offerId), ARRAY_A);
        if (!$row || $row['status'] !== 'draft') {
            throw new RuntimeException('Offre brouillon introuvable.');
        }
        $pid = (int) $row['product_id'];
        $p = wc_get_product($pid);
        $reg = $p ? self::get_raw_regular_price($p) : 0;
        $fp = (float) $row['flash_price'];
        if (!$p || $fp <= 0 || ($reg > 0 && $fp >= $reg)) {
            throw new RuntimeException('Le prix flash n’est plus valide par rapport au prix normal.');
        }
        $now = time();
        $wpdb->update($table, ['status' => 'cancelled', 'updated_at' => $now], [
            'product_id' => $pid,
            'status'     => 'active',
        ]);
        $mins = max(1, (int) $row['duration_minutes']);
        $wpdb->update($table, [
            'status'     => 'active',
            'started_at' => $now,
            'ends_at'    => $now + ($mins * 60),
            'updated_at' => $now,
        ], ['id' => $offerId]);
        self::flush_cache();
    }

    /**
     * Edit flash price (preserving ends_at on active offers!) and optionally update duration/end_time explicitly.
     */
    public static function update_flash_offer(int $offerId, float $newPrice, ?int $newDurationMinutes = null, ?int $explicitEndsAt = null): void {
        global $wpdb;
        $table = self::table_name();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $offerId), ARRAY_A);
        if (!$row) {
            throw new RuntimeException('Offre introuvable.');
        }
        $p = wc_get_product((int) $row['product_id']);
        $reg = $p ? self::get_raw_regular_price($p) : 0;
        if ($newPrice <= 0 || ($reg > 0 && $newPrice >= $reg)) {
            throw new RuntimeException(sprintf(
                'Le prix Vente flash (%s) doit être positif et inférieur au prix normal (%s).',
                sdbo_money($newPrice),
                sdbo_money($reg)
            ));
        }

        $now = time();
        $update = [
            'flash_price' => round($newPrice, 2),
            'updated_at'  => $now,
        ];

        if ($row['status'] === 'draft' && $newDurationMinutes !== null && $newDurationMinutes >= 1) {
            $update['duration_minutes'] = $newDurationMinutes;
        } elseif ($row['status'] === 'active' && $explicitEndsAt !== null) {
            if ($explicitEndsAt <= $now) {
                throw new RuntimeException('La nouvelle date/heure de fin doit être dans le futur.');
            }
            $update['ends_at'] = $explicitEndsAt;
        }

        $wpdb->update($table, $update, ['id' => $offerId]);
        self::flush_cache();
    }

    public static function cancel_flash_offer(int $offerId): void {
        global $wpdb;
        $table = self::table_name();
        $wpdb->update($table, [
            'status'     => 'cancelled',
            'updated_at' => time(),
        ], ['id' => $offerId]);
        self::flush_cache();
    }

    public static function delete_flash_offer(int $offerId): void {
        global $wpdb;
        $table = self::table_name();
        $wpdb->delete($table, ['id' => $offerId]);
        self::flush_cache();
    }

    // =========================================================================
    // ONE SINGLE AUTHORITATIVE PRICING RULE (NO STACKING, LOWEST ELIGIBLE PRICE)
    // =========================================================================
    public static function get_raw_regular_price(WC_Product $product): float {
        $reg = (float) $product->get_regular_price('edit');
        if ($reg <= 0 && $product->is_type('variable')) {
            $reg = (float) $product->get_variation_regular_price('min', false);
        }
        if ($reg <= 0 && $product->get_parent_id() > 0) {
            $parent = wc_get_product($product->get_parent_id());
            if ($parent instanceof WC_Product) {
                $reg = (float) $parent->get_regular_price('edit');
            }
        }
        return max(0.0, $reg);
    }

    /**
     * Compute effective server-clock pricing for any simple product or variation.
     */
    public static function get_pricing(WC_Product $product): array {
        $pid = (int) $product->get_id();
        $parentId = (int) $product->get_parent_id();
        $regular = self::get_raw_regular_price($product);
        $rawSale = (float) $product->get_sale_price('edit');
        $effective = $regular;
        $source = 'regular';
        $flashEndsAt = 0;

        // 1. Standard non-campaign sale price if set
        if ($rawSale > 0 && $regular > 0 && $rawSale < $regular) {
            $effective = $rawSale;
            $source = 'sale';
        }

        // 2. Black Friday price (only if master switch ON)
        $bfCfg = self::get_bf_config();
        if ($bfCfg['enabled']) {
            $bfRow = $bfCfg['items'][$pid] ?? ($parentId > 0 ? ($bfCfg['items'][$parentId] ?? null) : null);
            $bfPrice = is_array($bfRow) ? (float) ($bfRow['price'] ?? 0) : 0.0;
            if ($bfPrice > 0 && $regular > 0 && $bfPrice < $regular && $bfPrice < $effective) {
                $effective = $bfPrice;
                $source = 'black_friday';
            }
        }

        // 3. Vente Flash price (only if visibility switch ON and server clock < ends_at)
        if (self::is_flash_visible()) {
            $flashMap = self::get_live_flash_map();
            $flashRow = $flashMap[$pid] ?? ($parentId > 0 ? ($flashMap[$parentId] ?? null) : null);
            if ($flashRow && (int) $flashRow['ends_at'] > time()) {
                $fp = (float) $flashRow['flash_price'];
                if ($fp > 0 && $regular > 0 && $fp < $regular && $fp < $effective) {
                    $effective = $fp;
                    $source = 'flash';
                    $flashEndsAt = (int) $flashRow['ends_at'];
                }
            }
        }

        $discount = max(0.0, $regular - $effective);
        $pct = ($regular > 0 && $discount > 0) ? (int) round(($discount / $regular) * 100) : 0;

        return [
            'product_id'      => $pid,
            'regular_price'   => $regular,
            'effective_price' => $effective,
            'is_discounted'   => ($discount > 0.001),
            'discount_amount' => $discount,
            'discount_pct'    => $pct,
            'source'          => $source, // 'flash' | 'black_friday' | 'sale' | 'regular'
            'is_flash'        => ($source === 'flash'),
            'is_black_friday' => ($source === 'black_friday'),
            'flash_ends_at'   => $flashEndsAt,
            'server_now'      => time(),
        ];
    }

    public static function filter_price($price, $product) {
        if (self::$in_price_hook || !$product instanceof WC_Product || $product->is_type('variable')) {
            return $price;
        }
        self::$in_price_hook = true;
        try {
            $info = self::get_pricing($product);
            if ($info['regular_price'] > 0) {
                return (string) $info['effective_price'];
            }
            return $price;
        } finally {
            self::$in_price_hook = false;
        }
    }

    public static function filter_sale_price($salePrice, $product) {
        if (self::$in_price_hook || !$product instanceof WC_Product || $product->is_type('variable')) {
            return $salePrice;
        }
        self::$in_price_hook = true;
        try {
            $info = self::get_pricing($product);
            return $info['is_discounted'] ? (string) $info['effective_price'] : '';
        } finally {
            self::$in_price_hook = false;
        }
    }

    public static function filter_is_on_sale($onSale, $product) {
        if (self::$in_price_hook || !$product instanceof WC_Product) {
            return $onSale;
        }
        self::$in_price_hook = true;
        try {
            if ($product->is_type('variable')) {
                foreach ($product->get_children() as $childId) {
                    $child = wc_get_product($childId);
                    if ($child instanceof WC_Product && self::get_pricing($child)['is_discounted']) {
                        return true;
                    }
                }
                return false;
            }
            return self::get_pricing($product)['is_discounted'];
        } finally {
            self::$in_price_hook = false;
        }
    }

    public static function filter_variation_price($price, $variation, $product) {
        return self::filter_price($price, $variation);
    }

    public static function filter_variation_sale_price($price, $variation, $product) {
        return self::filter_sale_price($price, $variation);
    }

    public static function variation_prices_hash(array $hash): array {
        $bf = self::get_bf_config();
        $flashVis = self::is_flash_visible() ? '1' : '0';
        $flashSig = md5(wp_json_encode(self::get_live_flash_map()));
        $hash['sdbo_promos'] = ($bf['enabled'] ? '1' : '0') . ':' . md5(wp_json_encode($bf['items'])) . ':' . $flashVis . ':' . $flashSig;
        return $hash;
    }

    // =========================================================================
    // REST ENDPOINT FOR REAL-TIME CLIENT EXPIRY SYNC
    // =========================================================================
    public static function register_rest_routes(): void {
        register_rest_route('sdbo/v1', '/promotions/status', [
            'methods'             => 'GET',
            'permission_callback' => '__return_true',
            'callback'            => [__CLASS__, 'rest_promotions_status'],
        ]);
    }

    public static function rest_promotions_status(WP_REST_Request $req): WP_REST_Response {
        self::flush_cache();
        $rawIds = sanitize_text_field((string) $req->get_param('ids'));
        $ids = array_slice(array_unique(array_filter(array_map('absint', explode(',', $rawIds)))), 0, 50);
        $items = [];
        foreach ($ids as $id) {
            $p = wc_get_product($id);
            if (!$p instanceof WC_Product) {
                continue;
            }
            $info = self::get_pricing($p);
            $items[(string) $id] = [
                'regular_price'     => $info['regular_price'],
                'regular_price_fmt' => sdbo_money($info['regular_price']),
                'effective_price'   => $info['effective_price'],
                'effective_fmt'     => sdbo_money($info['effective_price']),
                'is_discounted'     => $info['is_discounted'],
                'discount_pct'      => $info['discount_pct'],
                'source'            => $info['source'],
                'is_flash'          => $info['is_flash'],
                'is_black_friday'   => $info['is_black_friday'],
                'flash_ends_at'     => $info['flash_ends_at'],
            ];
        }
        return rest_ensure_response([
            'server_now'          => time(),
            'flash_section_active'=> self::should_show_flash_sale(),
            'bf_section_active'   => self::should_show_black_friday(),
            'items'               => $items,
        ]);
    }
}
