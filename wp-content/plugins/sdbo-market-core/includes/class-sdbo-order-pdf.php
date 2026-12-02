<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pure-PHP Offline Multi-Page PDF 1.4 Order Generator (Commande-{numero-commande}.pdf).
 *
 * Features:
 * - Embeds baseline JPEG product/variant thumbnails directly inside the PDF (100% offline-visible).
 * - Uses GD to resize/convert PNG/WebP/JPG or draw a crisp placeholder when a photo is missing.
 * - Keeps every product photo together with its line details across automatic multi-page breaks.
 * - Uses frozen order snapshot metadata so later catalog/promo edits never change a saved order's PDF.
 * - Access-controlled via unguessable 64-char order token (guest) or staff/admin capability.
 */
class SDBO_Order_PDF {
    public static function init(): void {
        add_action('template_redirect', [__CLASS__, 'handle_download_request']);
    }

    public static function get_guest_pdf_url(WC_Order $order, bool $download = false): string {
        $token = (string) $order->get_meta('_sdbo_pdf_token');
        if ($token === '') {
            $token = bin2hex(random_bytes(32));
            $order->update_meta_data('_sdbo_pdf_token', $token);
            $order->save();
        }
        $args = [
            'sdbo_order_pdf' => $order->get_id(),
            'token'          => $token,
        ];
        if ($download) {
            $args['dl'] = '1';
        }
        return add_query_arg($args, home_url('/'));
    }

    public static function get_admin_pdf_url(WC_Order $order): string {
        return add_query_arg([
            'sdbo_order_pdf' => $order->get_id(),
            '_wpnonce'       => wp_create_nonce('sdbo_admin_pdf_' . $order->get_id()),
            'dl'             => '1',
        ], home_url('/'));
    }

    public static function handle_download_request(): void {
        if (empty($_GET['sdbo_order_pdf'])) {
            return;
        }
        $orderId = absint($_GET['sdbo_order_pdf']);
        $order = function_exists('wc_get_order') ? wc_get_order($orderId) : null;
        if (!$order instanceof WC_Order) {
            status_header(404);
            exit('Commande introuvable.');
        }

        $authorized = false;
        // 1. Authenticated staff/admin via nonce or direct capability
        if (class_exists('SDBO_Custom_Admin') && SDBO_Custom_Admin::can_access()) {
            $authorized = true;
        }
        // 2. Guest access via unguessable per-order token
        if (!$authorized) {
            $provided = sanitize_text_field((string) ($_GET['token'] ?? ''));
            $expected = (string) $order->get_meta('_sdbo_pdf_token');
            if ($provided !== '' && $expected !== '' && hash_equals($expected, $provided)) {
                $authorized = true;
            }
        }

        if (!$authorized) {
            status_header(403);
            exit('Accès refusé à ce document de commande.');
        }

        $pdfBytes = self::generate_bytes($order);
        $num = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $order->get_order_number()) ?: (string) $order->get_id();
        $filename = 'Commande-' . $num . '.pdf';
        $disposition = !empty($_GET['dl']) ? 'attachment' : 'inline';

        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('X-Content-Type-Options: nosniff');
        echo $pdfBytes;
        exit;
    }

    /**
     * Build snapshot array from frozen order meta or fall back gracefully for historical orders.
     */
    public static function get_order_snapshot(WC_Order $order): array {
        $raw = $order->get_meta('_sdbo_order_snapshot');
        $decoded = null;
        if (is_array($raw) && !empty($raw['items'])) {
            $decoded = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $tmp = json_decode($raw, true);
            if (is_array($tmp) && !empty($tmp['items'])) {
                $decoded = $tmp;
            }
        }
        if (is_array($decoded)) {
            $defaults = [
                'order_number'     => (string) $order->get_order_number(),
                'created_at'       => $order->get_date_created() ? $order->get_date_created()->date_i18n('d/m/Y à H:i') : date_i18n('d/m/Y à H:i'),
                'store_name'       => function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ',
                'store_phone'      => function_exists('sdbo_setting') ? sdbo_setting('phone', '') : '',
                'store_whatsapp'   => function_exists('sdbo_setting') ? sdbo_setting('whatsapp', '') : '',
                'store_address'    => function_exists('sdbo_setting') ? sdbo_setting('address', '') : '',
                'customer_name'    => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
                'customer_phone'   => (string) $order->get_billing_phone(),
                'delivery_label'   => 'Livraison standard',
                'delivery_address' => trim($order->get_billing_address_1() . ($order->get_billing_city() ? ', ' . $order->get_billing_city() : '')),
                'currency'         => 'MAD',
                'shipping_total'   => (float) ($decoded['shipping_fee'] ?? $order->get_shipping_total()),
                'fees'             => [],
                'subtotal'         => (float) $order->get_subtotal(),
                'total'            => (float) $order->get_total(),
                'total_units'      => 0,
            ];
            $merged = array_merge($defaults, $decoded);
            foreach ($merged['items'] as &$it) {
                if (empty($it['ref'])) {
                    $it['ref'] = (string) ($it['sku'] ?? ('#' . ($it['variation_id'] ?? $it['product_id'] ?? '')));
                }
                if (!isset($it['details'])) {
                    $it['details'] = (string) ($it['variant_details'] ?? '');
                }
            }
            unset($it);
            if ((int) $merged['total_units'] <= 0) {
                $merged['total_units'] = array_sum(array_map(fn($x) => max(1, (int) ($x['qty'] ?? 1)), $merged['items']));
            }
            return $merged;
        }

        // Fallback builder for historical WooCommerce orders created prior to snapshot storage
        $items = [];
        $totalUnits = 0;
        foreach ($order->get_items('line_item') as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $qty = max(1, (int) $item->get_quantity());
            $totalUnits += $qty;
            $prodId = (int) $item->get_product_id();
            $varId = (int) $item->get_variation_id();
            $product = $item->get_product();
            $sku = $product ? (string) $product->get_sku() : '';
            $ref = $sku !== '' ? $sku : ('#' . ($varId > 0 ? $varId : $prodId));

            // Variant photo first, then main product photo
            $imgId = 0;
            if ($varId > 0) {
                $vProd = wc_get_product($varId);
                if ($vProd instanceof WC_Product) {
                    $imgId = (int) $vProd->get_image_id();
                }
            }
            if ($imgId <= 0 && $prodId > 0) {
                $mProd = wc_get_product($prodId);
                if ($mProd instanceof WC_Product) {
                    $imgId = (int) $mProd->get_image_id();
                }
            }

            $details = [];
            foreach ($item->get_formatted_meta_data('_', true) as $m) {
                $k = wp_strip_all_tags((string) $m->display_key);
                $v = wp_strip_all_tags((string) $m->display_value);
                if ($k !== '' && $v !== '') {
                    $details[] = $k . ' : ' . $v;
                }
            }
            if ($prodId > 0) {
                $model = (string) get_post_meta($prodId, '_sdbo_model', true);
                if ($model !== '' && !str_contains(implode(' ', $details), $model)) {
                    $details[] = 'Modèle : ' . $model;
                }
            }

            $lineTotal = (float) $item->get_total();
            $unitPrice = $qty > 0 ? ($lineTotal / $qty) : $lineTotal;
            $items[] = [
                'product_id'   => $prodId,
                'variation_id' => $varId,
                'ref'          => $ref,
                'name'         => $item->get_name(),
                'details'      => implode(' · ', $details),
                'qty'          => $qty,
                'unit_price'   => $unitPrice,
                'line_total'   => $lineTotal,
                'image_id'     => $imgId,
            ];
        }

        $shipMethods = [];
        foreach ($order->get_shipping_methods() as $sm) {
            $shipMethods[] = $sm->get_name();
        }
        $fees = [];
        foreach ($order->get_fees() as $f) {
            $fees[] = ['label' => $f->get_name(), 'amount' => (float) $f->get_total()];
        }

        return [
            'order_number'    => (string) $order->get_order_number(),
            'created_at'      => $order->get_date_created() ? $order->get_date_created()->date_i18n('d/m/Y à H:i') : date_i18n('d/m/Y à H:i'),
            'store_name'      => function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ',
            'store_phone'     => function_exists('sdbo_setting') ? sdbo_setting('phone', '') : '',
            'store_whatsapp'  => function_exists('sdbo_setting') ? sdbo_setting('whatsapp', '') : '',
            'store_address'   => function_exists('sdbo_setting') ? sdbo_setting('address', '') : '',
            'customer_name'   => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'customer_phone'  => (string) $order->get_billing_phone(),
            'delivery_label'  => implode(', ', $shipMethods) ?: 'Livraison standard',
            'delivery_address'=> trim(implode(', ', array_filter([
                $order->get_billing_address_1(),
                $order->get_billing_city(),
                $order->get_billing_state(),
            ]))),
            'currency'        => 'MAD',
            'total_units'     => $totalUnits,
            'subtotal'        => (float) $order->get_subtotal(),
            'shipping_total'  => (float) $order->get_shipping_total(),
            'fees'            => $fees,
            'total'           => (float) $order->get_total(),
            'items'           => $items,
        ];
    }

    /**
     * Prepare a 132x132 baseline JPEG thumbnail (embedded offline inside PDF) or generate a crisp placeholder.
     *
     * @return array{data:string,w:int,h:int}
     */
    private static function prepare_jpeg_thumbnail(int $attachId): array {
        $size = 132;
        $srcImg = null;

        if ($attachId > 0) {
            $filePath = get_attached_file($attachId);
            if ($filePath && is_readable($filePath) && function_exists('imagecreatefromstring')) {
                $raw = @file_get_contents($filePath);
                if ($raw !== false && strlen($raw) > 32) {
                    $srcImg = @imagecreatefromstring($raw);
                }
            }
        }

        $canvas = imagecreatetruecolor($size, $size);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $size, $size, $white);

        if ($srcImg) {
            $sw = imagesx($srcImg);
            $sh = imagesy($srcImg);
            if ($sw > 0 && $sh > 0) {
                $pad = 6;
                $box = $size - ($pad * 2);
                $scale = min($box / $sw, $box / $sh);
                $dw = max(1, (int) round($sw * $scale));
                $dh = max(1, (int) round($sh * $scale));
                $dx = (int) floor(($size - $dw) / 2);
                $dy = (int) floor(($size - $dh) / 2);
                imagecopyresampled($canvas, $srcImg, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);
            }
            imagedestroy($srcImg);
        } else {
            // Crisp offline placeholder when product has no photo
            $bg = imagecolorallocate($canvas, 248, 243, 245);
            $border = imagecolorallocate($canvas, 226, 204, 210);
            $iconCol = imagecolorallocate($canvas, 176, 132, 144);
            $textCol = imagecolorallocate($canvas, 130, 96, 106);
            imagefilledrectangle($canvas, 0, 0, $size - 1, $size - 1, $bg);
            imagerectangle($canvas, 1, 1, $size - 2, $size - 2, $border);
            imagerectangle($canvas, 36, 30, 96, 72, $iconCol);
            imageline($canvas, 38, 70, 58, 50, $iconCol);
            imageline($canvas, 58, 50, 74, 62, $iconCol);
            imageline($canvas, 74, 62, 84, 52, $iconCol);
            imageline($canvas, 84, 52, 94, 70, $iconCol);
            imagefilledellipse($canvas, 52, 42, 10, 10, $iconCol);
            imagestring($canvas, 2, 26, 86, 'SANS PHOTO', $textCol);
        }

        // Light border around thumbnail
        $frame = imagecolorallocate($canvas, 232, 222, 226);
        imagerectangle($canvas, 0, 0, $size - 1, $size - 1, $frame);

        ob_start();
        imageinterlace($canvas, false); // Baseline JPEG required for PDF DCTDecode
        imagejpeg($canvas, null, 84);
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);

        return ['data' => $jpeg, 'w' => $size, 'h' => $size];
    }

    /**
     * Prepare optional store logo JPEG for header.
     */
    private static function prepare_store_logo_jpeg(): ?array {
        $opts = get_option('sdbo_market_settings', []);
        $logoId = is_array($opts) ? (int) ($opts['store_logo_id'] ?? 0) : 0;
        if ($logoId <= 0) {
            return null;
        }
        $filePath = get_attached_file($logoId);
        if (!$filePath || !is_readable($filePath) || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            return null;
        }
        $src = @imagecreatefromstring($raw);
        if (!$src) {
            return null;
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        $maxW = 140;
        $maxH = 76;
        $scale = min($maxW / max(1, $sw), $maxH / max(1, $sh));
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));
        $canvas = imagecreatetruecolor($dw, $dh);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $dw, $dh, $white);
        imagecopyresampled($canvas, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
        imagedestroy($src);

        ob_start();
        imageinterlace($canvas, false);
        imagejpeg($canvas, null, 88);
        $jpeg = (string) ob_get_clean();
        imagedestroy($canvas);

        return ['data' => $jpeg, 'w' => $dw, 'h' => $dh];
    }

    private static function pdf_encode_text(string $utf8): string {
        $clean = str_replace(
            ['’', '‘', '“', '”', '–', '—', '•', '·', '×', '€', "\u{00A0}", 'œ', 'Œ'],
            ["'", "'", '"', '"', '-', '-', '-', '-', 'x', 'EUR', ' ', 'oe', 'OE'],
            $utf8
        );
        $converted = function_exists('iconv')
            ? @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $clean)
            : utf8_decode($clean);
        if ($converted === false) {
            $converted = preg_replace('/[^\x20-\x7E]/', ' ', $clean);
        }
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], (string) $converted);
    }

    private static function wrap_text(string $text, int $maxChars): array {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if ($text === '') {
            return [];
        }
        $words = explode(' ', $text);
        $lines = [];
        $cur = '';
        foreach ($words as $w) {
            if ($cur === '') {
                $cur = $w;
            } elseif (mb_strlen($cur . ' ' . $w) <= $maxChars) {
                $cur .= ' ' . $w;
            } else {
                $lines[] = $cur;
                $cur = $w;
            }
        }
        if ($cur !== '') {
            $lines[] = $cur;
        }
        return $lines;
    }

    private static function fmt_money(float $amount, string $currency = 'MAD'): string {
        return number_format($amount, 0, ',', ' ') . ' ' . $currency;
    }

    /**
     * Generate raw PDF 1.4 bytes for an order.
     */
    public static function generate_bytes(WC_Order $order): string {
        $snap = self::get_order_snapshot($order);
        $currency = $snap['currency'] ?: 'MAD';

        // A4 Portrait in points: 595.28 x 841.89
        $W = 595.28;
        $H = 841.89;
        $M = 36.0;
        $usableW = $W - ($M * 2);

        // Collect unique image XObjects (key => ['name'=>'Im1', 'data'=>..., 'w'=>..., 'h'=>...])
        $images = [];
        $imgCounter = 0;

        $logoKey = null;
        $logoJpg = self::prepare_store_logo_jpeg();
        if ($logoJpg) {
            $imgCounter++;
            $logoKey = 'Im' . $imgCounter;
            $images[$logoKey] = $logoJpg;
        }

        $itemImgKeys = [];
        $thumbCache = [];
        foreach ($snap['items'] as $idx => $it) {
            $aid = (int) ($it['image_id'] ?? 0);
            $cacheKey = $aid > 0 ? ('aid_' . $aid) : 'placeholder';
            if (!isset($thumbCache[$cacheKey])) {
                $imgCounter++;
                $imName = 'Im' . $imgCounter;
                $images[$imName] = self::prepare_jpeg_thumbnail($aid);
                $thumbCache[$cacheKey] = $imName;
            }
            $itemImgKeys[$idx] = $thumbCache[$cacheKey];
        }

        // Helper closures for PDF drawing commands (top-down Y helper converts topY -> PDF bottom-up Y)
        $pages = [];
        $cur = '';

        $py = fn(float $topY): float => $H - $topY;
        $rect = function (float $x, float $topY, float $w, float $h, string $fillRgb = '', string $strokeRgb = '', float $lw = 0.6) use (&$cur, $py): void {
            $cur .= "q\n";
            if ($lw > 0) $cur .= sprintf("%.2f w\n", $lw);
            if ($fillRgb !== '') $cur .= "{$fillRgb} rg\n";
            if ($strokeRgb !== '') $cur .= "{$strokeRgb} RG\n";
            $op = ($fillRgb !== '' && $strokeRgb !== '') ? 'B' : ($fillRgb !== '' ? 'f' : 'S');
            $cur .= sprintf("%.2f %.2f %.2f %.2f re %s\n", $x, $py($topY + $h), $w, $h, $op);
            $cur .= "Q\n";
        };
        $line = function (float $x1, float $y1, float $x2, float $y2, string $strokeRgb = '0.88 0.80 0.83', float $lw = 0.6) use (&$cur, $py): void {
            $cur .= sprintf("q %.2f w %s RG %.2f %.2f m %.2f %.2f l S Q\n", $lw, $strokeRgb, $x1, $py($y1), $x2, $py($y2));
        };
        $text = function (float $x, float $topY, string $str, float $size = 10.0, bool $bold = false, string $rgb = '0.13 0.11 0.12', string $align = 'left') use (&$cur, $py): void {
            $font = $bold ? 'F2' : 'F1';
            $enc = self::pdf_encode_text($str);
            $drawX = $x;
            if ($align === 'right') {
                // Approximate Helvetica character width cleanly for right-aligned amounts
                $estW = strlen($str) * ($size * ($bold ? 0.54 : 0.50));
                $drawX = max(36.0, $x - $estW);
            }
            $cur .= sprintf("BT /%s %.2f Tf %s rg 1 0 0 1 %.2f %.2f Tm (%s) Tj ET\n", $font, $size, $rgb, $drawX, $py($topY), $enc);
        };
        $drawImage = function (string $imName, float $x, float $topY, float $w, float $h) use (&$cur, $py): void {
            $cur .= sprintf("q %.2f 0 0 %.2f %.2f %.2f cm /%s Do Q\n", $w, $h, $x, $py($topY + $h), $imName);
        };

        $drawTableHeader = function (float $topY) use ($M, $usableW, $rect, $text): float {
            $rect($M, $topY, $usableW, 24, '0.98 0.94 0.95', '0.91 0.82 0.85', 0.6);
            $text($M + 8, $topY + 15.5, 'Photo', 8.5, true, '0.52 0.08 0.18');
            $text($M + 64, $topY + 15.5, 'Ref. & Produit', 8.5, true, '0.52 0.08 0.18');
            $text($M + 340, $topY + 15.5, 'Qte', 8.5, true, '0.52 0.08 0.18');
            $text($M + 430, $topY + 15.5, 'Prix unit.', 8.5, true, '0.52 0.08 0.18', 'right');
            $text($M + $usableW - 8, $topY + 15.5, 'Total ligne', 8.5, true, '0.52 0.08 0.18', 'right');
            return $topY + 24;
        };

        $drawPageHeader = function (bool $isFirstPage) use ($M, $usableW, $snap, $logoKey, $images, $rect, $text, $drawImage): float {
            // Deep crimson brand banner matching Electro Wlad Lhaj identity
            $bannerH = $isFirstPage ? 74.0 : 42.0;
            $rect($M, $M, $usableW, $bannerH, '0.73 0.11 0.22');

            $textX = $M + 16;
            if ($isFirstPage && $logoKey && isset($images[$logoKey])) {
                $lw = $images[$logoKey]['w'];
                $lh = $images[$logoKey]['h'];
                $targetH = 44.0;
                $targetW = min(84.0, ($lw / max(1, $lh)) * $targetH);
                $rect($M + 14, $M + 15, $targetW + 6, $targetH + 6, '1 1 1');
                $drawImage($logoKey, $M + 17, $M + 18, $targetW, $targetH);
                $textX = $M + $targetW + 30;
            }

            if ($isFirstPage) {
                $text($textX, $M + 30, strtoupper($snap['store_name']), 15.5, true, '1 1 1');
                $sub = trim(implode(' | ', array_filter([$snap['store_phone'], $snap['store_address']])));
                if ($sub !== '') {
                    $text($textX, $M + 46, mb_substr($sub, 0, 68), 8.2, false, '1 0.90 0.93');
                }
                if (!empty($snap['store_whatsapp'])) {
                    $text($textX, $M + 59, 'WhatsApp : +' . preg_replace('/[^0-9]/', '', $snap['store_whatsapp']), 8.5, false, '1 0.90 0.93');
                }
                $text($M + $usableW - 14, $M + 32, 'COMMANDE N° #' . $snap['order_number'], 15.0, true, '1 1 1', 'right');
                $text($M + $usableW - 14, $M + 49, 'Date : ' . $snap['created_at'], 8.8, false, '1 0.90 0.93', 'right');
                $text($M + $usableW - 14, $M + 62, 'Statut : En attente de confirmation', 8.3, true, '1 0.95 0.96', 'right');
                return $M + $bannerH + 14;
            } else {
                $text($M + 14, $M + 25, strtoupper($snap['store_name']) . ' — Suite commande #' . $snap['order_number'], 11.0, true, '1 1 1');
                $text($M + $usableW - 14, $M + 25, $snap['created_at'], 8.5, false, '1 0.90 0.93', 'right');
                return $M + $bannerH + 12;
            }
        };

        // Start Page 1
        $y = $drawPageHeader(true);

        // Customer & Delivery Info Box
        $infoBoxH = 68.0;
        $rect($M, $y, $usableW, $infoBoxH, '0.99 0.97 0.98', '0.91 0.82 0.85', 0.6);
        $text($M + 12, $y + 16, 'CLIENT', 8.0, true, '0.73 0.11 0.22');
        $text($M + 12, $y + 31, $snap['customer_name'] ?: 'Client invité', 10.5, true, '0.13 0.11 0.12');
        $text($M + 12, $y + 46, 'Téléphone : ' . ($snap['customer_phone'] ?: '—'), 9.2, false, '0.25 0.22 0.23');
        $text($M + 12, $y + 59, 'Canal : Commande WhatsApp (Paiement à la livraison)', 8.4, false, '0.45 0.35 0.38');

        $col2 = $M + ($usableW * 0.50);
        $text($col2, $y + 16, 'LIVRAISON / RETRAIT', 8.0, true, '0.73 0.11 0.22');
        $text($col2, $y + 31, mb_substr($snap['delivery_label'], 0, 44), 9.5, true, '0.13 0.11 0.12');
        $addrLines = self::wrap_text($snap['delivery_address'] ?: 'Retrait en magasin', 44);
        $ay = $y + 45;
        foreach (array_slice($addrLines, 0, 2) as $al) {
            $text($col2, $ay, $al, 8.8, false, '0.25 0.22 0.23');
            $ay += 12;
        }

        $y += $infoBoxH + 14;
        $y = $drawTableHeader($y);

        // Render every product row, keeping each photo strictly together with its text across page breaks
        $bottomLimit = $H - 64.0;
        foreach ($snap['items'] as $idx => $it) {
            $nameLines = self::wrap_text((string) $it['name'], 42);
            $detailLines = !empty($it['details']) ? self::wrap_text((string) $it['details'], 46) : [];
            $textBlockH = 14 + (count($nameLines) * 12.5) + (count($detailLines) * 11.0) + 8;
            $rowH = max(58.0, $textBlockH);

            if ($y + $rowH > $bottomLimit) {
                $pages[] = $cur;
                $cur = '';
                $y = $drawPageHeader(false);
                $y = $drawTableHeader($y);
            }

            // Zebra slight tint
            if ($idx % 2 === 1) {
                $rect($M, $y, $usableW, $rowH, '0.995 0.985 0.988');
            }

            // Embedded offline JPEG thumbnail
            $imName = $itemImgKeys[$idx];
            $drawImage($imName, $M + 8, $y + 6, 46, 46);

            // Ref (SKU or #ID) + Name + Variant/Model details
            $ty = $y + 16;
            $text($M + 64, $ty, 'Réf : ' . (string) $it['ref'], 8.2, true, '0.58 0.14 0.24');
            $ty += 12.5;
            foreach (array_slice($nameLines, 0, 3) as $nl) {
                $text($M + 64, $ty, $nl, 9.5, true, '0.13 0.11 0.12');
                $ty += 12.0;
            }
            foreach (array_slice($detailLines, 0, 3) as $dl) {
                $text($M + 64, $ty, $dl, 8.2, false, '0.40 0.34 0.36');
                $ty += 10.8;
            }

            // Quantity, unit price, line total
            $midY = $y + 28;
            $text($M + 344, $midY, (string) $it['qty'], 10.0, true, '0.13 0.11 0.12');
            $text($M + 430, $midY, self::fmt_money((float) $it['unit_price'], $currency), 9.5, false, '0.20 0.18 0.19', 'right');
            $text($M + $usableW - 8, $midY, self::fmt_money((float) $it['line_total'], $currency), 10.0, true, '0.68 0.10 0.21', 'right');

            $y += $rowH;
            $line($M, $y, $M + $usableW, $y, '0.92 0.85 0.87', 0.5);
        }

        // Totals Summary Box — move to new page if not enough room
        $feesCount = count($snap['fees'] ?? []);
        $summaryH = 92.0 + ($feesCount * 16.0);
        if ($y + $summaryH + 18 > $bottomLimit) {
            $pages[] = $cur;
            $cur = '';
            $y = $drawPageHeader(false);
        }

        $y += 14;
        $sumW = 260.0;
        $sumX = $M + $usableW - $sumW;
        $rect($sumX, $y, $sumW, $summaryH, '0.99 0.96 0.97', '0.88 0.74 0.78', 0.8);

        // Left side COD / confirmation note
        $text($M + 4, $y + 18, 'Mode de règlement : Paiement en espèces à la livraison', 9.0, true, '0.18 0.15 0.16');
        $text($M + 4, $y + 33, 'Commande enregistrée sous la référence #' . $snap['order_number'] . '.', 8.5, false, '0.42 0.35 0.37');
        $text($M + 4, $y + 46, 'Merci d’envoyer ce document PDF sur WhatsApp pour confirmation.', 8.5, false, '0.42 0.35 0.37');

        $sy = $y + 18;
        $text($sumX + 12, $sy, 'Nombre total d’unités :', 9.0, false, '0.32 0.26 0.28');
        $text($sumX + $sumW - 12, $sy, (string) $snap['total_units'], 9.5, true, '0.13 0.11 0.12', 'right');
        $sy += 16;

        $text($sumX + 12, $sy, 'Sous-total produits :', 9.0, false, '0.32 0.26 0.28');
        $text($sumX + $sumW - 12, $sy, self::fmt_money((float) $snap['subtotal'], $currency), 9.5, true, '0.13 0.11 0.12', 'right');
        $sy += 16;

        $shipTotal = (float) $snap['shipping_total'];
        $text($sumX + 12, $sy, 'Frais de livraison :', 9.0, false, '0.32 0.26 0.28');
        $text($sumX + $sumW - 12, $sy, $shipTotal > 0 ? self::fmt_money($shipTotal, $currency) : 'Gratuit', 9.5, true, '0.13 0.11 0.12', 'right');
        $sy += 16;

        foreach (($snap['fees'] ?? []) as $fee) {
            $text($sumX + 12, $sy, mb_substr((string) $fee['label'], 0, 26) . ' :', 8.8, false, '0.32 0.26 0.28');
            $text($sumX + $sumW - 12, $sy, self::fmt_money((float) $fee['amount'], $currency), 9.2, true, '0.13 0.11 0.12', 'right');
            $sy += 16;
        }

        $line($sumX + 10, $sy - 4, $sumX + $sumW - 10, $sy - 4, '0.82 0.65 0.70', 0.8);
        $sy += 10;
        $text($sumX + 12, $sy, 'TOTAL FINAL :', 11.0, true, '0.73 0.11 0.22');
        $text($sumX + $sumW - 12, $sy, self::fmt_money((float) $snap['total'], $currency), 12.5, true, '0.73 0.11 0.22', 'right');

        $pages[] = $cur;

        // Add page numbers to every page footer
        $totalPages = count($pages);
        foreach ($pages as $pi => &$pStream) {
            $footerTxt = sprintf('%s · Commande #%s · Page %d / %d', $snap['store_name'], $snap['order_number'], $pi + 1, $totalPages);
            $enc = self::pdf_encode_text($footerTxt);
            $pStream .= sprintf("BT /F1 8 Tf 0.50 0.45 0.47 rg 1 0 0 1 %.2f 22 Tm (%s) Tj ET\n", $M, $enc);
        }
        unset($pStream);

        return self::assemble_pdf_document($pages, $images, $W, $H);
    }

    private static function assemble_pdf_document(array $pageStreams, array $images, float $W, float $H): string {
        $objects = [];
        $addObj = function (string $body) use (&$objects): int {
            $objects[] = $body;
            return count($objects);
        };

        // 1: Catalog (placeholder), 2: Pages (placeholder), 3: Font F1, 4: Font F2
        $catalogId = $addObj('');
        $pagesId = $addObj('');
        $f1Id = $addObj('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $f2Id = $addObj('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');

        $imgObjRefs = [];
        foreach ($images as $imName => $im) {
            $len = strlen($im['data']);
            $id = $addObj(sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                $im['w'],
                $im['h'],
                $len,
                $im['data']
            ));
            $imgObjRefs[$imName] = $id;
        }

        $xobjDict = '';
        if (!empty($imgObjRefs)) {
            $parts = [];
            foreach ($imgObjRefs as $imName => $oid) {
                $parts[] = "/{$imName} {$oid} 0 R";
            }
            $xobjDict = ' /XObject << ' . implode(' ', $parts) . ' >>';
        }

        $pageIds = [];
        foreach ($pageStreams as $stream) {
            $compressed = function_exists('gzcompress') ? gzcompress($stream, 6) : false;
            if ($compressed !== false) {
                $contentId = $addObj(sprintf(
                    "<< /Filter /FlateDecode /Length %d >>\nstream\n%s\nendstream",
                    strlen($compressed),
                    $compressed
                ));
            } else {
                $contentId = $addObj(sprintf(
                    "<< /Length %d >>\nstream\n%s\nendstream",
                    strlen($stream),
                    $stream
                ));
            }
            $pageId = $addObj(sprintf(
                '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 %d 0 R /F2 %d 0 R >>%s >> /Contents %d 0 R >>',
                $pagesId,
                $W,
                $H,
                $f1Id,
                $f2Id,
                $xobjDict,
                $contentId
            ));
            $pageIds[] = $pageId;
        }

        $kidsStr = implode(' ', array_map(fn($id) => "{$id} 0 R", $pageIds));
        $objects[$pagesId - 1] = sprintf('<< /Type /Pages /Kids [ %s ] /Count %d >>', $kidsStr, count($pageIds));
        $objects[$catalogId - 1] = sprintf('<< /Type /Catalog /Pages %d 0 R >>', $pagesId);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $idx => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($idx + 1) . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= sprintf("trailer\n<< /Size %d /Root %d 0 R >>\nstartxref\n%d\n%%%%EOF", $count, $catalogId, $xrefPos);
        return $pdf;
    }
}
