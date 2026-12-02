<?php
if (!defined('ABSPATH')) {
    exit;
}
$storeName = function_exists('sdbo_setting') ? sdbo_setting('store_name', 'ELECTRO WLAD LHAJ') : 'ELECTRO WLAD LHAJ';
$phone = function_exists('sdbo_setting') ? sdbo_setting('phone') : '';
$address = function_exists('sdbo_setting') ? sdbo_setting('address', 'Maroc · Vente en gros et au détail') : '';
$hours = function_exists('sdbo_setting') ? sdbo_setting('store_hours', 'Lun–Sam · 9h–18h') : '';
$email = function_exists('sdbo_setting') ? sdbo_setting('support_email') : '';
$mapsLinkUrl = function_exists('sdbo_get_google_maps_link_url') ? sdbo_get_google_maps_link_url() : '';
$mapsEmbedUrl = function_exists('sdbo_get_google_maps_embed_url') ? sdbo_get_google_maps_embed_url() : '';
$whatsappDigits = preg_replace('/[^0-9]/', '', function_exists('sdbo_setting') ? sdbo_setting('whatsapp') : '');
$whatsappLink = (strlen($whatsappDigits) >= 8 && strlen($whatsappDigits) <= 15) ? 'https://wa.me/' . $whatsappDigits : '';
$storeLogoUrl = function_exists('sdbo_get_brand_media_url') ? sdbo_get_brand_media_url('store_logo_id', 'thumbnail') : '';
$storeInitial = mb_strtoupper(mb_substr($storeName, 0, 1));
$shopUrl = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/boutique/');
$cartCount = (function_exists('WC') && WC()->cart) ? (int) WC()->cart->get_cart_contents_count() : 0;
$cartSubtotal = (function_exists('WC') && WC()->cart) ? (float) WC()->cart->get_subtotal() : 0.0;
$cartSubtotalFmt = function_exists('sdbo_money') ? sdbo_money($cartSubtotal) : ($cartSubtotal . ' MAD');
$isCustomAdminScreen = is_page('administration') && (current_user_can('manage_woocommerce') || current_user_can('manage_options'));
$showBlackFriday = class_exists('SDBO_Promotions') && SDBO_Promotions::should_show_black_friday();
$showFlashSale   = class_exists('SDBO_Promotions') && SDBO_Promotions::should_show_flash_sale();
?>
<?php if (!$isCustomAdminScreen): ?>
    </main>
</div>
<?php endif; ?>

<footer class="sdbo-red-footer">
    <div class="footer-grid">
        <div>
            <a class="brand footer-brand" href="<?php echo esc_url(home_url('/')); ?>">
                <?php if ($storeLogoUrl): ?>
                    <img class="footer-brand-logo" src="<?php echo esc_url($storeLogoUrl); ?>" alt="Logo <?php echo esc_attr($storeName); ?>">
                <?php else: ?>
                    <span class="footer-brand-mark" aria-hidden="true"><?php echo esc_html($storeInitial); ?></span>
                <?php endif; ?>
                <span><?php echo esc_html($storeName); ?></span>
            </a>
            <p>Les essentiels pour une maison<br>qui vous ressemble.</p>
        </div>
        <div>
            <h4>La boutique</h4>
            <a href="<?php echo esc_url($shopUrl); ?>">Vente au détail</a>
            <a href="<?php echo esc_url(home_url('/gros/')); ?>">Vente en gros</a>
            <?php if ($showFlashSale): ?>
                <a href="<?php echo esc_url(home_url('/#vente-flash')); ?>" data-flash-nav-link>Vente flash</a>
            <?php endif; ?>
            <?php if ($showBlackFriday): ?>
                <a href="<?php echo esc_url(home_url('/black-friday/')); ?>">Sélection Black Friday</a>
            <?php endif; ?>
            <a href="<?php echo esc_url(home_url('/garantie/')); ?>">Garanties &amp; SAV</a>
            <a href="<?php echo esc_url(home_url('/livraison-services/')); ?>">Livraison, retours &amp; SAV</a>
            <a href="<?php echo esc_url(home_url('/reprise-reservation/')); ?>">Demander une reprise</a>
        </div>
        <div>
            <h4>À votre écoute</h4>
            <?php if ($phone): ?><a href="tel:<?php echo esc_attr($phone); ?>"><?php echo esc_html($phone); ?></a><?php endif; ?>
            <?php if ($address): ?><p><?php echo esc_html($address); ?></p><?php endif; ?>
            <?php if ($hours): ?><p><?php echo esc_html($hours); ?></p><?php endif; ?>
            <?php if ($email): ?><a href="mailto:<?php echo esc_attr($email); ?>"><?php echo esc_html($email); ?></a><?php endif; ?>
            <?php if ($whatsappLink): ?><a href="<?php echo esc_url($whatsappLink); ?>" target="_blank" rel="noopener noreferrer">Nous écrire sur WhatsApp ↗</a><?php endif; ?>
            <?php if ($mapsLinkUrl): ?>
                <a class="footer-maps-link" href="<?php echo esc_url($mapsLinkUrl); ?>" target="_blank" rel="noopener noreferrer">📍 Ouvrir dans Google Maps ↗</a>
            <?php endif; ?>
            <?php if ($mapsEmbedUrl): ?>
                <div class="footer-map-wrap">
                    <iframe
                        class="footer-map-frame"
                        src="<?php echo esc_url($mapsEmbedUrl); ?>"
                        title="Localisation <?php echo esc_attr($storeName); ?> sur Google Maps"
                        loading="lazy"
                        referrerpolicy="no-referrer-when-downgrade"
                        allowfullscreen>
                    </iframe>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="footer-bottom">
        <span>© <?php echo esc_html(date('Y')); ?> <?php echo esc_html($storeName); ?></span>
        <span><?php echo esc_html($storeName); ?> · Commande rapide WhatsApp &amp; Paiement à la livraison</span>
    </div>
</footer>

<?php if (!$isCustomAdminScreen): ?>
<div class="cart-backdrop" data-cart-close aria-hidden="true"></div>
<aside id="cart-drawer" class="cart-drawer" role="dialog" aria-modal="true" aria-labelledby="cart-drawer-title" aria-hidden="true">
    <div class="cart-drawer-header">
        <div>
            <span class="eyebrow">VOTRE SÉLECTION</span>
            <h2 id="cart-drawer-title">Mon panier</h2>
        </div>
        <button type="button" class="cart-drawer-close" data-cart-close aria-label="Fermer le panier">×</button>
    </div>
    <div class="cart-drawer-content" id="cart-drawer-content" aria-live="polite">
        <p class="cart-panel-loading">Chargement du panier…</p>
    </div>
</aside>

<div class="cart-toast" id="cart-toast" role="status" aria-live="polite" hidden></div>

<button type="button"
        id="sdbo-mobile-cart-fab"
        class="sdbo-mobile-cart-fab"
        data-cart-toggle
        data-mobile-cart-fab
        aria-controls="cart-drawer"
        aria-label="Ouvrir mon panier"
        <?php echo $cartCount > 0 ? '' : 'hidden'; ?>>
    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3h2l2 12h12l2-9H6m3 13a1 1 0 1 0 0 2 1 1 0 0 0 0-2m9 0a1 1 0 1 0 0 2 1 1 0 0 0 0-2"/></svg>
    <span class="fab-cart-badge" data-cart-count><?php echo esc_html((string) $cartCount); ?></span>
    <span class="fab-cart-label">Panier · <strong data-cart-subtotal><?php echo esc_html($cartSubtotalFmt); ?></strong></span>
</button>

<button type="button" class="assistant-launcher" data-assistant-open aria-controls="sdbo-market-assistant" aria-expanded="false" aria-label="Ouvrir le conseiller intelligent">
    <span class="assistant-sparkle">✦</span><span>Conseiller <?php echo esc_html($storeName); ?></span>
</button>

<section id="sdbo-market-assistant" class="assistant-panel" aria-label="Conseiller intelligent <?php echo esc_attr($storeName); ?>" role="dialog" aria-modal="false" aria-hidden="true">
    <div class="assistant-head">
        <div>
            <span class="assistant-avatar">✦</span>
            <div>
                <strong><?php echo esc_html($storeName); ?> Assistant</strong>
                <small>Recherche intelligente · Équipe humaine disponible</small>
            </div>
        </div>
        <button type="button" data-assistant-close aria-label="Fermer le conseiller">×</button>
    </div>
    <div class="assistant-messages" data-assistant-messages aria-live="polite">
        <p class="assistant-bubble bot">Salam ! Je peux vous aider à trouver un produit ou vous orienter vers notre équipe pour une garantie ou un devis gros. Comment puis-je vous aider ?</p>
    </div>
    <div class="assistant-examples" aria-label="Exemples de recherches">
        <button type="button" data-assistant-example="Je cherche un frigo">Frigo</button>
        <button type="button" data-assistant-example="TV moins de 4000 DH">TV &amp; budget</button>
        <button type="button" data-assistant-example="J'ai besoin d'aide pour une garantie">Garantie</button>
    </div>
    <form class="assistant-composer" data-assistant-form>
        <input data-assistant-input maxlength="600" aria-label="Votre question" placeholder="Écrivez en FR, AR ou Darija..." required>
        <button type="submit" aria-label="Envoyer">↗</button>
    </form>
    <details class="callback-box" data-callback-box>
        <summary>Je préfère être rappelé par un conseiller</summary>
        <form data-callback-form>
            <input name="name" placeholder="Votre nom" maxlength="120" required aria-label="Votre nom">
            <input name="phone" type="tel" placeholder="Téléphone (ex. 06...)" maxlength="30" required aria-label="Votre téléphone">
            <input name="preferredTime" placeholder="Quand vous rappeler ? (facultatif)" maxlength="100" aria-label="Heure souhaitée">
            <textarea name="message" placeholder="Votre question, commande ou demande SAV" rows="2" maxlength="2000" required aria-label="Votre demande"></textarea>
            <label class="callback-consent"><input name="agreesToCallback" type="checkbox" required> J'accepte d'être contacté par téléphone pour cette demande.</label>
            <button class="btn small" type="submit">Demander un rappel</button>
            <p class="callback-status" data-callback-status role="status"></p>
        </form>
    </details>
    <p class="assistant-disclaimer">Paiement à la livraison uniquement. Ne saisissez pas d'informations bancaires.</p>
</section>
<?php endif; ?>

<?php wp_footer(); ?>
</body>
</html>
