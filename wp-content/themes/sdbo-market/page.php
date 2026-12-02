<?php
get_header();
if (have_posts()) :
    while (have_posts()) : the_post(); ?>
        <article class="section sdbo-page-article">
            <?php if (!is_front_page()): ?>
                <div class="section-heading">
                    <h1><?php the_title(); ?></h1>
                </div>
            <?php endif; ?>
            <div class="sdbo-page-content">
                <?php the_content(); ?>
            </div>
        </article>
    <?php endwhile;
else :
    echo '<p class="empty">Contenu introuvable.</p>';
endif;
get_footer();
