<?php
// Run only in the disposable WordPress fixture after rps-ci-seed.php.
if (!defined('ABSPATH') || !class_exists('Rescue_Shop_Engine') || !get_option('rps_fixture_state')) {
    throw new RuntimeException('Disposable WordPress required');
}

for ($i = 1; $i <= 14; $i++) {
    $slug = 'rps-scroll-fixture-gift-' . $i;
    if (get_page_by_path($slug, OBJECT, Rescue_Shop_Engine::POST_TYPE)) {
        continue;
    }
    $id = wp_insert_post([
        'post_type' => Rescue_Shop_Engine::POST_TYPE,
        'post_name' => $slug,
        'post_title' => 'Fictional gift ' . $i,
        'post_status' => 'publish',
        'meta_input' => [
            '_ssshop_visibility' => 'catalogue',
            '_ssshop_type' => 'digital',
            '_ssshop_digital_kind' => 'ecard',
            '_ssshop_price_pence' => 350,
        ],
    ], true);
    if (is_wp_error($id)) {
        throw new RuntimeException($id->get_error_message());
    }
}
if (!get_page_by_path('shop-scroll-fixture')) {
    $id = wp_insert_post([
        'post_type' => 'page',
        'post_name' => 'shop-scroll-fixture',
        'post_title' => 'Fictional shop',
        'post_status' => 'publish',
        'post_content' => '[rescue_shop]',
    ], true);
    if (is_wp_error($id)) {
        throw new RuntimeException($id->get_error_message());
    }
}
