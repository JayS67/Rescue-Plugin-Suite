<?php
/** Shareable campaign modal links; WordPress always renders the existing gallery page. */
if (!defined('ABSPATH')) exit;

final class Plugin_Donation_Campaign_Permalinks {
  const QUERY = 'rps_donation_campaign';
  const GALLERY = 'rps_campaign_gallery';
  private const GALLERY_TAG = 'donation_campaign_gallery';
  private const LEGACY_PREFIX = 'donation-campaigns';
  private const SITEMAP_QUERY = 'rps_donation_campaign_sitemap';
  private const SITEMAP_PATH = 'rps-donation-campaigns-sitemap.xml';
  private static $linked_campaign = '';

  public static function register() {
    add_action('template_redirect', [__CLASS__, 'route'], 1);
    add_action('wp_sitemaps_init', [__CLASS__, 'register_sitemap_provider']);
    add_filter('robots_txt', [__CLASS__, 'robots'], 10, 2);
  }

  private static function good_slug($slug): bool {
    return is_string($slug) && (bool)preg_match('/^[a-z0-9_-]{1,200}$/D', $slug);
  }

  private static function public_post(int $id) {
    $post = $id ? get_post($id) : null;
    return $post && $post->post_status === 'publish' && $post->post_password === '' && is_post_type_viewable($post->post_type)
      ? $post : null;
  }

  private static function has_gallery($post): bool {
    return $post && has_shortcode($post->post_content, self::GALLERY_TAG);
  }

  private static function discovered_page(): int {
    static $id;
    if ($id !== null) return $id;
    // A site can identify a builder/template-driven public gallery without
    // creating or editing any WordPress pages.
    $configured = (int)apply_filters('plugin_payments_campaign_gallery_page_id', 0);
    if (self::public_post($configured)) return $id = $configured;
    $posts = get_posts(['post_type'=>['page','post'], 'post_status'=>'publish', 'has_password'=>false,
      's'=>self::GALLERY_TAG, 'search_columns'=>['post_content'], 'numberposts'=>100, 'orderby'=>'ID', 'order'=>'ASC']);
    foreach ($posts as $post) if (self::has_gallery($post)) return $id = (int)$post->ID;
    return $id = 0;
  }

  public static function url($slug, int $page_id=0, int $gallery=0): string {
    if (!self::good_slug($slug)) return '';
    $post = self::public_post($page_id) ?: self::public_post(self::discovered_page());
    $url = $post ? get_permalink($post) : false;
    if (!$url) return '';
    $args = [];
    // Do not generate a modal path that is already a published child Page.
    $child_path = $post->post_type === 'page' ? get_page_uri($post) . '/' . $slug : '';
    $child = $child_path !== '' ? get_page_by_path($child_path, OBJECT, 'page') : null;
    $occupied = $child && self::public_post((int)$child->ID);
    if (get_option('permalink_structure') && wp_parse_url($url, PHP_URL_QUERY) === null && !$occupied) {
      $url = user_trailingslashit(trailingslashit($url) . $slug, 'page');
    } else {
      $args[self::QUERY] = $slug;
    }
    if ($gallery > 1) $args[self::GALLERY] = $gallery;
    return $args ? add_query_arg($args, $url) : $url;
  }

  public static function linked_campaign(): string { return self::$linked_campaign; }

  private static function is_gallery_page($post): bool {
    return self::has_gallery($post) || ($post && (int)$post->ID === self::discovered_page());
  }

  private static function path_target(string $path): array {
    if (!preg_match('~^(?:(.+)/)?([^/]+)$~D', $path, $parts)) return [];
    $slug = rawurldecode($parts[2]);
    if (!self::good_slug($slug)) return [];
    $campaign = Plugin_Payments_Module::public_campaigns()[$slug] ?? null;
    if (!$campaign) return [];
    $parent = ($parts[1] ?? '') === '' ? home_url('/') : home_url('/' . $parts[1] . '/');
    $post = self::public_post((int)url_to_postid($parent));
    if (!self::is_gallery_page($post)) return [];
    $target = self::url($slug, (int)$post->ID);
    $requested = wp_parse_url(home_url('/' . $path), PHP_URL_PATH);
    if ($target === '' || untrailingslashit((string)wp_parse_url($target, PHP_URL_PATH)) !== untrailingslashit((string)$requested)) return [];
    return [$post, $slug, $campaign, $target];
  }

  private static function sitemap_url(): string {
    return get_option('permalink_structure') ? home_url('/' . self::SITEMAP_PATH)
      : add_query_arg(self::SITEMAP_QUERY, '1', home_url('/'));
  }

  public static function sitemap_urls(): array {
    if (!(int)get_option('blog_public')) return [];
    $page = self::discovered_page();
    if (!$page) return [];
    $urls = [];
    foreach (Plugin_Payments_Module::public_campaigns() as $slug=>$campaign) {
      $url = self::url($slug, $page);
      if ($url !== '') $urls[] = ['loc'=>$url];
    }
    return $urls;
  }

  public static function register_sitemap_provider($server) {
    if (!class_exists('WP_Sitemaps_Provider')) return;
    $provider = new class extends WP_Sitemaps_Provider {
      public function __construct() { $this->name='rpscampaigns'; $this->object_type='donation-campaign'; }
      public function get_url_list($page_num, $object_subtype='') {
        return array_slice(Plugin_Donation_Campaign_Permalinks::sitemap_urls(), max(0, ((int)$page_num-1)*2000), 2000);
      }
      public function get_max_num_pages($object_subtype='') {
        return (int)ceil(count(Plugin_Donation_Campaign_Permalinks::sitemap_urls())/2000);
      }
    };
    $server->registry->add_provider('rpscampaigns', $provider);
  }

  public static function robots($text, $public) {
    return $public && self::sitemap_urls() ? $text . "\nSitemap: " . esc_url_raw(self::sitemap_url()) . "\n" : $text;
  }

  public static function route() {
    global $wp, $wp_query;
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true)) return;
    $path = trim((string)($wp->request ?? ''), '/');
    if (($path === self::SITEMAP_PATH && !is_singular()) ||
        ($path === '' && ($_GET[self::SITEMAP_QUERY] ?? null) === '1')) {
      $urls = self::sitemap_urls();
      if (!$urls) { status_header(404); exit; }
      status_header(200);
      header('Content-Type: application/xml; charset=UTF-8');
      if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
      echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
      foreach ($urls as $entry) echo '<url><loc>' . esc_xml($entry['loc']) . '</loc></url>';
      echo '</urlset>';
      exit;
    }
    // Only replace a WordPress 404. A real published page/route always wins.
    if (is_404() && get_option('permalink_structure') && ($target = self::path_target($path))) {
      [$post, $slug, $campaign, $canonical] = $target;
      $wp_query->query([$post->post_type === 'page' ? 'page_id' : 'p' => (int)$post->ID,
        'post_type'=>$post->post_type]);
      if (!is_singular() || (int)get_queried_object_id() !== (int)$post->ID) return;
      $wp->query_vars = $wp_query->query_vars;
      $wp->register_globals();
      status_header(200);
      remove_action('template_redirect', 'redirect_canonical');
      remove_action('template_redirect', 'wp_old_slug_redirect');
      self::$linked_campaign = $slug;
      self::set_modal_metadata($campaign, $canonical);
      return;
    }
    $legacy_path = preg_match('~^' . self::LEGACY_PREFIX . '/([^/]+)$~D', $path, $match) && !is_singular();
    $has_query = array_key_exists(self::QUERY, $_GET);
    if (!$legacy_path && !$has_query) return;
    $query = $has_query && is_string($_GET[self::QUERY]) ? wp_unslash($_GET[self::QUERY]) : '';
    $slug = $legacy_path ? rawurldecode($match[1]) : $query;
    $campaign = self::good_slug($slug) ? (Plugin_Payments_Module::public_campaigns()[$slug] ?? null) : null;
    $post = is_singular() ? self::public_post((int)get_queried_object_id()) : null;
    if (!$legacy_path && $post && $campaign && self::is_gallery_page($post)) {
      // Let WordPress and the theme render their original page. The campaign
      // query opens the correct modal and supplies only search/share metadata.
      self::$linked_campaign = $slug;
      self::set_modal_metadata($campaign, self::url($slug, (int)$post->ID));
      return;
    }
    $legacy_root_query = $path === '' && $has_query && !isset($_GET['page_id']) && !isset($_GET['p']);
    if (!$legacy_path && !$legacy_root_query) return;
    $url = $campaign ? self::url($slug) : '';
    if ($url) {
      $extra = [];
      foreach (['utm_source','utm_medium','utm_campaign','utm_content','utm_term',Plugin_Stripe_Donation_Return::QUERY_ARG] as $name) {
        if (isset($_GET[$name]) && is_string($_GET[$name])) $extra[$name] = substr(sanitize_text_field(wp_unslash($_GET[$name])), 0, 200);
      }
      nocache_headers();
      if (wp_safe_redirect(add_query_arg($extra,$url), 302, 'Rescue Plugin Suite')) exit;
    }
    if ($wp_query) $wp_query->set_404();
    status_header(404);
    remove_action('template_redirect', 'redirect_canonical');
    remove_action('template_redirect', 'wp_old_slug_redirect');
  }

  private static function set_modal_metadata(array $campaign, string $url) {
    $title = $campaign['title'] ?: ($campaign['name'] ?: $campaign['slug']);
    $description = wp_trim_words(wp_strip_all_tags($campaign['description'] ?: $campaign['subtitle']), 30, '…');
    $image = $campaign['featured_image'];
    remove_action('wp_head', 'rel_canonical');
    add_filter('pre_get_document_title', static fn()=>$title . ' | ' . get_bloginfo('name'));
    add_filter('wpseo_canonical', '__return_false', 99);
    add_filter('rank_math/frontend/canonical', '__return_false', 99);
    add_action('wp_head', static function () use ($url,$title,$description,$image) {
      echo '<link rel="canonical" href="'.esc_url($url).'">'."\n";
      if ($description !== '') echo '<meta name="description" content="'.esc_attr($description).'">'."\n";
      foreach (['og:type'=>'website','og:title'=>$title,'og:description'=>$description,'og:url'=>$url,'og:image'=>$image] as $key=>$value) {
        if ($value !== '') echo '<meta property="'.esc_attr($key).'" content="'.esc_attr($value).'">'."\n";
      }
    }, 2);
  }
}
