<?php
/** Disposable WordPress only, after rps-ci-seed.php. */
require __DIR__ . '/shop-typography-seed.php';
$s = Plugin_UI_Suite_Plugin::get_settings();
$s['global']['brand_color']='#512579';
$s['global']['widget_accent_color']='#febc0f';
$s['global']['widget_fit_screen']=0;
$s['adopted']['cols_desktop']=4;
$s['adopted']['cols_mobile']=2;
$s['adopted']['rows_desktop']=2;
$s['adopted']['layout_preset']='grid';
$s['adoptables']['apply_button_bg_color']='#febc0f';
$s['adoptables']['apply_button_text_color']='#ffffff';
update_option(Plugin_UI_Suite_Plugin::OPT_KEY, $s);
Plugin_UI_Suite_Plugin::sync_legacy_options($s);
update_option('ssshop_button_color','#ffbd59');
update_option('ssshop_secondary_button_color','#febc0f');
$helper = static fn($bg, $standard, $brand) => Plugin_UI_Suite_Plugin::button_ink($bg,$standard,$brand);
if ($helper('#febc0f','#000000','#512579') !== '#512579' ||
    $helper('#ffbd59','#000000','#ffffff') !== '#000000' ||
    $helper('#512579','#ffffff','#401268') !== '#ffffff' ||
    $helper('#fff','#101010','#401268') !== '#101010') throw new RuntimeException('Button ink palette regression.');
echo "PASS button palette respects configured brand, accessible fallback and non-yellow styling.\n";
$payment = Plugin_Payments_Module::settings();
$payment['appearance']['primary']='#febc0f';
update_option(Plugin_Payments_Module::OPTION_KEY,$payment);
wp_insert_post(['post_title'=>'Button palette fixture','post_name'=>'button-palette-fixture','post_type'=>'page','post_status'=>'publish','post_content'=>'[donation_widget]']);
