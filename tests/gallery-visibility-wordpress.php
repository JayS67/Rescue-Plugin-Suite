<?php
/** Run with the active plugin in a disposable WordPress fixture. */
if (!defined('ABSPATH') || !class_exists('Plugin_UI_Suite_Plugin')) throw new RuntimeException('Active plugin required.');
$assert = static function ($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS $message\n";
};
$restore = Plugin_UI_Suite_Plugin::get_settings();
$settings = $restore;
foreach (['widget_show_titles','widget_show_subtitles','widget_show_footers'] as $key) $settings['global'][$key] = 1;
$settings['global']['widget_transparent_background'] = 0;
$save = static function (array $s) {
    update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s,false);
    Plugin_UI_Suite_Plugin::sync_legacy_options($s);
};
$flags = ['hide_widget_title','hide_widget_header','hide_widget_footer','transparent_widget_background'];
foreach ($flags as $flag) $settings['adoptables'][$flag] = 1;
$settings['featured']['hide_widget_title'] = 1;
$save($settings);
try {
    $has = static fn ($html,$name,$value) => str_contains($html,'data-rps-'.$name.'="'.$value.'"');
    $adoptables = do_shortcode('[adoptables]');
    $adopted = do_shortcode('[adopted]');
    $featured = do_shortcode('[featured_animal]');
    foreach (['hide-header'=>'true','transparent'=>'true','show-titles'=>'false','show-subtitles'=>'false','show-footers'=>'false'] as $k=>$v) {
        $assert($has($adoptables,$k,$v), "Adoptables visibility: $k=$v");
        $assert($has($adopted,$k,$v === 'true'?'false':'true'), "Adoptables did not change the Adopted $k setting");
    }
    $assert($has($featured,'show-titles','false') && $has($featured,'show-subtitles','true')
        && str_contains($featured,'rps-featured-heading') && str_contains($featured,'data-featured-next'),
        'Featured title can hide independently of subtitle and navigation');
    $assert(str_contains($adoptables,'asm-adoptables-status') && str_contains($adopted,'asm-plugin-year'), 'Functional status and year controls remain in the gallery markup');
    $assert(str_contains($adoptables,'data-rps-ui data-rps-modal') && str_contains($adopted,'data-rps-ui data-rps-modal'),
        'Modal presentation remains independent of outer visibility');
    $settings['adoptables']['hide_widget_title'] = $settings['adoptables']['hide_widget_header'] = 0;
    $settings['global']['widget_show_titles'] = 0;
    $save($settings);
    $assert($has(do_shortcode('[adoptables]'),'show-titles','false'), 'Unticking the widget boxes restores its shared appearance default');
} finally {
    $save($restore);
}
