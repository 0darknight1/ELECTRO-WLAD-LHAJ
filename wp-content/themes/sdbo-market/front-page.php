<?php
/**
 * ELECTRO WLAD LHAJ Front Page — Guest-first Red & White WooCommerce homepage
 * with conditional Vente flash and Black Friday sections controlled from Admin.
 */
get_header();

$storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ';
$heroTitle = function_exists('sdbo_setting') ? sdbo_setting('hero_title', 'Votre quotidien. Bien équipé.') : 'Votre quotidien. Bien équipé.';
$heroSubtitle = function_exists('sdbo_setting') ? sdbo_setting('hero_subtitle', 'L’électroménager et les essentiels de la maison, en gros et au détail.') : '';
$heroParts = array_map('trim', explode('.', rtrim(trim($heroTitle), '.'), 2));
$shopUrl = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/boutique/');

$featuredProducts = function_exists('wc_get_products') ? wc_get_products([
    'status'   => 'publish',
    'featured' => true,
    'limit'    => 12,
]) : [];
if (empty($featuredProducts) && function_exists('wc_get_products')) {
    $featuredProducts = wc_get_products(['status' => 'publish', 'limit' => 12]);
}
$totalCatalogCount = function_exists('wp_count_posts') ? (int) (wp_count_posts('product')->publish ?? count($featuredProducts)) : count($featuredProducts);
$spotlight = !empty($featuredProducts) ? $featuredProducts[0] : null;

$flashProducts = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_visible_flash_products() : [];
$bfProducts    = class_exists('SDBO_Promotions') ? SDBO_Promotions::get_eligible_bf_products() : [];

$categories = get_terms([
    'taxonomy'   => 'product_cat',
    'hide_empty' => true,
    'exclude'    => [get_option('default_product_cat')],
]);
if (is_wp_error($categories)) {
    $categories = [];
}
$tiles = ['✦', '◈', '❖', '◇', '▣', '✳', '◉', '⬡'];
$brands = function_exists('sdbo_get_all_brands') ? sdbo_get_all_brands() : [];
$storePhotoUrl = function_exists('sdbo_get_brand_media_url') ? sdbo_get_brand_media_url('store_photo_id', 'large') : '';
$storeAddress = function_exists('sdbo_setting') ? sdbo_setting('address', 'Rendez-nous visite en magasin.') : '';
$storeHours = function_exists('sdbo_setting') ? sdbo_setting('store_hours', '') : '';
$mapsUrl = function_exists('sdbo_setting') ? sdbo_setting('maps_url', '') : '';
?>

<section class="hero" data-store-name="<?php echo esc_attr($storeName); ?>">
    <div class="hero-copy">
        <span class="eyebrow hero-label"><?php echo esc_html($storeName); ?> · L'ART DE BIEN S'ÉQUIPER</span>
        <h1>
            <?php echo esc_html($heroParts[0] . (count($heroParts) > 1 ? '.' : '')); ?>
            <?php if (count($heroParts) > 1): ?>
                <br><em><?php echo esc_html($heroParts[1]); ?>.</em>
            <?php endif; ?>
        </h1>
        <p><?php echo esc_html($heroSubtitle); ?></p>
        <div class="hero-actions">
            <a class="btn" href="<?php echo esc_url($shopUrl); ?>">Explorer la collection ↗</a>
            <a class="btn outline" href="<?php echo esc_url(home_url('/gros/')); ?>">Je suis professionnel</a>
        </div>
        <div class="hero-foot">
            PRIX EN MAD <span>·</span> PAIEMENT À LA LIVRAISON <span>·</span> COMMANDE RAPIDE SANS COMPTE <span>·</span> GARANTIES SUIVIES
        </div>
    </div>

    <?php if ($spotlight instanceof WC_Product):
        $spotImg = wp_get_attachment_image_url($spotlight->get_image_id(), 'medium')
            ?: get_template_directory_uri() . '/assets/img/product-placeholder.svg';
    ?>
        <a class="spotlight" href="<?php echo esc_url(get_permalink($spotlight->get_id())); ?>">
            <div class="spotlight-image">
                <img src="<?php echo esc_url($spotImg); ?>" alt="<?php echo esc_attr($spotlight->get_name()); ?>">
            </div>
            <div class="spotlight-body">
                <span class="eyebrow">NOTRE SÉLECTION DU MOMENT</span>
                <h3><?php echo esc_html($spotlight->get_name()); ?></h3>
                <div>
                    <b><?php echo esc_html(function_exists('sdbo_money') ? sdbo_money($spotlight->get_price()) : $spotlight->get_price() . ' MAD'); ?></b>
                    <span>Voir le produit ↗</span>
                </div>
            </div>
        </a>
    <?php endif; ?>
</section>

<!-- CONDITIONAL VENTE FLASH SECTION (HIDDEN WHEN NO ACTIVE VISIBLE OFFERS) -->
<?php if (!empty($flashProducts)): ?>
<section class="section sdbo-flash-section" id="vente-flash" data-flash-section>
    <div class="section-heading">
        <span class="eyebrow">⚡ OFFRES À DURÉE LIMITÉE</span>
        <div class="title-row">
            <h2>Vente flash.</h2>
            <span class="muted" data-flash-count><?php echo count($flashProducts); ?> offre<?php echo count($flashProducts) > 1 ? 's' : ''; ?> en cours</span>
        </div>
    </div>
    <?php if (class_exists('SDBO_Pages')) echo SDBO_Pages::render_product_grid($flashProducts, false, true); ?>
</section>
<?php endif; ?>

<!-- CONDITIONAL BLACK FRIDAY SECTION (HIDDEN WHEN DISABLED OR EMPTY) -->
<?php if (!empty($bfProducts)): ?>
<section class="section sdbo-bf-section" id="black-friday" data-bf-section>
    <div class="section-heading">
        <span class="eyebrow">✦ OFFRES ÉVÉNEMENTIELLES</span>
        <div class="title-row">
            <h2>Sélection Black Friday.</h2>
            <a class="muted" href="<?php echo esc_url(home_url('/black-friday/')); ?>">Voir tout Black Friday (<?php echo count($bfProducts); ?>) →</a>
        </div>
    </div>
    <?php if (class_exists('SDBO_Pages')) echo SDBO_Pages::render_product_grid(array_slice($bfProducts, 0, 8), false); ?>
</section>
<?php endif; ?>

<div class="feature-strip">
    <div><b>♡</b><strong>Commande invité rapide</strong><small>Sans création de compte</small></div>
    <div><b>✦</b><strong>Recherche intelligente</strong><small>Trouvez en FR ou Darija</small></div>
    <div><b>◈</b><strong>Garantie &amp; SAV traçables</strong><small>Votre passeport produit personnel</small></div>
    <div><b>☎</b><strong>Confirmation WhatsApp</strong><small>Bon de commande PDF inclus</small></div>
</div>

<?php if (!empty($categories)): ?>
<section class="section" id="categories">
    <div class="section-heading centered">
        <span class="eyebrow">NOTRE UNIVERS</span>
        <h2>Toutes vos envies, au même endroit.</h2>
        <p>Explorez notre collection par catégorie.</p>
    </div>
    <div class="category-grid">
        <?php foreach (array_values($categories) as $i => $cat): ?>
            <a href="<?php echo esc_url(get_term_link($cat)); ?>" class="category-card">
                <span class="category-symbol"><?php echo esc_html($tiles[$i % count($tiles)]); ?></span>
                <span class="category-arrow">↗</span>
                <h3><?php echo esc_html($cat->name); ?></h3>
                <small><?php echo esc_html((string) $cat->count); ?> produits</small>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="smart-promo" aria-label="Assistance et garantie">
    <div class="smart-promo-content">
        <span class="eyebrow">L'EXPÉRIENCE <?php echo esc_html(mb_strtoupper($storeName)); ?></span>
        <h2>Besoin d'un conseil ? <em>On s'occupe de vous.</em></h2>
        <p>Demandez à notre assistant de trouver le bon produit. Pour une question de commande, garantie ou SAV, un conseiller peut vous rappeler.</p>
        <button class="btn light" type="button" data-assistant-open>Parler à notre assistant ✦</button>
    </div>
    <div class="smart-promo-art" aria-hidden="true"><span>✦</span><small><?php echo esc_html($storeName); ?><br>ASSISTANT</small></div>
</section>

<?php if (!empty($brands)): ?>
<section class="brand-section">
    <span class="eyebrow">LES MARQUES DE NOTRE CATALOGUE</span>
    <div class="brand-row">
        <?php foreach ($brands as $brand): ?>
            <a href="<?php echo esc_url(add_query_arg('brand', $brand, $shopUrl)); ?>"><?php echo esc_html($brand); ?> ↗</a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($storePhotoUrl): ?>
<section class="store-showroom">
    <img src="<?php echo esc_url($storePhotoUrl); ?>" alt="Photo de la boutique <?php echo esc_attr($storeName); ?>" loading="lazy">
    <div>
        <span class="eyebrow">NOTRE MAGASIN</span>
        <h2>Retrouvez <?php echo esc_html($storeName); ?></h2>
        <p><?php echo esc_html($storeAddress); ?><?php if ($storeHours): ?><br><?php echo esc_html($storeHours); ?><?php endif; ?></p>
        <?php if ($mapsUrl): ?>
            <a class="btn outline" href="<?php echo esc_url($mapsUrl); ?>" target="_blank" rel="noopener noreferrer">Notre localisation ↗</a>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<section class="service-tiles service-tiles-3">
    <a href="<?php echo esc_url(home_url('/livraison-services/')); ?>"><strong>Livraison &amp; installation</strong><small>Vérifiez les zones et conditions</small><span>↗</span></a>
    <a href="<?php echo esc_url(home_url('/garantie/')); ?>"><strong>Garantie numérique</strong><small>Vos certificats et dossiers SAV</small><span>↗</span></a>
    <a href="<?php echo esc_url(home_url('/reprise-reservation/')); ?>"><strong>Reprise d'ancien appareil</strong><small>Demandez une évaluation personnalisée</small><span>↗</span></a>
</section>

<section class="section" id="catalogue">
    <div class="section-heading">
        <span class="eyebrow">LA SÉLECTION <?php echo esc_html(mb_strtoupper($storeName)); ?></span>
        <div class="title-row">
            <h2>Nos produits à la une.</h2>
            <a class="muted" href="<?php echo esc_url($shopUrl); ?>">Voir tout le catalogue (<?php echo esc_html((string) $totalCatalogCount); ?> produits) →</a>
        </div>
    </div>
    <?php
    if (class_exists('SDBO_Pages')) {
        echo SDBO_Pages::render_product_grid($featuredProducts, false);
    }
    ?>
</section>

<section class="confidence-panel">
    <div><span class="eyebrow">TRANSPARENCE ET CONFIANCE</span><h2>Votre garantie,<br><em>toujours à portée de main.</em></h2></div>
    <div>
        <p>Sur les produits éligibles, un passeport de garantie est enregistré pour chaque unité : fabricant ou magasin selon le produit, avec suivi SAV après livraison et paiement en espèces à la réception.</p>
        <a class="btn outline" href="<?php echo esc_url(home_url('/garantie/')); ?>">Consulter mes garanties →</a>
    </div>
</section>

<section class="about" id="about">
    <div class="about-brand" aria-label="<?php echo esc_attr($storeName); ?>, maison et multimédia">
        <span class="about-brand-kicker">VENTE EN GROS &amp; DÉTAIL</span>
        <strong><?php echo esc_html($storeName); ?></strong>
        <p>Votre quotidien, bien équipé.</p>
        <div class="about-brand-tags"><span>Maison</span><span>Électroménager</span><span>Multimédia</span></div>
    </div>
    <div>
        <span class="eyebrow">BIENVENUE CHEZ <?php echo esc_html(mb_strtoupper($storeName)); ?></span>
        <h2>Des produits pour la maison.<br>Une équipe à votre écoute.</h2>
        <p>Équiper votre cuisine, choisir un téléviseur ou simplifier le quotidien : retrouvez nos produits dans une boutique pensée pour les particuliers et les professionnels.</p>
        <ul class="check-list">
            <li>Un catalogue organisé par catégorie et par marque</li>
            <li>Commande rapide sans compte avec bon de commande PDF WhatsApp</li>
            <li>Paiement en espèces à la livraison et garanties suivies</li>
        </ul>
        <a class="btn" href="<?php echo esc_url($shopUrl); ?>">Explorer la boutique →</a>
    </div>
</section>

<section class="cta">
    <div>
        <span class="eyebrow">VOUS ACHETEZ EN QUANTITÉ ?</span>
        <h2>Un espace pensé pour les professionnels.</h2>
        <p>Accédez aux prix de gros indicatifs et envoyez votre demande de devis personnalisé.</p>
    </div>
    <a class="btn light" href="<?php echo esc_url(home_url('/gros/')); ?>">Découvrir l’espace pro ↗</a>
</section>

<?php
get_footer();
