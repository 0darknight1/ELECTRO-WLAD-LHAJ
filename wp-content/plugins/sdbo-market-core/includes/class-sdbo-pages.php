<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Shortcodes and form handlers for SDBO Market v2.7.2 dedicated pages:
 * Black Friday, Wholesale & Quotes, Compare, Favorites, Warranty & SAV, Policies & Delivery Zones, Trade-in/Reservation.
 */
class SDBO_Pages {
    public static function init(): void {
        add_shortcode('sdbo_black_friday', [__CLASS__, 'render_black_friday']);
        add_shortcode('sdbo_wholesale', [__CLASS__, 'render_wholesale']);
        add_shortcode('sdbo_warranty', [__CLASS__, 'render_warranty']);
        add_shortcode('sdbo_policies', [__CLASS__, 'render_policies']);
        add_shortcode('sdbo_service_request', [__CLASS__, 'render_service_request']);
    }

    /**
     * Render product cards using the unified server-clock pricing engine (no Compare/Favorites).
     */
    public static function render_product_grid(array $products, bool $wholesale = false, bool $isFlashSection = false): string {
        if (empty($products)) {
            return '<p class="empty">Aucun produit trouvé. Essayez une autre recherche.</p>';
        }
        $storeName = sdbo_setting('store_name', 'ELECTRO WLAD LHAJ');
        ob_start();
        echo '<div class="products">';
        foreach ($products as $product) {
            if (!$product instanceof WC_Product) {
                continue;
            }
            $id = $product->get_id();
            $img = wp_get_attachment_image_url($product->get_image_id(), 'medium')
                ?: get_template_directory_uri() . '/assets/img/product-placeholder.svg';
            $cats = wp_get_post_terms($id, 'product_cat', ['fields' => 'names']);
            $catName = !empty($cats) ? $cats[0] : 'Catalogue';

            $pricing = class_exists('SDBO_Promotions')
                ? SDBO_Promotions::get_pricing($product)
                : [
                    'regular_price'   => (float) $product->get_regular_price(),
                    'effective_price' => (float) $product->get_price(),
                    'is_discounted'   => $product->is_on_sale(),
                    'discount_pct'    => 0,
                    'source'          => 'regular',
                    'is_flash'        => false,
                    'is_black_friday' => false,
                    'flash_ends_at'   => 0,
                    'server_now'      => time(),
                ];

            $wKind = (string) get_post_meta($id, '_sdbo_warranty_kind', true);
            $wMonths = (int) get_post_meta($id, '_sdbo_warranty_months', true);
            $wsPrice = (float) get_post_meta($id, '_sdbo_wholesale_price', true);
            $wsMin = max(1, (int) get_post_meta($id, '_sdbo_wholesale_min', true));
            $regPrice = (float) $pricing['regular_price'];
            $effPrice = ($wholesale && $wsPrice > 0) ? $wsPrice : (float) $pricing['effective_price'];
            $inStock = $product->is_in_stock();
            $isVariable = $product->is_type('variable');
            $isFlash = !$wholesale && !empty($pricing['is_flash']) && (int) $pricing['flash_ends_at'] > time();
            $isBf = !$wholesale && !empty($pricing['is_black_friday']);
            $isDiscounted = !$wholesale && !empty($pricing['is_discounted']) && $regPrice > $effPrice;
            ?>
            <article class="product-card"
                     data-product-card-id="<?php echo esc_attr((string) $id); ?>"
                     <?php if ($isFlash): ?>
                         data-flash-product-id="<?php echo esc_attr((string) $id); ?>"
                         data-flash-ends-at="<?php echo esc_attr((string) $pricing['flash_ends_at']); ?>"
                         data-flash-server-now="<?php echo esc_attr((string) $pricing['server_now']); ?>"
                     <?php endif; ?>
                     <?php if ($isFlashSection): ?>data-flash-section-card="1"<?php endif; ?>>
                <a class="product-photo" href="<?php echo esc_url(get_permalink($id)); ?>">
                    <span class="badge"><?php echo $inStock ? 'DISPONIBLE' : 'INDISPONIBLE'; ?></span>
                    <?php if ($isFlash): ?>
                        <span class="flash-product-tag" data-flash-badge>⚡ VENTE FLASH −<?php echo esc_html((string) $pricing['discount_pct']); ?>%</span>
                    <?php elseif ($isBf): ?>
                        <span class="bf-product-tag" data-promo-badge>BLACK FRIDAY</span>
                    <?php endif; ?>
                    <?php if ($wKind !== 'none' && $wMonths > 0): ?>
                        <span class="warranty-tag">◈ Garantie <?php echo esc_html((string) $wMonths); ?> mois</span>
                    <?php endif; ?>
                    <img src="<?php echo esc_url($img); ?>" alt="<?php echo esc_attr($product->get_name()); ?>" loading="lazy">
                </a>
                <div class="product-body">
                    <small class="eyebrow"><?php echo esc_html($catName); ?></small>
                    <h3><a href="<?php echo esc_url(get_permalink($id)); ?>"><?php echo esc_html($product->get_name()); ?></a></h3>

                    <?php if ($isFlash): ?>
                        <div class="sdbo-card-flash-timer" data-flash-timer-box>
                            ⚡ Fin dans <strong data-flash-countdown>--:--:--</strong>
                        </div>
                    <?php endif; ?>

                    <div class="sdbo-card-price-box" data-price-box>
                        <?php if ($isDiscounted): ?>
                            <div class="bf-price-stack">
                                <span class="bf-old-price"><del><?php echo esc_html(sdbo_money($regPrice)); ?></del></span>
                                <strong class="product-price bf-new-price"><?php echo esc_html(sdbo_money($effPrice)); ?></strong>
                            </div>
                        <?php else: ?>
                            <strong class="product-price"><?php echo esc_html(sdbo_money($effPrice)); ?></strong>
                        <?php endif; ?>
                    </div>

                    <p class="product-assurance">
                        <?php echo esc_html($wKind === 'manufacturer' ? 'Garantie fabricant' : ($wKind === 'store' ? 'Garantie magasin' : 'Conseils et SAV')); ?> · Assistance <?php echo esc_html($storeName); ?>
                    </p>
                    <?php if ($wholesale): ?>
                        <p class="muted">Minimum : <?php echo esc_html((string) $wsMin); ?> unités · <a href="#devis-pro">Demander un devis</a></p>
                    <?php endif; ?>
                    <?php if (!$inStock): ?>
                        <button type="button" class="btn small" disabled>Indisponible</button>
                    <?php elseif ($isVariable): ?>
                        <a class="btn small" href="<?php echo esc_url(get_permalink($id)); ?>">Choisir une option →</a>
                    <?php else: ?>
                        <button type="button" class="btn small sdbo-ajax-add" data-product-id="<?php echo esc_attr((string) $id); ?>" data-quantity="<?php echo esc_attr((string) ($wholesale ? $wsMin : 1)); ?>">
                            Ajouter au panier +
                        </button>
                    <?php endif; ?>
                </div>
            </article>
            <?php
        }
        echo '</div>';
        return (string) ob_get_clean();
    }

    public static function render_black_friday(): string {
        if (!class_exists('SDBO_Promotions') || !SDBO_Promotions::should_show_black_friday()) {
            return '<div class="panel" style="padding:28px;border-radius:16px;text-align:center;"><p>Aucune offre Black Friday active actuellement.</p><a class="btn small" href="' . esc_url(wc_get_page_permalink('shop')) . '">Voir le catalogue →</a></div>';
        }
        $storeName = sdbo_setting('store_name', 'ELECTRO WLAD LHAJ');
        $products = SDBO_Promotions::get_eligible_bf_products();
        ob_start();
        ?>
        <section class="black-friday-landing" aria-label="Sélection Black Friday">
            <div>
                <span class="black-friday-kicker"><?php echo esc_html(mb_strtoupper($storeName)); ?> · OFFRES ÉVÉNEMENTIELLES</span>
                <h1>Black <em>Friday</em></h1>
                <p>Découvrez les produits choisis pour notre sélection Black Friday. Prix remisés et disponibilité affichés sur chaque produit, avec paiement à la livraison.</p>
                <a class="btn light" href="#catalogue">Voir les produits ↓</a>
            </div>
            <span class="black-friday-mark" aria-hidden="true">✦</span>
        </section>
        <section class="section" id="catalogue">
            <div class="section-heading">
                <span class="eyebrow">BLACK FRIDAY · SÉLECTION SPÉCIALE</span>
                <div class="title-row">
                    <h2>Les produits Black Friday.</h2>
                    <span class="muted"><?php echo count($products); ?> produits</span>
                </div>
            </div>
            <?php echo self::render_product_grid($products, false); ?>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    public static function render_wholesale(): string {
        if (!function_exists('wc_get_products')) {
            return '';
        }
        $notice = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sdbo_quote_submit']) && check_admin_referer('sdbo_quote_form')) {
            $company = sanitize_text_field(wp_unslash($_POST['company'] ?? ''));
            $contact = sanitize_text_field(wp_unslash($_POST['contact_name'] ?? ''));
            $phone = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
            $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
            $city = sanitize_text_field(wp_unslash($_POST['city'] ?? ''));
            $details = sanitize_textarea_field(wp_unslash($_POST['details'] ?? ''));
            if ($company && $phone && $details) {
                $ref = 'DEV-' . strtoupper(wp_generate_password(6, false, false));
                $pid = wp_insert_post([
                    'post_type'    => 'sdbo_quote',
                    'post_status'  => 'publish',
                    'post_title'   => sprintf('%s · %s (%s)', $ref, $company, $city ?: 'Maroc'),
                    'post_content' => sprintf("Contact: %s\nTéléphone: %s\nEmail: %s\nVille: %s\n\nDemande:\n%s", $contact, $phone, $email, $city, $details),
                ]);
                if (!is_wp_error($pid)) {
                    update_post_meta($pid, '_sdbo_quote_ref', $ref);
                    update_post_meta($pid, '_sdbo_quote_status', 'requested');
                    $notice = "Votre demande de devis professionnel ({$ref}) a été enregistrée. Notre équipe grossiste vous contactera rapidement.";
                }
            } else {
                $notice = 'Veuillez remplir la raison sociale, le téléphone et les produits souhaités.';
            }
        }

        $products = wc_get_products(['status' => 'publish', 'limit' => 24, 'orderby' => 'date', 'order' => 'DESC']);
        $preselected = isset($_GET['product']) ? wc_get_product(absint($_GET['product'])) : null;

        ob_start();
        ?>
        <section class="hero">
            <div class="hero-copy">
                <span class="eyebrow hero-label">SDBO MARKET PRO · VENTE EN GROS</span>
                <h1>Un espace pensé pour <em>les professionnels.</em></h1>
                <p>Revendeurs, hôtels, promoteurs et entreprises : accédez aux tarifs grossistes dégressifs dès les quantités minimales par référence et demandez un devis personnalisé.</p>
                <div class="hero-actions">
                    <a class="btn" href="#devis-pro">Demander un devis pro ↗</a>
                    <a class="btn outline" href="#catalogue-pro">Voir les tarifs gros</a>
                </div>
            </div>
        </section>

        <div class="wholesale-benefits" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin:28px 0;">
            <div style="padding:20px;border-radius:16px;border:1px solid #f2d5dd;"><strong>Tarifs dégressifs</strong><p>Prix gros affichés sur chaque fiche dès 2 à 3 unités selon le modèle.</p></div>
            <div style="padding:20px;border-radius:16px;border:1px solid #f2d5dd;"><strong>Devis sous 24h ouvrées</strong><p>Un interlocuteur dédié valide la disponibilité et la livraison multi-colis.</p></div>
            <div style="padding:20px;border-radius:16px;border:1px solid #f2d5dd;"><strong>Garantie & facturation</strong><p>Suivi des garanties par numéro de série et livraison sur tout le Maroc.</p></div>
        </div>

        <?php if ($notice): ?>
            <div class="notice" role="status"><?php echo esc_html($notice); ?></div>
        <?php endif; ?>

        <section class="panel" id="devis-pro" style="padding:28px;border-radius:20px;border:1px solid #f1dce1;margin:28px 0;">
            <span class="eyebrow">DEVIS GROSSISTE</span>
            <h2>Demander un devis professionnel</h2>
            <form method="post" class="sdbo-form-grid">
                <?php wp_nonce_field('sdbo_quote_form'); ?>
                <label>Entreprise / Boutique *<input name="company" required maxlength="150" placeholder="Ex. Électro Atlas SARL"></label>
                <label>Nom du contact *<input name="contact_name" required maxlength="120" placeholder="Votre nom complet"></label>
                <label>Téléphone *<input name="phone" type="tel" required maxlength="30" placeholder="06..."></label>
                <label>Email professionnel<input name="email" type="email" maxlength="190" placeholder="achats@entreprise.ma"></label>
                <label>Ville<input name="city" maxlength="100" placeholder="Casablanca, Rabat, Tanger..."></label>
                <label class="sdbo-full">Produits, quantités et besoins *
                    <textarea name="details" rows="4" required placeholder="Indiquez les références/produits et quantités souhaitées..."><?php
                        if ($preselected) {
                            echo esc_textarea($preselected->get_name() . ' (SKU: ' . $preselected->get_sku() . ') — Quantité souhaitée : ');
                        }
                    ?></textarea>
                </label>
                <div><button type="submit" name="sdbo_quote_submit" value="1" class="btn">Envoyer ma demande de devis →</button></div>
            </form>
        </section>

        <section class="section" id="catalogue-pro">
            <div class="section-heading">
                <span class="eyebrow">SDBO MARKET PRO · TARIFS INDICATIFS GROS</span>
                <div class="title-row"><h2>Votre sélection professionnelle.</h2><span class="muted"><?php echo count($products); ?> produits</span></div>
            </div>
            <?php echo self::render_product_grid($products, true); ?>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    public static function render_warranty(): string {
        $notice = '';
        $verifyResult = '';
        if (isset($_GET['code']) && trim((string) $_GET['code']) !== '') {
            $code = sanitize_text_field(wp_unslash($_GET['code']));
            $found = get_posts([
                'post_type'   => 'sdbo_warranty',
                'meta_key'    => '_sdbo_certificate_code',
                'meta_value'  => $code,
                'numberposts' => 1,
            ]);
            if (!empty($found)) {
                $verifyResult = 'Certificat trouvé : ' . $found[0]->post_title . ' — Statut : Actif.';
            } else {
                $verifyResult = 'Aucun certificat enregistré pour le code « ' . $code . ' ». Vérifiez le code sur votre bon de livraison ou contactez notre SAV.';
            }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sdbo_warranty_submit']) && check_admin_referer('sdbo_warranty_form')) {
            $name = sanitize_text_field(wp_unslash($_POST['customer_name'] ?? ''));
            $phone = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
            $orderRef = sanitize_text_field(wp_unslash($_POST['order_ref'] ?? ''));
            $productName = sanitize_text_field(wp_unslash($_POST['product_name'] ?? ''));
            $issue = sanitize_textarea_field(wp_unslash($_POST['issue'] ?? ''));
            if ($name && $phone && $issue) {
                $cert = 'GAR-' . strtoupper(wp_generate_password(8, false, false));
                $pid = wp_insert_post([
                    'post_type'    => 'sdbo_warranty',
                    'post_status'  => 'publish',
                    'post_title'   => sprintf('%s · %s (%s)', $cert, $productName ?: 'Produit SDBO', $name),
                    'post_content' => sprintf("Client: %s\nTéléphone: %s\nCommande: %s\nProduit: %s\n\nDescription SAV:\n%s", $name, $phone, $orderRef, $productName, $issue),
                ]);
                if (!is_wp_error($pid)) {
                    update_post_meta($pid, '_sdbo_certificate_code', $cert);
                    update_post_meta($pid, '_sdbo_status', 'new');
                    $notice = "Dossier SAV / Garantie ouvert sous la référence {$cert}. Notre équipe vous contactera sous peu.";
                }
            }
        }
        ob_start();
        ?>
        <section class="confidence-panel" style="margin-top:24px;">
            <div><span class="eyebrow">PASSEPORT PRODUIT & SAV</span><h2>Votre garantie,<br><em>toujours à portée de main.</em></h2></div>
            <div><p>Vérifiez un certificat de garantie ou ouvrez un dossier SAV en ligne. Les commandes passées en invité bénéficient du même suivi sur présentation du numéro de commande.</p></div>
        </section>

        <?php if ($notice): ?><div class="notice"><?php echo esc_html($notice); ?></div><?php endif; ?>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:24px;margin:28px 0;">
            <section class="panel" style="padding:26px;border-radius:18px;border:1px solid #f1dce1;">
                <span class="eyebrow">VÉRIFICATION</span>
                <h3>Vérifier un certificat</h3>
                <form method="get" class="sdbo-form-stack">
                    <label>Code certificat (ex. GAR-XXXXXXXX)<input name="code" value="<?php echo esc_attr((string) ($_GET['code'] ?? '')); ?>" placeholder="GAR-..." required></label>
                    <button type="submit" class="btn small">Vérifier →</button>
                </form>
                <?php if ($verifyResult): ?><p class="notice" style="margin-top:14px;"><?php echo esc_html($verifyResult); ?></p><?php endif; ?>
            </section>

            <section class="panel" style="padding:26px;border-radius:18px;border:1px solid #f1dce1;">
                <span class="eyebrow">DOSSIER SAV</span>
                <h3>Déclarer une demande garantie / SAV</h3>
                <form method="post" class="sdbo-form-stack">
                    <?php wp_nonce_field('sdbo_warranty_form'); ?>
                    <label>Votre nom *<input name="customer_name" required></label>
                    <label>Téléphone *<input name="phone" type="tel" required placeholder="06..."></label>
                    <label>Numéro de commande<input name="order_ref" placeholder="#..."></label>
                    <label>Produit concerné<input name="product_name" placeholder="Ex. LG Lave-linge 9 kg"></label>
                    <label>Détail de la demande *<textarea name="issue" rows="3" required></textarea></label>
                    <button type="submit" name="sdbo_warranty_submit" value="1" class="btn">Ouvrir le dossier SAV →</button>
                </form>
            </section>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function render_policies(): string {
        $storeName = sdbo_setting('store_name', 'SDBO Market');
        $zones = [
            ['city' => 'Casablanca & Mohammedia', 'fee' => '30 MAD', 'eta' => '24h – 48h', 'install' => 'Disponible (sur demande)'],
            ['city' => 'Rabat – Salé – Kénitra', 'fee' => '45 MAD', 'eta' => '1 – 2 jours ouvrés', 'install' => 'Disponible (sur demande)'],
            ['city' => 'Tanger, Marrakech, Fès, Agadir', 'fee' => '65 MAD', 'eta' => '2 – 4 jours ouvrés', 'install' => 'Sur devis'],
            ['city' => 'Autres villes du Maroc', 'fee' => '85 MAD', 'eta' => '3 – 6 jours ouvrés', 'install' => 'Non incluse'],
            ['city' => 'Retrait en magasin ' . $storeName, 'fee' => 'Gratuit', 'eta' => 'Même jour', 'install' => 'Conseil sur place'],
        ];
        ob_start();
        ?>
        <section class="section">
            <div class="section-heading">
                <span class="eyebrow">LIVRAISON, PAIEMENT & RETOURS</span>
                <h2>Nos zones de livraison & services.</h2>
                <p>Paiement à la livraison uniquement (espèces), vérification à la réception et accompagnement SAV.</p>
            </div>
            <div class="panel" style="padding:24px;border-radius:18px;border:1px solid #f1dce1;overflow-x:auto;">
                <table class="sdbo-table">
                    <thead><tr><th>Zone</th><th>Tarif indicatif</th><th>Délai estimé</th><th>Installation</th></tr></thead>
                    <tbody>
                    <?php foreach ($zones as $z): ?>
                        <tr>
                            <td><strong><?php echo esc_html($z['city']); ?></strong></td>
                            <td><?php echo esc_html($z['fee']); ?></td>
                            <td><?php echo esc_html($z['eta']); ?></td>
                            <td><?php echo esc_html($z['install']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="service-tiles" style="margin-top:24px;">
                <a href="<?php echo esc_url(home_url('/garantie/')); ?>"><strong>Garantie & SAV</strong><small>Suivi transparent fabricant ou magasin</small><span>↗</span></a>
                <a href="<?php echo esc_url(home_url('/reprise-reservation/')); ?>"><strong>Reprise d’ancien appareil</strong><small>Évaluation personnalisée</small><span>↗</span></a>
                <a href="<?php echo esc_url(home_url('/gros/')); ?>"><strong>Livraison grossistes</strong><small>Expéditions palettes & devis pro</small><span>↗</span></a>
                <a href="<?php echo esc_url(wc_get_page_permalink('shop')); ?>"><strong>Retour au catalogue</strong><small>Découvrir tous les produits</small><span>↗</span></a>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    public static function render_service_request(): string {
        $notice = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sdbo_srv_submit']) && check_admin_referer('sdbo_srv_form')) {
            $kind = sanitize_text_field(wp_unslash($_POST['kind'] ?? 'trade_in'));
            $name = sanitize_text_field(wp_unslash($_POST['customer_name'] ?? ''));
            $phone = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
            $city = sanitize_text_field(wp_unslash($_POST['city'] ?? ''));
            $desc = sanitize_textarea_field(wp_unslash($_POST['description'] ?? ''));
            if ($name && $phone && $desc) {
                $label = $kind === 'reservation' ? 'Réservation' : 'Reprise appareil';
                wp_insert_post([
                    'post_type'    => 'sdbo_service_req',
                    'post_status'  => 'publish',
                    'post_title'   => sprintf('%s · %s (%s)', $label, $name, $city ?: 'Maroc'),
                    'post_content' => sprintf("Type: %s\nNom: %s\nTéléphone: %s\nVille: %s\n\nDétails:\n%s", $label, $name, $phone, $city, $desc),
                ]);
                $notice = 'Votre demande a bien été transmise à notre équipe SDBO Market.';
            }
        }
        ob_start();
        ?>
        <section class="section">
            <div class="section-heading">
                <span class="eyebrow">SERVICES SDBO MARKET</span>
                <h2>Reprise d’ancien appareil ou réservation.</h2>
                <p>Décrivez l’appareil à reprendre ou le modèle à réserver ; un conseiller vous rappelle pour confirmer les conditions.</p>
            </div>
            <?php if ($notice): ?><div class="notice"><?php echo esc_html($notice); ?></div><?php endif; ?>
            <div class="panel" style="padding:28px;border-radius:18px;border:1px solid #f1dce1;max-width:720px;">
                <form method="post" class="sdbo-form-stack">
                    <?php wp_nonce_field('sdbo_srv_form'); ?>
                    <label>Type de demande
                        <select name="kind">
                            <option value="trade_in">Reprise d’ancien appareil</option>
                            <option value="reservation">Réservation produit en magasin</option>
                        </select>
                    </label>
                    <label>Votre nom *<input name="customer_name" required></label>
                    <label>Téléphone *<input name="phone" type="tel" required placeholder="06..."></label>
                    <label>Ville<input name="city" placeholder="Casablanca, Rabat..."></label>
                    <label>Description *<textarea name="description" rows="4" required placeholder="Marque, modèle, état ou référence souhaitée..."></textarea></label>
                    <button type="submit" name="sdbo_srv_submit" value="1" class="btn">Envoyer ma demande →</button>
                </form>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }
}
