<?php
if (!defined('ABSPATH')) {
    exit;
}
get_header();

global $post;
$post_id =  $post->ID;
?>

<section class="single__inner">

    <div class="single__wrapper container">

        <main id="main-content" role="main" class="single__main formatted-text">

            <?php while (have_posts()) {
                the_post();
                img_print_picture_tag(img: get_the_post_thumbnail_url(), max_size: 'large', min_size: 'content', is_cover: false, classes: "single__image", context: 'single/post/featured-image');
                if (get_post_type() === 'post') get_template_part('template-parts/post-meta');
                the_content();
            }
            ?>

        </main>

        <?php
        if (!get_page_field("hide_sidebar")) {
            $args = array('ID' => $post_id, 'classes' => 'single__sidebar');
            get_sidebar('blog', $args);
        }
        ?>

    </div>

</section>

<?php get_footer() ?>