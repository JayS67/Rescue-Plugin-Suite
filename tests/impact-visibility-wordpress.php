<?php
/** Run only in a disposable WordPress install: wp eval-file tests/impact-visibility-wordpress.php */
if (!defined('ABSPATH') || !class_exists('Plugin_UI_Suite_Plugin')) throw new RuntimeException('Active plugin required.');
$check = static function ($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
  echo "ok: $message\n";
};
$has = static function ($html, $fragment) { return strpos($html, $fragment) !== false; };
$enabled = static function ($html, $attribute) use ($has) { return $has($html, 'data-rps-' . $attribute . '="true"'); };
$settings = Plugin_UI_Suite_Plugin::get_settings();
$settings['global']['widget_show_titles'] = 0;
$settings['global']['widget_show_subtitles'] = 0;
$settings['global']['widget_transparent_background'] = 1;
foreach (['title','heading','subheading','background'] as $part) $settings['stats'][$part . '_visibility'] = 'inherit';
$settings['stats']['paw_count'] = 2;
$settings['shortcodes']['statistics'] = 'test_rescue_impact';
update_option(Plugin_UI_Suite_Plugin::OPT_KEY, $settings, false);
Plugin_UI_Suite_Plugin::sync_legacy_options($settings);
Plugin_UI_Suite_Plugin::register_custom_ui_shortcodes();

$original = do_shortcode('[stats]');
$check(!$enabled($original, 'show-titles') && !$enabled($original, 'show-subtitles') && $enabled($original, 'transparent')
  && $has($original, 'Together, we make a difference') && $has($original, 'class="paw-bg"'),
  'Unmodified Statistics embed respects global controls and existing decorative paws');
$title_only = do_shortcode('[stats show_title="1"]');
$check($has($title_only, 'Together, we make a difference') && !$has($title_only, '<h2')
  && $has($title_only, 'aria-label="Our Rescue Impact"') && $has($title_only, 'aria-describedby='),
  'Per-widget title toggle is independent from the main heading and preserves the landmark name');
$heading_only = do_shortcode('[test_rescue_impact show_heading="on" show_subheading="true" show_background="yes"]');
$check(!$has($heading_only, 'Together, we make a difference') && $has($heading_only, '<h2')
  && $has($heading_only, 'aria-labelledby=') && $enabled($heading_only, 'show-subtitles')
  && !$enabled($heading_only, 'transparent'), 'Configured shortcode alias accepts the independent widget overrides');
$block = do_blocks('<!-- wp:asm-suite/statistics {"show_title":false,"show_heading":false,"show_subheading":false,"show_background":false} /-->');
$check(!$has($block, 'Together, we make a difference') && !$has($block, '<h2') && !$has($block, 'plugin-subheading')
  && $enabled($block, 'transparent') && !$has($block, 'class="paw-bg"')
  && $has($block, 'aria-label="Impact statistics year"') && $has($block, 'data-plugin-grid')
  && $has($block, 'role="status"'), 'Actual Statistics block removes decorative elements without removing functional content');
$unrelated = WP_Block_Type_Registry::get_instance()->get_registered('asm-suite/adoptables');
$check(!isset($unrelated->attributes['show_heading']), 'Visibility controls are not exposed on unrelated block types');

wp_set_current_user(1);
$old = Plugin_UI_Suite_Plugin::get_settings();
$_GET['subtab'] = 'design';
$tab = new ReflectionMethod('Plugin_UI_Suite_Plugin', 'render_stats_tab');
$tab->setAccessible(true);
ob_start();
$tab->invoke(null, $old['stats'], $old['global']);
$admin = ob_get_clean();
foreach (['title','heading','subheading','background'] as $part) {
  $check($has($admin, 'name="suite[stats]['.$part.'_visibility]"'), 'Statistics Design exposes '.$part.' visibility');
}

$change = ['title_visibility'=>'hide','heading_visibility'=>'show','subheading_visibility'=>'show','background_visibility'=>'hide'];
add_filter('wp_redirect', '__return_false');
register_shutdown_function(static function () use ($old, $change, $check, $has, $enabled) {
  $new = Plugin_UI_Suite_Plugin::get_settings();
  foreach ($change as $key => $value) $check($new['stats'][$key] === $value, 'WordPress admin save persists '.$key);
  $check($new['global'] === $old['global'] && $new['adoptables'] === $old['adoptables'] && $new['adopted'] === $old['adopted']
    && $new['featured'] === $old['featured'], 'Statistics settings do not modify global, Adoptables, Adopted or Featured settings');
  $default = do_shortcode('[stats]');
  $check(!$has($default, 'Together, we make a difference') && $has($default, '<h2')
    && $enabled($default, 'show-subtitles') && $enabled($default, 'transparent') && !$has($default, 'class="paw-bg"'),
    'Saved Statistics settings are used by an unmodified embed');
  $pair = do_shortcode('[stats show_title="1" show_heading="0" show_subheading="invalid" show_background="1"][stats]');
  $check(substr_count($pair, 'Together, we make a difference') === 1 && substr_count($pair, '<h2') === 1
    && substr_count($pair, 'data-rps-transparent="false"') === 1
    && substr_count($pair, 'data-rps-transparent="true"') === 1
    && substr_count($pair, 'plugin-subheading') >= 2, 'One embed can override saved defaults without affecting another; invalid overrides inherit');
});
$_POST=['active_tab'=>'stats','active_subtab'=>'design','suite'=>['stats'=>$change],'_wpnonce'=>wp_create_nonce('plugin_ui_suite_save')];
$_REQUEST=$_POST;
Plugin_UI_Suite_Plugin::handle_save();
