<?php
if (!defined('ABSPATH')) {
    exit;
}

// Metadata line of a blog post, under its featured image (or at the top of the post when it has none): author,
// publish date (date format of Settings › General) and categories linked to their archives. One flowing line: each
// separator stays with the item before it, so on small screens the line wraps between items instead of stacking
// them. Site Options › Internal Pages › Hide Post Metadata turns it off.
$options = get_current_language_options();
if (!empty($options['hide_post_meta'])) return;

$author = get_the_author();
$categories = get_the_category_list(', ');
?>
<div class="post-meta formatted-text">
    <p>
        <?php if ($author): ?>
            <span class="post-meta__item"><?= esc_html__('Author:', 'growthlabseotheme02') ?> <?= esc_html($author) ?><span class="post-meta__separator" aria-hidden="true"> |</span></span>
        <?php endif; ?>
        <span class="post-meta__item"><time datetime="<?= esc_attr(get_the_date('c')) ?>"><?= esc_html(get_the_date()) ?></time><?php if ($categories): ?><span class="post-meta__separator" aria-hidden="true"> |</span><?php endif; ?></span>
        <?php if ($categories): ?>
            <span class="post-meta__categories"><?= $categories ?></span>
        <?php endif; ?>
    </p>
</div>
