<?php
/** Standalone regression harness: mock WordPress dependencies without a live site. */
define('ABSPATH', __DIR__);
define('PLUGIN_SUITE_SCHEMA_VERSION', '1.2.2');
define('PLUGIN_SUITE_VERSION', '15.3.0');
define('PLUGIN_SUITE_URL', 'https://fixture.test/plugin/');
function get_option($key, $fallback = false) {
  if ($key === Plugin_UI_Suite_Plugin::OPT_KEY) return $GLOBALS['fixture_options'] ?? [];
  return $fallback;
}
function wp_enqueue_style(...$args) {}
function wp_enqueue_script(...$args) {}
function wp_add_inline_style(...$args) {}
function wp_unique_id($prefix) { static $i=0; return $prefix.(++$i); }
function wp_create_nonce($action) { return 'mock-nonce'; }
function wp_json_encode($value) { return json_encode($value, JSON_HEX_TAG); }
function sanitize_hex_color($colour) { return preg_match('/^#[a-f\d]{3}(?:[a-f\d]{3})?$/iD', $colour) ? $colour : ''; }
function esc_attr($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return esc_attr($value); }
function esc_url_raw($url) { return $url; }
function rest_url($path) { return 'https://fixture.test/wp-json/'.$path; }
function admin_url($path) { return 'https://fixture.test/wp-admin/'.$path; }
require __DIR__.'/../includes/core/class-plugin.php';
require __DIR__.'/../includes/core/class-seo.php';
function home_url($path = '') { return 'https://fixture.test'.$path; }
function wp_parse_url($url, $part = -1) { return parse_url($url,$part); }

function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function config($markup) {
  preg_match('/data-rps-featured="([^"]+)"/', $markup, $matches);
  return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true);
}
check(Plugin_UI_Suite_Plugin::normalise_featured_ids(' 042, 42; 7 invalid12 0 -3  8') === '42,7,8', 'Manual ID sanitisation');
$GLOBALS['fixture_options'] = ['featured'=>['mode'=>'manual','manual_id'=>'42'], 'global'=>['adoptables_page_url'=>'https://fixture.test/adopt/']];
$legacy = Plugin_UI_Suite_Plugin::render_featured_shortcode();
check(config($legacy)['ids'] === '42', 'Legacy manual ID retained');
check(config($legacy)['count'] === 1, 'Single-animal default retained');
check(config($legacy)['button'] === 'Meet {name}', 'New installations use a named button');
$GLOBALS['fixture_options']['featured']['button_text'] = 'View animal';
check(config(Plugin_UI_Suite_Plugin::render_featured_shortcode())['button'] === 'Meet {name}', 'Previous stock label upgraded');
$GLOBALS['fixture_options']['featured']['button_text'] = 'Read my story';
check(config(Plugin_UI_Suite_Plugin::render_featured_shortcode())['button'] === 'Read my story', 'Custom label preserved');
$GLOBALS['fixture_options']['featured']['button_text'] = 'Get to know {name}';
check(config(Plugin_UI_Suite_Plugin::render_featured_shortcode())['button'] === 'Get to know {name}', 'Custom template preserved');
$GLOBALS['fixture_options']['featured'] = ['mode'=>'newest','count'=>6,'manual_ids'=>'42,7'];
$multi = Plugin_UI_Suite_Plugin::render_featured_shortcode();
$manual = Plugin_UI_Suite_Plugin::render_featured_shortcode(['ids'=>'3,2,99,1']);
check(config($multi)['count'] === 6 && config($multi)['mode'] === 'newest', 'Multiple animal setting');
check(config($manual)['mode'] === 'manual' && config($manual)['ids'] === '3,2,99,1', 'Shortcode override');
check(config(Plugin_UI_Suite_Plugin::render_featured_shortcode(['count'=>'-2']))['count'] === 1, 'Invalid count clamped');
check(config(Plugin_UI_Suite_Plugin::render_featured_shortcode(['count'=>'99']))['count'] === 12, 'Excessive count clamped');
$GLOBALS['fixture_options']['global']['widget_fit_screen'] = 0;
$GLOBALS['fixture_options']['global']['widget_theme'] = 'classic';
check(strpos(Plugin_UI_Suite_Plugin::render_featured_shortcode(), 'data-rps-fit="false"') !== false, 'Fit opt out');
check(strpos(Plugin_UI_Suite_Plugin::render_featured_shortcode(), 'data-rps-theme="classic"') !== false, 'Classic option');
$GLOBALS['fixture_options']['featured']['transparent_background'] = 1;
$GLOBALS['fixture_options']['featured']['hide_header'] = 1;
$transparent = Plugin_UI_Suite_Plugin::render_featured_shortcode();
check(strpos($transparent, 'data-rps-transparent="true"') !== false, 'Per-widget transparent background');
check(strpos($transparent, '<header') === false && strpos($transparent, 'aria-label="Featured animals"') !== false, 'Hidden header retains a named accessible region');
$GLOBALS['fixture_options']['featured']['enabled'] = 0;
check(Plugin_UI_Suite_Plugin::render_featured_shortcode() === '', 'Disabled feature preserved');
if (in_array('--markup', $argv, true)) echo $multi.$manual.$legacy;
else echo "PASS featured shortcode, manual ID migration, count clamping and presentation options\n";
