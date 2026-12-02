<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Customer Forgot Password + Optional SMTP Mailer:
 * - Routes WooCommerce "Mot de passe perdu ?" to a clean Red & White /mot-de-passe-oublie/ page.
 * - Generates a real native WooCommerce/WordPress one-time cryptographic reset link.
 * - If SMTP is configured in Paramètres boutique, emails the reset link automatically via PHPMailer.
 * - Always logs a secure request in Administration -> Clients so the store owner can also share
 *   the one-time reset link via WhatsApp in 1 click (zero SMTP required to work immediately).
 */
class SDBO_Password_Reset {
    public static function init(): void {
        add_action('init', [__CLASS__, 'register_cpt']);
        add_action('phpmailer_init', [__CLASS__, 'configure_smtp']);
        add_filter('lostpassword_url', [__CLASS__, 'custom_lostpassword_url'], 20, 2);
        add_shortcode('sdbo_forgot_password', [__CLASS__, 'render_forgot_password_page']);
    }

    public static function register_cpt(): void {
        register_post_type('sdbo_pw_reset', [
            'labels'       => ['name' => 'Réinitialisations MDP', 'singular_name' => 'Réinitialisation MDP'],
            'public'       => false,
            'show_ui'      => false,
            'supports'     => ['title'],
        ]);
    }

    public static function custom_lostpassword_url(string $url, string $redirect = ''): string {
        $page = get_page_by_path('mot-de-passe-oublie');
        if ($page instanceof WP_Post && $page->post_status === 'publish') {
            return get_permalink($page->ID);
        }
        return $url;
    }

    public static function smtp_is_configured(): bool {
        $host = trim(sdbo_setting('smtp_host', ''));
        $user = trim(sdbo_setting('smtp_user', ''));
        $pass = trim(sdbo_setting('smtp_pass', ''));
        return $host !== '' && $user !== '' && $pass !== '';
    }

    /**
     * Configure WordPress PHPMailer with SMTP settings saved in Administration -> Paramètres boutique.
     */
    public static function configure_smtp($phpmailer): void {
        if (!self::smtp_is_configured()) {
            return;
        }
        $host = trim(sdbo_setting('smtp_host', ''));
        $port = max(1, (int) sdbo_setting('smtp_port', '587'));
        $secure = sdbo_setting('smtp_secure', 'tls');
        $user = trim(sdbo_setting('smtp_user', ''));
        $pass = sdbo_setting('smtp_pass', '');
        $from = trim(sdbo_setting('smtp_from', '')) ?: $user;
        $storeName = sdbo_setting('store_name', 'SDBO Market');

        $phpmailer->isSMTP();
        $phpmailer->Host = $host;
        $phpmailer->SMTPAuth = true;
        $phpmailer->Port = $port;
        $phpmailer->Username = $user;
        $phpmailer->Password = $pass;
        if (in_array($secure, ['tls', 'ssl'], true)) {
            $phpmailer->SMTPSecure = $secure;
        }
        if (is_email($from)) {
            $phpmailer->setFrom($from, $storeName);
        }
    }

    public static function render_forgot_password_page(): string {
        $storeName = sdbo_setting('store_name', 'SDBO Market');
        $accountUrl = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('myaccount') : home_url('/mon-compte/');
        $waDigits = preg_replace('/[^0-9]/', '', sdbo_setting('whatsapp', ''));
        $waLink = (strlen($waDigits) >= 8 && strlen($waDigits) <= 15) ? 'https://wa.me/' . $waDigits : '';

        $statusMsg = '';
        $isError = false;

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sdbo_forgot_submit'])) {
            if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), 'sdbo_forgot_form')) {
                $statusMsg = 'Session expirée. Veuillez réessayer.';
                $isError = true;
            } else {
                $loginInput = sanitize_text_field(wp_unslash($_POST['user_login'] ?? ''));
                $phoneInput = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));

                if ($loginInput === '') {
                    $statusMsg = 'Veuillez saisir votre adresse e-mail ou votre identifiant.';
                    $isError = true;
                } else {
                    $user = is_email($loginInput) ? get_user_by('email', $loginInput) : get_user_by('login', $loginInput);
                    $emailSent = false;

                    // Only process customer/subscriber accounts (protect admin accounts from public reset requests)
                    if ($user instanceof WP_User && !user_can($user, 'manage_options') && !user_can($user, 'manage_woocommerce')) {
                        $key = get_password_reset_key($user);
                        if (!is_wp_error($key)) {
                            $resetUrl = add_query_arg(
                                [
                                    'key' => rawurlencode($key),
                                    'id'  => $user->ID,
                                ],
                                wc_get_endpoint_url('lost-password', '', $accountUrl)
                            );

                            // 1. Send email if SMTP is configured
                            if (self::smtp_is_configured()) {
                                $subject = sprintf('[%s] Réinitialisation de votre mot de passe', $storeName);
                                $body = sprintf(
                                    "Bonjour %s,\n\nVous avez demandé la réinitialisation de votre mot de passe sur %s.\n\nCliquez sur ce lien sécurisé pour choisir un nouveau mot de passe :\n%s\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez simplement cet e-mail.\n\nL'équipe %s",
                                    $user->display_name ?: $user->user_login,
                                    $storeName,
                                    $resetUrl,
                                    $storeName
                                );
                                $emailSent = (bool) wp_mail($user->user_email, $subject, $body);
                            }

                            // 2. Always log request for Admin -> Clients (enables 1-click WhatsApp / manual share)
                            $reqId = wp_insert_post([
                                'post_type'   => 'sdbo_pw_reset',
                                'post_status' => 'publish',
                                'post_title'  => sprintf('%s (%s)', $user->user_login, $user->user_email),
                            ]);
                            if (!is_wp_error($reqId)) {
                                $billingPhone = (string) get_user_meta($user->ID, 'billing_phone', true);
                                update_post_meta($reqId, '_sdbo_user_id', $user->ID);
                                update_post_meta($reqId, '_sdbo_email', $user->user_email);
                                update_post_meta($reqId, '_sdbo_phone', $phoneInput ?: $billingPhone);
                                update_post_meta($reqId, '_sdbo_reset_url', $resetUrl);
                                update_post_meta($reqId, '_sdbo_email_sent', $emailSent ? 'yes' : 'no');
                                update_post_meta($reqId, '_sdbo_status', 'pending');
                            }
                        }
                    }

                    // Generic non-enumerating confirmation message
                    if (self::smtp_is_configured()) {
                        $statusMsg = 'Si un compte client correspond à cette adresse, un e-mail contenant votre lien de réinitialisation sécurisé vient d’être envoyé. Pensez à vérifier vos courriers indésirables (spam).';
                    } else {
                        $statusMsg = 'Votre demande de réinitialisation a bien été enregistrée ! Notre équipe va vous transmettre votre lien sécurisé sur WhatsApp ou par téléphone très rapidement.';
                    }
                }
            }
        }

        ob_start();
        ?>
        <section class="section" style="max-width:520px;margin:28px auto;">
            <div class="panel" style="padding:32px;border-radius:20px;border:1px solid #f1cbd4;">
                <span class="eyebrow">COMPTE CLIENT · <?php echo esc_html(mb_strtoupper($storeName)); ?></span>
                <h2 style="margin-top:8px;">Mot de passe oublié ?</h2>
                <p>Indiquez l’adresse e-mail de votre compte client (et votre numéro WhatsApp pour une réception rapide du lien sécurisé).</p>

                <?php if ($statusMsg): ?>
                    <div class="notice" role="status" style="<?php echo $isError ? 'border-color:#b91c1c;color:#991b1b;' : ''; ?>">
                        <?php echo esc_html($statusMsg); ?>
                    </div>
                    <?php if (!$isError && $waLink): ?>
                        <p style="margin-top:12px;">
                            <a class="btn outline small" href="<?php echo esc_url($waLink . '?text=' . rawurlencode('Bonjour ' . $storeName . ', j’ai demandé une réinitialisation de mon mot de passe client.')); ?>" target="_blank" rel="noopener noreferrer">
                                Recevoir mon lien sur WhatsApp ↗
                            </a>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>

                <form method="post" class="sdbo-form-stack" style="margin-top:16px;">
                    <?php wp_nonce_field('sdbo_forgot_form'); ?>
                    <label>Adresse e-mail ou identifiant *
                        <input name="user_login" required autocomplete="username" placeholder="exemple@email.com">
                    </label>
                    <label>Numéro WhatsApp / Téléphone (recommandé)
                        <input name="phone" type="tel" autocomplete="tel" placeholder="Ex. 06 00 00 00 00">
                    </label>
                    <button type="submit" name="sdbo_forgot_submit" value="1" class="btn">Demander la réinitialisation →</button>
                </form>

                <p style="margin-top:18px;font-size:13px;">
                    <a href="<?php echo esc_url($accountUrl); ?>">← Retour à la connexion</a>
                </p>
            </div>
        </section>
        <?php
        return (string) ob_get_clean();
    }
}
