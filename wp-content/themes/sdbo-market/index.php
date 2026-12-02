<?php
get_header();
if (have_posts()) :
    while (have_posts()) : the_post(); ?>
        <article class="section sdbo-page-article">
            <h2><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
            <div><?php the_content(); ?></div>
        </article>
    <?php endwhile;
else :
    echo '<p class="empty">Aucun contenu trouvé.</p>';
endif;
get_footer();
