<?php
/**
 * WooCommerce wrapper for SDBO Market v2.7.2.
 * Uses the exact SDBO filter bar + product card grid on Shop & Category archives,
 * and standard styled WooCommerce content on Single Product pages.
 */
get_header();

if (is_singular('product')) {
    echo '<section class="section sdbo-single-product-wrap">';
    woocommerce_content();
    echo '</section>';
} else {
    $shopUrl = wc_get_page_permalink('shop');
    $search = sanitize_text_field((string) ($_GET['search'] ?? $_GET['s'] ?? ''));
    $selectedCat = '';
    if (is_product_category()) {
        $queried = get_queried_object();
        if ($queried instanceof WP_Term) {
            $selectedCat = $queried->slug;
        }
    } elseif (!empty($_GET['category'])) {
        $selectedCat = sanitize_title((string) $_GET['category']);
    }
    $selectedBrand = sanitize_text_field((string) ($_GET['brand'] ?? ''));
    $minPrice = isset($_GET['minPrice']) && $_GET['minPrice'] !== '' ? (float) $_GET['minPrice'] : null;
    $maxPrice = isset($_GET['maxPrice']) && $_GET['maxPrice'] !== '' ? (float) $_GET['maxPrice'] : null;
    $availableOnly = !empty($_GET['availableOnly']);
    $sort = sanitize_text_field((string) ($_GET['sort'] ?? 'relevance'));

    $categories = get_terms([
        'taxonomy'   => 'product_cat',
        'hide_empty' => false,
        'exclude'    => [get_option('default_product_cat')],
    ]);
    if (is_wp_error($categories)) {
        $categories = [];
    }
    $brands = function_exists('sdbo_get_all_brands') ? sdbo_get_all_brands() : [];

    // Fetch & filter products
    $all = wc_get_products(['status' => 'publish', 'limit' => 120]);
    $parsedSearch = ($search !== '' && function_exists('sdbo_expand_search_terms'))
        ? sdbo_expand_search_terms($search)
        : ['tokens' => [], 'max_price' => null];

    if ($maxPrice === null && $parsedSearch['max_price'] !== null) {
        $maxPrice = $parsedSearch['max_price'];
    }

    $filtered = [];
    foreach ($all as $product) {
        $id = $product->get_id();
        $price = (float) $product->get_price();
        if ($availableOnly && !$product->is_in_stock()) {
            continue;
        }
        if ($minPrice !== null && $price < $minPrice) {
            continue;
        }
        if ($maxPrice !== null && $price > $maxPrice) {
            continue;
        }
        if ($selectedCat !== '' && !has_term($selectedCat, 'product_cat', $id)) {
            continue;
        }
        if ($selectedBrand !== '') {
            $pBrand = (string) get_post_meta($id, '_sdbo_brand', true);
            if (mb_strtolower($pBrand) !== mb_strtolower($selectedBrand)) {
                continue;
            }
        }
        if (!empty($parsedSearch['tokens'])) {
            $haystack = mb_strtolower(implode(' ', [
                $product->get_name(),
                $product->get_sku(),
                $product->get_short_description(),
                (string) get_post_meta($id, '_sdbo_brand', true),
                (string) get_post_meta($id, '_sdbo_model', true),
                (string) get_post_meta($id, '_sdbo_capacity', true),
                (string) get_post_meta($id, '_sdbo_search_aliases', true),
                implode(' ', wp_get_post_terms($id, 'product_cat', ['fields' => 'names']) ?: []),
            ]));
            $matched = false;
            foreach ($parsedSearch['tokens'] as $tok) {
                if (str_contains($haystack, $tok)) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                continue;
            }
        }
        $filtered[] = $product;
    }

    if ($sort === 'asc') {
        usort($filtered, fn($a, $b) => (float) $a->get_price() <=> (float) $b->get_price());
    } elseif ($sort === 'desc') {
        usort($filtered, fn($a, $b) => (float) $b->get_price() <=> (float) $a->get_price());
    } elseif ($sort === 'newest') {
        usort($filtered, fn($a, $b) => $b->get_id() <=> $a->get_id());
    }
    ?>
    <section class="section" id="catalogue">
        <div class="section-heading">
            <span class="eyebrow">VENTE AU DÉTAIL · PAIEMENT À LA LIVRAISON</span>
            <div class="title-row">
                <h1><?php echo is_product_category() ? esc_html(single_term_title('', false)) : 'Trouvez votre prochain essentiel.'; ?></h1>
                <span class="muted"><?php echo count($filtered); ?> produits</span>
            </div>
        </div>

        <form action="<?php echo esc_url($shopUrl); ?>" method="get" class="filters">
            <input name="search" placeholder="Essayez : frigo, tlaja, TV moins de 3000 DH..." aria-label="Rechercher" value="<?php echo esc_attr($search); ?>">
            <select name="category" aria-label="Catégorie">
                <option value="">Toutes les catégories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo esc_attr($cat->slug); ?>" <?php selected($selectedCat, $cat->slug); ?>>
                        <?php echo esc_html($cat->name); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <select name="brand" aria-label="Marque">
                <option value="">Toutes les marques</option>
                <?php foreach ($brands as $b): ?>
                    <option value="<?php echo esc_attr($b); ?>" <?php selected($selectedBrand, $b); ?>>
                        <?php echo esc_html($b); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="number" name="minPrice" min="0" step="1" placeholder="Prix min (DH)" value="<?php echo esc_attr($minPrice !== null ? (string) $minPrice : ''); ?>">
            <input type="number" name="maxPrice" min="0" step="1" placeholder="Prix max (DH)" value="<?php echo esc_attr($maxPrice !== null ? (string) $maxPrice : ''); ?>">
            <label class="availability-check">
                <input type="checkbox" name="availableOnly" value="1" <?php checked($availableOnly); ?>> En stock
            </label>
            <select name="sort" aria-label="Trier">
                <option value="relevance" <?php selected($sort, 'relevance'); ?>>Pertinence</option>
                <option value="newest" <?php selected($sort, 'newest'); ?>>Nouveautés</option>
                <option value="asc" <?php selected($sort, 'asc'); ?>>Prix croissant</option>
                <option value="desc" <?php selected($sort, 'desc'); ?>>Prix décroissant</option>
            </select>
            <button type="submit" class="btn">Filtrer</button>
            <a href="<?php echo esc_url($shopUrl); ?>">Effacer</a>
        </form>

        <?php
        if (class_exists('SDBO_Pages')) {
            echo SDBO_Pages::render_product_grid($filtered, false);
        }
        ?>
    </section>
    <?php
}

get_footer();
