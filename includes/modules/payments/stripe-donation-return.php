<?php
/** Track and verify a hosted donation Checkout return without trusting URL status. */
if (!defined('ABSPATH')) exit;

final class Plugin_Stripe_Donation_Return {
  const QUERY_ARG = 'rps_donation_return';
  const TTL = 2 * DAY_IN_SECONDS;

  public static function register() {
    add_action('wp_ajax_plugin_payments_checkout_result', [__CLASS__, 'handle_result']);
    add_action('wp_ajax_nopriv_plugin_payments_checkout_result', [__CLASS__, 'handle_result']);
  }

  private static function origin(array $parts) {
    $scheme = strtolower($parts['scheme'] ?? '');
    $host = strtolower($parts['host'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) return null;
    return [$scheme, $host, (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80))];
  }

  public static function begin($page, $widget, $campaign, $thank_you, $widget_key = '') {
    if (!is_string($page) || strlen($page) > 2000 || preg_match('/[\x00-\x20\x7f]/', $page) || strpos($page, '\\') !== false ||
        !is_string($widget) || !preg_match('/^[0-9]{1,3}$/D', $widget)) return null;
    $parts = wp_parse_url($page);
    $home = wp_parse_url(home_url('/'));
    if (!is_array($parts) || !is_array($home) || !self::origin($home) || self::origin($parts) !== self::origin($home)) return null;
    // Build from the trusted WordPress origin, never the raw caller-supplied authority.
    $base = strtolower($home['scheme']) . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
    $path = $parts['path'] ?? '/';
    if ($path === '' || $path[0] !== '/' || strpos($path, '//') === 0) return null;
    $page = remove_query_arg(self::QUERY_ARG, $base . $path . (isset($parts['query']) ? '?' . $parts['query'] : ''));
    $token = bin2hex(random_bytes(24));
    return [
      'reference' => hash('sha256', $token),
      'url' => add_query_arg(self::QUERY_ARG, $token, $page),
      'widget' => (int)$widget,
      'widget_key' => is_string($widget_key) && preg_match('/^gallery-[1-9][0-9]{0,5}-[a-f0-9]{64}$/D', $widget_key) ? $widget_key : '',
      'campaign' => $campaign,
      'thank_you' => sanitize_text_field($thank_you),
    ];
  }

  private static function valid_session($id) {
    return is_string($id) && preg_match('/^cs_(?:test|live)_[A-Za-z0-9_]{1,220}$/D', $id);
  }

  private static function key($reference) {
    return 'rps_donation_return_' . $reference;
  }

  public static function remember(array $return, $session_id) {
    if (!self::valid_session($session_id)) return false;
    return set_transient(self::key($return['reference']), [
      'session_id' => $session_id, 'campaign' => $return['campaign'], 'widget' => $return['widget'],
      'thank_you' => $return['thank_you'], 'widget_key'=>$return['widget_key'] ?? '', 'expires' => time() + self::TTL,
    ], self::TTL);
  }

  public static function status($token, Plugin_Stripe_Payment_Provider $provider, array $settings) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token)) return null;
    $reference = hash('sha256', $token);
    $key = self::key($reference);
    $return = get_transient($key);
    if (!is_array($return) || !self::valid_session($return['session_id'] ?? null) || ($return['expires'] ?? 0) <= time()) return null;
    $state = $return['state'] ?? 'unverified';
    if (!in_array($state, ['paid', 'expired'], true) && ($return['checked'] ?? 0) <= time() - 10) {
      $session = $provider->donation_checkout_session($return['session_id'], $settings);
      $state = 'unverified';
      if (!is_wp_error($session) && ($session['id'] ?? '') === $return['session_id']
          && ($session['metadata']['source'] ?? '') === 'plugin_payments'
          && ($session['metadata']['campaign'] ?? '') === ($return['campaign'] ?? '')
          && is_string($session['metadata']['return_ref'] ?? null) && hash_equals($reference, $session['metadata']['return_ref'])) {
        if (($session['payment_status'] ?? '') === 'paid') {
          $state = 'paid';
          Plugin_Payments_Module::reconcile_paid_stripe_donation($session);
        }
        elseif (($session['status'] ?? '') === 'expired') $state = 'expired';
        elseif (($session['status'] ?? '') === 'complete') $state = 'pending';
        elseif (($session['status'] ?? '') === 'open') {
          $intent = $session['payment_intent'] ?? null;
          $state = is_array($intent) && ($intent['status'] ?? '') === 'requires_payment_method'
            && !empty($intent['last_payment_error']) ? 'failed' : 'incomplete';
        }
      }
      $return['state'] = $state;
      $return['checked'] = time();
      set_transient($key, $return, max(1, $return['expires'] - time()));
    }
    $copy = [
      'paid' => strpos($return['session_id'], 'cs_test_') === 0
        ? __('Stripe confirmed your test donation. No money was collected, and public campaign progress is unchanged.', 'plugin-ui-suite')
        : ($return['thank_you'] ?: __('Thank you. Your donation was received.', 'plugin-ui-suite')),
      'expired' => __('Checkout expired and the donation was not completed. You can try again below.', 'plugin-ui-suite'),
      'pending' => __('Your payment is still being processed. Please don’t donate again for this payment.', 'plugin-ui-suite'),
      'failed' => __('Your payment didn’t go through. You can try again below.', 'plugin-ui-suite'),
      'incomplete' => __('Checkout was not completed. You can return to the donation form below.', 'plugin-ui-suite'),
      'unverified' => __('We couldn’t confirm your donation yet. Check for a Stripe receipt before trying again.', 'plugin-ui-suite'),
    ];
    $result = ['state'=>$state, 'message'=>$copy[$state] ?? $copy['unverified'], 'campaign'=>$return['campaign'], 'widget'=>$return['widget'], 'widget_key'=>$return['widget_key'] ?? ''];
    if ($state === 'paid' && strpos($return['session_id'], 'cs_live_') === 0 && !empty($return['campaign'])) {
      $result['progress'] = Plugin_Payments_Module::public_campaign_progress($return['campaign']);
    }
    return $result;
  }

  public static function handle_result() {
    nocache_headers();
    $token = isset($_POST['token']) && is_string($_POST['token']) ? wp_unslash($_POST['token']) : '';
    $provider = Plugin_Payments_Module::gateway_manager()->get('stripe');
    if (!$provider instanceof Plugin_Stripe_Payment_Provider) wp_send_json_error(null, 404);
    $settings = Plugin_Payments_Module::settings();
    $result = self::status($token, $provider, $settings['provider_settings']['stripe'] ?? []);
    if ($result === null) wp_send_json_error(null, 404);
    wp_send_json_success($result);
  }
}
