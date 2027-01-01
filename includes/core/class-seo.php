<?php
if (!defined('ABSPATH')) exit;

/**
 * SEO and public profile layer for Rescue Plugin Suite.
 * Keeps modal-based UIs while exposing crawlable, canonical animal pages.
 */
final class Plugin_UI_Suite_SEO {
  const ADOPTABLE_VAR = 'plugin_animal_slug';
  const ADOPTED_VAR   = 'plugin_adopted_slug';

  public static function init() {
    add_action('init', [__CLASS__, 'rewrite_rules'], 5);
    add_filter('query_vars', [__CLASS__, 'query_vars']);
    add_action('parse_request', [__CLASS__, 'route_pretty_profile']);
    add_filter('redirect_canonical', [__CLASS__, 'preserve_pretty_profile'], 10, 2);
    add_action('template_redirect', [__CLASS__, 'redirect_pretty_profile'], 2);
    add_action('template_redirect', [__CLASS__, 'render_general_application'], 1);
    add_action('template_redirect', [__CLASS__, 'redirect_legacy_modal'], 2);
    add_action('template_redirect', [__CLASS__, 'render_profile_page']);
    add_action('template_redirect', [__CLASS__, 'render_animal_sitemap'], 0);
    add_filter('wpseo_sitemap_index', [__CLASS__, 'seo_sitemap_index']);
    add_filter('rank_math/sitemap/index', [__CLASS__, 'seo_sitemap_index']);
    add_filter('the_content', [__CLASS__, 'profile_content'], 9);
    add_filter('do_shortcode_tag', [__CLASS__, 'listing_fallback'], 10, 2);
    add_action('update_option_plugin_ui_suite_settings_v83', [__CLASS__, 'remember_page_prefixes'], 10, 2);
    add_filter('wpseo_opengraph_url', [__CLASS__, 'filter_canonical']);
    add_filter('rank_math/opengraph/facebook/url', [__CLASS__, 'filter_canonical']);
    add_filter('document_title_parts', [__CLASS__, 'title_parts']);
    add_action('wp_head', [__CLASS__, 'head_metadata'], 2);
    add_filter('robots_txt', [__CLASS__, 'robots_txt'], 10, 2);
    add_action('wp_sitemaps_init', [__CLASS__, 'register_sitemap_provider']);
    add_action('wp_head', [__CLASS__, 'page_level_schema'], 30);
    add_filter('wpseo_canonical', [__CLASS__, 'filter_canonical']);
    add_filter('wpseo_title', [__CLASS__, 'filter_seo_title']);
    add_filter('wpseo_metadesc', [__CLASS__, 'filter_description']);
    add_filter('wpseo_opengraph_title', [__CLASS__, 'filter_seo_title']);
    add_filter('wpseo_opengraph_desc', [__CLASS__, 'filter_description']);
    add_filter('wpseo_opengraph_image', [__CLASS__, 'filter_social_image']);
    add_filter('wpseo_twitter_title', [__CLASS__, 'filter_seo_title']);
    add_filter('wpseo_twitter_description', [__CLASS__, 'filter_description']);
    add_filter('wpseo_twitter_image', [__CLASS__, 'filter_social_image']);
    add_filter('rank_math/frontend/canonical', [__CLASS__, 'filter_canonical']);
    add_filter('rank_math/frontend/title', [__CLASS__, 'filter_seo_title']);
    add_filter('rank_math/frontend/description', [__CLASS__, 'filter_description']);
    add_filter('rank_math/opengraph/facebook/title', [__CLASS__, 'filter_seo_title']);
    add_filter('rank_math/opengraph/facebook/description', [__CLASS__, 'filter_description']);
    add_filter('rank_math/opengraph/facebook/image', [__CLASS__, 'filter_social_image']);
    add_filter('rank_math/opengraph/twitter/title', [__CLASS__, 'filter_seo_title']);
    add_filter('rank_math/opengraph/twitter/description', [__CLASS__, 'filter_description']);
    add_filter('rank_math/opengraph/twitter/image', [__CLASS__, 'filter_social_image']);
  }

  public static function rewrite_rules() {
    add_rewrite_rule('^cats/([^/]+)/?$', 'index.php?' . self::ADOPTABLE_VAR . '=$matches[1]', 'top');
    add_rewrite_rule('^happy-endings/([^/]+)/?$', 'index.php?' . self::ADOPTED_VAR . '=$matches[1]', 'top');
  }

  public static function query_vars($vars) {
    $vars[] = self::ADOPTABLE_VAR;
    $vars[] = self::ADOPTED_VAR;
    return $vars;
  }

  private static $pretty_profile = null;
  private static $pretty_widget_page = false;

  public static function profile_base($adopted = false) {
    return rtrim(self::ui_page_url($adopted) ?: home_url($adopted ? '/happy-tails/' : '/adopt/'), '/') . '/';
  }

  public static function profile_url($animal, $adopted = false) {
    $id = self::animal_id($animal);
    if (!$id) return home_url('/');
    return self::profile_base($adopted) . rawurlencode(self::modal_slug($animal)) . '/';
  }

  public static function current_route_id($adopted = false) {
    $p = self::$pretty_profile;
    return $p && $p['adopted'] === $adopted ? self::animal_id($p['animal']) : '';
  }

  // Resolve the public path before the main query, loading the existing
  // listing page and its normal theme instead of redirecting to query args.
  public static function route_pretty_profile($wp) {
    $request = trim((string)$wp->request, '/');
    $prefixes = self::public_prefixes();
    $slug = null;
    foreach ($prefixes as $prefix) {
      if (preg_match('~^' . ($prefix === '' ? '' : preg_quote($prefix, '~') . '/') . '([^/]+)/?$~', $request, $m)) {
        $slug = rawurldecode($m[1]);
        break;
      }
    }
    if ($slug === null) return;
    $existing = get_page_by_path($request, OBJECT, ['page', 'post']);
    if ($existing && $existing->post_status === 'publish') return;
    $p = self::resolve_public_animal($slug);
    if (!$p) return;
    $p['requested_path'] = $request;
    $p['requested_slug'] = $slug;
    self::$pretty_profile = $p;
    $base = self::ui_page_url($p['adopted']);
    $page_id = self::widget_page_id($base);
    if ($page_id) {
      $wp->query_vars = ['page_id' => $page_id];
      self::$pretty_widget_page = true;
    }
  }

  public static function preserve_pretty_profile($redirect, $requested = '') {
    return self::$pretty_profile ? false : $redirect;
  }

  public static function redirect_pretty_profile() {
    $p = self::$pretty_profile;
    if (!$p) return;
    $canonical = self::profile_url($p['animal'], $p['adopted']);
    nocache_headers();
    if ($p['requested_path'] !== self::relative_path($canonical)) {
      if (wp_safe_redirect($canonical, 302, 'Rescue Plugin Suite')) exit;
    }
  }

  private static function ui_page_url($adopted) {
    $module = $adopted ? 'adopted' : 'adoptables';
    $settings = class_exists('Plugin_UI_Suite_Plugin') ? Plugin_UI_Suite_Plugin::get_settings() : get_option('plugin_ui_suite_settings_v83', []);
    $global = is_array($settings) && isset($settings['global']) && is_array($settings['global']) ? $settings['global'] : [];
    $base = esc_url_raw($global[$adopted ? 'adopted_page_url' : 'adoptables_page_url'] ?? '');
    // A saved path can go stale when a page is renamed. Prefer the explicitly
    // configured published page (even for a builder template), then discover
    // the real widget page rather than creating links under a dead pathname.
    if ($base !== '' && function_exists('url_to_postid')) {
      $configured_id = self::widget_page_id($base);
      if (!$configured_id) $base = '';
    }
    if ($base === '') {
      $tag = $settings['shortcodes'][$module] ?? $module;
      $legacy = $adopted ? 'plugin_adopted_ui' : 'plugin_adoptables_ui';
      $block = 'asm-suite/' . $module;
      foreach (array_unique([$tag, $legacy, $block]) as $search) {
        $pages = get_posts(['post_type'=>'page','post_status'=>'publish','numberposts'=>100,'has_password'=>false,'s'=>$search,'orderby'=>'menu_order ID','order'=>'ASC']);
        foreach ($pages as $page) {
          if (has_shortcode($page->post_content, $tag) || has_shortcode($page->post_content, $legacy) || (function_exists('has_block') && has_block($block, $page->post_content))) {
            $base = get_permalink($page->ID);
            break 2;
          }
        }
      }
    }
    if ($base === '' && function_exists('get_page_by_path')) {
      foreach ($adopted ? ['happy-tails', 'happy-endings'] : ['adopt'] as $path) {
        $page = get_page_by_path($path);
        if ($page && $page->post_status === 'publish' && $page->post_password === '') {
          $base = get_permalink($page);
          break;
        }
      }
    }
    // Only use clean local page URLs under the WordPress home path.
    $path = trim((string)wp_parse_url($base, PHP_URL_PATH), '/');
    if ($base === '' || wp_parse_url($base, PHP_URL_HOST) !== wp_parse_url(home_url('/'), PHP_URL_HOST) || wp_parse_url($base, PHP_URL_QUERY) || wp_parse_url($base, PHP_URL_FRAGMENT)) return '';
    $home_path = trim((string)wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ($home_path !== '' && strpos($path . '/', $home_path . '/') !== 0) return '';
    return $base;
  }

  private static function widget_page_id($url): int {
    if (!$url || wp_parse_url($url, PHP_URL_HOST) !== wp_parse_url(home_url('/'), PHP_URL_HOST)) return 0;
    $id = url_to_postid($url);
    $post = $id ? get_post($id) : null;
    return $post && $post->post_status === 'publish' && $post->post_password === '' ? (int)$post->ID : 0;
  }

  // WP's request path is relative to home_url(), not the domain root.
  private static function relative_path($url) {
    $path = trim((string)wp_parse_url($url, PHP_URL_PATH), '/');
    $home = trim((string)wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    return $home !== '' && strpos($path . '/', $home . '/') === 0 ? trim(substr($path, strlen($home)), '/') : $path;
  }

  private static function public_prefixes() {
    $prefixes = ['adopt', 'happy-tails', 'cats', 'happy-endings'];
    foreach ([false, true] as $status) $prefixes[] = self::relative_path(self::profile_base($status));
    $settings = class_exists('Plugin_UI_Suite_Plugin') ? Plugin_UI_Suite_Plugin::get_settings() : get_option('plugin_ui_suite_settings_v83', []);
    $global = $settings['global'] ?? [];
    $former = array_merge((array)get_option('rps_animal_previous_pages', []), [$global['adoptables_page_url'] ?? '', $global['adopted_page_url'] ?? '']);
    foreach ($former as $url) {
      if ($url && wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(home_url('/'), PHP_URL_HOST)) {
        $prefixes[] = self::relative_path($url);
      }
    }
    $prefixes = array_values(array_unique($prefixes));
    usort($prefixes, function($a, $b) { return strlen($b) - strlen($a); });
    return $prefixes;
  }

  public static function remember_page_prefixes($old, $new) {
    $history = (array)get_option('rps_animal_previous_pages', []);
    foreach (['adoptables_page_url', 'adopted_page_url'] as $key) {
      $url = $old['global'][$key] ?? '';
      if ($url && $url !== ($new['global'][$key] ?? '') && wp_parse_url($url, PHP_URL_HOST) === wp_parse_url(home_url('/'), PHP_URL_HOST)) $history[] = $url;
    }
    update_option('rps_animal_previous_pages', array_values(array_unique($history)), false);
  }

  public static function listing_fallback($output, $tag) {
    $settings = Plugin_UI_Suite_Plugin::get_settings();
    $adopted = in_array($tag, [$settings['shortcodes']['adopted'] ?? 'adopted', 'plugin_adopted_ui'], true);
    $available = in_array($tag, [$settings['shortcodes']['adoptables'] ?? 'adoptables', 'plugin_adoptables_ui', $settings['featured']['shortcode'] ?? 'featured_animal'], true);
    if (!$adopted && !$available) return $output;
    $html = '<noscript><section aria-label="Animal directory"><ul>';
    foreach ($adopted ? self::fetch_adopted() : self::fetch_adoptables() as $animal) {
      $html .= '<li><a href="' . esc_url(self::profile_url($animal, $adopted)) . '">' . esc_html(self::animal_name($animal)) . '</a></li>';
    }
    return $output . $html . '</ul></section></noscript>';
  }

  // Visible HTML is retained even when scripts fail or visitors disable them.
  public static function profile_content($content) {
    if (!self::$pretty_widget_page || !in_the_loop() || !is_main_query()) return $content;
    $p = self::$pretty_profile;
    $a = $p['animal'];
    $name = self::animal_name($a);
    $html = '<article class="rps-public-profile" aria-labelledby="rps-public-profile-title"><h1 id="rps-public-profile-title">' . esc_html($name) . '</h1>';
    $html .= '<p>' . esc_html($p['adopted'] ? 'Adopted' : 'Available for adoption') . '</p>';
    $html .= '<img src="' . esc_url(self::image_url($a)) . '" alt="' . esc_attr($name) . '" width="480" height="480" style="max-width:100%;height:auto" />';
    $html .= '<dl>';
    foreach (['Shelter code'=>self::shelter_code($a), 'Age'=>self::pick($a, ['ANIMALAGE','AnimalAge']), 'Sex'=>self::pick($a, ['SEXNAME','SexName']), 'Breed'=>self::pick($a, ['BREEDNAME','BreedName','BREEDNAME1'])] as $label=>$value) {
      if ($value !== '') $html .= '<dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd>';
    }
    $html .= '</dl>' . wpautop(esc_html(self::description($a))) . '</article>';
    $module = $p['adopted'] ? 'adopted' : 'adoptables';
    $options = Plugin_UI_Suite_Plugin::get_settings()[$module] ?? [];
    $modals_enabled = (bool)($options['enable_modals'] ?? $options['enable_adoptables_modals'] ?? true);
    // With a modal, never insert a duplicate profile above the gallery in a
    // script-enabled browser. Keep the crawlable and no-script alternative.
    return ($modals_enabled ? '<noscript>' . $html . '</noscript>' : $html) . $content;
  }

  private static function ui_modal_url($animal, $adopted = false) {
    return self::profile_url($animal, $adopted);
  }

  private static function animal_id($a) {
    if (!is_array($a)) return '';
    $raw = $a['ANIMALID'] ?? $a['AnimalID'] ?? $a['animalid'] ?? $a['ID'] ?? $a['Id'] ?? '';
    return preg_replace('/\D+/', '', (string)$raw);
  }

  private static function animal_name($a) {
    if (!is_array($a)) return 'Cat';
    $name = trim((string)($a['ANIMALNAME'] ?? $a['AnimalName'] ?? $a['NAME'] ?? 'Cat'));
    return $name !== '' ? $name : 'Cat';
  }

  private static function shelter_code($a) {
    if (!is_array($a)) return '';
    return self::pick($a, ['CODE','SHELTERCODE','ShelterCode','sheltercode'], '');
  }

  private static function slug_part($value) {
    $value = strtolower((string)$value);
    $value = str_replace('&', ' and ', $value);
    $value = preg_replace('/[^a-z0-9]+/', '-', $value);
    $value = trim((string)$value, '-');
    return preg_replace('/-{2,}/', '-', $value);
  }

  private static function modal_slug($animal) {
    $name = self::slug_part(self::animal_name($animal)) ?: 'cat';
    $code = self::slug_part(self::shelter_code($animal));
    $slug = trim(implode('-', array_filter([$name, $code])), '-');
    return $code !== '' && $slug !== '' ? $slug : self::animal_id($animal);
  }

  private static function pick($a, $keys, $fallback = '') {
    foreach ($keys as $key) {
      if (isset($a[$key]) && trim((string)$a[$key]) !== '') return trim((string)$a[$key]);
    }
    return $fallback;
  }

  private static function description($a) {
    return self::pick($a, ['ANIMALCOMMENTS','WEBSITEMEDIANOTES','DESCRIPTION','ANIMALDESCRIPTION','AnimalComments','WebsiteMediaNotes'], '');
  }

  /** Keep summaries plain, nonempty and bounded; full animal stories remain visible. */
  private static function description_summary($value, $fallback, $limit = 500) {
    $plain = wp_strip_all_tags(html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $plain = trim((string)preg_replace('/[\p{Z}\s]+/u', ' ', $plain));
    if ($plain === '') $plain = $fallback;
    // A Unicode-aware match avoids splitting a UTF-8 character without requiring mbstring.
    if (preg_match('/^.{0,' . ((int)$limit - 1) . '}/us', $plain, $match) && strlen($match[0]) < strlen($plain)) {
      return rtrim($match[0]) . '…';
    }
    return $plain;
  }

  private static function image_url($a, $seq = 1) {
    $id = self::animal_id($a);
    return $id ? add_query_arg(['animalid'=>$id, 'seq'=>(int)$seq], rest_url('plugin/v1/animal-image')) : '';
  }

  private static function cache_bypass() {
    if (function_exists('plugin_suite_cache_bypass')) return plugin_suite_cache_bypass();
    $settings = get_option('plugin_ui_suite_settings_v83', []);
    return is_array($settings) && !empty($settings['global']['bypass_plugin_cache']);
  }

  private static function cache_get($key) {
    if (self::cache_bypass()) return false;
    return get_transient($key);
  }

  private static function cache_set($key, $value, $ttl) {
    if (self::cache_bypass()) return;
    set_transient($key, $value, (int)$ttl);
  }

  private static function fetch_custom_api_items($endpoint_key, $preferred_key, $normalizer, $query = []) {
    if (!function_exists('plugin_custom_api_config') || !function_exists('plugin_custom_api_request') || !function_exists('plugin_custom_api_extract_items')) return [];
    $cfg = plugin_custom_api_config();
    $url = $cfg[$endpoint_key] ?? '';
    if (!$url) return [];
    if (!empty($cfg['api_key'])) $query['api_key'] = $cfg['api_key'];
    $res = plugin_custom_api_request($url, $query);
    if (is_wp_error($res)) return [];
    $data = json_decode(wp_remote_retrieve_body($res), true);
    if (!is_array($data)) return [];
    $items = plugin_custom_api_extract_items($data, $preferred_key);
    $items = array_values(array_filter($items, 'is_array'));
    return function_exists($normalizer) ? array_values(array_map($normalizer, $items)) : $items;
  }

  private static function fetch_adoptables() {
    // Keep repeated title, canonical, social and schema hooks to one lookup per request.
    static $animals = null;
    if ($animals === null) $animals = self::load_adoptables();
    return $animals;
  }

  private static function load_adoptables() {
    $cache = self::cache_get('asm_suite_seo_adoptables_v1');
    if (class_exists('WP_REST_Request') && function_exists('rest_do_request')) {
      $data = self::public_gallery_items('/plugin/v1/adoptables');
      if ($data !== null) return $data;
    }
    if (is_array($cache)) return $cache;
    $source = function_exists('plugin_suite_data_source') ? plugin_suite_data_source() : 'asm';
    if ($source === 'custom_api') {
      $data = self::fetch_custom_api_items('adoptables_url', 'adoptables', 'plugin_custom_api_normalize_adoptable');
      self::cache_set('asm_suite_seo_adoptables_v1', $data, 300);
      return $data;
    }
    if ($source !== 'asm') return [];
    if (!function_exists('plugin_asm_http_get')) return [];
    $res = plugin_asm_http_get([
      'method' => 'json_adoptable_animals',
      'username' => function_exists('plugin_asm_user') ? plugin_asm_user() : '',
      'password' => function_exists('plugin_asm_pass') ? plugin_asm_pass() : '',
    ]);
    if (is_wp_error($res)) return [];
    $data = json_decode(wp_remote_retrieve_body($res), true);
    if (!is_array($data)) return [];
    self::cache_set('asm_suite_seo_adoptables_v1', $data, 300);
    return $data;
  }

  private static function fetch_adopted() {
    // Keep repeated title, canonical, social and schema hooks to one lookup per request.
    static $animals = null;
    if ($animals === null) $animals = self::load_adopted();
    return $animals;
  }

  private static function load_adopted() {
    $cache = self::cache_get('asm_suite_seo_adopted_v1');
    if (class_exists('WP_REST_Request') && function_exists('rest_do_request')) {
      $data = self::public_gallery_items('/plugin/v1/adoptions', ['years'=>20]);
      if ($data !== null) return $data;
    }
    if (is_array($cache)) return $cache;
    $source = function_exists('plugin_suite_data_source') ? plugin_suite_data_source() : 'asm';
    if ($source === 'custom_api') {
      $data = self::fetch_custom_api_items('adoptions_url', 'adoptions', 'plugin_custom_api_normalize_adoption', ['years' => 10]);
      self::cache_set('asm_suite_seo_adopted_v1', $data, 900);
      return $data;
    }
    if ($source !== 'asm') return [];
    if (!function_exists('plugin_asm_http_get')) return [];
    $to = current_time('timestamp');
    $from = strtotime('-10 years', $to);
    $res = plugin_asm_http_get([
      'method' => 'json_adopted_animals',
      'username' => function_exists('plugin_asm_user') ? plugin_asm_user() : '',
      'password' => function_exists('plugin_asm_pass') ? plugin_asm_pass() : '',
      'fromdate' => date('d/m/Y', $from),
      'todate' => date('d/m/Y', $to),
    ]);
    if (is_wp_error($res)) return [];
    $data = json_decode(wp_remote_retrieve_body($res), true);
    if (!is_array($data)) return [];
    self::cache_set('asm_suite_seo_adopted_v1', $data, 900);
    return $data;
  }

  private static function public_gallery_items(string $route, array $query = []): ?array {
    $request = new WP_REST_Request('GET', $route);
    $request->set_query_params($query);
    $response = rest_do_request($request);
    $data = $response->get_data();
    return $response->get_status() === 200 && is_array($data) && array_values($data) === $data ? $data : null;
  }

  private static function resolve_public_animal($raw) {
    $wanted = self::slug_part($raw);
    if ($wanted === '') return null;
    $records = [];
    foreach ([false,true] as $status) {
      foreach ($status ? self::fetch_adopted() : self::fetch_adoptables() as $animal) {
        $id = self::animal_id($animal);
        if ($id !== '' && !isset($records[$id])) $records[$id] = ['animal'=>$animal,'adopted'=>$status];
      }
    }
    // Canonical slug first, then a unique stable shelter-code suffix (for
    // renamed animals), and finally legacy numerical IDs.
    $exact = [];
    foreach ($records as $id=>$p) {
      if ($wanted === self::modal_slug($p['animal'])) $exact[$id] = $p;
    }
    if (count($exact) === 1) return reset($exact);
    if (count($exact) > 1) return null;
    // Legacy numeric IDs must not be mistaken for a different animal's numeric code.
    if (preg_match('/^(\d+)(?:-|$)/', $wanted, $m) && isset($records[$m[1]])) return $records[$m[1]];
    $matches = [];
    foreach ($records as $id=>$p) {
      $code = self::slug_part(self::shelter_code($p['animal']));
      if ($code !== '' && ($wanted === $code || substr($wanted, -strlen($code)-1) === '-' . $code)) $matches[$id] = $p;
    }
    if (count($matches) === 1) return reset($matches);
    if (count($matches) > 1) return null;
    // Older name-only links remain resolvable only where unambiguous.
    $names = [];
    foreach ($records as $id=>$p) {
      if ($wanted === self::slug_part(self::animal_name($p['animal']))) $names[$id] = $p;
    }
    return count($names) === 1 ? reset($names) : null;
  }

  private static function requested_profile() {
    if (self::$pretty_profile) return self::$pretty_profile;
    $adoptable = get_query_var(self::ADOPTABLE_VAR);
    $adopted = get_query_var(self::ADOPTED_VAR);
    if (!$adoptable && !$adopted) return null;
    return self::resolve_public_animal($adopted ?: $adoptable) ?: ['animal'=>null,'adopted'=>(bool)$adopted];
  }

  private static function requested_modal_profile($allow_other_status = false) {
    $cat_value = $_GET['rps_cat'] ?? $_GET['cat'] ?? '';
    $cat = is_string($cat_value) ? sanitize_text_field(wp_unslash($cat_value)) : '';
    $adopted = isset($_GET['adopted']) && is_string($_GET['adopted']) ? sanitize_text_field(wp_unslash($_GET['adopted'])) : '';
    if ($cat === '' && $adopted === '') return null;
    $is_adopted = $adopted !== '';
    // WordPress itself uses ?cat= for category queries. Only suite display pages
    // may turn a query parameter into animal metadata.
    if (!is_singular()) return null;
    $post = get_queried_object();
    $content = $post && isset($post->post_content) ? $post->post_content : '';
    $settings = class_exists('Plugin_UI_Suite_Plugin') ? Plugin_UI_Suite_Plugin::get_settings() : [];
    $tag = $settings['shortcodes'][$is_adopted ? 'adopted' : 'adoptables'] ?? ($is_adopted ? 'adopted' : 'adoptables');
    $legacy = $is_adopted ? 'plugin_adopted_ui' : 'plugin_adoptables_ui';
    $block = $is_adopted ? 'asm-suite/adopted' : 'asm-suite/adoptables';
    $page_url = self::ui_page_url($is_adopted);
    $current_url = get_permalink($post);
    $configured_page = $page_url !== '' && $current_url && untrailingslashit(strtok($page_url, '?')) === untrailingslashit(strtok($current_url, '?'));
    if (!$configured_page && !has_shortcode($content, $tag) && !has_shortcode($content, $legacy) && !(function_exists('has_block') && has_block($block, $content))) return null;
    $wanted_raw = $is_adopted ? $adopted : $cat;
    $wanted = self::slug_part($wanted_raw);
    if ($wanted === '') return null;
    if ($allow_other_status) {
      $profile = self::resolve_public_animal($wanted);
      if ($profile) return array_merge($profile, ['modal'=>true,'requested_adopted'=>$is_adopted]);
      return null;
    }
    $matches = [];
    foreach ($is_adopted ? self::fetch_adopted() : self::fetch_adoptables() as $animal) {
      $id = self::animal_id($animal);
      $slug = self::modal_slug($animal);
      $code = self::slug_part(self::shelter_code($animal));
      if ($id !== '' && ($wanted === $id || $wanted === $slug || strpos($wanted, $id . '-') === 0 ||
          $wanted === self::slug_part(self::animal_name($animal)) ||
          ($code !== '' && substr($wanted, -strlen($code)-1) === '-' . $code))) {
        $matches[$id] = ['animal'=>$animal, 'adopted'=>$is_adopted, 'modal'=>true, 'requested_adopted'=>$is_adopted];
      }
    }
    if (count($matches) === 1) return reset($matches);
    return null;
  }

  public static function redirect_legacy_modal() {
    $profile = self::requested_modal_profile(true);
    if (!$profile) {
      // rps_cat is owned by the suite, unlike WordPress's cat parameter.
      $raw = $_GET['rps_cat'] ?? '';
      if (is_string($raw) && $raw !== '') $profile = self::resolve_public_animal($raw);
    }
    if (!$profile) {
      // WP may interpret legacy ?cat= as a taxonomy query before is_singular().
      // Recover it only on a known suite listing path, never on a category archive.
      global $wp;
      $path = trim((string)($wp->request ?? ''), '/');
      $raw = $_GET['adopted'] ?? $_GET['cat'] ?? '';
      if ($path !== '' && is_string($raw) && $raw !== '' && in_array($path, self::public_prefixes(), true)) {
        $profile = self::resolve_public_animal(wp_unslash($raw));
      }
    }
    if (!$profile) return;
    $destination = self::ui_modal_url($profile['animal'], $profile['adopted']);
    nocache_headers();
    if (wp_safe_redirect($destination, 302, 'Rescue Plugin Suite')) exit;
  }

  private static function current_profile() {
    $profile = self::requested_profile();
    if ($profile && !empty($profile['animal'])) {
      $profile['modal'] = self::$pretty_widget_page;
      return $profile;
    }
    $modal = self::requested_modal_profile();
    return ($modal && !empty($modal['animal'])) ? $modal : null;
  }

  private static function preview_title($profile) {
    $name = self::animal_name($profile['animal']);
    $code = self::shelter_code($profile['animal']);
    return $code !== '' ? $name . ' - ' . $code : $name;
  }

  private static function preview_description($profile) {
    $a = $profile['animal'];
    $name = self::animal_name($a);
    $breed = self::pick($a, ['BREEDNAME','BreedName','BREEDNAME1','BreedName1'], 'cat');
    $desc = self::description($a);
    $fallback = !empty($profile['adopted']) ? "Read {$name}'s adoption success story." : "Meet {$name}, a {$breed} currently available for adoption.";
    return self::description_summary($desc, $fallback, 160);
  }

  private static function preview_url($profile) {
    // Index the actual destination, not a temporary redirect URL.
    return self::ui_modal_url($profile['animal'], !empty($profile['adopted']));
  }

  public static function title_parts($parts) {
    $profile = self::current_profile();
    if (!$profile || empty($profile['animal'])) return $parts;
    $parts['title'] = self::preview_title($profile);
    return $parts;
  }

  public static function filter_canonical($value) {
    $profile = self::current_profile();
    return ($profile && !empty($profile['animal'])) ? self::preview_url($profile) : $value;
  }

  public static function filter_seo_title($value) {
    $profile = self::current_profile();
    return ($profile && !empty($profile['animal'])) ? self::preview_title($profile) : $value;
  }

  public static function filter_description($value) {
    $profile = self::current_profile();
    if (!$profile || empty($profile['animal'])) return $value;
    return self::preview_description($profile);
  }

  public static function filter_social_image($value) {
    $profile = self::current_profile();
    if (!$profile || empty($profile['animal'])) return $value;
    $image = self::image_url($profile['animal']);
    return $image ?: $value;
  }

  public static function head_metadata() {
    $profile = self::current_profile();
    if (!$profile || empty($profile['animal'])) return;
    $a = $profile['animal'];
    $title = self::preview_title($profile);
    $desc = self::preview_description($profile);
    $url = self::preview_url($profile);
    $image = self::image_url($a);
    // Rank Math can be active while its fresh-install registration gate disables
    // all frontend output. Keep our metadata until its frontend is enabled.
    $rank_math_active = defined('RANK_MATH_VERSION') &&
      !(class_exists('\\RankMath\\Helper') && \RankMath\Helper::is_invalid_registration());
    $seo_plugin_active = defined('WPSEO_VERSION') || $rank_math_active;
    // Core must not output the listing canonical even with an SEO plugin active.
    remove_action('wp_head', 'rel_canonical');
    if (!$seo_plugin_active) {
      echo "\n" . '<link rel="canonical" href="' . esc_url($url) . '">' . "\n";
      echo '<meta name="description" content="' . esc_attr($desc) . '">' . "\n";
    }
    // Yoast and Rank Math receive the values through the filters registered above.
    if ($seo_plugin_active) return;
    echo '<meta property="og:type" content="article">' . "\n";
    echo '<meta property="og:title" content="' . esc_attr($title) . '">' . "\n";
    echo '<meta property="og:description" content="' . esc_attr($desc) . '">' . "\n";
    echo '<meta property="og:url" content="' . esc_url($url) . '">' . "\n";
    if ($image) echo '<meta property="og:image" content="' . esc_url($image) . '">' . "\n";
    echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
    echo '<meta name="twitter:title" content="' . esc_attr($title) . '">' . "\n";
    echo '<meta name="twitter:description" content="' . esc_attr($desc) . '">' . "\n";
    if ($image) echo '<meta name="twitter:image" content="' . esc_url($image) . '">' . "\n";
  }

  private static $general_application = false;

  public static function is_general_application() {
    return self::$general_application;
  }

  public static function general_application_url() {
    return home_url('/apply-to-adopt/');
  }

  public static function render_general_application() {
    global $wp, $wp_query;
    $legacy = isset($_GET['rps_general_application']) && $_GET['rps_general_application'] === '1';
    $path = trim((string)($wp->request ?? ''), '/');
    $route = $path === 'apply-to-adopt';
    if ($path === 'adoption-form' && is_404()) {
      if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true)) $legacy = true;
      else $route = true; // Preserve existing form submissions.
    }
    if (!$legacy && !$route) return;
    $settings = Plugin_UI_Suite_Plugin::get_settings();
    $options = $settings['adoptables'] ?? [];
    $configured = trim((string)($options['apply_form_shortcode'] ?? ''));
    if (empty($options['enable_general_apply']) || $configured === '') return;
    // Let a real published page with this slug take precedence. For a virtual
    // page use the parsed WordPress request, including existing rewrite tables.
    if ($legacy && !$route && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true)) {
      nocache_headers();
      wp_safe_redirect(self::general_application_url(), 302, 'Rescue Plugin Suite');
      exit;
    }
    if (!$route || !is_404()) return;
    self::$general_application = true;
    $wp_query->is_404 = false;
    add_filter('pre_get_document_title', function() { return 'Adoption form | ' . get_bloginfo('name'); });
    $shortcode = $configured[0] === '[' ? $configured : '[' . $configured . ']';
    Plugin_UI_Suite_Plugin::enqueue_widget_experience_assets();
    $form = do_shortcode($shortcode);
    if (trim($form) === '' || $form === $shortcode) $form = '<p>The adoption form is temporarily unavailable. Please contact the rescue.</p>';
    status_header(200);
    nocache_headers();
    add_filter('wp_robots', function($robots) { $robots['noindex'] = true; return $robots; });
    get_header();
    $brand = Plugin_UI_Suite_Plugin::get_adoptables_render_options()['brand_color'] ?? '#401268';
    $brand = sanitize_hex_color($brand) ?: '#401268';
    $theme = ($settings['global']['widget_theme'] ?? '') === 'classic' ? 'classic' : 'editorial';
    echo '<main id="rps-general-application" data-rps-theme="' . esc_attr($theme) . '" style="--asm-brand:' . esc_attr($brand) . ';--rps-banner-ink:' . esc_attr(Plugin_UI_Suite_Plugin::contrast_ink($brand)) . ';">';
    echo '<header class="rps-general-form-heading"><h1>Adoption form</h1><p>You do not need to have chosen a particular animal before applying.</p></header>';
    echo $form; // Output from the administrator-configured shortcode.
    echo '</main>';
    get_footer();
    exit;
  }

  public static function render_profile_page() {
    $profile = self::requested_profile();
    if (!$profile) return;
    if (empty($profile['animal'])) {
      global $wp_query;
      $wp_query->set_404(); status_header(404); nocache_headers();
      return;
    }
    $a = $profile['animal'];
    $adopted = $profile['adopted'];
    if (self::$pretty_widget_page) return;
    if (!self::$pretty_profile) {
      nocache_headers();
      if (wp_safe_redirect(self::profile_url($a, $adopted), 302, 'Rescue Plugin Suite')) exit;
    }
    $name = self::animal_name($a);
    $age = self::pick($a, ['ANIMALAGE','AnimalAge']);
    $sex = self::pick($a, ['SEXNAME','SexName','SEX']);
    $breed = self::pick($a, ['BREEDNAME','BreedName','BREEDNAME1','BreedName1']);
    $code = self::pick($a, ['CODE','SHELTERCODE','ShelterCode']);
    $desc = self::description($a);
    $image = self::image_url($a);
    $canonical = self::profile_url($a, $adopted);
    $schema = [
      '@context'=>'https://schema.org', '@type'=>'Article',
      'headline'=>$adopted ? $name . ' adoption success story' : $name . ' available for adoption',
      'description'=>self::description_summary($desc, $adopted ? 'An adoption success story.' : 'A cat available for adoption.'),
      'mainEntityOfPage'=>$canonical,
      'image'=>$image ? [$image] : [],
      'about'=>[
        '@type'=>'Thing', 'name'=>$name, 'additionalType'=>'https://schema.org/Animal',
        'additionalProperty'=>array_values(array_filter([
          $breed ? ['@type'=>'PropertyValue','name'=>'Breed','value'=>$breed] : null,
          $age ? ['@type'=>'PropertyValue','name'=>'Age','value'=>$age] : null,
          $sex ? ['@type'=>'PropertyValue','name'=>'Sex','value'=>$sex] : null,
        ])),
      ],
    ];
    global $wp_query;
    if ($wp_query) $wp_query->is_404 = false;
    status_header(200);
    get_header();
    ?>
    <main data-rps-ui id="primary" class="site-main asm-animal-profile" style="max-width:1040px;margin:0 auto;padding:32px 20px;">
      <article>
        <nav aria-label="Breadcrumb" style="margin-bottom:18px;"><a href="<?php echo esc_url(home_url('/')); ?>">Home</a> <span aria-hidden="true">›</span> <span><?php echo esc_html($adopted ? 'Happy endings' : 'Cats for adoption'); ?></span></nav>
        <div class="rps-profile-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr));gap:32px;align-items:start;">
          <div><?php if ($image): ?><img src="<?php echo esc_url($image); ?>" alt="<?php echo esc_attr($name . ($breed ? ', ' . $breed : '') . ($adopted ? ', adopted cat' : ', cat available for adoption')); ?>" width="900" height="900" style="width:100%;height:auto;aspect-ratio:1/1;object-fit:cover;border-radius:24px;" fetchpriority="high"><?php endif; ?></div>
          <div>
            <h1><?php echo esc_html($name); ?></h1>
            <p><strong><?php echo esc_html($adopted ? 'Adoption success story' : 'Available for adoption'); ?></strong></p>
            <dl style="display:grid;grid-template-columns:max-content 1fr;gap:8px 18px;">
              <?php if ($breed): ?><dt><strong>Breed</strong></dt><dd><?php echo esc_html($breed); ?></dd><?php endif; ?>
              <?php if ($age): ?><dt><strong>Age</strong></dt><dd><?php echo esc_html($age); ?></dd><?php endif; ?>
              <?php if ($sex): ?><dt><strong>Sex</strong></dt><dd><?php echo esc_html($sex); ?></dd><?php endif; ?>
              <?php if ($code): ?><dt><strong>Shelter code</strong></dt><dd><?php echo esc_html($code); ?></dd><?php endif; ?>
            </dl>
            <?php if ($desc): ?><div style="margin-top:24px;line-height:1.7;"><?php echo wpautop(esc_html($desc)); ?></div><?php endif; ?>
            <?php if (!$adopted): ?><p style="margin-top:24px;"><a href="<?php echo esc_url(self::profile_base(false)); ?>" class="button">Apply to adopt <?php echo esc_html($name); ?></a></p><?php endif; ?>
          </div>
        </div>
      </article>
      <script type="application/ld+json"><?php echo wp_json_encode($schema, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?></script>
    </main>
    <?php
    get_footer();
    exit;
  }

  public static function page_level_schema() {
    $profile = self::current_profile();
    if ($profile && !empty($profile['animal']) && self::$pretty_widget_page) {
      $schema = ['@context'=>'https://schema.org', '@type'=>'Article', 'headline'=>self::preview_title($profile), 'description'=>self::preview_description($profile), 'mainEntityOfPage'=>self::preview_url($profile), 'image'=>self::image_url($profile['animal']), 'about'=>['@type'=>'Thing','name'=>self::animal_name($profile['animal'])]];
      echo '<script type="application/ld+json">' . wp_json_encode($schema, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) . '</script>';
      return;
    }
    if (!is_singular()) return;
    $post = get_queried_object();
    if (!$post || empty($post->post_content)) return;
    $settings = class_exists('Plugin_UI_Suite_Plugin') ? Plugin_UI_Suite_Plugin::get_settings() : [];
    $content = (string)$post->post_content;
    $schemas = [];
    $adoptables_tag = $settings['shortcodes']['adoptables'] ?? 'adoptables';
    $adopted_tag = $settings['shortcodes']['adopted'] ?? 'adopted';
    $quiz_tag = $settings['quiz']['quiz_shortcode'] ?? 'adoption_match_quiz';
    if (has_shortcode($content, $adoptables_tag) || has_shortcode($content, 'plugin_adoptables_ui')) {
      $items = [];
      foreach (array_slice(self::fetch_adoptables(), 0, 50) as $i=>$a) {
        $items[] = ['@type'=>'ListItem','position'=>$i+1,'url'=>self::profile_url($a,false),'name'=>self::animal_name($a)];
      }
      $schemas[] = ['@context'=>'https://schema.org','@type'=>'ItemList','name'=>'Cats available for adoption','itemListElement'=>$items];
    }
    if (has_shortcode($content, $adopted_tag) || has_shortcode($content, 'plugin_adopted_ui')) {
      $items = [];
      foreach (array_slice(self::fetch_adopted(), 0, 50) as $i=>$a) {
        $items[] = ['@type'=>'ListItem','position'=>$i+1,'url'=>self::profile_url($a,true),'name'=>self::animal_name($a)];
      }
      $schemas[] = ['@context'=>'https://schema.org','@type'=>'ItemList','name'=>'Adoption success stories','itemListElement'=>$items];
    }
    if (has_shortcode($content, $quiz_tag)) {
      $schemas[] = ['@context'=>'https://schema.org','@type'=>'WebApplication','name'=>'Cat adoption match quiz','applicationCategory'=>'LifestyleApplication','operatingSystem'=>'Web','url'=>get_permalink($post)];
    }
    $suite_tags = [];
    if (class_exists('Plugin_UI_Suite_Plugin')) $suite_tags = Plugin_UI_Suite_Plugin::all_suite_shortcodes();
    $has_suite = false;
    foreach ($suite_tags as $tag) { if ($tag && has_shortcode($content, $tag)) { $has_suite = true; break; } }
    if ($has_suite) {
      $schemas[] = [
        '@context'=>'https://schema.org', '@type'=>'NGO', 'name'=>get_bloginfo('name') ?: 'Animal rescue',
        'url'=>home_url('/'),
        'knowsAbout'=>['Cat rescue','Cat adoption','Cat fostering','Animal welfare']
      ];
    }
    $form_tags = class_exists('Plugin_UI_Suite_Plugin') ? array_keys(Plugin_UI_Suite_Plugin::get_forms()) : [];
    foreach ($form_tags as $tag) {
      if ($tag && has_shortcode($content, $tag)) {
        $schemas[] = ['@context'=>'https://schema.org','@type'=>'ContactPage','name'=>get_the_title($post),'url'=>get_permalink($post)];
        break;
      }
    }
    foreach ($schemas as $schema) {
      echo "\n<script type=\"application/ld+json\">" . wp_json_encode($schema, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) . "</script>\n";
    }
  }

  public static function seo_sitemap_index($xml) {
    // SEO plugins can disable WP core sitemaps; provide real URL sets for them.
    $pages = (int)ceil(count(self::sitemap_animals()) / 2000);
    for ($page = 1; $page <= $pages; $page++) {
      $xml .= '<sitemap><loc>' . esc_url(home_url('/rps-animals-sitemap-' . $page . '.xml')) . '</loc></sitemap>';
    }
    return $xml;
  }

  public static function render_animal_sitemap() {
    global $wp;
    if (!preg_match('/^rps-animals-sitemap(?:-([1-9][0-9]*))?\.xml$/', (string)$wp->request, $match)) return;
    if (!(int)get_option('blog_public')) return;
    $animals = self::sitemap_animals();
    $page = isset($match[1]) ? (int)$match[1] : 0;
    $pages = (int)ceil(count($animals) / 2000);
    if ($page > $pages) { status_header(404); exit; }
    status_header(200);
    header('Content-Type: application/xml; charset=UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    if (!$page) {
      echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . self::seo_sitemap_index('') . '</sitemapindex>';
    } else {
      echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
      foreach (array_slice($animals, ($page - 1) * 2000, 2000) as $item) echo '<url><loc>' . esc_url($item['url']) . '</loc></url>';
      echo '</urlset>';
    }
    exit;
  }

  public static function robots_txt($output, $public) {
    if ($public) $output .= "\nSitemap: " . esc_url_raw(home_url('/rps-animals-sitemap.xml')) . "\n";
    return $output;
  }

  public static function register_sitemap_provider($server) {
    if (!class_exists('WP_Sitemaps_Provider')) return;
    $provider = new class extends WP_Sitemaps_Provider {
      public function __construct() { $this->name='rpsanimals'; $this->object_type='plugin-animals'; }
      public function get_url_list($page_num, $object_subtype='') {
        $urls=[];
        foreach (array_slice(Plugin_UI_Suite_SEO::sitemap_animals(), max(0, ((int)$page_num - 1)) * 2000, 2000) as $item) $urls[]=['loc'=>$item['url']];
        return $urls;
      }
      public function get_max_num_pages($object_subtype='') { return (int) ceil(count(Plugin_UI_Suite_SEO::sitemap_animals()) / 2000); }
    };
    $server->registry->add_provider('rpsanimals', $provider);
  }

  public static function sitemap_animals() {
    $out=[];
    $seen = [];
    foreach ([false, true] as $status) {
      foreach ($status ? self::fetch_adopted() : self::fetch_adoptables() as $a) {
        $id = self::animal_id($a);
        if ($id === '' || isset($seen[$id])) continue;
        $seen[$id] = true;
        $out[]=['url'=>self::ui_modal_url($a,$status)];
      }
    }
    return $out;
  }
}
