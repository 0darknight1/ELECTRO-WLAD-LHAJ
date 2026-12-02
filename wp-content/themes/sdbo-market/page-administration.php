<?php
/**
 * Custom full-page template for /administration/ — renders the SDBO Market v2.7.2.1-style
 * burgundy-sidebar Admin Panel directly on the site (no wp-admin needed).
 */
get_header();

if (class_exists('SDBO_Custom_Admin')) {
    if (SDBO_Custom_Admin::can_access()) {
        SDBO_Custom_Admin::render_admin_shell();
    } else {
        SDBO_Custom_Admin::render_login_screen();
    }
} else {
    echo '<p class="empty">Module SDBO Market Core requis.</p>';
}

get_footer();
