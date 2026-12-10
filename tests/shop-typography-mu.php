<?php
// Only loaded by the disposable Shop browser fixture.
add_action('wp_head', static function () {
    if (!is_page(['shop-scroll-fixture','shop-type-basket','shop-type-product'])) return;
    echo '<style>.entry-content p,.entry-content h2,.entry-content h3,.entry-content button,.wp-block-post-content p,.wp-block-post-content h2,.wp-block-post-content h3,.wp-block-post-content button,#shop-host-control{color:#f7f7f7 !important} #shop-host-control{background:white}</style>';
}, 999);
