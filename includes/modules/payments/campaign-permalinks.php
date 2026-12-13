<?php
/** Public campaign pages and their canonical URLs. */
if (!defined('ABSPATH')) exit;

final class Plugin_Donation_Campaign_Permalinks {
  private const PREFIX = 'donation-campaigns';
  private const QUERY = 'rps_donation_campaign';
  private const SITEMAP_QUERY = 'rps_donation_campaign_sitemap';
  private const SITEMAP_PATH = 'rps-donation-campaigns-sitemap.xml';
  private static $current = null;

  public static function register() {
    add_action('template_redirect', [__CLASS__, 'route'], 1);
    add_action('wp_sitemaps_init', [__CLASS__, 'register_sitemap_provider']);
    add_filter('robots_txt', [__CLASS__, 'robots'], 10, 2);
  }

  private static function good_slug($slug): bool {
    return is_string($slug) && (bool)preg_match('/^[a-z0-9_-]{1,200}$/D', $slug);
  }

  private static function published_page_at(string $path): bool {
    $post = get_page_by_path($path, OBJECT, ['page', 'post']);
    return $post && $post->post_status === 'publish';
  }

  public static function url($slug): string {
    if (!self::good_slug($slug)) return '';
    $path = self::PREFIX . '/' . $slug;
    if (get_option('permalink_structure') && !self::published_page_at($path)) {
      return home_url(user_trailingslashit('/' . $path, 'single'));
    }
    return add_query_arg(self::QUERY, $slug, home_url('/'));
  }

  private static function sitemap_url(): string {
    if (get_option('permalink_structure')) return home_url('/' . self::SITEMAP_PATH);
    return add_query_arg(self::SITEMAP_QUERY, '1', home_url('/'));
  }

  public static function sitemap_urls(): array {
    if (!(int)get_option('blog_public')) return [];
    $urls = [];
    foreach (Plugin_Payments_Module::public_campaigns() as $slug=>$campaign) {
      $url = self::url($slug);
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
    if (($path === self::SITEMAP_PATH && !self::published_page_at($path)) ||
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
    $slug = null;
    $is_page_link = $path === '' && array_key_exists(self::QUERY, $_GET);
    if (preg_match('~^' . self::PREFIX . '/([^/]+)$~D', $path, $match)) {
      if (self::published_page_at($path)) return; // Existing site content wins.
      $slug = rawurldecode($match[1]);
    } elseif ($is_page_link) {
      $slug = is_string($_GET[self::QUERY]) ? wp_unslash($_GET[self::QUERY]) : '';
    } else return;
    $campaign = self::good_slug($slug) ? (Plugin_Payments_Module::public_campaigns()[$slug] ?? null) : null;
    if (!$campaign) {
      if ($wp_query) $wp_query->set_404();
      status_header(404);
      remove_action('template_redirect', 'redirect_canonical');
      remove_action('template_redirect', 'wp_old_slug_redirect');
      return;
    }
    $title = $campaign['title'] ?: ($campaign['name'] ?: $slug);
    $description = wp_trim_words(wp_strip_all_tags($campaign['description'] ?: $campaign['subtitle']), 30, '…');
    self::$current = ['title'=>$title, 'description'=>$description, 'image'=>$campaign['featured_image'], 'url'=>self::url($slug), 'campaign'=>$campaign];
    if ($wp_query) { $wp_query->is_404 = false; $wp_query->is_home = false; }
    status_header(200);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD') exit;
    if (isset($_GET[Plugin_Stripe_Donation_Return::QUERY_ARG])) nocache_headers();
    remove_action('template_redirect', 'redirect_canonical');
    remove_action('template_redirect', 'wp_old_slug_redirect');
    remove_action('wp_head', 'rel_canonical');
    add_filter('pre_get_document_title', static fn()=>$title . ' | ' . get_bloginfo('name'));
    add_action('wp_head', [__CLASS__, 'metadata'], 2);
    // Prevent seo plugins from outputting a conflicting canonical from the underlying query.
    add_filter('wpseo_canonical', '__return_false', 99);
    add_filter('rank_math/frontend/canonical', '__return_false', 99);
    Plugin_Payments_Module::enqueue_frontend_assets();
    add_filter('template_include', static fn()=>__DIR__ . '/campaign-permalink-view.php', PHP_INT_MAX);
  }

  public static function metadata() {
    $m = self::$current;
    if (!$m) return;
    echo '<link rel="canonical" href="'.esc_url($m['url']).'">'."\n";
    if ($m['description'] !== '') echo '<meta name="description" content="'.esc_attr($m['description']).'">'."\n";
    foreach (['og:type'=>'website','og:title'=>$m['title'],'og:description'=>$m['description'],'og:url'=>$m['url'],'og:image'=>$m['image']] as $key=>$value) {
      if ($value !== '') echo '<meta property="'.esc_attr($key).'" content="'.esc_attr($value).'">'."\n";
    }
  }

  public static function render_current() {
    if (!self::$current) return;
    $body = Plugin_Payments_Module::render_public_campaign_page(self::$current['campaign'], self::$current['title']);
    if (!function_exists('wp_is_block_theme') || !wp_is_block_theme()) {
      get_header();
      echo $body; // Rendered by the escaped campaign widget.
      get_footer();
      return;
    }
    // Keep native header/footer parts on block themes without requiring a created post.
    $head = do_blocks('<!-- wp:template-part {"slug":"header","tagName":"header"} /-->');
    $foot = do_blocks('<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->');
    ?><!doctype html>
    <html <?php language_attributes(); ?>>
    <head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head>
    <body <?php body_class(); ?>><?php wp_body_open(); ?><div class="wp-site-blocks"><?php echo $head . $body . $foot; ?></div><?php wp_footer(); ?></body>
    </html><?php
  }
}
