<?php
// After rps-ci-seed.php, in disposable WordPress only.
require __DIR__ . '/shop-typography-seed.php';
delete_option(Plugin_UI_Suite_Plugin::WIZARD_KEY);
wp_set_current_user(1);
$s = Plugin_UI_Suite_Plugin::get_settings();
foreach (['widget_show_titles','widget_show_subtitles','widget_show_footers'] as $key) $s['global'][$key] = 1;
update_option(Plugin_UI_Suite_Plugin::OPT_KEY, $s);
Plugin_UI_Suite_Plugin::sync_legacy_options($s);
wp_insert_post([
    'post_title'=>'Site style fixture','post_name'=>'site-style-fixture','post_type'=>'page',
    'post_status'=>'publish','post_content'=>
        '<style>body{--fixture-heading:monospace;--fixture-title:31px;--fixture-caption:21px;--wp--preset--font-family--fixture:serif;--fixture-button-size:18px}@media(max-width:500px){body{--fixture-title:25px}}#host-button{border-radius:3px}</style>
        <button id="host-button">Host control</button>[stats][featured_animal][rescue_shop]',
]);
