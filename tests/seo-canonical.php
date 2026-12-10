<?php
/** Standalone canonical, metadata, sitemap and request-cache regressions. */
define('ABSPATH', __DIR__ . '/');
$queries = [];
$reads = 0;
$removed = [];
function get_query_var($key) { global $queries; return $queries[$key] ?? ''; }
function get_option($key, $default = []) { return $default; }
function get_transient($key) {
  global $reads; $reads++;
  return [['ID'=>'901', 'ANIMALID'=>'42', 'ANIMALNAME'=>'Mittens </script><script>alert(1)</script>', 'ANIMALCOMMENTS'=>'A friendly rescue cat.']];
}
function esc_url_raw($url) { return $url; }
function get_posts($args) { return []; }
function wp_parse_url($url, $part = -1) { return parse_url($url,$part); }
function wp_validate_redirect($url, $fallback) { return $url ?: $fallback; }
function untrailingslashit($value) { return rtrim($value,'/'); }
function home_url($path = '') { return 'https://rescue.example' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function rest_url($path) { return 'https://rescue.example/wp-json/' . $path; }
function sanitize_title($value) { return 'mittens'; }
function sanitize_text_field($value) { return strip_tags($value); }
function wp_unslash($value) { return $value; }
function esc_url($value) { return htmlspecialchars($value, ENT_QUOTES); }
function esc_attr($value) { return htmlspecialchars($value, ENT_QUOTES); }
function wp_strip_all_tags($value) { return strip_tags($value); }
function wp_trim_words($value, ...$args) { return $value; }
function remove_action($hook, $callback) { global $removed; $removed[] = $callback; }
function is_singular() { return true; }
function get_queried_object() { global $host_only, $content_override; return (object)['post_content'=>$content_override ?? (!empty($host_only) ? 'Ordinary host article' : '[adoptables][adopted]')]; }
function get_bloginfo($key) { return 'Fixture rescue'; }
function has_shortcode($content, $tag) { return strpos($content, '[' . $tag . ']') !== false; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function get_permalink($post) { return home_url('/adopt/'); }
require dirname(__DIR__) . '/includes/core/class-seo.php';
function ok($condition, $message) { if (!$condition) throw new RuntimeException($message); echo "ok: $message\n"; }
$canonical = 'https://rescue.example/adopt/42/';
$_GET['rps_cat'] = '42';
$_SERVER['REQUEST_URI'] = '/adopt/?cat=42&utm_source=mail';
ok(Plugin_UI_Suite_SEO::filter_canonical('original') === $canonical, 'Modal and tracking variants select the crawlable profile canonical');
$_SERVER['REQUEST_URI'] = '//other.example/adopt/?cat=42';
ok(Plugin_UI_Suite_SEO::filter_canonical('original') === $canonical, 'Request URI cannot change the canonical host');
unset($_GET['rps_cat']);
$queries[Plugin_UI_Suite_SEO::ADOPTABLE_VAR] = '42-old-name';
ok(Plugin_UI_Suite_SEO::filter_canonical('original') === $canonical, 'Old profile slugs canonicalise to the current public profile');
ob_start(); Plugin_UI_Suite_SEO::head_metadata(); $head = ob_get_clean();
ok(substr_count($head, 'rel="canonical"') === 1 && in_array('rel_canonical', $removed, true), 'Exactly one suite canonical replaces the WordPress page canonical');
ok(strpos($head, 'utm_source') === false, 'Tracking parameters are excluded from metadata');
$urls = Plugin_UI_Suite_SEO::sitemap_animals();
ok($urls[0]['url'] === $canonical && !isset($urls[0]['lastmod']), 'Sitemap uses profile URLs without fabricated modification dates');
ok($reads === 2, 'Repeated metadata and sitemap lookups read each animal collection once');
ob_start(); Plugin_UI_Suite_SEO::page_level_schema(); $schema = ob_get_clean();
ok(substr_count($schema, '</script>') === 2 && strpos($schema, '\\u003C') !== false, 'Feed text cannot terminate JSON-LD script elements');
$queries = [];
$_GET = ['adopted'=>'42'];
ok(Plugin_UI_Suite_SEO::filter_canonical('original') === 'https://rescue.example/happy-tails/42/', 'Adopted modal variants use the adoption story URL');
$_GET = ['cat'=>'mittens-script-script-alert-1-script'];
ok(Plugin_UI_Suite_SEO::filter_canonical('original') === $canonical, 'Name-based shared modal links select the same canonical');
$_GET = ['cat'=>'42'];
$host_only = true;
$queries = []; $_GET = ['cat'=>'42'];
ok(Plugin_UI_Suite_SEO::filter_canonical('host-canonical') === 'host-canonical', 'Unrelated host pages keep their own metadata even with WordPress cat parameters');
$host_only = false; $queries[Plugin_UI_Suite_SEO::ADOPTABLE_VAR] = '42-mittens';
define('WPSEO_VERSION', 'test');
ob_start(); Plugin_UI_Suite_SEO::head_metadata(); $head = ob_get_clean();
ok($head === '', 'Active SEO plugins own canonical and social tags without duplicate suite output');
$summary = new ReflectionMethod(Plugin_UI_Suite_SEO::class, 'description_summary');
$summary->setAccessible(true);
$long = $summary->invoke(null, str_repeat('🐾 Rescue cat &amp; friend. ', 1000), 'Fallback', 500);
ok(preg_match_all('/./us', $long) === 500 && substr($long, -3) === '…', 'Article summaries have a Unicode-safe character bound');
$plain = $summary->invoke(null, "&lt;b&gt;Friendly&lt;/b&gt;\n\tcat&nbsp;story", 'Fallback', 160);
ok($plain === 'Friendly cat story', 'Descriptions decode HTML entities and collapse visible whitespace to plain text');
ok($summary->invoke(null, '&lt;p&gt;&nbsp;&lt;/p&gt;', 'An adoption success story.', 500) === 'An adoption success story.', 'Markup-only descriptions have a useful nonempty fallback');
if (!class_exists('Plugin_UI_Suite_Plugin')) {
  class Plugin_UI_Suite_Plugin {
    public static function get_settings() { return []; }
    public static function all_suite_shortcodes() { return ['stats']; }
    public static function get_forms() { return []; }
  }
}
$content_override = '[stats]';
ob_start(); Plugin_UI_Suite_SEO::page_level_schema(); $stats_schema = ob_get_clean();
preg_match('/<script[^>]*>(.*?)<\/script>/s', $stats_schema, $match);
$stats_data = json_decode($match[1] ?? '', true);
ok(($stats_data['@type'] ?? '') === 'NGO' && stripos($stats_schema, 'Dataset') === false, 'Impact widgets do not emit an inapplicable Dataset rich result or Dataset description');

ok(Plugin_UI_Suite_SEO::profile_url(['ID'=>901,'ANIMALID'=>42,'ANIMALNAME'=>'Mittens','CODE'=>'TEST-42'],false) === 'https://rescue.example/adopt/mittens-test-42/', 'Available URL uses name and code');
ok(Plugin_UI_Suite_SEO::profile_url(['ID'=>700,'ANIMALID'=>42,'ANIMALNAME'=>'Mittens','CODE'=>'TEST-42'],true) === 'https://rescue.example/happy-tails/mittens-test-42/', 'Adopted URL uses same name and code, different prefix');
