<?php
if (!defined('ABSPATH')) {
    exit;
}
$storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', get_bloginfo('name') ?: 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ';
$initial = mb_strtoupper(mb_substr($storeName, 0, 1));
$storeLogoUrl = function_exists('sdbo_get_brand_media_url') ? sdbo_get_brand_media_url('store_logo_id', 'medium') : '';
$faviconUrl = function_exists('sdbo_get_brand_media_url') ? sdbo_get_brand_media_url('store_logo_id', 'thumbnail') : '';
$fallbackFavicon = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="16" fill="#bc1b39"/><text x="50%" y="54%" dominant-baseline="middle" text-anchor="middle" fill="#ffffff" font-family="Segoe UI,Arial,sans-serif" font-weight="800" font-size="36">' . $initial . '</text></svg>');
$announcementText = function_exists('sdbo_setting') ? sdbo_setting('announcement_text', 'Bienvenue chez ELECTRO WLAD LHAJ · Électroménager, maison & multimédia · Paiement à la livraison') : '';
$showAnnouncement = (function_exists('sdbo_setting') ? sdbo_setting('announcement_visible', '1') : '1') !== '0';

$facebook = function_exists('sdbo_setting') ? sdbo_setting('facebook') : '';
$instagram = function_exists('sdbo_setting') ? sdbo_setting('instagram') : '';
$tiktok = function_exists('sdbo_setting') ? sdbo_setting('tiktok') : '';
$youtube = function_exists('sdbo_setting') ? sdbo_setting('youtube') : '';
$whatsappDigits = preg_replace('/[^0-9]/', '', function_exists('sdbo_setting') ? sdbo_setting('whatsapp') : '');
$whatsappLink = (strlen($whatsappDigits) >= 8 && strlen($whatsappDigits) <= 15) ? 'https://wa.me/' . $whatsappDigits : '';

$cartCount = (function_exists('WC') && WC()->cart) ? (int) WC()->cart->get_cart_contents_count() : 0;
$shopUrl = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/boutique/');
$cartUrl = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/panier/');
$isAdmin = is_user_logged_in() && (current_user_can('manage_woocommerce') || current_user_can('manage_options'));
$isCustomAdminScreen = is_page('administration') && $isAdmin;
$adminPanelUrl = home_url('/administration/');

$showBlackFriday = class_exists('SDBO_Promotions') && SDBO_Promotions::should_show_black_friday();
$showFlashSale   = class_exists('SDBO_Promotions') && SDBO_Promotions::should_show_flash_sale();
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="theme-color" content="#bc1b39">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <?php $faviconAttr = $faviconUrl ? esc_url($faviconUrl) : esc_attr($fallbackFavicon); ?>
    <link rel="icon" href="<?php echo $faviconAttr; ?>">
    <link rel="shortcut icon" href="<?php echo $faviconAttr; ?>">
    <link rel="apple-touch-icon" href="<?php echo $faviconAttr; ?>">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>

<?php if ($showAnnouncement || $facebook || $instagram || $tiktok || $youtube || $whatsappLink): ?>
<div class="sdbo-promo" role="region" aria-label="Informations et réseaux sociaux <?php echo esc_attr($storeName); ?>">
    <span class="sdbo-promo-spacer" aria-hidden="true"></span>
    <div class="sdbo-promo-message">
        <?php if ($showAnnouncement && $announcementText): ?>
            <span><?php echo esc_html($announcementText); ?></span>
        <?php endif; ?>
    </div>
    <nav class="sdbo-socials" aria-label="Réseaux sociaux">
        <?php if ($facebook): ?>
            <a class="sdbo-social-link" href="<?php echo esc_url($facebook); ?>" target="_blank" rel="noopener noreferrer" aria-label="Facebook" title="Facebook" data-label="Facebook">
                <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/></svg>
            </a>
        <?php endif; ?>
        <?php if ($instagram): ?>
            <a class="sdbo-social-link" href="<?php echo esc_url($instagram); ?>" target="_blank" rel="noopener noreferrer" aria-label="Instagram" title="Instagram" data-label="Instagram">
                <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="20" rx="5"/><circle cx="12" cy="12" r="4"/><path d="M17.5 6.5h.01"/></svg>
            </a>
        <?php endif; ?>
        <?php if ($tiktok): ?>
            <a class="sdbo-social-link" href="<?php echo esc_url($tiktok); ?>" target="_blank" rel="noopener noreferrer" aria-label="TikTok" title="TikTok" data-label="TikTok">
                <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3v11.5a4.5 4.5 0 1 1-4.5-4.5"/><path d="M14 3c.5 3.5 3 5 6 5"/></svg>
            </a>
        <?php endif; ?>
        <?php if ($youtube): ?>
            <a class="sdbo-social-link" href="<?php echo esc_url($youtube); ?>" target="_blank" rel="noopener noreferrer" aria-label="YouTube" title="YouTube" data-label="YouTube">
                <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="4"/><path d="m10 9 5 3-5 3z"/></svg>
            </a>
        <?php endif; ?>
        <?php if ($whatsappLink): ?>
            <a class="sdbo-social-link" href="<?php echo esc_url($whatsappLink); ?>" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp" title="WhatsApp" data-label="WhatsApp">
                <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11.6a8 8 0 0 1-11.9 7l-4.5 1.2 1.2-4.5A8 8 0 1 1 20 11.6Z"/><path d="M9 8.5c0 3 3 5.8 6.2 6.4l1.3-1.4-2.3-1.3-.9 1c-1.1-.4-2.2-1.5-2.6-2.6l1-.9-1.3-2.3z"/></svg>
            </a>
        <?php endif; ?>
    </nav>
</div>
<?php endif; ?>

<header class="site-header">
    <div class="header-inner">
        <a class="brand" href="<?php echo esc_url(home_url('/')); ?>">
            <?php if ($storeLogoUrl): ?>
                <img class="store-logo" src="<?php echo esc_url($storeLogoUrl); ?>" alt="Logo <?php echo esc_attr($storeName); ?>">
            <?php else: ?>
                <span class="brand-mark" aria-hidden="true"><?php echo esc_html($initial); ?></span>
            <?php endif; ?>
            <span>
                <?php echo esc_html($storeName); ?>
                <small>VOTRE QUOTIDIEN, BIEN ÉQUIPÉ.</small>
            </span>
        </a>

        <form action="<?php echo esc_url($shopUrl); ?>" method="get" class="search smart-search" role="search" autocomplete="off">
            <input name="search" value="<?php echo esc_attr((string) ($_GET['search'] ?? '')); ?>" aria-label="Rechercher" placeholder="Un frigo, TV, machine à laver..." data-smart-search autocomplete="off">
            <button type="submit" aria-label="Lancer la recherche">⌕</button>
            <div class="search-suggestions" data-search-suggestions role="listbox" hidden></div>
        </form>

        <div class="header-actions">
            <?php if ($isAdmin): ?>
                <a class="account-link" href="<?php echo esc_url($adminPanelUrl); ?>">
                    <span class="account-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4.5 21a7.5 7.5 0 0 1 15 0"/></svg>
                    </span>
                    <span>Administration</span>
                </a>
            <?php endif; ?>

            <a class="cart-link" href="<?php echo esc_url($cartUrl); ?>" data-cart-toggle aria-controls="cart-drawer" aria-expanded="false">
                <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3h2l2 12h12l2-9H6m3 13a1 1 0 1 0 0 2 1 1 0 0 0 0-2m9 0a1 1 0 1 0 0 2 1 1 0 0 0 0-2"/></svg>
                <span class="cart-action-text">Panier</span>
                <b data-cart-count><?php echo esc_html((string) $cartCount); ?></b>
            </a>

            <button class="menu-toggle" aria-controls="mainnav" aria-expanded="false" type="button">Menu ☰</button>
        </div>
    </div>

    <nav id="mainnav" aria-label="Navigation principale">
        <a href="<?php echo esc_url(home_url('/')); ?>">Accueil</a>
        <?php if ($showFlashSale): ?>
            <a href="<?php echo esc_url(home_url('/#vente-flash')); ?>" class="flash-sale-nav" data-flash-nav-link>⚡ Vente flash</a>
        <?php endif; ?>
        <?php if ($showBlackFriday): ?>
            <a href="<?php echo esc_url(home_url('/black-friday/')); ?>" class="black-friday-nav">✦ Black Friday</a>
        <?php endif; ?>
        <a href="<?php echo esc_url($shopUrl); ?>">Tous les produits</a>
        <a href="<?php echo esc_url(home_url('/gros/')); ?>">Espace grossiste</a>
        <a href="<?php echo esc_url(home_url('/#categories')); ?>">Catégories</a>
        <a href="<?php echo esc_url(home_url('/livraison-services/')); ?>">Livraison &amp; services</a>
        <a href="<?php echo esc_url(home_url('/garantie/')); ?>">Garanties &amp; SAV</a>
        <a href="<?php echo esc_url(home_url('/#about')); ?>">À propos</a>
        <?php if ($isAdmin): ?>
            <a href="<?php echo esc_url($adminPanelUrl); ?>" style="font-weight:800;">Administration</a>
        <?php endif; ?>
    </nav>
</header>

<?php if (!$isCustomAdminScreen): ?>
<div class="page-shell">
    <main class="container">
<?php endif; ?>
