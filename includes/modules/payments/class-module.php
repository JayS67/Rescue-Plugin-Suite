<?php
/**
 * Generic provider-based payments module for the suite.
 */
if (!defined('ABSPATH')) exit;
require_once __DIR__ . '/stripe-donation-return.php';
require_once __DIR__ . '/campaign-permalinks.php';

interface Plugin_Payment_Provider_Interface {
  public function get_id();
  public function get_name();
  public function get_capabilities();
  public function get_configuration_fields();
  public function validate_configuration(array $settings);
  public function create_checkout(array $request, array $settings);
}

abstract class Plugin_Abstract_Payment_Provider implements Plugin_Payment_Provider_Interface {
  protected $id = '';
  protected $name = '';
  protected $capabilities = [];
  protected $fields = [];
  public function get_id() { return $this->id; }
  public function get_name() { return $this->name; }
  public function get_capabilities() { return wp_parse_args($this->capabilities, Plugin_Payment_Gateway_Manager::default_capabilities()); }
  public function get_configuration_fields() { return $this->fields; }
  public function validate_configuration(array $settings) {
    $missing = [];
    foreach ($this->fields as $key => $field) {
      if (!empty($field['required']) && empty($settings[$key])) $missing[] = $field['label'];
    }
    return ['connected' => empty($missing), 'message' => empty($missing) ? __('Configuration present. Live credential checks can be added by the provider adapter.', 'plugin-ui-suite') : sprintf(__('Missing: %s', 'plugin-ui-suite'), implode(', ', $missing))];
  }
  public function create_checkout(array $request, array $settings) {
    return new WP_Error('provider_not_connected', __('This provider adapter is ready for credentials but does not include a remote API implementation yet.', 'plugin-ui-suite'));
  }
}

final class Plugin_Stripe_Payment_Provider extends Plugin_Abstract_Payment_Provider {
  const API_BASE = 'https://api.stripe.com/v1/';
  public function __construct(){ $this->id='stripe'; $this->name='Stripe'; $this->capabilities=['subscriptions'=>true,'variable_subscriptions'=>true,'variable_one_off_amounts'=>true,'apple_pay'=>true,'google_pay'=>true,'link'=>true,'gift_aid'=>true,'fee_recovery'=>true,'saved_cards'=>true,'embedded_checkout'=>true]; $this->fields=['publishable_key'=>['label'=>'Publishable Key','type'=>'text','required'=>true],'secret_key'=>['label'=>'Secret Key','type'=>'password','required'=>true],'webhook_secret'=>['label'=>'Webhook Secret','type'=>'password','required'=>false],'test_mode'=>['label'=>'Test Mode','type'=>'checkbox','required'=>false]]; }
  public function validate_configuration(array $settings) {
    $status = parent::validate_configuration($settings);
    if (!$status['connected']) return $status;
    if (strpos((string)$settings['secret_key'], 'sk_') !== 0) return ['connected'=>false,'message'=>__('Stripe secret keys must start with sk_.', 'plugin-ui-suite')];
    if (strpos((string)$settings['publishable_key'], 'pk_') !== 0) return ['connected'=>false,'message'=>__('Stripe publishable keys must start with pk_.', 'plugin-ui-suite')];
    return ['connected'=>true,'message'=>__('Stripe credentials are configured. Checkout will use Stripe Checkout with automatic payment methods.', 'plugin-ui-suite')];
  }
  public static function donation_intervals() {
    return ['week'=>__('Weekly', 'plugin-ui-suite'), 'month'=>__('Monthly', 'plugin-ui-suite'), 'year'=>__('Yearly', 'plugin-ui-suite')];
  }
  public function create_checkout(array $request, array $settings) {
    $status = $this->validate_configuration($settings);
    if (empty($status['connected'])) return new WP_Error('stripe_not_configured', $status['message']);
    $amount = isset($request['amount']) ? (float)$request['amount'] : 0;
    if ($amount <= 0) return new WP_Error('stripe_invalid_amount', __('Please choose a valid donation amount.', 'plugin-ui-suite'));
    $currency = strtolower(preg_replace('/[^a-zA-Z]/', '', $request['currency'] ?? 'gbp')) ?: 'gbp';
    $unit_amount = $this->unit_amount($amount, $currency);
    if ($unit_amount < 1) return new WP_Error('stripe_invalid_amount', __('The selected amount is too small for Stripe.', 'plugin-ui-suite'));
    $is_recurring = ($request['type'] ?? 'one_off') === 'recurring';
    $interval = $request['recurring_interval'] ?? 'month';
    if ($is_recurring && (!is_string($interval) || !isset(self::donation_intervals()[$interval]))) {
      return new WP_Error('stripe_invalid_interval', __('Choose a valid donation frequency.', 'plugin-ui-suite'));
    }
    // Saved blank fields override defaults. Always send Stripe usable return URLs.
    $home = home_url('/');
    $success_url = $this->checkout_return_url($request['success_url'] ?? '', $home);
    $cancel_url = $this->checkout_return_url($request['cancel_url'] ?? '', $home);
    if ($success_url === '' || $cancel_url === '') {
      return new WP_Error('stripe_invalid_checkout_return_url', __('Donation checkout is unavailable right now. Please contact the rescue.', 'plugin-ui-suite'));
    }
    $line_item = $is_recurring ? ['price'=>$this->recurring_price($settings, $unit_amount, $currency, $interval), 'quantity'=>1] : ['price_data'=>['currency'=>$currency,'product_data'=>['name'=>__('Donation', 'plugin-ui-suite')],'unit_amount'=>$unit_amount], 'quantity'=>1];
    if (is_wp_error($line_item['price'] ?? null)) return $line_item['price'];
    // Hosted Checkout selects eligible Dashboard payment methods when
    // payment_method_types is omitted. automatic_payment_methods is not a Session parameter.
    $body = [
      'mode' => $is_recurring ? 'subscription' : 'payment',
      'success_url' => $success_url,
      'cancel_url' => $cancel_url,
      'line_items' => [$line_item],
      'metadata' => ['source'=>'plugin_payments','donation_type'=>$is_recurring?'recurring':'one_off','amount'=>(string)$amount,'currency'=>strtoupper($currency)],
    ];
    $campaign = sanitize_key($request['campaign'] ?? '');
    if ($campaign !== '') $body['metadata']['campaign'] = $campaign;
    if (is_string($request['stripe_return_reference'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $request['stripe_return_reference'])) {
      $body['metadata']['return_ref'] = $request['stripe_return_reference'];
    }
    if ($is_recurring) {
      $body['metadata']['recurring_interval'] = $interval;
      $body['subscription_data'] = ['metadata'=>$body['metadata']];
    } else $body['payment_intent_data'] = ['metadata'=>$body['metadata']];
    $session = $this->request('checkout/sessions', $settings, $body);
    if (is_wp_error($session)) return $session;
    if (empty($session['url'])) return new WP_Error('stripe_checkout_missing_url', __('Stripe did not return a Checkout URL.', 'plugin-ui-suite'));
    return ['url'=>esc_url_raw($session['url']),'id'=>sanitize_text_field($session['id'] ?? ''),'provider'=>'stripe'];
  }
  private function checkout_return_url($configured, $fallback = '') {
    foreach ([$configured, $fallback] as $value) {
      if (!is_string($value)) continue;
      $value = trim($value);
      if (!preg_match('~^https?://~i', $value)) continue;
      $url = esc_url_raw($value, ['http', 'https']);
      $parts = wp_parse_url($url);
      if (!empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])) return $url;
    }
    return '';
  }
  public function donation_checkout_session($id, array $settings) {
    if (!is_string($id) || !preg_match('/^cs_(?:live|test)_[A-Za-z0-9_]{1,220}$/D', $id)) return new WP_Error('stripe_invalid_session', __('Invalid Checkout session.', 'plugin-ui-suite'));
    return $this->request('checkout/sessions/' . $id, $settings, ['expand'=>['payment_intent', 'invoice']], 'GET');
  }
  private function recurring_price(array $settings, $unit_amount, $currency, $interval) {
    $lookup_slug = ['week'=>'weekly', 'month'=>'monthly', 'year'=>'yearly'][$interval];
    $lookup_key = 'plugin_donation_' . $lookup_slug . '_' . strtolower($currency) . '_' . (int)$unit_amount;
    $existing = $this->request('prices', $settings, ['active'=>'true','limit'=>1,'lookup_keys'=>[$lookup_key]], 'GET');
    if (is_wp_error($existing)) return $existing;
    $matches = static function (array $price) use ($unit_amount, $currency, $interval) {
      return !empty($price['id']) && (int)($price['unit_amount'] ?? 0) === (int)$unit_amount
        && strtolower($price['currency'] ?? '') === $currency
        && ($price['recurring']['interval'] ?? '') === $interval
        && (int)($price['recurring']['interval_count'] ?? 1) === 1
        && ($price['recurring']['usage_type'] ?? 'licensed') === 'licensed';
    };
    if (!empty($existing['data'][0]['id'])) {
      $price = $existing['data'][0];
      if (!$matches($price)) return new WP_Error('stripe_price_mismatch', __('The Stripe donation price does not match the requested amount or frequency.', 'plugin-ui-suite'));
      return sanitize_text_field($price['id']);
    }
    // Preserve the existing unkeyed monthly-price fallback only for monthly donations.
    // Weekly/yearly prices must belong to this donation flow, not another Stripe product.
    if ($interval === 'month') {
      $matching = $this->request('prices', $settings, ['active'=>'true','currency'=>$currency,'limit'=>100], 'GET');
      if (is_wp_error($matching)) return $matching;
      foreach (($matching['data'] ?? []) as $candidate) {
        if (is_array($candidate) && $matches($candidate)) return sanitize_text_field($candidate['id']);
      }
    }
    $product_names = ['week'=>__('Weekly donation', 'plugin-ui-suite'), 'month'=>__('Monthly donation', 'plugin-ui-suite'), 'year'=>__('Yearly donation', 'plugin-ui-suite')];
    $price = $this->request('prices', $settings, ['currency'=>$currency,'unit_amount'=>(int)$unit_amount,'recurring'=>['interval'=>$interval],'product_data'=>['name'=>$product_names[$interval]],'lookup_key'=>$lookup_key], 'POST');
    if (is_wp_error($price)) return $price;
    if (empty($price['id'])) return new WP_Error('stripe_price_missing_id', __('Stripe did not return a recurring Price ID.', 'plugin-ui-suite'));
    return sanitize_text_field($price['id']);
  }
  private function unit_amount($amount, $currency) {
    $zero_decimal = ['bif','clp','djf','gnf','jpy','kmf','krw','mga','pyg','rwf','ugx','vnd','vuv','xaf','xof','xpf'];
    return in_array(strtolower($currency), $zero_decimal, true) ? (int)round((float)$amount) : (int)round((float)$amount * 100);
  }
  private function request($endpoint, array $settings, array $body=[], $method='POST') {
    $secret = trim((string)($settings['secret_key'] ?? ''));
    if ($secret === '') return new WP_Error('stripe_missing_secret', __('Stripe secret key is not configured.', 'plugin-ui-suite'));
    $url = self::API_BASE . ltrim($endpoint, '/');
    $args = ['method'=>$method,'timeout'=>20,'headers'=>['Authorization'=>'Bearer '.$secret,'Content-Type'=>'application/x-www-form-urlencoded']];
    if ($method === 'GET' && !empty($body)) $url = add_query_arg($body, $url); else $args['body'] = http_build_query($body, '', '&');
    $response = wp_remote_request($url, $args);
    if (is_wp_error($response)) return new WP_Error('stripe_request_failed', sprintf(__('Stripe request failed: %s', 'plugin-ui-suite'), $response->get_error_message()));
    $code = (int) wp_remote_retrieve_response_code($response);
    $json = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) {
      $message = $json['error']['message'] ?? __('Stripe returned an error while creating checkout.', 'plugin-ui-suite');
      return new WP_Error('stripe_api_error', sanitize_text_field($message), ['status'=>$code]);
    }
    return is_array($json) ? $json : new WP_Error('stripe_invalid_response', __('Stripe returned an invalid response.', 'plugin-ui-suite'));
  }
}
final class Plugin_PayPal_Payment_Provider extends Plugin_Abstract_Payment_Provider {
  const LIVE_API = 'https://api-m.paypal.com/';
  const SANDBOX_API = 'https://api-m.sandbox.paypal.com/';
  const PLAN_CACHE_KEY = 'plugin_payments_paypal_plan_cache_v1';
  public function __construct(){ $this->id='paypal'; $this->name='PayPal'; $this->capabilities=['subscriptions'=>true,'variable_subscriptions'=>true,'variable_one_off_amounts'=>true,'apple_pay'=>false,'google_pay'=>false,'fee_recovery'=>true,'saved_cards'=>false,'embedded_checkout'=>false]; $this->fields=['client_id'=>['label'=>'Client ID','type'=>'text','required'=>true],'secret'=>['label'=>'Secret','type'=>'password','required'=>true],'webhook_id'=>['label'=>'Webhook ID','type'=>'text','required'=>false],'sandbox_mode'=>['label'=>'Sandbox Mode','type'=>'checkbox','required'=>false]]; }
  public function validate_configuration(array $settings) {
    $status = parent::validate_configuration($settings);
    if (!$status['connected']) return $status;
    return ['connected'=>true,'message'=>!empty($settings['sandbox_mode']) ? __('PayPal sandbox credentials are configured.', 'plugin-ui-suite') : __('PayPal live credentials are configured.', 'plugin-ui-suite')];
  }
  public function create_checkout(array $request, array $settings) {
    $status = $this->validate_configuration($settings);
    if (empty($status['connected'])) return new WP_Error('paypal_not_configured', $status['message']);
    $amount = isset($request['amount']) ? (float)$request['amount'] : 0;
    if ($amount <= 0) return new WP_Error('paypal_invalid_amount', __('Please choose a valid donation amount.', 'plugin-ui-suite'));
    $currency = strtoupper(preg_replace('/[^a-zA-Z]/', '', $request['currency'] ?? 'GBP')) ?: 'GBP';
    $value = number_format($amount, 2, '.', '');
    $success = esc_url_raw($request['success_url'] ?? home_url('/'));
    $cancel = esc_url_raw($request['cancel_url'] ?? home_url('/'));
    $is_recurring = ($request['type'] ?? 'one_off') === 'recurring';
    if ($is_recurring) {
      $plan_id = $this->subscription_plan($settings, $value, $currency);
      if (is_wp_error($plan_id)) return $plan_id;
      $checkout = $this->request('v1/billing/subscriptions', $settings, ['plan_id'=>$plan_id,'custom_id'=>'plugin_payments','application_context'=>['brand_name'=>get_bloginfo('name'),'user_action'=>'SUBSCRIBE_NOW','return_url'=>$success,'cancel_url'=>$cancel]], 'POST');
    } else {
      $checkout = $this->request('v2/checkout/orders', $settings, ['intent'=>'CAPTURE','purchase_units'=>[['description'=>__('Donation', 'plugin-ui-suite'),'custom_id'=>'plugin_payments','amount'=>['currency_code'=>$currency,'value'=>$value]]],'application_context'=>['brand_name'=>get_bloginfo('name'),'user_action'=>'PAY_NOW','return_url'=>$success,'cancel_url'=>$cancel]], 'POST');
    }
    if (is_wp_error($checkout)) return $checkout;
    $url = $this->approval_url($checkout['links'] ?? []);
    if (!$url) return new WP_Error('paypal_checkout_missing_url', __('PayPal did not return an approval URL.', 'plugin-ui-suite'));
    return ['url'=>esc_url_raw($url),'id'=>sanitize_text_field($checkout['id'] ?? ''),'provider'=>'paypal'];
  }
  private function subscription_plan(array $settings, $value, $currency) {
    $cache = get_option(self::PLAN_CACHE_KEY, []);
    $mode = !empty($settings['sandbox_mode']) ? 'sandbox' : 'live';
    $key = $mode . '_' . strtolower($currency) . '_' . str_replace('.', '_', $value);
    if (!empty($cache[$key])) return sanitize_text_field($cache[$key]);
    $product = $this->request('v1/catalogs/products', $settings, ['name'=>__('Monthly donation', 'plugin-ui-suite'),'type'=>'SERVICE','category'=>'NONPROFIT'], 'POST');
    if (is_wp_error($product)) return $product;
    if (empty($product['id'])) return new WP_Error('paypal_product_missing_id', __('PayPal did not return a product ID for subscriptions.', 'plugin-ui-suite'));
    $plan = $this->request('v1/billing/plans', $settings, ['product_id'=>$product['id'],'name'=>sprintf(__('Monthly donation %1$s %2$s', 'plugin-ui-suite'), $currency, $value),'status'=>'ACTIVE','billing_cycles'=>[['frequency'=>['interval_unit'=>'MONTH','interval_count'=>1],'tenure_type'=>'REGULAR','sequence'=>1,'total_cycles'=>0,'pricing_scheme'=>['fixed_price'=>['currency_code'=>$currency,'value'=>$value]]]],'payment_preferences'=>['auto_bill_outstanding'=>true,'setup_fee_failure_action'=>'CONTINUE','payment_failure_threshold'=>3]], 'POST');
    if (is_wp_error($plan)) return $plan;
    if (empty($plan['id'])) return new WP_Error('paypal_plan_missing_id', __('PayPal did not return a subscription plan ID.', 'plugin-ui-suite'));
    $cache[$key] = sanitize_text_field($plan['id']);
    update_option(self::PLAN_CACHE_KEY, array_slice($cache, -200, null, true), false);
    return $cache[$key];
  }
  private function approval_url(array $links) { foreach ($links as $link) if (($link['rel'] ?? '') === 'approve' && !empty($link['href'])) return $link['href']; return ''; }
  private function request($endpoint, array $settings, array $body=[], $method='POST') {
    $token = $this->access_token($settings);
    if (is_wp_error($token)) return $token;
    $response = wp_remote_request($this->base_url($settings).ltrim($endpoint,'/'), ['method'=>$method,'timeout'=>20,'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json','Accept'=>'application/json'],'body'=>empty($body)?null:wp_json_encode($body)]);
    if (is_wp_error($response)) return new WP_Error('paypal_request_failed', sprintf(__('PayPal request failed: %s', 'plugin-ui-suite'), $response->get_error_message()));
    $code = (int) wp_remote_retrieve_response_code($response);
    $json = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) return new WP_Error('paypal_api_error', sanitize_text_field($json['message'] ?? $json['details'][0]['description'] ?? __('PayPal returned an error while creating checkout.', 'plugin-ui-suite')), ['status'=>$code]);
    return is_array($json) ? $json : new WP_Error('paypal_invalid_response', __('PayPal returned an invalid response.', 'plugin-ui-suite'));
  }
  private function access_token(array $settings) {
    $client = trim((string)($settings['client_id'] ?? '')); $secret = trim((string)($settings['secret'] ?? ''));
    if ($client === '' || $secret === '') return new WP_Error('paypal_missing_credentials', __('PayPal client ID and secret are required.', 'plugin-ui-suite'));
    $response = wp_remote_post($this->base_url($settings).'v1/oauth2/token', ['timeout'=>20,'headers'=>['Authorization'=>'Basic '.base64_encode($client.':'.$secret),'Accept'=>'application/json','Accept-Language'=>'en_US'],'body'=>['grant_type'=>'client_credentials']]);
    if (is_wp_error($response)) return new WP_Error('paypal_token_failed', sprintf(__('PayPal authentication failed: %s', 'plugin-ui-suite'), $response->get_error_message()));
    $json = json_decode((string) wp_remote_retrieve_body($response), true);
    if ((int)wp_remote_retrieve_response_code($response) >= 300 || empty($json['access_token'])) return new WP_Error('paypal_token_failed', sanitize_text_field($json['error_description'] ?? __('PayPal authentication failed.', 'plugin-ui-suite')));
    return sanitize_text_field($json['access_token']);
  }
  private function base_url(array $settings) { return !empty($settings['sandbox_mode']) ? self::SANDBOX_API : self::LIVE_API; }
}
final class Plugin_Square_Payment_Provider extends Plugin_Abstract_Payment_Provider {
  const LIVE_API = 'https://connect.squareup.com/';
  const SANDBOX_API = 'https://connect.squareupsandbox.com/';
  const API_VERSION = '2024-06-04';
  public function __construct(){ $this->id='square'; $this->name='Square'; $this->capabilities=['subscriptions'=>true,'variable_subscriptions'=>false,'variable_one_off_amounts'=>true,'apple_pay'=>true,'google_pay'=>true,'fee_recovery'=>true,'saved_cards'=>true,'embedded_checkout'=>true]; $this->fields=['application_id'=>['label'=>'Application ID','type'=>'text','required'=>true],'access_token'=>['label'=>'Access Token','type'=>'password','required'=>true],'location_id'=>['label'=>'Location ID','type'=>'text','required'=>true],'subscription_plan_variation_id'=>['label'=>'Subscription Plan Variation ID','type'=>'text','required'=>false],'sandbox_mode'=>['label'=>'Sandbox Mode','type'=>'checkbox','required'=>false]]; }
  public function validate_configuration(array $settings) {
    $status = parent::validate_configuration($settings);
    if (!$status['connected']) return $status;
    return ['connected'=>true,'message'=>!empty($settings['sandbox_mode']) ? __('Square sandbox credentials are configured.', 'plugin-ui-suite') : __('Square live credentials are configured.', 'plugin-ui-suite')];
  }
  public function create_checkout(array $request, array $settings) {
    $status = $this->validate_configuration($settings);
    if (empty($status['connected'])) return new WP_Error('square_not_configured', $status['message']);
    $amount = isset($request['amount']) ? (float)$request['amount'] : 0;
    if ($amount <= 0) return new WP_Error('square_invalid_amount', __('Please choose a valid donation amount.', 'plugin-ui-suite'));
    $currency = strtoupper(preg_replace('/[^a-zA-Z]/', '', $request['currency'] ?? 'GBP')) ?: 'GBP';
    $is_recurring = ($request['type'] ?? 'one_off') === 'recurring';
    $body = [
      'idempotency_key' => wp_generate_uuid4(),
      'quick_pay' => ['name'=>__('Donation', 'plugin-ui-suite'),'price_money'=>['amount'=>$this->minor_amount($amount, $currency),'currency'=>$currency],'location_id'=>sanitize_text_field($settings['location_id'] ?? '')],
      'checkout_options' => ['redirect_url'=>esc_url_raw($request['success_url'] ?? home_url('/')),'accepted_payment_methods'=>['apple_pay'=>true,'google_pay'=>true]],
      'pre_populated_data' => new stdClass(),
    ];
    if ($is_recurring) {
      $plan = sanitize_text_field($settings['subscription_plan_variation_id'] ?? '');
      if ($plan === '') return new WP_Error('square_missing_subscription_plan', __('Square recurring donations require a Subscription Plan Variation ID.', 'plugin-ui-suite'));
      $body['checkout_options']['subscription_plan_id'] = $plan;
    }
    $link = $this->request('v2/online-checkout/payment-links', $settings, $body, 'POST');
    if (is_wp_error($link)) return $link;
    $url = $link['payment_link']['url'] ?? '';
    if (!$url) return new WP_Error('square_checkout_missing_url', __('Square did not return a checkout URL.', 'plugin-ui-suite'));
    return ['url'=>esc_url_raw($url),'id'=>sanitize_text_field($link['payment_link']['id'] ?? ''),'provider'=>'square'];
  }
  private function minor_amount($amount, $currency) { $zero_decimal = ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF']; return in_array(strtoupper($currency), $zero_decimal, true) ? (int)round((float)$amount) : (int)round((float)$amount * 100); }
  private function request($endpoint, array $settings, array $body=[], $method='POST') {
    $token = trim((string)($settings['access_token'] ?? ''));
    if ($token === '') return new WP_Error('square_missing_token', __('Square access token is required.', 'plugin-ui-suite'));
    $response = wp_remote_request($this->base_url($settings).ltrim($endpoint, '/'), ['method'=>$method,'timeout'=>20,'headers'=>['Authorization'=>'Bearer '.$token,'Square-Version'=>self::API_VERSION,'Content-Type'=>'application/json','Accept'=>'application/json'],'body'=>empty($body)?null:wp_json_encode($body)]);
    if (is_wp_error($response)) return new WP_Error('square_request_failed', sprintf(__('Square request failed: %s', 'plugin-ui-suite'), $response->get_error_message()));
    $code = (int) wp_remote_retrieve_response_code($response);
    $json = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) return new WP_Error('square_api_error', sanitize_text_field($json['errors'][0]['detail'] ?? $json['errors'][0]['code'] ?? __('Square returned an error while creating checkout.', 'plugin-ui-suite')), ['status'=>$code]);
    return is_array($json) ? $json : new WP_Error('square_invalid_response', __('Square returned an invalid response.', 'plugin-ui-suite'));
  }
  private function base_url(array $settings) { return !empty($settings['sandbox_mode']) ? self::SANDBOX_API : self::LIVE_API; }
}
final class Plugin_GoCardless_Payment_Provider extends Plugin_Abstract_Payment_Provider {
  const LIVE_API = 'https://api.gocardless.com/';
  const SANDBOX_API = 'https://api-sandbox.gocardless.com/';
  const API_VERSION = '2015-07-06';
  public function __construct(){ $this->id='gocardless'; $this->name='GoCardless'; $this->capabilities=['subscriptions'=>true,'variable_subscriptions'=>true,'variable_one_off_amounts'=>false,'apple_pay'=>false,'google_pay'=>false,'gift_aid'=>true,'fee_recovery'=>false,'saved_cards'=>false,'embedded_checkout'=>false]; $this->fields=['access_token'=>['label'=>'Access Token','type'=>'password','required'=>true],'webhook_secret'=>['label'=>'Webhook Secret','type'=>'password','required'=>false],'sandbox_mode'=>['label'=>'Sandbox Mode','type'=>'checkbox','required'=>false]]; }
  public function validate_configuration(array $settings) { $status = parent::validate_configuration($settings); if (!$status['connected']) return $status; return ['connected'=>true,'message'=>!empty($settings['sandbox_mode']) ? __('GoCardless sandbox access token is configured.', 'plugin-ui-suite') : __('GoCardless live access token is configured.', 'plugin-ui-suite')]; }
  public function create_checkout(array $request, array $settings) {
    $status = $this->validate_configuration($settings);
    if (empty($status['connected'])) return new WP_Error('gocardless_not_configured', $status['message']);
    $amount = isset($request['amount']) ? (float)$request['amount'] : 0;
    if ($amount <= 0) return new WP_Error('gocardless_invalid_amount', __('Please choose a valid Direct Debit amount.', 'plugin-ui-suite'));
    $currency = strtoupper(preg_replace('/[^a-zA-Z]/', '', $request['currency'] ?? 'GBP')) ?: 'GBP';
    $session_token = wp_generate_password(32, false, false);
    $return_url = add_query_arg(['session_token'=>$session_token], rest_url('plugin-payments/v1/gocardless-return'));
    $pending = ['amount'=>$amount,'currency'=>$currency,'type'=>($request['type'] ?? 'one_off') === 'recurring' ? 'recurring' : 'one_off','success_url'=>esc_url_raw($request['success_url'] ?? home_url('/')),'cancel_url'=>esc_url_raw($request['cancel_url'] ?? home_url('/')),'created_at'=>time(),'mode'=>!empty($settings['sandbox_mode'])?'sandbox':'live'];
    $flow = $this->request('redirect_flows', $settings, ['redirect_flows'=>['description'=>__('Donation Direct Debit mandate', 'plugin-ui-suite'),'session_token'=>$session_token,'success_redirect_url'=>$return_url,'metadata'=>['source'=>'plugin_payments','donation_type'=>$pending['type'],'amount'=>(string)$amount,'currency'=>$currency]]], 'POST');
    if (is_wp_error($flow)) return $flow;
    $redirect = $flow['redirect_flows'] ?? [];
    if (empty($redirect['redirect_url']) || empty($redirect['id'])) return new WP_Error('gocardless_redirect_missing_url', __('GoCardless did not return a redirect URL.', 'plugin-ui-suite'));
    $pending['redirect_flow_id'] = sanitize_text_field($redirect['id']);
    Plugin_Payments_Module::store_gocardless_pending_flow($session_token, $pending);
    return ['url'=>esc_url_raw($redirect['redirect_url']),'id'=>sanitize_text_field($redirect['id']),'provider'=>'gocardless'];
  }
  public function complete_redirect_flow(array $settings, $redirect_flow_id, $session_token) {
    $flow = $this->request('redirect_flows/'.rawurlencode($redirect_flow_id).'/actions/complete', $settings, ['data'=>['session_token'=>$session_token]], 'POST');
    if (is_wp_error($flow)) return $flow;
    return $flow['redirect_flows'] ?? [];
  }
  public function create_payment(array $settings, $mandate_id, array $pending) {
    return $this->request('payments', $settings, ['payments'=>['amount'=>$this->minor_amount($pending['amount'], $pending['currency']),'currency'=>$pending['currency'],'description'=>__('Donation', 'plugin-ui-suite'),'links'=>['mandate'=>$mandate_id],'metadata'=>['source'=>'plugin_payments','type'=>'one_off']]], 'POST');
  }
  public function create_subscription(array $settings, $mandate_id, array $pending) {
    return $this->request('subscriptions', $settings, ['subscriptions'=>['amount'=>$this->minor_amount($pending['amount'], $pending['currency']),'currency'=>$pending['currency'],'name'=>__('Monthly donation', 'plugin-ui-suite'),'interval_unit'=>'monthly','links'=>['mandate'=>$mandate_id],'metadata'=>['source'=>'plugin_payments','type'=>'recurring']]], 'POST');
  }
  public function cancel_mandate(array $settings, $mandate_id) { return $this->request('mandates/'.rawurlencode($mandate_id).'/actions/cancel', $settings, ['data'=>new stdClass()], 'POST'); }
  private function minor_amount($amount, $currency) { $zero_decimal = ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF']; return in_array(strtoupper($currency), $zero_decimal, true) ? (int)round((float)$amount) : (int)round((float)$amount * 100); }
  private function request($endpoint, array $settings, array $body=[], $method='POST') {
    $token = trim((string)($settings['access_token'] ?? ''));
    if ($token === '') return new WP_Error('gocardless_missing_token', __('GoCardless access token is required.', 'plugin-ui-suite'));
    $response = wp_remote_request($this->base_url($settings).ltrim($endpoint, '/'), ['method'=>$method,'timeout'=>20,'headers'=>['Authorization'=>'Bearer '.$token,'GoCardless-Version'=>self::API_VERSION,'Content-Type'=>'application/json','Accept'=>'application/json'],'body'=>empty($body)?null:wp_json_encode($body)]);
    if (is_wp_error($response)) return new WP_Error('gocardless_request_failed', sprintf(__('GoCardless request failed: %s', 'plugin-ui-suite'), $response->get_error_message()));
    $code = (int) wp_remote_retrieve_response_code($response);
    $json = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) return new WP_Error('gocardless_api_error', sanitize_text_field($json['error']['message'] ?? __('GoCardless returned an error.', 'plugin-ui-suite')), ['status'=>$code]);
    return is_array($json) ? $json : new WP_Error('gocardless_invalid_response', __('GoCardless returned an invalid response.', 'plugin-ui-suite'));
  }
  private function base_url(array $settings) { return !empty($settings['sandbox_mode']) ? self::SANDBOX_API : self::LIVE_API; }
}
final class Plugin_SumUp_Payment_Provider extends Plugin_Abstract_Payment_Provider {
  const API_BASE = 'https://api.sumup.com/';
  public function __construct(){ $this->id='sumup'; $this->name='SumUp'; $this->capabilities=['subscriptions'=>false,'variable_subscriptions'=>false,'variable_one_off_amounts'=>true,'apple_pay'=>true,'google_pay'=>true,'fee_recovery'=>false,'saved_cards'=>false,'embedded_checkout'=>false]; $this->fields=['merchant_code'=>['label'=>'Merchant Code','type'=>'text','required'=>true],'api_key'=>['label'=>'API Key','type'=>'password','required'=>true],'sandbox_mode'=>['label'=>'Sandbox Mode','type'=>'checkbox','required'=>false]]; }
  public function validate_configuration(array $settings) { $status = parent::validate_configuration($settings); if (!$status['connected']) return $status; return ['connected'=>true,'message'=>!empty($settings['sandbox_mode']) ? __('SumUp sandbox API key is configured.', 'plugin-ui-suite') : __('SumUp live API key is configured.', 'plugin-ui-suite')]; }
  public function create_checkout(array $request, array $settings) {
    if (($request['type'] ?? 'one_off') === 'recurring') return new WP_Error('sumup_recurring_not_supported', __('SumUp checkout does not support recurring donations in this integration.', 'plugin-ui-suite'));
    $status = $this->validate_configuration($settings);
    if (empty($status['connected'])) return new WP_Error('sumup_not_configured', $status['message']);
    $amount = isset($request['amount']) ? (float)$request['amount'] : 0;
    if ($amount <= 0) return new WP_Error('sumup_invalid_amount', __('Please choose a valid donation amount.', 'plugin-ui-suite'));
    $currency = strtoupper(preg_replace('/[^a-zA-Z]/', '', $request['currency'] ?? 'GBP')) ?: 'GBP';
    $reference = 'plugin-' . wp_generate_uuid4();
    $checkout = $this->request('v0.1/checkouts', $settings, ['checkout_reference'=>$reference,'amount'=>(float)number_format($amount, 2, '.', ''),'currency'=>$currency,'merchant_code'=>sanitize_text_field($settings['merchant_code'] ?? ''),'description'=>__('Donation', 'plugin-ui-suite'),'redirect_url'=>esc_url_raw($request['success_url'] ?? home_url('/')),'hosted_checkout'=>['enabled'=>true]], 'POST');
    if (is_wp_error($checkout)) return $checkout;
    $url = $checkout['hosted_checkout_url'] ?? '';
    if (!$url) return new WP_Error('sumup_checkout_missing_url', __('SumUp did not return a hosted checkout URL.', 'plugin-ui-suite'));
    $methods = !empty($checkout['id']) ? $this->payment_methods($settings, $checkout['id']) : [];
    return ['url'=>esc_url_raw($url),'id'=>sanitize_text_field($checkout['id'] ?? ''),'provider'=>'sumup','payment_methods'=>$methods];
  }
  private function payment_methods(array $settings, $checkout_id) {
    $methods = $this->request('v0.1/checkouts/'.rawurlencode($checkout_id).'/payment-methods', $settings, [], 'GET');
    if (is_wp_error($methods) || empty($methods['items']) || !is_array($methods['items'])) return [];
    return array_values(array_filter(array_map(function($method){ return sanitize_key($method['id'] ?? ''); }, $methods['items'])));
  }
  private function request($endpoint, array $settings, array $body=[], $method='POST') {
    $key = trim((string)($settings['api_key'] ?? ''));
    if ($key === '') return new WP_Error('sumup_missing_key', __('SumUp API key is required.', 'plugin-ui-suite'));
    $args = ['method'=>$method,'timeout'=>20,'headers'=>['Authorization'=>'Bearer '.$key,'Content-Type'=>'application/json','Accept'=>'application/json']];
    if ($method !== 'GET') $args['body'] = wp_json_encode($body);
    $response = wp_remote_request(self::API_BASE.ltrim($endpoint, '/'), $args);
    if (is_wp_error($response)) return new WP_Error('sumup_request_failed', sprintf(__('SumUp request failed: %s', 'plugin-ui-suite'), $response->get_error_message()));
    $code = (int) wp_remote_retrieve_response_code($response);
    $json = json_decode((string) wp_remote_retrieve_body($response), true);
    if ($code < 200 || $code >= 300) return new WP_Error('sumup_api_error', sanitize_text_field($json['message'] ?? $json['error_message'] ?? __('SumUp returned an error while creating checkout.', 'plugin-ui-suite')), ['status'=>$code]);
    return is_array($json) ? $json : new WP_Error('sumup_invalid_response', __('SumUp returned an invalid response.', 'plugin-ui-suite'));
  }
}


final class Plugin_Payment_Gateway_Manager {
  private $providers = [];
  public static function default_capabilities() { return ['subscriptions'=>false,'variable_subscriptions'=>false,'variable_one_off_amounts'=>false,'apple_pay'=>false,'google_pay'=>false,'gift_aid'=>false,'fee_recovery'=>false,'saved_cards'=>false,'embedded_checkout'=>false]; }
  public function __construct() {
    foreach ([new Plugin_Stripe_Payment_Provider(), new Plugin_PayPal_Payment_Provider(), new Plugin_Square_Payment_Provider(), new Plugin_GoCardless_Payment_Provider(), new Plugin_SumUp_Payment_Provider()] as $provider) $this->register($provider);
    /**
     * Fires when the payment gateway manager is ready for provider registration.
     *
     * @param Plugin_Payment_Gateway_Manager $manager Gateway manager.
     */
    do_action('plugin_payments_register_providers', $this);
  }
  public function register(Plugin_Payment_Provider_Interface $provider) { $this->providers[$provider->get_id()] = $provider; }
  public function unregister($provider_id) { unset($this->providers[sanitize_key($provider_id)]); }
  public function all() {
    /**
     * Filters the registered payment providers.
     *
     * @param array $providers Provider objects keyed by provider ID.
     */
    $providers = apply_filters('plugin_payments_providers', $this->providers);
    return is_array($providers) ? $providers : [];
  }
  public function get($id) { $all = $this->all(); return $all[$id] ?? reset($all); }
  public function create_checkout(array $request, array $settings) {
    $provider = $this->get($settings['active_provider'] ?? 'stripe');
    if (!$provider) return new WP_Error('no_provider', __('No payment provider is available.', 'plugin-ui-suite'));
    /**
     * Allows extensions to fully handle checkout before the provider adapter runs.
     *
     * Return null to continue with the active provider, an array with a checkout URL
     * to complete the request, or WP_Error to stop checkout.
     *
     * @param null|array|WP_Error $result   Checkout result override.
     * @param array               $request  Normalized checkout request.
     * @param array               $settings Full module settings.
     * @param Plugin_Payment_Provider_Interface $provider Active provider.
     */
    $handled = apply_filters('plugin_payments_custom_checkout_handler', null, $request, $settings, $provider);
    if (null !== $handled) return $handled;
    /**
     * Filters the checkout request passed to the provider adapter.
     *
     * @param array $request Checkout request.
     * @param array $settings Full module settings.
     * @param Plugin_Payment_Provider_Interface $provider Active provider.
     */
    $request = apply_filters('plugin_payments_checkout_request', $request, $settings, $provider);
    $result = $provider->create_checkout($request, $settings['provider_settings'][$provider->get_id()] ?? []);
    /**
     * Filters the provider checkout result.
     *
     * @param array|WP_Error $result Provider result.
     * @param array          $request Checkout request.
     * @param array          $settings Full module settings.
     * @param Plugin_Payment_Provider_Interface $provider Active provider.
     */
    return apply_filters('plugin_payments_checkout_result', $result, $request, $settings, $provider);
  }
}

if (!function_exists('registerPaymentProvider')) {
  function registerPaymentProvider(Plugin_Payment_Provider_Interface $provider) { Plugin_Payments_Module::gateway_manager()->register($provider); }
}
if (!function_exists('unregisterPaymentProvider')) {
  function unregisterPaymentProvider($provider_id) { Plugin_Payments_Module::gateway_manager()->unregister($provider_id); }
}
if (!function_exists('registerPaymentCampaign')) {
  function registerPaymentCampaign($slug, array $campaign) { Plugin_Payments_Module::register_campaign($slug, $campaign); }
}
if (!function_exists('registerPaymentType')) {
  function registerPaymentType($type, array $definition) { Plugin_Payments_Module::register_payment_type($type, $definition); }
}

final class Plugin_Payments_Module {
  const OPTION_KEY = 'plugin_payments_settings_v1';
  const AUDIT_KEY = 'plugin_payments_audit_v1';
  const WEBHOOK_EVENTS_KEY = 'plugin_payments_webhook_events_v1';
  const PAYMENT_EVENTS_KEY = 'plugin_payments_payment_events_v1';
  const SUBSCRIPTION_EVENTS_KEY = 'plugin_payments_subscription_events_v1';
  const GOCARDLEPS_PENDING_KEY = 'plugin_payments_gocardless_pending_v1';
  const GIFT_AID_KEY = 'plugin_payments_gift_aid_v1';
  private const SHORTCODE = 'donation_widget';
  private const GALLERY_SHORTCODE = 'donation_campaign_gallery';
  private static $gallery_sequence = 0;
  private static $registered_campaigns = [];
  private static $registered_payment_types = [];
  public static function register_campaign($slug, array $campaign) {
    $slug = sanitize_key($slug);
    if ($slug !== '') self::$registered_campaigns[$slug] = $campaign;
  }
  public static function register_payment_type($type, array $definition) {
    $type = sanitize_key($type);
    if ($type !== '') self::$registered_payment_types[$type] = $definition;
  }
  public static function payment_types() {
    $types = array_merge([
      'one_off'=>['label'=>__('One-off','plugin-ui-suite'),'settings_key'=>'one_off','recurring'=>false],
      'recurring'=>['label'=>__('Monthly','plugin-ui-suite'),'settings_key'=>'recurring','recurring'=>true],
    ], self::$registered_payment_types);
    /**
     * Filters payment type definitions available to checkout and extensions.
     *
     * @param array $types Payment type definitions keyed by type ID.
     */
    return apply_filters('plugin_payments_payment_types', $types);
  }

  public static function register_registry_metadata() {
    if (!class_exists('Plugin_UI_Suite_Registry')) return;
    Plugin_UI_Suite_Registry::register_module('payments', ['name'=>'Payments','description'=>'Donation providers, campaigns, Gift Aid, fee recovery, transactions and reports.','icon'=>'money-alt','flags'=>['installed'=>true,'enabled'=>true,'hidden'=>false,'experimental'=>false,'beta'=>false,'deprecated'=>false,'future_premium'=>false]]);
    foreach (self::gateway_manager()->all() as $id=>$provider) {
      Plugin_UI_Suite_Registry::register('integrations', 'payment_'.$id, ['module'=>'payments','type'=>'payment_provider','name'=>$provider->get_name(),'configuration_fields'=>$provider->get_configuration_fields(),'capabilities'=>$provider->get_capabilities(),'supported_features'=>array_keys(array_filter($provider->get_capabilities())),'conditional_settings'=>['active_provider'=>$id]]);
    }
    $defaults = self::defaults();
    $settings = [
      'active_provider'=>['label'=>'Active payment provider','field_type'=>'select','options'=>array_map(function($p){ return $p->get_name(); }, self::gateway_manager()->all()),'page'=>'providers','section'=>'providers','search_keywords'=>['Stripe','PayPal','Square','GoCardless','SumUp','provider']],
      'general_enabled'=>['label'=>'Enable payments','field_type'=>'checkbox','page'=>'general','section'=>'general','field_id'=>'enabled','default'=>$defaults['general']['enabled'],'description'=>'Allow donation checkout from public widgets.'],
      'general_currency'=>['label'=>'Currency','field_type'=>'text','page'=>'general','section'=>'general','field_id'=>'currency','default'=>$defaults['general']['currency'],'search_keywords'=>['currency','GBP','USD','EUR']],
      'general_title'=>['label'=>'Widget title','field_type'=>'text','page'=>'widget','section'=>'content','field_id'=>'title','default'=>$defaults['general']['title'],'search_keywords'=>['widget','donation']],
      'general_subtitle'=>['label'=>'Widget subtitle','field_type'=>'text','page'=>'widget','section'=>'content','field_id'=>'subtitle','default'=>$defaults['general']['subtitle'],'search_keywords'=>['widget','donation']],
      'gift_aid_enabled'=>['label'=>'Enable Gift Aid','field_type'=>'checkbox','page'=>'gift-aid','section'=>'gift_aid','field_id'=>'enabled','default'=>$defaults['gift_aid']['enabled'],'search_keywords'=>['Gift Aid']],
      'gift_aid_wording'=>['label'=>'Gift Aid wording','field_type'=>'text','page'=>'gift-aid','section'=>'gift_aid','field_id'=>'wording','default'=>$defaults['gift_aid']['wording'],'search_keywords'=>['Gift Aid']],
      'fee_recovery_enabled'=>['label'=>'Enable fee recovery','field_type'=>'checkbox','page'=>'fees','section'=>'fee_recovery','field_id'=>'enabled','default'=>$defaults['fee_recovery']['enabled'],'search_keywords'=>['fees','cover fees']],
      'fee_recovery_payer'=>['label'=>'Who covers fees?','field_type'=>'select','page'=>'fees','section'=>'fee_recovery','field_id'=>'payer','default'=>$defaults['fee_recovery']['payer'],'options'=>['rescue'=>'Rescue absorbs fees','donor'=>'Donor covers fees'],'search_keywords'=>['fees','donor covers fees']],
      'appearance_primary'=>['label'=>'Primary colour','field_type'=>'color','page'=>'appearance','section'=>'appearance','field_id'=>'primary','default'=>$defaults['appearance']['primary'],'search_keywords'=>['appearance','colour']],
      'appearance_continue_accent'=>['label'=>'Continue button accent colour','field_type'=>'color','page'=>'appearance','section'=>'appearance','field_id'=>'continue_accent','default'=>'','search_keywords'=>['accent','continue','button','colour']],
    ];
    foreach ($settings as $id=>$meta) {
      $module_section = explode('_', $id, 2)[0];
      Plugin_UI_Suite_Registry::register_setting('payments_'.$id, $meta + ['module'=>'payments','field_id'=>$meta['field_id'] ?? $id,'default'=>$meta['default'] ?? '']);
    }
    foreach (['dashboard'=>'Dashboard','general'=>'General','providers'=>'Providers','campaigns'=>'Campaigns','widget'=>'Donation Widget','gift-aid'=>'Gift Aid','fees'=>'Cover Fees','appearance'=>'Appearance','embed'=>'Embed','transactions'=>'Transactions','reports'=>'Reports','diagnostics'=>'Diagnostics','help'=>'Help'] as $i=>$label) Plugin_UI_Suite_Registry::register_navigation('payments_'.$i, ['context'=>'payments','module'=>'payments','slug'=>$i,'label'=>$label,'order'=>count(Plugin_UI_Suite_Registry::navigation_items('payments'))]);
  }

  public static function init() { Plugin_Stripe_Donation_Return::register(); Plugin_Donation_Campaign_Permalinks::register(); self::register_registry_metadata(); add_action('admin_init',[__CLASS__,'register_settings']); add_action('rest_api_init',[__CLASS__,'register_rest_routes']); add_action('admin_enqueue_scripts',[__CLASS__,'enqueue_admin_assets']); add_action('wp_ajax_plugin_payments_checkout',[__CLASS__,'handle_checkout']); add_action('wp_ajax_nopriv_plugin_payments_checkout',[__CLASS__,'handle_checkout']); add_action('admin_post_plugin_payments_export_gift_aid',[__CLASS__,'export_gift_aid']); add_shortcode(self::SHORTCODE,[__CLASS__,'render_shortcode']); add_shortcode(self::GALLERY_SHORTCODE,[__CLASS__,'render_campaign_gallery']); add_action('init',[__CLASS__,'register_block']); add_action('wp_enqueue_scripts',[__CLASS__,'conditionally_enqueue_frontend_assets']); }
  public static function gateway_manager() { static $m; if (!$m) $m = new Plugin_Payment_Gateway_Manager(); return $m; }
  public static function defaults() { return ['active_provider'=>'stripe','provider_settings'=>[],'general'=>['enabled'=>1,'test_mode'=>1,'live_mode'=>0,'default_type'=>'one_off','currency'=>'GBP','success_url'=>home_url('/thank-you/'),'cancel_url'=>home_url('/'),'button_text'=>'Continue','thank_you_message'=>'Thank you for your support.','enable_campaigns'=>1,'title'=>'Support our work','subtitle'=>'Choose an amount that works for you','intro_text'=>'','learn_more_url'=>''],'one_off'=>['enabled'=>1,'allow_custom'=>1,'min'=>1,'max'=>10000,'default'=>5,'presets'=>[['amount'=>'3','description'=>'Makes a small contribution'],['amount'=>'5','description'=>'Supports essential work'],['amount'=>'10','description'=>'Helps fund ongoing services'],['amount'=>'17.50','description'=>'Creates meaningful impact']]],'recurring'=>['enabled'=>1,'allow_custom'=>1,'min'=>1,'max'=>1000,'default'=>5,'presets'=>[['amount'=>'3','description'=>'Provides steady monthly support'],['amount'=>'5','description'=>'Funds reliable monthly help'],['amount'=>'10','description'=>'Sustains ongoing work'],['amount'=>'17.50','description'=>'Creates lasting impact']]],'campaigns'=>[],'gift_aid'=>['enabled'=>0,'wording'=>'Add Gift Aid to this donation.','declaration'=>'I confirm I am a UK taxpayer and want this charity to reclaim Gift Aid on my donation.','required'=>0,'store_declaration'=>1],'fee_recovery'=>['enabled'=>0,'payer'=>'rescue','override_defaults'=>0,'percentage'=>'','fixed'=>'','wording'=>'I would like to cover payment processing fees.'],'appearance'=>['primary'=>'#401268','continue_accent'=>'','background'=>'#ffffff','text'=>'#1f2937','font_family'=>'','button_style'=>'rounded','spacing'=>16,'radius'=>16,'shadow'=>1,'mode'=>'light','show_logo'=>0,'hide_widget_title'=>0,'hide_widget_header'=>0,'transparent_widget_background'=>0,'hide_campaign_filter_container'=>0,'hide_campaign_embed_title'=>0,'campaign_card_button_alignment'=>'right','campaign_status_button_alignment'=>'left']]; }
  public static function settings() {
    $settings = self::merge_settings(get_option(self::OPTION_KEY, []), self::defaults());
    $settings['campaigns'] = self::registered_campaigns($settings['campaigns'] ?? []);
    /**
     * Filters loaded payment settings after defaults are merged.
     *
     * @param array $settings Complete payment settings.
     */
    return apply_filters('plugin_payments_settings', $settings);
  }
  private static function merge_settings($settings, $defaults) {
    if (!is_array($settings)) return $defaults;
    foreach ($defaults as $key => $value) {
      if (is_array($value)) $settings[$key] = self::merge_settings($settings[$key] ?? [], $value);
      elseif (!array_key_exists($key, $settings)) $settings[$key] = $value;
    }
    return $settings;
  }
  private static function registered_campaigns($campaigns) {
    $campaigns = is_array($campaigns) ? $campaigns : [];
    foreach (self::$registered_campaigns as $slug=>$campaign) $campaigns[$slug] = self::sanitize_registered_campaign($slug, $campaign);
    /**
     * Filters reusable campaigns available to shortcodes and checkout.
     *
     * @param array $campaigns Campaign definitions keyed by campaign slug.
     */
    $campaigns = apply_filters('plugin_payments_campaigns', $campaigns);
    $clean = [];
    foreach ((array)$campaigns as $slug=>$campaign) $clean[sanitize_key($slug)] = self::sanitize_registered_campaign($slug, (array)$campaign);
    return array_filter($clean);
  }
  private static function sanitize_registered_campaign($slug, array $campaign) {
    $campaign['slug'] = sanitize_key($campaign['slug'] ?? $slug);
    $sanitized = self::sanitize_campaigns([$campaign]);
    return $sanitized[$campaign['slug']] ?? [];
  }
  public static function register_settings() {
    register_setting('plugin_payments_settings', self::OPTION_KEY, ['type'=>'array','sanitize_callback'=>[__CLASS__,'sanitize_settings'],'default'=>self::defaults()]);
    /**
     * Fires after Payments registers its Settings API option.
     */
    do_action('plugin_payments_register_settings');
  }
  private static function admin_capability() {
    /**
     * Filters the capability required to manage Payments settings.
     *
     * @param string $capability WordPress capability.
     */
    return apply_filters('plugin_payments_admin_capability', 'manage_options');
  }
  public static function conditionally_enqueue_frontend_assets() {
    if (!is_singular()) return;
    $post = get_queried_object();
    if (!$post || empty($post->post_content)) return;
    if (!has_shortcode($post->post_content, self::SHORTCODE) && !has_shortcode($post->post_content, self::GALLERY_SHORTCODE) && !has_block('asm-suite/donation-widget', $post)) return;
    self::enqueue_frontend_assets();
  }
  public static function enqueue_frontend_assets() {
    if (wp_script_is('plugin-payments', 'enqueued')) return;
    wp_enqueue_style('rescue-plugin-suite-utilities', PLUGIN_SUITE_URL . 'assets/css/utilities.css', [], PLUGIN_SUITE_VERSION);
    wp_enqueue_style('rescue-plugin-suite-frontend', PLUGIN_SUITE_URL . 'assets/css/frontend.css', ['rescue-plugin-suite-utilities'], PLUGIN_SUITE_VERSION);
    wp_enqueue_style('plugin-payments', PLUGIN_SUITE_URL.'assets/css/payments.css', [], PLUGIN_SUITE_VERSION);
    wp_enqueue_script('plugin-payments', PLUGIN_SUITE_URL.'assets/js/payments.js', [], PLUGIN_SUITE_VERSION, true);
    $config = ['ajaxUrl'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('plugin_payments_checkout')];
    /**
     * Filters frontend JavaScript configuration for the donation widget.
     *
     * @param array $config Localized script data.
     */
    wp_localize_script('plugin-payments','PluginPayments',apply_filters('plugin_payments_frontend_config', $config));
    /**
     * Fires after Payments frontend assets are enqueued.
     */
    do_action('plugin_payments_enqueue_assets');
  }
  public static function enqueue_admin_assets($hook) {
    if (!in_array($hook, ['toplevel_page_plugin-ui-suite','settings_page_plugin-ui-suite'], true) || ($_GET['tab'] ?? '') !== 'payments') return;
    self::enqueue_frontend_assets();
    if (($_GET['payments_section'] ?? '') === 'campaigns') {
      wp_enqueue_media();
      wp_enqueue_script('rps-campaign-photos-admin', PLUGIN_SUITE_URL.'assets/js/campaign-photos-admin.js', ['media-editor'], PLUGIN_SUITE_VERSION, true);
      wp_localize_script('rps-campaign-photos-admin', 'RPSCampaignPhotos', [
        'pick'=>__('Choose campaign photos','plugin-ui-suite'),
        'select'=>__('Add selected photos','plugin-ui-suite'),
        'up'=>__('Move up','plugin-ui-suite'),
        'down'=>__('Move down','plugin-ui-suite'),
        'remove'=>__('Remove photo','plugin-ui-suite'),
      ]);
    }
  }
  public static function register_block() { if (function_exists('register_block_type')) register_block_type('asm-suite/donation-widget',['api_version'=>2,'title'=>'Payments Donation Widget','category'=>'widgets','attributes'=>['campaign'=>['type'=>'string'],'default'=>['type'=>'string'],'theme'=>['type'=>'string']],'render_callback'=>function($a=[]){ return self::render_shortcode($a); }]); }
  public static function register_rest_routes() { register_rest_route('plugin-payments/v1','/stripe-webhook',['methods'=>'POST','callback'=>[__CLASS__,'handle_stripe_webhook'],'permission_callback'=>'__return_true']); register_rest_route('plugin-payments/v1','/paypal-webhook',['methods'=>'POST','callback'=>[__CLASS__,'handle_paypal_webhook'],'permission_callback'=>'__return_true']); register_rest_route('plugin-payments/v1','/gocardless-webhook',['methods'=>'POST','callback'=>[__CLASS__,'handle_gocardless_webhook'],'permission_callback'=>'__return_true']); register_rest_route('plugin-payments/v1','/gocardless-return',['methods'=>'GET','callback'=>[__CLASS__,'handle_gocardless_return'],'permission_callback'=>'__return_true']); }
  public static function sanitize_settings($input) {
    $input = is_array($input) ? wp_unslash($input) : [];
    $clean = self::settings();
    $providers = self::gateway_manager()->all();
    // Integrations submits one provider, while Donations submits its own settings.
    // A provider-only save must not reset donation options or other credentials.
    if (array_key_exists('_integration_provider', $input)) {
      $id = is_scalar($input['_integration_provider']) ? sanitize_key((string)$input['_integration_provider']) : '';
      $values = $input['provider_settings'][$id] ?? null;
      if (!isset($providers[$id]) || !is_array($values)) return $clean;
      $clean['provider_settings'][$id] = self::sanitize_provider_settings($clean['provider_settings'][$id] ?? [], $values, $providers[$id]);
      self::audit('integration_saved', ['provider'=>$id]);
      return apply_filters('plugin_payments_sanitized_settings', $clean, $input);
    }
    $active = sanitize_key($input['active_provider'] ?? $clean['active_provider']);
    $clean['active_provider'] = isset($providers[$active]) ? $active : (isset($providers['stripe']) ? 'stripe' : (string) array_key_first($providers));
    foreach ($providers as $id=>$provider) {
      if (!isset($input['provider_settings'][$id]) || !is_array($input['provider_settings'][$id])) continue;
      $clean['provider_settings'][$id] = self::sanitize_provider_settings($clean['provider_settings'][$id] ?? [], $input['provider_settings'][$id], $provider);
    }
    if (isset($input['general']) && is_array($input['general'])) {
      $g=$input['general'];
      foreach(['title','subtitle','intro_text','button_text','thank_you_message'] as $k) $clean['general'][$k]=sanitize_text_field($g[$k]??$clean['general'][$k]);
      foreach(['success_url','cancel_url','learn_more_url'] as $k) $clean['general'][$k]=esc_url_raw($g[$k]??$clean['general'][$k]);
      $clean['general']['enabled']=!empty($g['enabled'])?1:0;
      $clean['general']['test_mode']=!empty($g['test_mode'])?1:0;
      $clean['general']['live_mode']=!empty($g['live_mode'])?1:0;
      $clean['general']['enable_campaigns']=!empty($g['enable_campaigns'])?1:0;
      $clean['general']['currency']=preg_replace('/[^A-Z]/','',strtoupper($g['currency']??$clean['general']['currency'])) ?: 'GBP';
      $clean['general']['default_type']=in_array(($g['default_type']??$clean['general']['default_type']),['one_off','recurring'],true)?($g['default_type']??$clean['general']['default_type']):'one_off';
    }
    foreach(['one_off','recurring'] as $section){
      if (!isset($input[$section]) || !is_array($input[$section])) continue;
      $in=$input[$section];
      $clean[$section]['enabled']=!empty($in['enabled'])?1:0;
      $clean[$section]['allow_custom']=!empty($in['allow_custom'])?1:0;
      foreach(['min','max','default'] as $k) $clean[$section][$k]=max(0,(float)($in[$k]??$clean[$section][$k]));
      $clean[$section]['presets']=[];
      foreach(($in['presets']??[]) as $row){
        if (!is_array($row) || !is_numeric($row['amount']??'')) continue;
        $clean[$section]['presets'][]=['amount'=>(string)max(0,(float)$row['amount']),'description'=>sanitize_text_field($row['description']??''),'icon'=>sanitize_text_field($row['icon']??''),'colour'=>sanitize_hex_color($row['colour']??'') ?: '#401268','campaign'=>sanitize_key($row['campaign']??'')];
      }
    }
    if (array_key_exists('campaigns', $input)) $clean['campaigns']=self::sanitize_campaigns($input['campaigns'], $clean['campaigns'] ?? []);
    if (isset($input['gift_aid']) && is_array($input['gift_aid'])) {
      $ga=$input['gift_aid'];
      $clean['gift_aid']['enabled']=!empty($ga['enabled'])?1:0;
      $clean['gift_aid']['required']=!empty($ga['required'])?1:0;
      $clean['gift_aid']['store_declaration']=!empty($ga['store_declaration'])?1:0;
      $clean['gift_aid']['wording']=sanitize_text_field($ga['wording']??$clean['gift_aid']['wording']);
      $clean['gift_aid']['declaration']=sanitize_textarea_field($ga['declaration']??$clean['gift_aid']['declaration']);
    }
    if (isset($input['fee_recovery']) && is_array($input['fee_recovery'])) {
      $fr=$input['fee_recovery'];
      $clean['fee_recovery']['enabled']=!empty($fr['enabled'])?1:0;
      $clean['fee_recovery']['payer']=in_array(($fr['payer']??$clean['fee_recovery']['payer']), ['rescue','donor'], true) ? ($fr['payer']??$clean['fee_recovery']['payer']) : 'rescue';
      $clean['fee_recovery']['override_defaults']=!empty($fr['override_defaults'])?1:0;
      $clean['fee_recovery']['percentage']=$clean['fee_recovery']['override_defaults'] ? (string)max(0,(float)($fr['percentage']??0)) : '';
      $clean['fee_recovery']['fixed']=$clean['fee_recovery']['override_defaults'] ? (string)max(0,(float)($fr['fixed']??0)) : '';
      $clean['fee_recovery']['wording']=sanitize_text_field($fr['wording']??$clean['fee_recovery']['wording']);
    }
    if (isset($input['appearance']) && is_array($input['appearance'])) {
      $a=$input['appearance'];
      foreach(['primary','background','text'] as $k) $clean['appearance'][$k]=sanitize_hex_color($a[$k]??$clean['appearance'][$k]) ?: $clean['appearance'][$k];
      if (array_key_exists('custom_continue_accent', $a)) {
        $accent = $a['continue_accent'] ?? '';
        $clean['appearance']['continue_accent'] = !empty($a['custom_continue_accent']) && is_string($accent) ? (sanitize_hex_color($accent) ?: '') : '';
      }
      $clean['appearance']['font_family']=sanitize_text_field($a['font_family']??$clean['appearance']['font_family']);
      $clean['appearance']['button_style']=in_array(($a['button_style']??$clean['appearance']['button_style']),['rounded','square','pill'],true)?($a['button_style']??$clean['appearance']['button_style']):'rounded';
      $clean['appearance']['spacing']=max(0,min(64,(int)($a['spacing']??16)));
      $clean['appearance']['radius']=max(0,min(48,(int)($a['radius']??16)));
      $clean['appearance']['shadow']=!empty($a['shadow'])?1:0;
      $clean['appearance']['mode']=($a['mode']??'light')==='dark'?'dark':'light';
      $clean['appearance']['show_logo']=!empty($a['show_logo'])?1:0;
      foreach (['hide_widget_title','hide_widget_header','transparent_widget_background','hide_campaign_filter_container','hide_campaign_embed_title'] as $key) {
        if (array_key_exists($key, $a)) $clean['appearance'][$key] = !empty($a[$key]) ? 1 : 0;
      }
      foreach (['campaign_card_button_alignment','campaign_status_button_alignment'] as $key) {
        if (isset($a[$key]) && in_array($a[$key], ['left','centre','right'], true)) $clean['appearance'][$key] = $a[$key];
      }
    }
    self::audit('settings_saved',['provider'=>$clean['active_provider']]);
    return apply_filters('plugin_payments_sanitized_settings',$clean,$input);
  }
  private static function sanitize_provider_settings($current, array $input, Plugin_Payment_Provider_Interface $provider) {
    $clean = is_array($current) ? $current : [];
    $clean['enabled'] = !empty($input['enabled']) ? 1 : 0;
    foreach ($provider->get_configuration_fields() as $key=>$field) {
      $type = $field['type'] ?? 'text';
      if ($type === 'checkbox') { $clean[$key] = !empty($input[$key]) ? 1 : 0; continue; }
      if (!array_key_exists($key, $input) || !is_scalar($input[$key])) continue;
      $value = sanitize_text_field((string)$input[$key]);
      if ($type !== 'password' || $value !== '') $clean[$key] = $value;
    }
    return $clean;
  }

  public static function audit($event,$data=[]) {
    $entry = array_merge(['time'=>current_time('mysql'),'event'=>sanitize_key($event),'user'=>get_current_user_id()],['data'=>$data]);
    $log = get_option(self::AUDIT_KEY, []);
    $log[] = $entry;
    update_option(self::AUDIT_KEY, array_slice($log, -100), false);
    /**
     * Fires after a Payments audit entry is written.
     *
     * @param array $entry Audit entry.
     */
    do_action('plugin_payments_audit_logged', $entry);
  }
  public static function store_gocardless_pending_flow($session_token, array $pending) {
    $flows = get_option(self::GOCARDLEPS_PENDING_KEY, []);
    $flows[sanitize_text_field($session_token)] = self::sanitize_event_data($pending);
    foreach ($flows as $token=>$flow) if (!empty($flow['created_at']) && (int)$flow['created_at'] < time() - DAY_IN_SECONDS) unset($flows[$token]);
    update_option(self::GOCARDLEPS_PENDING_KEY, array_slice($flows, -200, null, true), false);
  }
  public static function handle_gocardless_return($request) {
    $session_token = sanitize_text_field($request->get_param('session_token') ?? '');
    $redirect_flow_id = sanitize_text_field($request->get_param('redirect_flow_id') ?? '');
    $flows = get_option(self::GOCARDLEPS_PENDING_KEY, []);
    $pending = $flows[$session_token] ?? null;
    if (!$pending || $redirect_flow_id === '') return new WP_REST_Response(['message'=>__('GoCardless mandate session was not found.', 'plugin-ui-suite')], 400);
    $settings = self::settings();
    $provider = self::gateway_manager()->get('gocardless');
    if (!$provider instanceof Plugin_GoCardless_Payment_Provider) return new WP_REST_Response(['message'=>__('GoCardless provider is not available.', 'plugin-ui-suite')], 400);
    $gc_settings = $settings['provider_settings']['gocardless'] ?? [];
    $flow = $provider->complete_redirect_flow($gc_settings, $redirect_flow_id, $session_token);
    if (is_wp_error($flow)) { wp_safe_redirect(add_query_arg('gocardless_error', rawurlencode($flow->get_error_message()), $pending['cancel_url'])); exit; }
    $mandate_id = sanitize_text_field($flow['links']['mandate'] ?? '');
    if ($mandate_id === '') { wp_safe_redirect(add_query_arg('gocardless_error', rawurlencode(__('GoCardless did not return a mandate.', 'plugin-ui-suite')), $pending['cancel_url'])); exit; }
    self::record_subscription_event($mandate_id, 'mandate_created', 'gocardless-return-'.$redirect_flow_id, ['provider'=>'gocardless','redirect_flow'=>$redirect_flow_id,'customer'=>$flow['links']['customer'] ?? ''], 'gocardless');
    $result = ($pending['type'] ?? 'one_off') === 'recurring' ? $provider->create_subscription($gc_settings, $mandate_id, $pending) : $provider->create_payment($gc_settings, $mandate_id, $pending);
    if (is_wp_error($result)) { wp_safe_redirect(add_query_arg('gocardless_error', rawurlencode($result->get_error_message()), $pending['cancel_url'])); exit; }
    unset($flows[$session_token]); update_option(self::GOCARDLEPS_PENDING_KEY, $flows, false);
    if (($pending['type'] ?? 'one_off') === 'recurring') self::record_subscription_event(sanitize_text_field($result['subscriptions']['id'] ?? $mandate_id), 'created', 'gocardless-return-'.$redirect_flow_id, ['provider'=>'gocardless','mandate'=>$mandate_id], 'gocardless');
    else self::record_payment_event(sanitize_text_field($result['payments']['id'] ?? $mandate_id), 'created', 'gocardless-return-'.$redirect_flow_id, ['provider'=>'gocardless','mandate'=>$mandate_id], 'gocardless');
    wp_safe_redirect($pending['success_url']); exit;
  }
  public static function handle_gocardless_webhook($request) {
    $settings = self::settings();
    $gc = $settings['provider_settings']['gocardless'] ?? [];
    $secret = trim((string)($gc['webhook_secret'] ?? ''));
    if ($secret === '') return new WP_REST_Response(['message'=>__('GoCardless webhook secret is not configured.', 'plugin-ui-suite')], 400);
    $payload = method_exists($request, 'get_body') ? $request->get_body() : file_get_contents('php://input');
    $signature = isset($_SERVER['HTTP_WEBHOOK_SIGNATURE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_WEBHOOK_SIGNATURE'])) : '';
    if (!self::verify_gocardless_signature($payload, $signature, $secret)) return new WP_REST_Response(['message'=>__('Invalid GoCardless webhook signature.', 'plugin-ui-suite')], 498);
    $body = json_decode((string)$payload, true);
    if (!is_array($body) || empty($body['events']) || !is_array($body['events'])) return new WP_REST_Response(['message'=>__('Invalid GoCardless webhook payload.', 'plugin-ui-suite')], 400);
    foreach ($body['events'] as $event) {
      $event_id = sanitize_text_field($event['id'] ?? md5(wp_json_encode($event)));
      if (self::webhook_event_processed($event_id)) { self::audit('gocardless_webhook_duplicate', ['event_id'=>$event_id]); continue; }
      $resource_type = sanitize_key($event['resource_type'] ?? '');
      $action = sanitize_key($event['action'] ?? '');
      $links = is_array($event['links'] ?? null) ? $event['links'] : [];
      if ($resource_type === 'payments') self::record_payment_event(sanitize_text_field($links['payment'] ?? $event_id), $action, $event_id, ['provider'=>'gocardless','cause'=>$event['details']['cause'] ?? '', 'description'=>$event['details']['description'] ?? '', 'mandate'=>$links['mandate'] ?? ''], 'gocardless');
      elseif ($resource_type === 'subscriptions') self::record_subscription_event(sanitize_text_field($links['subscription'] ?? $event_id), $action, $event_id, ['provider'=>'gocardless','cause'=>$event['details']['cause'] ?? '', 'description'=>$event['details']['description'] ?? ''], 'gocardless');
      elseif ($resource_type === 'mandates') self::record_subscription_event(sanitize_text_field($links['mandate'] ?? $event_id), 'mandate_'.$action, $event_id, ['provider'=>'gocardless','cause'=>$event['details']['cause'] ?? '', 'description'=>$event['details']['description'] ?? ''], 'gocardless');
      else self::audit('gocardless_webhook_ignored', ['event_id'=>$event_id,'resource_type'=>$resource_type,'action'=>$action]);
      self::mark_webhook_event_processed($event_id, 'gocardless:'.$resource_type.'.'.$action);
    }
    return new WP_REST_Response(['received'=>true], 200);
  }
  private static function verify_gocardless_signature($payload, $signature, $secret) {
    return $payload !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $payload, $secret), $signature);
  }
  public static function handle_paypal_webhook($request) {
    $settings = self::settings();
    $paypal = $settings['provider_settings']['paypal'] ?? [];
    $webhook_id = trim((string)($paypal['webhook_id'] ?? ''));
    if ($webhook_id === '') return new WP_REST_Response(['message'=>__('PayPal webhook ID is not configured.', 'plugin-ui-suite')], 400);
    $payload = method_exists($request, 'get_body') ? $request->get_body() : file_get_contents('php://input');
    $event = json_decode((string)$payload, true);
    if (!is_array($event) || empty($event['event_type'])) return new WP_REST_Response(['message'=>__('Invalid PayPal webhook payload.', 'plugin-ui-suite')], 400);
    if (!self::verify_paypal_webhook($paypal, $webhook_id, $event)) return new WP_REST_Response(['message'=>__('Invalid PayPal webhook signature.', 'plugin-ui-suite')], 400);
    $event_id = sanitize_text_field($event['id'] ?? ($event['event_type'].'-'.($event['resource']['id'] ?? md5((string)$payload))));
    if (self::webhook_event_processed($event_id)) { self::audit('paypal_webhook_duplicate', ['event_id'=>$event_id,'type'=>sanitize_text_field($event['event_type'])]); return new WP_REST_Response(['received'=>true,'duplicate'=>true], 200); }
    $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
    $type = sanitize_text_field($event['event_type']);
    switch ($type) {
      case 'CHECKOUT.ORDER.APPROVED':
      case 'CHECKOUT.ORDER.COMPLETED':
        self::record_payment_event(sanitize_text_field($resource['id'] ?? $event_id), strtolower(str_replace('CHECKOUT.ORDER.', '', $type)), $event_id, ['provider'=>'paypal','mode'=>!empty($paypal['sandbox_mode'])?'test':'live','payer'=>$resource['payer']['payer_id'] ?? '', 'status'=>$resource['status'] ?? ''], 'paypal');
        break;
      case 'PAYMENT.CAPTURE.COMPLETED':
      case 'PAYMENT.CAPTURE.DENIED':
      case 'PAYMENT.CAPTURE.DECLINED':
      case 'PAYMENT.CAPTURE.REFUNDED':
      case 'PAYMENT.CAPTURE.REVERSED':
      case 'PAYMENT.CAPTURE.PENDING':
        self::record_payment_event(sanitize_text_field($resource['id'] ?? $event_id), strtolower(str_replace('PAYMENT.CAPTURE.', '', $type)), $event_id, ['provider'=>'paypal','mode'=>!empty($paypal['sandbox_mode'])?'test':'live','amount'=>$resource['amount']['value'] ?? '', 'currency'=>$resource['amount']['currency_code'] ?? '', 'status'=>$resource['status'] ?? ''], 'paypal');
        break;
      case 'BILLING.SUBSCRIPTION.CREATED':
      case 'BILLING.SUBSCRIPTION.ACTIVATED':
      case 'BILLING.SUBSCRIPTION.UPDATED':
      case 'BILLING.SUBSCRIPTION.CANCELLED':
      case 'BILLING.SUBSCRIPTION.SUSPENDED':
      case 'BILLING.SUBSCRIPTION.EXPIRED':
      case 'BILLING.SUBSCRIPTION.PAYMENT.FAILED':
        self::record_subscription_event(sanitize_text_field($resource['id'] ?? $event_id), strtolower(str_replace('BILLING.SUBSCRIPTION.', '', $type)), $event_id, ['provider'=>'paypal','subscriber'=>$resource['subscriber']['payer_id'] ?? '', 'status'=>$resource['status'] ?? '', 'plan_id'=>$resource['plan_id'] ?? ''], 'paypal');
        break;
      default:
        self::audit('paypal_webhook_ignored', ['event_id'=>$event_id,'type'=>$type]);
    }
    self::mark_webhook_event_processed($event_id, 'paypal:'.$type);
    return new WP_REST_Response(['received'=>true], 200);
  }
  private static function verify_paypal_webhook(array $settings, $webhook_id, array $event) {
    $headers = array_change_key_case(function_exists('getallheaders') ? (array)getallheaders() : [], CASE_LOWER);
    foreach (['paypal-auth-algo','paypal-cert-url','paypal-transmission-id','paypal-transmission-sig','paypal-transmission-time'] as $header) { $server_key = 'HTTP_' . strtoupper(str_replace('-', '_', $header)); if (empty($headers[$header]) && isset($_SERVER[$server_key])) $headers[$header] = sanitize_text_field(wp_unslash($_SERVER[$server_key])); }
    $token = self::paypal_access_token($settings);
    if (is_wp_error($token)) return false;
    $body = ['auth_algo'=>$headers['paypal-auth-algo'] ?? '', 'cert_url'=>$headers['paypal-cert-url'] ?? '', 'transmission_id'=>$headers['paypal-transmission-id'] ?? '', 'transmission_sig'=>$headers['paypal-transmission-sig'] ?? '', 'transmission_time'=>$headers['paypal-transmission-time'] ?? '', 'webhook_id'=>$webhook_id, 'webhook_event'=>$event];
    $response = wp_remote_post(self::paypal_base_url($settings).'v1/notifications/verify-webhook-signature', ['timeout'=>20,'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json','Accept'=>'application/json'],'body'=>wp_json_encode($body)]);
    if (is_wp_error($response) || (int)wp_remote_retrieve_response_code($response) >= 300) return false;
    $json = json_decode((string)wp_remote_retrieve_body($response), true);
    return is_array($json) && ($json['verification_status'] ?? '') === 'SUCCESS';
  }
  private static function paypal_access_token(array $settings) {
    $client = trim((string)($settings['client_id'] ?? '')); $secret = trim((string)($settings['secret'] ?? ''));
    if ($client === '' || $secret === '') return new WP_Error('paypal_missing_credentials', __('PayPal client ID and secret are required.', 'plugin-ui-suite'));
    $response = wp_remote_post(self::paypal_base_url($settings).'v1/oauth2/token', ['timeout'=>20,'headers'=>['Authorization'=>'Basic '.base64_encode($client.':'.$secret),'Accept'=>'application/json','Accept-Language'=>'en_US'],'body'=>['grant_type'=>'client_credentials']]);
    if (is_wp_error($response)) return $response;
    $json = json_decode((string)wp_remote_retrieve_body($response), true);
    return !empty($json['access_token']) ? sanitize_text_field($json['access_token']) : new WP_Error('paypal_token_failed', __('PayPal authentication failed.', 'plugin-ui-suite'));
  }
  private static function paypal_base_url(array $settings) { return !empty($settings['sandbox_mode']) ? Plugin_PayPal_Payment_Provider::SANDBOX_API : Plugin_PayPal_Payment_Provider::LIVE_API; }
  public static function handle_stripe_webhook($request) {
    $settings = self::settings();
    $stripe = $settings['provider_settings']['stripe'] ?? [];
    $secret = trim((string)($stripe['webhook_secret'] ?? ''));
    if ($secret === '') return new WP_REST_Response(['message'=>__('Stripe webhook secret is not configured.', 'plugin-ui-suite')], 400);
    $payload = method_exists($request, 'get_body') ? $request->get_body() : file_get_contents('php://input');
    $signature = isset($_SERVER['HTTP_STRIPE_SIGNATURE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_STRIPE_SIGNATURE'])) : '';
    if (!self::verify_stripe_signature($payload, $signature, $secret)) return new WP_REST_Response(['message'=>__('Invalid Stripe webhook signature.', 'plugin-ui-suite')], 400);
    $event = json_decode((string)$payload, true);
    if (!is_array($event) || empty($event['type'])) return new WP_REST_Response(['message'=>__('Invalid Stripe webhook payload.', 'plugin-ui-suite')], 400);
    $event_id = sanitize_text_field($event['id'] ?? ($event['type'].'-'.($event['data']['object']['id'] ?? md5((string)$payload))));
    // A signed resend can reconcile a historical event under the new rules.
    $tracking_id = 'stripe-donation-v2:'.$event_id;
    if (self::webhook_event_processed($tracking_id)) {
      self::audit('stripe_webhook_duplicate', ['event_id'=>$event_id,'type'=>sanitize_text_field($event['type'])]);
      return new WP_REST_Response(['received'=>true,'duplicate'=>true], 200);
    }
    $object = is_array($event['data']['object'] ?? null) ? $event['data']['object'] : [];
    $type = sanitize_text_field($event['type']);
    // Event payload is signed. Do not guess the environment from today's API key.
    $mode = is_bool($event['livemode'] ?? null) ? ($event['livemode'] ? 'live' : 'test') : '';
    $created = $event['created'] ?? null;
    $recorded_at = is_int($created) && $created > 0 ? wp_date('Y-m-d H:i:s', $created) : current_time('mysql');
    switch ($type) {
      case 'checkout.session.completed':
      case 'checkout.session.async_payment_succeeded':
      case 'checkout.session.async_payment_failed':
        self::record_stripe_checkout_event($object, $type, $event_id, $mode, $recorded_at);
        break;
      case 'payment_intent.succeeded':
      case 'payment_intent.payment_failed':
        // Recurring charges are counted via their invoices only. Exclude Shop,
        // other Stripe integrations and intents that cannot be linked to donations.
        $metadata = self::stripe_donation_metadata($object['metadata'] ?? [], 'one_off');
        $id = self::stripe_object_id($object['id'] ?? '', 'pi_');
        if ($metadata !== null && $id !== '' && empty($object['invoice'])) {
          $paid = $type === 'payment_intent.succeeded';
          self::record_stripe_donation_payment($id, $paid ? 'succeeded' : 'failed', $event_id, $object, $metadata, $mode, $recorded_at,
            $paid ? ($object['amount_received'] ?? $object['amount'] ?? null) : ($object['amount'] ?? null));
        }
        break;
      case 'invoice.paid':
      case 'invoice.payment_succeeded':
      case 'invoice.payment_failed':
        // A payment can be applied to an invoice without settling it in full.
        if ($type !== 'invoice.payment_succeeded' || ($object['status'] ?? '') === 'paid' || ($object['paid'] ?? false) === true) {
          self::record_stripe_invoice_event($object, $type === 'invoice.payment_failed' ? 'failed' : 'paid', $event_id, $mode, $recorded_at);
        }
        break;
      case 'customer.subscription.created':
      case 'customer.subscription.updated':
      case 'customer.subscription.deleted':
        $metadata = self::stripe_donation_metadata($object['metadata'] ?? [], 'recurring');
        $id = self::stripe_object_id($object['id'] ?? '', 'sub_');
        if ($metadata !== null && $id !== '') {
          self::record_subscription_event($id, sanitize_key($object['status'] ?? ($type === 'customer.subscription.deleted' ? 'deleted' : 'updated')), $event_id,
            $metadata + ['mode'=>$mode,'customer'=>$object['customer'] ?? '', 'current_period_start'=>$object['current_period_start'] ?? '', 'current_period_end'=>$object['current_period_end'] ?? '', 'cancel_at_period_end'=>$object['cancel_at_period_end'] ?? false, 'event_type'=>$type]);
        }
        break;
      default:
        self::audit('stripe_webhook_ignored', ['event_id'=>$event_id,'type'=>$type]);
    }
    self::mark_webhook_event_processed($tracking_id, $type);
    return new WP_REST_Response(['received'=>true], 200);
  }

  private static function stripe_object_id($value, string $prefix): string {
    if (is_array($value)) $value = $value['id'] ?? '';
    return is_string($value) && preg_match('/^'.preg_quote($prefix, '/').'[a-zA-Z0-9_]+$/D', $value) ? $value : '';
  }

  private static function stripe_donation_metadata($metadata, string $donation_type): ?array {
    if (!is_array($metadata) || ($metadata['source'] ?? '') !== 'plugin_payments' || ($metadata['donation_type'] ?? '') !== $donation_type) return null;
    $data = ['type'=>$donation_type, 'campaign'=>sanitize_key($metadata['campaign'] ?? '')];
    if ($donation_type === 'recurring') {
      $interval = $metadata['recurring_interval'] ?? '';
      $data['recurring_interval'] = is_string($interval) && isset(Plugin_Stripe_Payment_Provider::donation_intervals()[$interval]) ? $interval : '';
    }
    return $data;
  }

  /** Accept only the exact paid Checkout Session verified against the stored return token. */
  public static function reconcile_paid_stripe_donation(array $session): void {
    if (($session['payment_status'] ?? '') !== 'paid' || !is_bool($session['livemode'] ?? null)) return;
    $session_id = self::stripe_object_id($session['id'] ?? '', $session['livemode'] ? 'cs_live_' : 'cs_test_');
    if ($session_id === '') return;
    $mode = $session['livemode'] ? 'live' : 'test';
    $event_id = 'verified-return-'.$session_id;
    $recorded_at = current_time('mysql');
    if (($session['mode'] ?? '') === 'payment') {
      $metadata = self::stripe_donation_metadata($session['metadata'] ?? [], 'one_off');
      $intent = $session['payment_intent'] ?? null;
      if (!is_array($intent) || ($intent['status'] ?? '') !== 'succeeded' || ($intent['livemode'] ?? null) !== $session['livemode']
          || ($intent['currency'] ?? '') !== ($session['currency'] ?? '') || ($intent['amount_received'] ?? null) !== ($session['amount_total'] ?? null)) return;
      $id = self::stripe_object_id($intent['id'] ?? '', 'pi_');
      $amount = $intent['amount_received'] ?? null;
      if ($metadata !== null && $id !== '' && is_int($amount) && $amount > 0) {
        self::record_stripe_donation_payment($id, 'succeeded', $event_id, $intent, $metadata, $mode, $recorded_at, $amount, ['session'=>$session_id]);
      }
    } elseif (($session['mode'] ?? '') === 'subscription') {
      // Use only the invoice tied to this Checkout, not a later renewal.
      $metadata = self::stripe_donation_metadata($session['metadata'] ?? [], 'recurring');
      $invoice = $session['invoice'] ?? null;
      if ($metadata === null || !is_array($invoice) || ($invoice['status'] ?? '') !== 'paid' || ($invoice['livemode'] ?? null) !== $session['livemode']
          || ($invoice['currency'] ?? '') !== ($session['currency'] ?? '') || ($invoice['amount_paid'] ?? null) !== ($session['amount_total'] ?? null)
          || !is_int($invoice['amount_paid'] ?? null) || $invoice['amount_paid'] <= 0) return;
      $subscription = self::stripe_object_id($session['subscription'] ?? '', 'sub_');
      $invoice_subscription = self::stripe_object_id($invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? '', 'sub_');
      if ($subscription === '' || $invoice_subscription !== $subscription || !empty($invoice['paid_out_of_band'])) return;
      $id = self::stripe_object_id($invoice['id'] ?? '', 'in_');
      if ($id === '') return;
      $paid_at = $invoice['status_transitions']['paid_at'] ?? null;
      if (is_int($paid_at) && $paid_at > 0) $recorded_at = wp_date('Y-m-d H:i:s', $paid_at);
      self::record_stripe_donation_payment($id, 'invoice_paid', $event_id, $invoice, $metadata, $mode, $recorded_at, $invoice['amount_paid'], ['subscription'=>$subscription,'session'=>$session_id]);
    }
  }

  private static function record_stripe_checkout_event(array $object, string $type, string $event_id, string $mode, string $recorded_at): void {
    $session_id = self::stripe_object_id($object['id'] ?? '', 'cs_');
    if ($session_id === '') return;
    if (($object['mode'] ?? '') === 'subscription') {
      $metadata = self::stripe_donation_metadata($object['metadata'] ?? [], 'recurring');
      $id = self::stripe_object_id($object['subscription'] ?? '', 'sub_');
      if ($metadata !== null && $id !== '') {
        self::record_subscription_event($id, 'checkout_completed', $event_id, $metadata + ['mode'=>$mode, 'session'=>$session_id, 'customer'=>$object['customer'] ?? '', 'payment_status'=>$object['payment_status'] ?? '']);
      }
      return; // An invoice, not a subscription checkout, represents a charge.
    }
    if (($object['mode'] ?? '') !== 'payment') return;
    $metadata = self::stripe_donation_metadata($object['metadata'] ?? [], 'one_off');
    $id = self::stripe_object_id($object['payment_intent'] ?? '', 'pi_');
    if ($metadata === null || $id === '') return;
    $status = ($object['payment_status'] ?? '') === 'paid' ? 'paid' : ($type === 'checkout.session.async_payment_failed' ? 'failed' : 'pending');
    self::record_stripe_donation_payment($id, $status, $event_id, $object, $metadata, $mode, $recorded_at, $object['amount_total'] ?? null, ['session'=>$session_id]);
  }

  private static function record_stripe_invoice_event(array $object, string $status, string $event_id, string $mode, string $recorded_at): void {
    // Basil and later put subscription details under parent; older events put
    // them directly on Invoice. Metadata is a snapshot set by Checkout.
    $details = $object['parent']['subscription_details'] ?? $object['subscription_details'] ?? [];
    if (!is_array($details)) return;
    $subscription = self::stripe_object_id($details['subscription'] ?? $object['subscription'] ?? '', 'sub_');
    $id = self::stripe_object_id($object['id'] ?? '', 'in_');
    $metadata = self::stripe_donation_metadata($details['metadata'] ?? [], 'recurring');
    if ($id === '' || $subscription === '' || $metadata === null || !empty($object['paid_out_of_band'])) return;
    $amount = $status === 'paid' ? ($object['amount_paid'] ?? null) : ($object['amount_due'] ?? null);
    $data = ['subscription'=>$subscription];
    $paid_at = $object['status_transitions']['paid_at'] ?? null;
    if ($status === 'paid' && is_int($paid_at) && $paid_at > 0) $recorded_at = wp_date('Y-m-d H:i:s', $paid_at);
    self::record_stripe_donation_payment($id, 'invoice_'.$status, $event_id, $object, $metadata, $mode, $recorded_at, $amount, $data);
    self::record_subscription_event($subscription, 'invoice_'.$status, $event_id, $metadata + $data + ['mode'=>$mode,'invoice'=>$id,'customer'=>$object['customer'] ?? '', 'amount'=>$amount, 'currency'=>$object['currency'] ?? '']);
  }

  private static function record_stripe_donation_payment(string $id, string $status, string $event_id, array $object, array $metadata, string $mode, string $recorded_at, $amount, array $extra=[]): void {
    $currency = $object['currency'] ?? '';
    if ($mode === '' || !is_string($currency) || !preg_match('/^[a-zA-Z]{3}$/D', $currency)
        || !is_int($amount) || $amount < 0) return;
    // Currency units are recorded with their source. Never guess by magnitude.
    self::record_payment_event($id, $status, $event_id, $metadata + $extra + [
      'mode'=>$mode,'recorded_at'=>$recorded_at,'currency'=>$currency,'amount'=>$amount,'amount_unit'=>'stripe_minor',
      'customer'=>$object['customer'] ?? '',
    ]);
  }

  public static function record_payment_event($payment_id, $status, $event_id, array $data=[], $provider='stripe') {
    $payment_id = $payment_id !== '' ? sanitize_text_field($payment_id) : $event_id;
    $events = get_option(self::PAYMENT_EVENTS_KEY, []);
    $status = sanitize_key($status);
    $provider = sanitize_key($provider);
    $old = $events[$payment_id] ?? [];
    $old_data = is_array($old['data'] ?? null) ? $old['data'] : [];
    if ($provider === 'stripe' && ($data['amount_unit'] ?? '') === 'stripe_minor' && ($old_data['amount_unit'] ?? '') === 'stripe_minor') {
      if (($data['mode'] ?? '') !== ($old_data['mode'] ?? '')) return;
      // A delayed failure or pending notification must not undo a paid row.
      // A second successful event must not refresh the payment date or double-count it.
      if (self::payment_is_successful($old['status'] ?? '')) return;
      if (!self::payment_is_successful($status) && strcmp($data['recorded_at'] ?? '', $old_data['recorded_at'] ?? '') < 0) return;
    }
    $events[$payment_id] = ['id'=>$payment_id,'status'=>$status,'provider'=>$provider,'event_id'=>sanitize_text_field($event_id),'updated_at'=>current_time('mysql'),'data'=>self::sanitize_event_data($data)];
    update_option(self::PAYMENT_EVENTS_KEY, array_slice($events, -500, null, true), false);
    self::audit(sanitize_key($provider).'_payment_event_recorded', ['payment_id'=>$payment_id,'status'=>sanitize_key($status),'event_id'=>sanitize_text_field($event_id)]);
    /**
     * Fires after a payment event is recorded.
     *
     * @param string $payment_id Payment identifier.
     * @param string $status Payment status.
     * @param string $event_id Webhook or source event identifier.
     * @param array  $data Sanitized event data.
     * @param string $provider Provider ID.
     */
    do_action('plugin_payments_payment_event_recorded', $payment_id, sanitize_key($status), sanitize_text_field($event_id), self::sanitize_event_data($data), sanitize_key($provider));
  }
  public static function record_subscription_event($subscription_id, $status, $event_id, array $data=[], $provider='stripe') {
    $subscription_id = $subscription_id !== '' ? sanitize_text_field($subscription_id) : $event_id;
    $events = get_option(self::SUBSCRIPTION_EVENTS_KEY, []);
    $events[$subscription_id] = ['id'=>$subscription_id,'status'=>sanitize_key($status),'event_id'=>sanitize_text_field($event_id),'updated_at'=>current_time('mysql'),'data'=>self::sanitize_event_data($data)];
    update_option(self::SUBSCRIPTION_EVENTS_KEY, array_slice($events, -500, null, true), false);
    self::audit(sanitize_key($provider).'_subscription_event_recorded', ['subscription_id'=>$subscription_id,'status'=>sanitize_key($status),'event_id'=>sanitize_text_field($event_id)]);
    /**
     * Fires after a subscription event is recorded.
     *
     * @param string $subscription_id Subscription identifier.
     * @param string $status Subscription status.
     * @param string $event_id Webhook or source event identifier.
     * @param array  $data Sanitized event data.
     * @param string $provider Provider ID.
     */
    do_action('plugin_payments_subscription_event_recorded', $subscription_id, sanitize_key($status), sanitize_text_field($event_id), self::sanitize_event_data($data), sanitize_key($provider));
  }
  private static function sanitize_event_data(array $data) {
    $clean = [];
    foreach ($data as $key=>$value) {
      if (is_array($value) || is_object($value)) {
        $encoded = wp_json_encode($value);
        $value = false === $encoded ? '' : $encoded;
      }
      $clean[sanitize_key($key)] = is_bool($value) ? (bool)$value : sanitize_text_field((string)$value);
    }
    return $clean;
  }
  private static function webhook_event_processed($event_id) {
    $events = get_option(self::WEBHOOK_EVENTS_KEY, []);
    return isset($events[$event_id]);
  }
  private static function mark_webhook_event_processed($event_id, $type) {
    $events = get_option(self::WEBHOOK_EVENTS_KEY, []);
    $events[sanitize_text_field($event_id)] = ['type'=>sanitize_text_field($type),'processed_at'=>current_time('mysql')];
    update_option(self::WEBHOOK_EVENTS_KEY, array_slice($events, -500, null, true), false);
  }
  private static function verify_stripe_signature($payload, $header, $secret) {
    if ($payload === '' || $header === '' || $secret === '') return false;
    $parts = [];
    foreach (explode(',', $header) as $piece) { $kv = explode('=', trim($piece), 2); if (count($kv) === 2) $parts[$kv[0]][] = $kv[1]; }
    $timestamp = isset($parts['t'][0]) ? (int)$parts['t'][0] : 0;
    if ($timestamp <= 0 || abs(time() - $timestamp) > 300 || empty($parts['v1'])) return false;
    $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    foreach ($parts['v1'] as $signature) if (hash_equals($expected, $signature)) return true;
    return false;
  }
  private static function sanitize_campaign_photos($value): array {
    $rows = is_string($value) ? preg_split('/\R/', $value, 32) : $value;
    if (!is_array($rows)) return [];
    $photos = [];
    foreach ($rows as $row) {
      if (!is_string($row) || strlen($row) > 2048) continue;
      $url = esc_url_raw(trim($row), ['http','https']);
      $scheme = strtolower((string)wp_parse_url($url, PHP_URL_SCHEME));
      if (!$url || !in_array($scheme, ['http','https'], true) || !wp_parse_url($url, PHP_URL_HOST)) continue;
      if (!in_array($url, $photos, true)) $photos[] = $url;
      if (count($photos) >= 12) break;
    }
    return $photos;
  }

  private static function sanitize_campaigns($input, array $existing = []) {
    $campaigns = [];
    if (!is_array($input)) return $campaigns;
    $explicit = [];
    foreach ($input as $row) {
      if (is_array($row) && is_string($row['slug'] ?? null)) $explicit[sanitize_key($row['slug'])] = true;
    }
    foreach ($input as $row) {
      if (!is_array($row)) continue;
      $slug = sanitize_key(is_string($row['slug'] ?? null) ? $row['slug'] : '');
      if ($slug === '') {
        $base = sanitize_key(sanitize_title(sanitize_text_field($row['name'] ?? $row['title'] ?? '')));
        if ($base === '') continue; // Ignore empty admin rows.
        $slug = $base;
        for ($suffix = 2; isset($campaigns[$slug]) || isset($explicit[$slug]) || isset($existing[$slug]); $suffix++) {
          $slug = $base . '-' . $suffix;
        }
      } elseif (isset($campaigns[$slug])) {
        add_settings_error(self::OPTION_KEY, 'rps_duplicate_campaign_' . $slug,
          sprintf(__('Use a different short name for the second campaign using “%s”.', 'plugin-ui-suite'), $slug));
        continue;
      }
      $previous = $existing[$slug] ?? [];
      foreach (['subtitle','background','text','success_url','thank_you_message'] as $field) {
        if (!array_key_exists($field, $row) && isset($previous[$field])) $row[$field] = $previous[$field];
      }
      if (!array_key_exists('title', $row) && !empty($previous['title']) && $previous['title'] !== ($previous['name'] ?? '')) {
        $row['title'] = $previous['title'];
      }
      $campaigns[$slug] = [
        'slug'=>$slug,
        'title'=>sanitize_text_field($row['title'] ?? ($row['name'] ?? '')),
        'name'=>sanitize_text_field($row['name'] ?? ($row['title'] ?? '')),
        'subtitle'=>sanitize_text_field($row['subtitle'] ?? ''),
        'description'=>sanitize_textarea_field($row['description'] ?? ''),
        'featured_image'=>esc_url_raw($row['featured_image'] ?? ''),
        'campaign_photos'=>self::sanitize_campaign_photos($row['campaign_photos'] ?? ($previous['campaign_photos'] ?? [])),
        'goal'=>max(0,(float)($row['goal'] ?? 0)),
        'progress'=>0,
        'amount_raised'=>0,
        'primary'=>sanitize_hex_color($row['primary'] ?? '') ?: '',
        'background'=>sanitize_hex_color($row['background'] ?? '') ?: '',
        'text'=>sanitize_hex_color($row['text'] ?? '') ?: '',
        'end_date'=>sanitize_text_field($row['end_date'] ?? ''),
        'status'=>in_array(($row['status'] ?? 'active'), ['active','archived'], true) ? ($row['status'] ?? 'active') : 'active',
        'default_campaign'=>!empty($row['default_campaign'])?1:0,
        'success_url'=>esc_url_raw($row['success_url'] ?? ''),
        'thank_you_message'=>sanitize_text_field($row['thank_you_message'] ?? ''),
        'one_off_presets'=>self::sanitize_campaign_presets($row['one_off_presets'] ?? ''),
        'recurring_presets'=>self::sanitize_campaign_presets($row['recurring_presets'] ?? ''),
      ];
    }
    return $campaigns;
  }
  private static function sanitize_campaign_presets($value) {
    $presets = [];
    $lines = is_array($value) ? $value : preg_split('/\r\n|\r|\n/', (string)$value);
    foreach ((array)$lines as $line) {
      if (is_array($line)) { $amount = $line['amount'] ?? ''; $description = $line['description'] ?? ''; }
      else { $parts = array_map('trim', explode('|', (string)$line, 2)); $amount = $parts[0] ?? ''; $description = $parts[1] ?? ''; }
      if (!is_numeric($amount)) continue;
      $presets[] = ['amount'=>(string)max(0,(float)$amount),'description'=>sanitize_text_field($description)];
    }
    return $presets;
  }
  private static function campaign_presets_text($presets) {
    $lines = [];
    foreach ((array)$presets as $preset) if (isset($preset['amount'])) $lines[] = $preset['amount'].' | '.($preset['description'] ?? '');
    return implode("\n", $lines);
  }

  private static function campaign_metrics($slug, $currency='GBP', $mode='live') {
    $slug = sanitize_key($slug);
    $rows = self::dashboard_rows(['campaign'=>$slug,'currency'=>strtoupper($currency),'mode'=>$mode]);
    $metrics = ['raised'=>0.0,'donor_count'=>0,'recurring_monthly'=>0.0,'recent'=>[]];
    $donors = [];
    foreach ($rows as $row) {
      if (!self::payment_is_successful($row['status']) || $row['amount'] === null || $row['amount'] <= 0) continue;
      $amount = $row['amount'];
      if ($row['type'] === 'recurring') $metrics['recurring_monthly'] += $amount;
      $metrics['raised'] += $amount;
      if (!empty($row['id'])) $donors[$row['id']] = true;
      $metrics['recent'][] = $row;
    }
    $metrics['donor_count'] = count($donors);
    usort($metrics['recent'], function($a,$b){ return strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? '')); });
    $metrics['recent'] = array_slice($metrics['recent'], 0, 5);
    return $metrics;
  }
  private static function campaign_with_metrics(array $campaign, $currency='GBP', $mode='live') {
    $metrics = self::campaign_metrics($campaign['slug'] ?? '', $currency, $mode);
    $goal = max(0, (float)($campaign['goal'] ?? 0));
    $campaign['amount_raised'] = $metrics['raised'];
    $campaign['progress'] = $metrics['raised'];
    $campaign['_metrics'] = $metrics + ['goal'=>$goal,'remaining'=>max(0, $goal - $metrics['raised']),'percentage'=>$goal > 0 ? min(100, ($metrics['raised'] / $goal) * 100) : 0];
    return $campaign;
  }

  public static function public_campaigns(): array {
    $settings = self::settings();
    return !empty($settings['general']['enabled']) && !empty($settings['general']['enable_campaigns'])
      ? array_filter($settings['campaigns'], static fn($campaign)=>in_array($campaign['status'] ?? '', ['active','archived'], true))
      : [];
  }

  /** Minimal public progress for a confirmed live campaign return. */
  public static function public_campaign_progress(string $slug): ?array {
    $campaign = self::public_campaigns()[$slug] ?? null;
    if (!is_array($campaign) || (float)($campaign['goal'] ?? 0) <= 0) return null;
    $currency = self::settings()['general']['currency'];
    $m = self::campaign_with_metrics($campaign, $currency)['_metrics'];
    return [
      'label'=>sprintf(__('%1$s raised of %2$s','plugin-ui-suite'), self::money($m['raised'],$currency), self::money($m['goal'],$currency)),
      'percent'=>(int)round(max(0, min(100, (float)$m['percentage']))),
    ];
  }

  private static function available_campaign(array $settings, string $slug): bool {
    $row = $settings['campaigns'][$slug] ?? null;
    return $slug !== '' && !empty($settings['general']['enable_campaigns']) && is_array($row) && ($row['status'] ?? 'active') === 'active';
  }

  private static function default_campaign_slug(array $settings): string {
    foreach ($settings['campaigns'] ?? [] as $slug=>$campaign) {
      if (!empty($campaign['default_campaign']) && self::available_campaign($settings, (string)$slug)) return (string)$slug;
    }
    return '';
  }

  private static function apply_campaign($settings, $campaign_slug) {
    $slug = sanitize_key($campaign_slug);
    if (!self::available_campaign($settings, $slug)) return apply_filters('plugin_payments_applied_campaign_settings', $settings, $slug, null);
    $campaign = self::campaign_with_metrics($settings['campaigns'][$slug], $settings['general']['currency'] ?? 'GBP');
    if (empty($campaign['title']) && !empty($campaign['name'])) $campaign['title'] = $campaign['name'];
    foreach (['title','subtitle'] as $key) if (!empty($campaign[$key])) $settings['general'][$key] = $campaign[$key];
    if (!empty($campaign['description'])) $settings['general']['intro_text'] = $campaign['description'];
    if (!empty($campaign['success_url'])) $settings['general']['success_url'] = $campaign['success_url'];
    if (!empty($campaign['thank_you_message'])) $settings['general']['thank_you_message'] = $campaign['thank_you_message'];
    foreach (['primary','background','text'] as $key) if (!empty($campaign[$key])) $settings['appearance'][$key] = $campaign[$key];
    if (!empty($campaign['one_off_presets'])) $settings['one_off']['presets'] = $campaign['one_off_presets'];
    if (!empty($campaign['recurring_presets'])) $settings['recurring']['presets'] = $campaign['recurring_presets'];
    $settings['active_campaign'] = $campaign;
    /**
     * Filters settings after a campaign has been applied.
     *
     * @param array $settings Campaign-adjusted settings.
     * @param string $slug Campaign slug.
     * @param array $campaign Campaign definition.
     */
    return apply_filters('plugin_payments_applied_campaign_settings', $settings, $slug, $campaign);
  }
  private static function provider_fee_profiles() {
    return apply_filters('plugin_payments_provider_fee_profiles', [
      'stripe'=>['name'=>'Stripe','rate'=>0.015,'fixed'=>0.20,'note'=>'UK charity card estimate; adjust through provider config if your account differs.'],
      'paypal'=>['name'=>'PayPal','rate'=>0.029,'fixed'=>0.30,'note'=>'Standard online donation estimate.'],
      'square'=>['name'=>'Square','rate'=>0.0175,'fixed'=>0.00,'note'=>'UK online card estimate.'],
      'gocardless'=>['name'=>'GoCardless','rate'=>0.01,'fixed'=>0.20,'cap'=>4.00,'note'=>'Direct Debit estimate with cap.'],
      'sumup'=>['name'=>'SumUp','rate'=>0.025,'fixed'=>0.00,'note'=>'Online payment link estimate.'],
    ]);
  }
  private static function fee_profile($provider_id, $currency='GBP') {
    $currency = strtoupper($currency);
    $profiles = self::provider_fee_profiles();
    $profile = $profiles[$provider_id] ?? ['rate'=>0,'fixed'=>0,'note'=>'No processing fee profile configured.'];
    if (in_array($currency, ['JPY','KRW','VND'], true)) $profile['fixed'] = 0;
    $settings = self::settings();
    if (!empty($settings['fee_recovery']['override_defaults'])) {
      $profile['rate'] = ((float)($settings['fee_recovery']['percentage'] ?? 0)) / 100;
      $profile['fixed'] = (float)($settings['fee_recovery']['fixed'] ?? 0);
      $profile['note'] = __('Advanced manual override is active.', 'plugin-ui-suite');
    }
    return apply_filters('plugin_payments_fee_profile', $profile, $provider_id, $currency);
  }
  private static function amount_with_fee_recovery($amount, $provider_id, $currency='GBP') {
    $profile = self::fee_profile($provider_id, $currency);
    $rate = max(0, min(0.3, (float)($profile['rate'] ?? 0)));
    $fixed = max(0, (float)($profile['fixed'] ?? 0));
    if ($rate <= 0 && $fixed <= 0) return (float)$amount;
    return round(((float)$amount + $fixed) / (1 - $rate), 2);
  }
  /** Resolve consent only when both the setting and provider support it. */
  public static function gift_aid_selection($settings, $capabilities, $consent) {
    if (empty($settings['gift_aid']['enabled']) || empty($capabilities['gift_aid'])) return false;
    if (!empty($settings['gift_aid']['required']) && !$consent) return new WP_Error('gift_aid_required', __('Please confirm the Gift Aid declaration to continue.', 'plugin-ui-suite'));
    return (bool)$consent;
  }

  public static function handle_checkout() {
    check_ajax_referer('plugin_payments_checkout','nonce');
    $raw_campaign = $_POST['campaign'] ?? '';
    if (!is_string($raw_campaign)) wp_send_json_error(['message'=>__('This campaign is not accepting donations.', 'plugin-ui-suite')], 400);
    $campaign = sanitize_key(wp_unslash($raw_campaign));
    $settings = self::settings();
    if ($raw_campaign !== '' && !self::available_campaign($settings, $campaign)) {
      wp_send_json_error(['message'=>__('This campaign is not accepting donations.', 'plugin-ui-suite')], 400);
    }
    // Do not assign a new default to a cached form rendered as a general donation.
    $s = self::apply_campaign($settings, $campaign);
    $type = sanitize_key($_POST['type'] ?? 'one_off');
    $payment_types = self::payment_types();
    $definition = $payment_types[$type] ?? $payment_types['one_off'];
    $section = $definition['settings_key'] ?? ($type === 'recurring' ? 'recurring' : 'one_off');
    $amount = (float)($_POST['amount'] ?? 0);
    /**
     * Fires before checkout validation.
     *
     * @param array $request Raw checkout request context.
     * @param array $settings Active payment settings.
     */
    do_action('plugin_payments_before_checkout_validation', ['type'=>$type,'amount'=>$amount,'campaign'=>$campaign], $s);
    $validation_error = null;
    if (empty($s['general']['enabled']) || empty($s[$section]['enabled'] ?? 0) || $amount < (float)($s[$section]['min'] ?? 0) || $amount > (float)($s[$section]['max'] ?? PHP_FLOAT_MAX)) $validation_error = __('Please enter a valid amount.', 'plugin-ui-suite');
    /**
     * Filters checkout validation errors.
     *
     * @param null|string $validation_error Error message or null.
     * @param array       $request Checkout request context.
     * @param array       $settings Active payment settings.
     */
    $validation_error = apply_filters('plugin_payments_checkout_validation_error', $validation_error, ['type'=>$type,'amount'=>$amount,'campaign'=>$campaign,'payment_type'=>$definition], $s);
    if ($validation_error) wp_send_json_error(['message'=>$validation_error], 400);
    $provider = self::gateway_manager()->get($s['active_provider']);
    $caps = $provider ? $provider->get_capabilities() : [];
    $gift_aid = self::gift_aid_selection($s, $caps, !empty($_POST['gift_aid']));
    if (is_wp_error($gift_aid)) wp_send_json_error(['message'=>$gift_aid->get_error_message()], 400);
    $donor_covers = !empty($caps['fee_recovery']) && !empty($s['fee_recovery']['enabled']) && ($s['fee_recovery']['payer'] ?? 'rescue') === 'donor' && !empty($_POST['fee_recovery']);
    $checkout_amount = (!empty($caps['fee_recovery']) && $donor_covers) ? self::amount_with_fee_recovery($amount, $s['active_provider'], $s['general']['currency']) : $amount;
    $request = ['amount'=>$checkout_amount,'base_amount'=>$amount,'type'=>$type,'payment_type'=>$definition,'currency'=>$s['general']['currency'],'success_url'=>$s['general']['success_url'],'cancel_url'=>$s['general']['cancel_url'],'campaign'=>$campaign,'fee_recovery'=>$donor_covers,'gift_aid'=>$gift_aid];
    if ($s['active_provider'] === 'stripe' && $type === 'recurring') {
      $interval = $_POST['recurring_interval'] ?? 'month';
      if (!is_string($interval) || !isset(Plugin_Stripe_Payment_Provider::donation_intervals()[$interval])) {
        wp_send_json_error(['message'=>__('Choose a valid donation frequency.', 'plugin-ui-suite')], 400);
      }
      $request['recurring_interval'] = $interval;
    } elseif ($type === 'recurring' && isset($_POST['recurring_interval']) && $_POST['recurring_interval'] !== 'month') {
      wp_send_json_error(['message'=>__('This donation frequency is no longer available. Refresh the page and try again.', 'plugin-ui-suite')], 400);
    }
    /**
     * Fires immediately before creating checkout.
     *
     * @param array $request Normalized checkout request.
     * @param array $settings Active payment settings.
     */
    do_action('plugin_payments_before_checkout', $request, $s);
    $stripe_return = null;
    if ($s['active_provider'] === 'stripe') {
      $page = isset($_POST['return_page']) && is_string($_POST['return_page']) ? wp_unslash($_POST['return_page']) : '';
      $widget = isset($_POST['return_widget']) && is_string($_POST['return_widget']) ? wp_unslash($_POST['return_widget']) : '';
      $key = isset($_POST['return_widget_key']) && is_string($_POST['return_widget_key']) ? wp_unslash($_POST['return_widget_key']) : '';
      $stripe_return = Plugin_Stripe_Donation_Return::begin($page, $widget, $campaign, $s['general']['thank_you_message'] ?? '', $key);
      if ($stripe_return !== null) {
        $request['success_url'] = $request['cancel_url'] = $stripe_return['url'];
        $request['stripe_return_reference'] = $stripe_return['reference'];
      }
    }
    $result = self::gateway_manager()->create_checkout($request, $s);
    if ($stripe_return !== null && !is_wp_error($result) &&
        !Plugin_Stripe_Donation_Return::remember($stripe_return, $result['id'] ?? null)) {
      $result = new WP_Error('stripe_checkout_return_unavailable', __('Could not prepare the donation return. Please try again.', 'plugin-ui-suite'));
    }
    if (is_wp_error($result)) {
      /**
       * Fires when checkout creation fails.
       *
       * @param WP_Error $result Error returned by checkout.
       * @param array    $request Normalized checkout request.
       * @param array    $settings Active payment settings.
       */
      do_action('plugin_payments_checkout_failed', $result, $request, $s);
      wp_send_json_error(['message'=>$result->get_error_message()], 400);
    }
    if ($gift_aid && !empty($s['gift_aid']['store_declaration'])) self::record_gift_aid($result['id'] ?? wp_generate_uuid4(), ['provider'=>$s['active_provider'],'campaign'=>$campaign,'type'=>$type,'amount'=>$checkout_amount,'currency'=>$s['general']['currency'],'declaration'=>$s['gift_aid']['declaration'],'wording'=>$s['gift_aid']['wording']]);
    /**
     * Fires after checkout is created successfully.
     *
     * @param array $result Checkout result.
     * @param array $request Normalized checkout request.
     * @param array $settings Active payment settings.
     */
    do_action('plugin_payments_checkout_created', $result, $request, $s);
    wp_send_json_success($result);
  }
  private static function record_gift_aid($checkout_id, array $data) {
    $checkout_id = sanitize_text_field($checkout_id);
    $rows = get_option(self::GIFT_AID_KEY, []);
    if (!is_array($rows)) $rows = [];
    $rows[$checkout_id] = [
      'checkout_id'=>$checkout_id,
      'status'=>'declared',
      'declaration_date'=>current_time('mysql'),
      'declaration_text'=>sanitize_textarea_field($data['declaration'] ?? ''),
      'consent_wording'=>sanitize_text_field($data['wording'] ?? ''),
      'provider'=>sanitize_key($data['provider'] ?? ''),
      'campaign'=>sanitize_key($data['campaign'] ?? ''),
      'type'=>sanitize_key($data['type'] ?? ''),
      'amount'=>sanitize_text_field((string)($data['amount'] ?? '')),
      'currency'=>sanitize_text_field((string)($data['currency'] ?? '')),
    ];
    update_option(self::GIFT_AID_KEY, array_slice($rows, -1000, null, true), false);
    self::audit('gift_aid_declared', ['checkout_id'=>$checkout_id,'provider'=>$rows[$checkout_id]['provider'],'date'=>$rows[$checkout_id]['declaration_date']]);
  }
  public static function export_gift_aid() {
    if (!current_user_can(self::admin_capability())) wp_die('Permission denied.');
    check_admin_referer('plugin_payments_export_gift_aid');
    $rows = get_option(self::GIFT_AID_KEY, []);
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=plugin-gift-aid.csv');
    $out = fopen('php://output', 'w');
    if (false === $out) wp_die('Unable to open CSV output.');
    fputcsv($out, ['checkout_id','status','declaration_date','provider','campaign','type','amount','currency','declaration_text','consent_wording']);
    foreach ($rows as $row) fputcsv($out, array_map([__CLASS__,'safe_csv_cell'], [$row['checkout_id'] ?? '', $row['status'] ?? '', $row['declaration_date'] ?? '', $row['provider'] ?? '', $row['campaign'] ?? '', $row['type'] ?? '', $row['amount'] ?? '', $row['currency'] ?? '', $row['declaration_text'] ?? '', $row['consent_wording'] ?? '']));
    fclose($out); exit;
  }
  private static function safe_csv_cell($value) {
    $value = (string)$value;
    return preg_match('/^[=+\-@]/', $value) ? "\t".$value : $value;
  }
  public static function render_shortcode($atts=[], $content=null, $tag='') {
    return self::render_donation_widget($atts);
  }

  public static function render_campaign_gallery($atts=[]) {
    $settings = self::settings();
    if (empty($settings['general']['enabled']) || empty($settings['general']['enable_campaigns'])) return '';
    self::enqueue_frontend_assets();
    $campaigns = [];
    foreach ($settings['campaigns'] as $slug=>$campaign) {
      if (self::available_campaign($settings, (string)$slug) || ($campaign['status'] ?? '') === 'archived') {
        $campaigns[] = self::campaign_with_metrics($campaign, $settings['general']['currency']);
      }
    }
    $instance = wp_unique_id('rps-campaign-gallery-');
    $sequence = ++self::$gallery_sequence;
    $gallery_page = is_singular() ? (int)get_queried_object_id() : 0;
    // Use the approved gallery's presentation tokens without changing its options.
    $suite_style = Plugin_UI_Suite_Plugin::get_settings();
    $gallery_style = Plugin_UI_Suite_Plugin::get_adoptables_render_options($suite_style);
    $brand = sanitize_hex_color($gallery_style['brand_color'] ?? '') ?: '#401268';
    $background = sanitize_hex_color($gallery_style['background_color'] ?? '') ?: '#fcf5fd';
    $muted = sanitize_hex_color($gallery_style['text_muted_color'] ?? '') ?: '#475569';
    $border = sanitize_hex_color($gallery_style['card_border_color'] ?? '') ?: $brand;
    $border_width = !empty($gallery_style['card_border_enabled']) ? max(0, min(20, (int)($gallery_style['card_border_weight'] ?? 2))) : 0;
    $modal_width = max(280, min(1600, (int)($gallery_style['modal_max_width'] ?? 896)));
    $modal_sizes = [];
    foreach (['mobile'=>27, 'tablet'=>32, 'desktop'=>36] as $device=>$fallback) {
      $default_size = $device === 'mobile' ? 18 : 20;
      $size = (int)($gallery_style['fs_modal_name_'.$device] ?? $default_size);
      $editorial = ($suite_style['global']['widget_theme'] ?? '') !== 'classic';
      $modal_sizes[$device] = $editorial && $size === $default_size ? $fallback : max(10, min(80, $size));
    }
    $ink = Plugin_UI_Suite_Plugin::button_ink($brand, self::readable_text_color($brand));
    $scales = [];
    foreach (['mobile','tablet','desktop'] as $device) {
      $scales[$device] = max(.5, min(2, (int)($gallery_style['card_scale_'.$device] ?? 100) / 100));
    }
    $paw_count = max(0, min(40, (int)($gallery_style['paw_count'] ?? 10)));
    $paw_opacity = max(0, min(.25, (float)($gallery_style['paw_opacity'] ?? .08)));
    $active_seen = 0;
    ob_start(); ?>
    <section <?php echo Plugin_UI_Suite_Plugin::widget_presentation_attributes(false, Plugin_UI_Suite_Plugin::widget_visibility_overrides($settings['appearance'])); ?> class="rps-widget rps-campaign-gallery" data-rps-campaign-gallery="<?php echo esc_attr($sequence); ?>" data-rps-campaign-page-url="<?php echo esc_url($gallery_page ? get_permalink($gallery_page) : ''); ?>" data-rps-linked-campaign="<?php echo esc_attr(Plugin_Donation_Campaign_Permalinks::linked_campaign()); ?>" data-rps-campaign-card-align="<?php echo esc_attr($settings['appearance']['campaign_card_button_alignment']); ?>" data-rps-campaign-status-align="<?php echo esc_attr($settings['appearance']['campaign_status_button_alignment']); ?>" aria-label="<?php esc_attr_e('Donation campaigns','plugin-ui-suite'); ?>" style="--rps-campaign-brand:<?php echo esc_attr($brand); ?>;--rps-campaign-ink:<?php echo esc_attr($ink); ?>;--rps-campaign-background:<?php echo esc_attr($background); ?>;--rps-campaign-muted:<?php echo esc_attr($muted); ?>;--rps-campaign-card-border:<?php echo (int)$border_width; ?>px solid <?php echo esc_attr($border); ?>;--rps-campaign-modal-width:<?php echo (int)$modal_width; ?>px;--rps-campaign-title-m:<?php echo (int)$modal_sizes['mobile']; ?>px;--rps-campaign-title-t:<?php echo (int)$modal_sizes['tablet']; ?>px;--rps-campaign-title-d:<?php echo (int)$modal_sizes['desktop']; ?>px;--rps-campaign-scale-m:<?php echo esc_attr($scales['mobile']); ?>;--rps-campaign-scale-t:<?php echo esc_attr($scales['tablet']); ?>;--rps-campaign-scale-d:<?php echo esc_attr($scales['desktop']); ?>;--rps-campaign-paw-opacity:<?php echo esc_attr($paw_opacity); ?>">
      <div class="rps-campaign-paws" aria-hidden="true">
        <?php for ($paw=0; $paw<$paw_count; $paw++): ?>
          <svg width="40" height="40" viewBox="0 0 100 100" fill="currentColor" focusable="false"
            style="inset-block-start:<?php echo (int)(4 + ($paw * 29) % 90); ?>%;inset-inline-start:<?php echo (int)(3 + ($paw * 47 + 17) % 89); ?>%;--rps-campaign-paw-rotation:<?php echo (int)(($paw * 17) % 47 - 23); ?>deg;--rps-campaign-paw-delay:<?php echo (int)(-($paw * 571 % 3600)); ?>ms;--rps-campaign-paw-duration:<?php echo (int)(3600 + ($paw * 317 % 1601)); ?>ms">
            <ellipse cx="50" cy="70" rx="18" ry="20"/><ellipse cx="59" cy="38" rx="6" ry="8"/><ellipse cx="44" cy="41" rx="6" ry="8"/><ellipse cx="73" cy="51" rx="6" ry="8"/><ellipse cx="32" cy="48" rx="6" ry="8"/>
          </svg>
        <?php endfor; ?>
      </div>
      <div class="rps-widget-shell max-w-6xl mx-auto px-4 sm:px-6 lg:px-8 py-8 relative z-10">
        <div class="rps-widget-heading">
          <h2 class="rps-widget-title text-2xl sm:text-3xl md:text-4xl font-extrabold"><?php esc_html_e('Donation campaigns','plugin-ui-suite'); ?></h2>
        </div>
      <div class="rps-campaign-filter rps-widget-toolbar" data-rps-campaign-filter-container="<?php echo empty($settings['appearance']['hide_campaign_filter_container']) ? 'true' : 'false'; ?>" role="group" aria-label="<?php esc_attr_e('Campaign status','plugin-ui-suite'); ?>">
        <button type="button" data-rps-campaign-filter="active" aria-pressed="true" aria-controls="<?php echo esc_attr($instance.'-grid'); ?>"><?php esc_html_e('Active','plugin-ui-suite'); ?></button>
        <button type="button" data-rps-campaign-filter="closed" aria-pressed="false" aria-controls="<?php echo esc_attr($instance.'-grid'); ?>"><?php esc_html_e('Closed','plugin-ui-suite'); ?></button>
      </div>
      <div class="rps-campaign-stage">
      <p data-rps-campaign-empty="active" role="status" <?php if (array_filter($campaigns, static fn($row)=>($row['status'] ?? 'active') === 'active')) echo 'hidden'; ?>><?php esc_html_e('There are no active campaigns at the moment.','plugin-ui-suite'); ?></p>
      <p data-rps-campaign-empty="closed" role="status" hidden><?php esc_html_e('There are no closed campaigns to show yet.','plugin-ui-suite'); ?></p>
      <div class="rps-campaign-grid" id="<?php echo esc_attr($instance.'-grid'); ?>">

        <?php foreach ($campaigns as $i=>$campaign):
          $title = $campaign['title'] ?: ($campaign['name'] ?: $campaign['slug']);
          $dialog_id = $instance . '-dialog-' . $i;
          $photos = $campaign['campaign_photos'] ?? [];
          if (!$photos && !empty($campaign['featured_image'])) $photos = [$campaign['featured_image']];
          $public_url = Plugin_Donation_Campaign_Permalinks::url($campaign['slug'], $gallery_page, $sequence);
          $key = 'gallery-' . $sequence . '-' . hash('sha256', $campaign['slug']);
          $progress = $campaign['_metrics'];
          $closed = ($campaign['status'] ?? '') === 'archived';
          $status = $closed ? 'closed' : 'active';
          $initially_hidden = $closed || ++$active_seen > 4;
          ?>
          <article class="rps-animal-card rps-campaign-card" data-rps-campaign-status="<?php echo esc_attr($status); ?>" data-rps-campaign-metrics-slug="<?php echo esc_attr($campaign['slug']); ?>" <?php if ($initially_hidden) echo 'hidden'; ?>>
            <div class="rps-card-media">
              <?php if (!empty($campaign['featured_image'])): ?><img src="<?php echo esc_url($campaign['featured_image']); ?>" alt="" loading="lazy" decoding="async" /><?php endif; ?>
            </div>
            <div class="rps-card-details">
              <h3 class="rps-card-name"><?php echo esc_html($title); ?></h3>
              <?php if ($campaign['description'] !== ''): ?><p class="rps-card-meta"><?php echo esc_html(wp_trim_words($campaign['description'], 20)); ?></p><?php endif; ?>
              <?php if ($closed): ?><span class="rps-campaign-closed-badge"><?php esc_html_e('Closed','plugin-ui-suite'); ?></span><?php endif; ?>
              <?php echo self::render_campaign_thermometer($progress, $settings['general']['currency'], $title, true); ?>
            </div>
            <div class="rps-card-footer">
              <?php $control = $public_url ? 'a' : 'button'; ?>
              <<?php echo $control; ?> <?php if ($public_url): ?>href="<?php echo esc_url($public_url); ?>"<?php else: ?>type="button"<?php endif; ?> class="rps-card-link rps-campaign-open" aria-haspopup="dialog" aria-controls="<?php echo esc_attr($dialog_id); ?>" aria-label="<?php echo esc_attr(sprintf(__('View campaign: %s','plugin-ui-suite'),$title)); ?>" data-rps-campaign-open><?php esc_html_e('View campaign','plugin-ui-suite'); ?> <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 19 19 5M5 5h14v14"/></svg></<?php echo $control; ?>>
            </div>
          </article>
          <dialog <?php echo Plugin_UI_Suite_Plugin::modal_presentation_attributes(); ?> id="<?php echo esc_attr($dialog_id); ?>" class="rps-campaign-dialog" aria-labelledby="<?php echo esc_attr($dialog_id.'-title'); ?>" data-rps-campaign-dialog data-rps-campaign-slug="<?php echo esc_attr($campaign['slug']); ?>" data-rps-campaign-metrics-slug="<?php echo esc_attr($campaign['slug']); ?>" data-rps-dialog-status="<?php echo esc_attr($status); ?>">
            <div class="rps-campaign-panel rps-dialog-panel">
              <header class="rps-campaign-dialog-heading rps-dialog-header">
                <div class="min-w-0">
                  <span class="rps-dialog-kicker" aria-hidden="true"><?php esc_html_e('Fundraising campaign','plugin-ui-suite'); ?></span>
                  <h2 id="<?php echo esc_attr($dialog_id.'-title'); ?>" class="rps-dialog-name"><?php echo esc_html($title); ?></h2>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                  <?php if ($public_url): ?>
                    <button type="button" class="rps-campaign-share-button inline-flex items-center justify-center gap-2 rounded-xl border-2 bg-white shrink-0" aria-label="<?php esc_attr_e('Copy link to this campaign','plugin-ui-suite'); ?>" data-rps-campaign-share="<?php echo esc_url($public_url); ?>" data-copied-text="<?php esc_attr_e('Link copied','plugin-ui-suite'); ?>">
                      <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M4 12v7a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-7M16 6l-4-4-4 4M12 2v13"/></svg>
                      <span data-rps-campaign-share-text><?php esc_html_e('Share','plugin-ui-suite'); ?></span>
                    </button>
                    <span class="rps-sr-only" role="status" data-rps-campaign-share-status></span>
                    <input type="url" class="rps-campaign-share-fallback" aria-label="<?php esc_attr_e('Copy this campaign link','plugin-ui-suite'); ?>" value="<?php echo esc_url($public_url); ?>" data-rps-campaign-share-fallback readonly hidden />
                  <?php endif; ?>
                  <button type="button" class="rps-campaign-close inline-flex items-center justify-center w-10 h-10 rounded-xl border-2 bg-white shrink-0" aria-label="<?php esc_attr_e('Close campaign','plugin-ui-suite'); ?>" data-rps-campaign-close autofocus>
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="M18 6L6 18M6 6l12 12"/></svg>
                  </button>
                </div>
              </header>
              <div class="rps-campaign-dialog-scroll">
                <div class="rps-campaign-dialog-body<?php if (!$photos && $progress['goal'] <= 0 && $campaign['description'] === '') echo ' rps-campaign-dialog-no-overview'; ?>">
                  <?php if ($photos || $progress['goal'] > 0 || $campaign['description'] !== ''): ?>
                  <div class="rps-campaign-dialog-overview" tabindex="0" role="region" aria-label="<?php esc_attr_e('About this campaign','plugin-ui-suite'); ?>">
                    <?php if ($photos): ?>
                      <div class="rps-campaign-dialog-media">
                        <div class="relative"><img src="<?php echo esc_url($photos[0]); ?>" alt="<?php echo esc_attr($title); ?>" loading="lazy" decoding="async" data-rps-campaign-main-photo /></div>
                        <?php if (count($photos) > 1): ?>
                        <div class="rps-campaign-photo-thumbs" role="group" aria-label="<?php esc_attr_e('Campaign photos','plugin-ui-suite'); ?>">
                          <?php foreach ($photos as $photo_index=>$photo): ?>
                            <button type="button" class="rps-modal-photo-thumb" data-rps-campaign-photo="<?php echo esc_url($photo); ?>" data-photo-alt="<?php echo esc_attr(sprintf(__('%1$s photo %2$d','plugin-ui-suite'),$title,$photo_index+1)); ?>" aria-current="<?php echo $photo_index === 0 ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr(sprintf(__('Show photo %d','plugin-ui-suite'),$photo_index+1)); ?>"><img src="<?php echo esc_url($photo); ?>" alt="" loading="lazy" decoding="async" /></button>
                          <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                      </div>
                    <?php endif; ?>
                    <?php if ($progress['goal'] > 0): ?>
                      <div class="rps-campaign-dialog-info">
                        <div class="rps-campaign-dialog-progress">
                          <h3 class="rps-dialog-detail-heading"><?php esc_html_e('Fundraising progress','plugin-ui-suite'); ?></h3>
                          <?php echo self::render_campaign_thermometer($progress, $settings['general']['currency'], $title); ?>
                        </div>
                      </div>
                    <?php endif; ?>
                    <?php if ($campaign['description'] !== ''): ?>
                      <div class="rps-campaign-dialog-description">
                        <h3 class="rps-dialog-section-title"><?php esc_html_e('About this campaign','plugin-ui-suite'); ?></h3>
                        <?php echo wpautop(esc_html($campaign['description'])); ?>
                      </div>
                    <?php endif; ?>
                  </div>
                  <?php endif; ?>
                  <div class="rps-campaign-dialog-details" tabindex="0" role="region" aria-label="<?php esc_attr_e('Campaign donations','plugin-ui-suite'); ?>">
                    <?php if ($closed): ?>
                      <p class="rps-campaign-closed-badge"><?php esc_html_e('This campaign is closed and is no longer accepting donations.','plugin-ui-suite'); ?></p>
                    <?php else: ?>
                      <?php echo self::render_donation_widget(['campaign'=>$campaign['slug']], $key); ?>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </div>
          </dialog>
        <?php endforeach; ?>
        </div>
        </div>
        <nav class="rps-campaign-pagination" data-rps-campaign-pagination data-rps-campaign-pager-visible="false" aria-hidden="true" aria-label="<?php esc_attr_e('Campaign pages','plugin-ui-suite'); ?>">
          <button type="button" data-rps-campaign-page-change="-1" aria-controls="<?php echo esc_attr($instance.'-grid'); ?>"><?php esc_html_e('Previous','plugin-ui-suite'); ?></button>
          <span data-rps-campaign-page-label role="status" aria-live="polite"></span>
          <button type="button" data-rps-campaign-page-change="1" aria-controls="<?php echo esc_attr($instance.'-grid'); ?>"><?php esc_html_e('Next','plugin-ui-suite'); ?></button>
        </nav>
        <noscript><p><?php esc_html_e('Enable JavaScript to browse all campaigns, open details or make a donation.','plugin-ui-suite'); ?></p></noscript>
      </div>
    </section>
    <?php return ob_get_clean();
  }

  private static function render_campaign_thermometer(array $metrics, string $currency, string $label, bool $horizontal = false): string {
    if (($metrics['goal'] ?? 0) <= 0) return '';
    $text = sprintf(__('%1$s raised of %2$s','plugin-ui-suite'), self::money($metrics['raised'],$currency), self::money($metrics['goal'],$currency));
    $percentage = (int)round(max(0, min(100, (float)$metrics['percentage'])));
    return '<div class="rps-campaign-thermometer' . ($horizontal ? ' rps-campaign-thermometer-horizontal' : '') . '"><div class="rps-campaign-thermometer-gauge" role="progressbar" aria-label="' .
      esc_attr(sprintf(__('Fundraising progress: %s','plugin-ui-suite'), $label)) . '" aria-valuenow="' . esc_attr($percentage) .
      '" aria-valuemin="0" aria-valuemax="100" aria-valuetext="' . esc_attr($text) . '" style="--rps-campaign-fill:' . esc_attr($percentage) .
      '%"><span aria-hidden="true"></span></div><p class="rps-campaign-progress-label"><strong>' . esc_html($text) .
      '</strong><span aria-hidden="true">' . esc_html($percentage . '%') . '</span></p></div>';
  }

  private static function render_donation_widget($atts, string $return_key = '') {
    $settings = self::settings();
    $raw_campaign = is_string($atts['campaign'] ?? null) ? trim($atts['campaign']) : '';
    $slug = $raw_campaign === '' ? self::default_campaign_slug($settings) : sanitize_key($raw_campaign);
    if ($raw_campaign !== '' && !self::available_campaign($settings, $slug)) {
      return empty($settings['general']['enabled']) ? '' : '<p class="plugin-payments-campaign-unavailable">'.esc_html__('This campaign is not accepting donations.', 'plugin-ui-suite').'</p>';
    }
    $s=apply_filters('plugin_payments_widget_settings', self::apply_campaign($settings, $slug), $atts);
    if (empty($s['general']['enabled'])) return '';
    self::enqueue_frontend_assets();
    $p=self::gateway_manager()->get($s['active_provider']);
    $caps=$p?$p->get_capabilities():[];
    $supports_recurring=!empty($caps['subscriptions']) && !empty($s['recurring']['enabled']);
    $supports_intervals=$supports_recurring && $p->get_id() === 'stripe';
    $show_fee_recovery=!empty($caps['fee_recovery']) && !empty($s['fee_recovery']['enabled']) && ($s['fee_recovery']['payer'] ?? 'rescue') === 'donor';
    $frequency_suffixes=['week'=>__('per week','plugin-ui-suite'),'month'=>__('per month','plugin-ui-suite'),'year'=>__('per year','plugin-ui-suite')];
    $default=($atts['default']??$s['general']['default_type'])==='monthly'?'recurring':($atts['default']??$s['general']['default_type']);
    $default=$default==='recurring' && $supports_recurring ? 'recurring' : 'one_off';
    $choices=[];
    if (!empty($s['one_off']['enabled'])) {
      $choices['one_off']=['label'=>$p && $p->get_id() === 'stripe' ? __('One-Time','plugin-ui-suite') : __('One-off','plugin-ui-suite'),'settings'=>'one_off','cadence'=>''];
    }
    if ($supports_intervals) {
      foreach (Plugin_Stripe_Payment_Provider::donation_intervals() as $interval=>$label) {
        $choices[$interval]=['label'=>$label,'settings'=>'recurring','cadence'=>$frequency_suffixes[$interval]];
      }
      if ($default === 'recurring') $default='month';
    } elseif ($supports_recurring) {
      $choices['recurring']=['label'=>__('Monthly','plugin-ui-suite'),'settings'=>'recurring','cadence'=>''];
    }
    if (!$choices) return '';
    if (!isset($choices[$default])) $default=isset($choices['month']) ? 'month' : array_key_first($choices);
    $continue_accent=sanitize_hex_color($s['appearance']['continue_accent'] ?? '');
    $continue_ink=$continue_accent ? Plugin_UI_Suite_Plugin::button_ink($continue_accent, Plugin_UI_Suite_Plugin::contrast_ink($continue_accent)) : '';
    $widget_id=function_exists('wp_unique_id') ? wp_unique_id('plugin-payments-') : 'plugin-payments-'.uniqid();
    $describedby=$widget_id.'-impact '.$widget_id.'-error';
    $campaign_widget = !empty($s['active_campaign']['slug']);
    $campaign_modal = $campaign_widget && $return_key !== '';
    $campaign_embed = $campaign_widget && !$campaign_modal && $raw_campaign !== '';
    $show_embed_title = empty($s['appearance']['hide_campaign_embed_title']);
    $photos = $campaign_embed ? self::sanitize_campaign_photos($s['active_campaign']['campaign_photos'] ?? []) : [];
    if ($campaign_embed && !$photos && !empty($s['active_campaign']['featured_image'])) {
      $photos = self::sanitize_campaign_photos([$s['active_campaign']['featured_image']]);
    }
    $display_title = $campaign_widget && !$campaign_modal ? ($s['active_campaign']['name'] ?: $s['general']['title']) : $s['general']['title'];
    if ($campaign_embed) $display_title = ($s['active_campaign']['title'] ?? '') ?: $display_title;
    ob_start(); ?>
<section <?php echo Plugin_UI_Suite_Plugin::widget_presentation_attributes(!$campaign_modal, ($campaign_modal ? ['widget_transparent_background'=>1,'widget_wave_style'=>'minimal'] : []) + Plugin_UI_Suite_Plugin::widget_visibility_overrides($s['appearance'])); ?> id="<?php echo esc_attr($widget_id); ?>" class="plugin-payments-widget plugin-payments-<?php echo esc_attr($s['appearance']['mode']); ?><?php if ($campaign_embed) echo ' rps-campaign-embed'; ?>" style="--ssp-primary:<?php echo esc_attr($s['appearance']['primary']); ?>;--ssp-on-primary:<?php echo esc_attr(Plugin_UI_Suite_Plugin::button_ink($s['appearance']['primary'], self::readable_text_color($s['appearance']['primary']))); ?>;--ssp-bg:<?php echo esc_attr($s['appearance']['background']); ?>;--ssp-text:<?php echo esc_attr($s['appearance']['text']); ?>;--ssp-radius:<?php echo (int)$s['appearance']['radius']; ?>px<?php if($continue_accent): ?>;--ssp-continue-accent:<?php echo esc_attr($continue_accent); ?>;--ssp-continue-ink:<?php echo esc_attr($continue_ink); ?><?php endif; ?>" data-currency="<?php echo esc_attr($s['general']['currency']); ?>" data-default-type="<?php echo esc_attr($default); ?>" data-provider="<?php echo esc_attr($p?$p->get_id():''); ?>" data-campaign="<?php echo esc_attr($s['active_campaign']['slug'] ?? ''); ?>" data-payment-return-key="<?php echo esc_attr($return_key); ?>" data-fee-rate="<?php echo esc_attr(self::fee_profile($s['active_provider'],$s['general']['currency'])['rate'] ?? 0); ?>" data-fee-fixed="<?php echo esc_attr(self::fee_profile($s['active_provider'],$s['general']['currency'])['fixed'] ?? 0); ?>" <?php if ($campaign_embed && !$show_embed_title): ?>aria-label="<?php echo esc_attr($display_title); ?>"<?php else: ?>aria-labelledby="<?php echo esc_attr($widget_id); ?>-title"<?php endif; ?>>
  <?php if (!$campaign_widget): ?><p class="rps-donation-eyebrow rps-widget-title">Support the rescue</p><?php endif; ?>
  <?php if (!$campaign_embed || $show_embed_title): ?>
    <h2 class="<?php echo $campaign_embed ? 'rps-campaign-embed-title' : 'rps-widget-title'; ?>" id="<?php echo esc_attr($widget_id); ?>-title"><?php echo esc_html($display_title); ?></h2>
  <?php endif; ?>
  <?php if ($photos): ?>
    <div class="rps-campaign-embed-photos" data-rps-campaign-embed-media>
      <img class="rps-campaign-embed-image" src="<?php echo esc_url($photos[0]); ?>" alt="<?php echo esc_attr($display_title); ?>" loading="lazy" decoding="async" data-rps-campaign-main-photo />
      <?php if (count($photos) > 1): ?>
        <div class="rps-campaign-embed-thumbs" role="group" aria-label="<?php esc_attr_e('Campaign photos','plugin-ui-suite'); ?>">
          <?php foreach ($photos as $photo_index => $photo): ?>
            <button type="button" data-rps-campaign-photo="<?php echo esc_url($photo); ?>" data-photo-alt="<?php echo esc_attr(sprintf(__('%1$s photo %2$d','plugin-ui-suite'),$display_title,$photo_index+1)); ?>" aria-current="<?php echo $photo_index === 0 ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr(sprintf(__('Show photo %d','plugin-ui-suite'),$photo_index+1)); ?>"><img src="<?php echo esc_url($photo); ?>" alt="" loading="lazy" decoding="async" /></button>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if (!$campaign_widget || $campaign_modal): ?><p class="plugin-payments-subtitle rps-widget-subtitle"><?php echo esc_html($s['general']['subtitle']); ?></p><?php endif; ?>
  <?php if(!$campaign_widget && $s['general']['intro_text']): ?><p class="plugin-payments-intro"><?php echo esc_html($s['general']['intro_text']); ?></p><?php endif; ?>
  <?php if((!$campaign_widget || $campaign_modal) && $s['general']['learn_more_url']): ?><p><a class="plugin-payments-learn" href="<?php echo esc_url($s['general']['learn_more_url']); ?>"><?php esc_html_e('Learn more','plugin-ui-suite'); ?></a></p><?php endif; ?>
  <div class="plugin-payments-types<?php echo $supports_intervals ? ' plugin-payments-types-intervals' : ''; ?>" role="tablist" aria-label="<?php esc_attr_e('Donation frequency','plugin-ui-suite'); ?>">
    <?php foreach($choices as $choice=>$option): ?>
      <button id="<?php echo esc_attr($widget_id.'-tab-'.$choice); ?>" type="button" role="tab" data-payment-type="<?php echo esc_attr($choice); ?>" aria-controls="<?php echo esc_attr($widget_id.'-panel-'.$choice); ?>" aria-selected="<?php echo $choice===$default ? 'true' : 'false'; ?>" tabindex="<?php echo $choice===$default ? '0' : '-1'; ?>"<?php echo $choice===$default ? ' class="is-active"' : ''; ?>><?php echo esc_html($option['label']); ?><?php if($choice==='recurring'): ?> <span aria-hidden="true">&hearts;</span><?php endif; ?></button>
    <?php endforeach; ?>
  </div>
  <?php foreach($choices as $choice=>$option): $section=$option['settings']; ?>
    <div id="<?php echo esc_attr($widget_id.'-panel-'.$choice); ?>" class="plugin-payments-amounts" role="tabpanel" data-payment-section="<?php echo esc_attr($choice); ?>" data-payment-charge-type="<?php echo esc_attr($section); ?>" data-payment-label="<?php echo esc_attr($option['label']); ?>"<?php if($option['cadence']!==''): ?> data-payment-interval="<?php echo esc_attr($choice); ?>" data-payment-cadence="<?php echo esc_attr($option['cadence']); ?>"<?php endif; ?> data-min-amount="<?php echo esc_attr($s[$section]['min']); ?>" data-max-amount="<?php echo esc_attr($s[$section]['max']); ?>" data-min-label="<?php echo esc_attr(self::money($s[$section]['min'],$s['general']['currency'])); ?>" data-max-label="<?php echo esc_attr(self::money($s[$section]['max'],$s['general']['currency'])); ?>" aria-labelledby="<?php echo esc_attr($widget_id.'-tab-'.$choice); ?>" <?php echo $choice===$default?'':'hidden'; ?>>
      <?php foreach($s[$section]['presets'] as $preset): ?><button type="button" data-payment-amount="<?php echo esc_attr($preset['amount']); ?>" data-payment-description="<?php echo esc_attr($preset['description']); ?>" aria-pressed="false"><?php echo esc_html(self::money($preset['amount'],$s['general']['currency'])); ?></button><?php endforeach; ?>
      <?php if(!empty($s[$section]['allow_custom']) && ($section==='one_off' || !empty($caps['variable_subscriptions']))): ?>
        <label for="<?php echo esc_attr($widget_id.'-'.$choice.'-custom'); ?>"><?php esc_html_e('Choose your own amount','plugin-ui-suite'); ?><span class="plugin-payments-hint"><?php printf(esc_html__('Between %1$s and %2$s','plugin-ui-suite'), esc_html(self::money($s[$section]['min'],$s['general']['currency'])), esc_html(self::money($s[$section]['max'],$s['general']['currency']))); ?></span><input id="<?php echo esc_attr($widget_id.'-'.$choice.'-custom'); ?>" type="number" min="<?php echo esc_attr($s[$section]['min']); ?>" max="<?php echo esc_attr($s[$section]['max']); ?>" step="0.01" inputmode="decimal" data-payment-custom data-payment-description="<?php esc_attr_e('Custom donation amount selected.','plugin-ui-suite'); ?>" aria-describedby="<?php echo esc_attr($describedby); ?>" /></label>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if($show_fee_recovery): ?><label class="plugin-payments-fee-recovery"><input type="checkbox" data-payment-fee-recovery checked /> <span><?php echo esc_html($s['fee_recovery']['wording']); ?></span></label><?php endif; ?>
  <?php if($show_fee_recovery || $supports_intervals): ?><p class="plugin-payments-total" data-payment-total aria-live="polite"></p><?php endif; ?>
  <?php if(!empty($caps['gift_aid']) && !empty($s['gift_aid']['enabled'])): ?><label class="plugin-payments-gift-aid"><input type="checkbox" data-payment-gift-aid <?php echo !empty($s['gift_aid']['required']) ? 'required aria-required="true"' : ''; ?> /> <span><strong><?php echo esc_html($s['gift_aid']['wording']); ?></strong><br><?php echo esc_html($s['gift_aid']['declaration']); ?></span></label><?php endif; ?>
  <p id="<?php echo esc_attr($widget_id); ?>-impact" class="plugin-payments-impact" data-payment-impact aria-live="polite"></p>
  <p id="<?php echo esc_attr($widget_id); ?>-error" class="plugin-payments-error" data-payment-error role="status" aria-live="polite"></p>
  <button type="button" class="plugin-payments-continue" data-payment-continue disabled><?php echo esc_html($s['general']['button_text']); ?></button>
</section><?php return ob_get_clean(); }
  private static function money($amount,$currency){ $symbol=['GBP'=>'£','USD'=>'$','EUR'=>'€'][$currency]??$currency.' '; return $symbol.rtrim(rtrim(number_format((float)$amount,2), '0'), '.'); }
  private static function readable_text_color($hex){ $hex=ltrim((string)$hex,'#'); if(strlen($hex)===3) $hex=$hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2]; if(strlen($hex)!==6) return '#ffffff'; $r=hexdec(substr($hex,0,2)); $g=hexdec(substr($hex,2,2)); $b=hexdec(substr($hex,4,2)); $l=(0.2126*$r+0.7152*$g+0.0722*$b)/255; return $l>0.55?'#111827':'#ffffff'; }
  private static function payment_is_successful(string $status): bool {
    return in_array($status, ['succeeded','paid','invoice_paid','completed','captured','confirmed'], true);
  }

  private static function stripe_has_minor_units(string $currency): bool {
    return !in_array(strtoupper($currency), ['BIF','CLP','DJF','GNF','JPY','KMF','KRW','MGA','PYG','RWF','UGX','VND','VUV','XAF','XOF','XPF'], true);
  }

  /** Legacy Stripe rows are visible, but can't prove environment or attribution. */
  private static function payment_row(array $event): array {
    $data = is_array($event['data'] ?? null) ? $event['data'] : [];
    $id = (string)($event['id'] ?? '');
    $provider = sanitize_key($event['provider'] ?? $data['provider'] ?? '');
    $event_id = (string)($event['event_id'] ?? '');
    $legacy_stripe = $provider === '' && self::stripe_object_id($event_id, 'evt_') !== ''
      && (self::stripe_object_id($id, 'pi_') !== '' || self::stripe_object_id($id, 'cs_') !== '' || self::stripe_object_id($id, 'in_') !== '');
    if ($legacy_stripe) $provider = 'stripe';
    $currency = strtoupper(sanitize_text_field($data['currency'] ?? $event['currency'] ?? ''));
    $raw = $data['amount'] ?? $event['amount'] ?? null;
    $amount = is_numeric($raw) && preg_match('/^[A-Z]{3}$/D', $currency) ? (float)$raw : null;
    $unit = $data['amount_unit'] ?? '';
    if ($amount !== null && ($unit === 'stripe_minor' || $legacy_stripe) && self::stripe_has_minor_units($currency)) $amount /= 100;
    if ($provider === 'stripe' && $unit !== 'stripe_minor' && !$legacy_stripe) $amount = null;
    $type = sanitize_key($data['type'] ?? '');
    if ($legacy_stripe && !empty($data['subscription'])) $type = 'recurring';
    $mode = sanitize_key($data['mode'] ?? '');
    if (!in_array($mode, ['live','test'], true) || ($provider === 'stripe' && $unit !== 'stripe_minor')) $mode = 'unverified';
    return [
      'id'=>$id, 'status'=>sanitize_key($event['status'] ?? ''), 'date'=>$data['recorded_at'] ?? $event['updated_at'] ?? $event['created_at'] ?? '',
      'provider'=>$provider, 'campaign'=>sanitize_key($data['campaign'] ?? ''), 'type'=>$type,
      'recurring_interval'=>sanitize_key($data['recurring_interval'] ?? ''), 'mode'=>$mode, 'currency'=>$currency, 'amount'=>$amount,
    ];
  }

  private static function dashboard_rows($filters=[]): array {
    $rows = [];
    foreach ((array)get_option(self::PAYMENT_EVENTS_KEY, []) as $event) {
      if (!is_array($event)) continue;
      $row = self::payment_row($event);
      // Gift Aid is a declaration, not evidence of funds received, and is
      // reported separately. Historical unverified rows remain in Transactions.
      if ($row['mode'] !== 'unverified' && self::dashboard_row_matches($row, $filters)) $rows[] = $row;
    }
    return $rows;
  }

  private static function report_money(float $amount, string $currency): string {
    $symbol = ['GBP'=>'£','USD'=>'$','EUR'=>'€'][$currency] ?? $currency.' ';
    return $symbol.number_format_i18n($amount, self::stripe_has_minor_units($currency) ? 2 : 0);
  }

  private static function dashboard_row_matches($row, $filters) {
    foreach (['campaign','provider','type','currency','mode'] as $key) if (!empty($filters[$key]) && strtolower((string)$row[$key]) !== strtolower((string)$filters[$key])) return false;
    $time = !empty($row['date']) ? strtotime($row['date']) : 0;
    if (!empty($filters['date_from']) && $time && $time < strtotime($filters['date_from'].' 00:00:00')) return false;
    if (!empty($filters['date_to']) && $time && $time > strtotime($filters['date_to'].' 23:59:59')) return false;
    return true;
  }
  private static function dashboard_sum($rows, $callback) { $sum=0; foreach($rows as $row) if($callback($row)) $sum+=(float)$row['amount']; return $sum; }
  private static function dashboard_top($rows, $key) { $totals=[]; foreach($rows as $row){ $label=$row[$key] ?: __('Unassigned','plugin-ui-suite'); $totals[$label]=($totals[$label]??0)+(float)$row['amount']; } arsort($totals); return array_slice($totals,0,5,true); }
  private static function render_dashboard($settings, $providers) {
    $filter_mode = sanitize_key($_GET['dashboard_mode'] ?? '');
    if (!in_array($filter_mode, ['live','test'], true)) {
      $filter_mode = ($settings['active_provider'] ?? '') === 'stripe'
        && str_starts_with((string)($settings['provider_settings']['stripe']['secret_key'] ?? ''), 'sk_test_') ? 'test' : 'live';
    }
    $currency = strtoupper(sanitize_text_field($_GET['dashboard_currency'] ?? ''));
    if (!preg_match('/^[A-Z]{3}$/D', $currency)) $currency = strtoupper($settings['general']['currency'] ?? 'GBP');
    $filters = ['campaign'=>sanitize_key($_GET['dashboard_campaign']??''),'provider'=>sanitize_key($_GET['dashboard_provider']??''),'type'=>sanitize_key($_GET['dashboard_type']??''),'currency'=>$currency,'mode'=>$filter_mode,'date_from'=>sanitize_text_field($_GET['dashboard_date_from']??''),'date_to'=>sanitize_text_field($_GET['dashboard_date_to']??'')];
    $rows = self::dashboard_rows($filters);
    $paid = array_values(array_filter($rows, static fn($row) => self::payment_is_successful($row['status']) && $row['amount'] !== null && $row['amount'] > 0));
    $now = current_time('Y-m-d');
    $today = self::dashboard_sum($paid, static fn($r) => str_starts_with($r['date'], $now));
    $month = self::dashboard_sum($paid, static fn($r) => str_starts_with($r['date'], substr($now,0,7)));
    $year = self::dashboard_sum($paid, static fn($r) => str_starts_with($r['date'], substr($now,0,4)));
    $recurring = self::dashboard_sum($paid, static fn($r) => $r['type'] === 'recurring');
    $avg = $paid ? array_sum(array_column($paid,'amount'))/count($paid) : 0;
    $failure = ['failed','invoice_failed','declined','denied'];
    $refund = ['refunded','reversed','chargeback'];
    $failed = count(array_filter($rows, static fn($r) => in_array($r['status'], $failure, true)));
    $refunded = count(array_filter($rows, static fn($r) => in_array($r['status'], $refund, true)));
    $successful = count($paid);
    $completed = $successful + $failed + $refunded;
    $success_rate = $completed ? round((($successful + $refunded)/$completed)*100,1).'%' : '—';
    $refund_rate = $refunded ? round(($refunded/($successful + $refunded))*100,1).'%' : '—';
    echo '<style>.ssp-dashboard{display:grid;gap:16px;margin:16px 0}.ssp-dashboard-filters,.ssp-dashboard-cards,.ssp-dashboard-charts{display:grid;gap:12px}.ssp-dashboard-filters{grid-template-columns:repeat(auto-fit,minmax(150px,1fr));align-items:end}.ssp-dashboard-cards{grid-template-columns:repeat(auto-fit,minmax(160px,1fr))}.ssp-card,.ssp-chart{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px}.ssp-card strong{display:block;font-size:1.35rem}.ssp-bar{height:12px;background:#eef2f7;border-radius:999px;overflow:hidden}.ssp-bar span{display:block;height:100%;background:#401268}.ssp-chart-row{display:grid;grid-template-columns:minmax(90px,160px) 1fr auto;gap:8px;align-items:center;margin:8px 0}@media(max-width:600px){.ssp-chart-row{grid-template-columns:1fr}.ssp-dashboard-filters{grid-template-columns:1fr}}</style>';
    echo '<div class="ssp-dashboard"><h2>'.esc_html__('Payments Dashboard','plugin-ui-suite').'</h2><form class="ssp-dashboard-filters" method="get"><input type="hidden" name="page" value="plugin-ui-suite"/><input type="hidden" name="tab" value="payments"/>';
    echo '<label>'.esc_html__('Payment environment','plugin-ui-suite').' <select name="dashboard_mode"><option value="live" '.selected($filter_mode,'live',false).'>'.esc_html__('Live payments','plugin-ui-suite').'</option><option value="test" '.selected($filter_mode,'test',false).'>'.esc_html__('Sandbox tests','plugin-ui-suite').'</option></select></label>';
    echo '<label>Campaign <select name="dashboard_campaign"><option value="">All</option>'; foreach($settings['campaigns']??[] as $slug=>$c) echo '<option value="'.esc_attr($slug).'" '.selected($filters['campaign'],$slug,false).'>'.esc_html($slug).'</option>'; echo '</select></label>';
    echo '<label>Provider <select name="dashboard_provider"><option value="">All</option>'; foreach($providers as $id=>$p) echo '<option value="'.esc_attr($id).'" '.selected($filters['provider'],$id,false).'>'.esc_html($p->get_name()).'</option>'; echo '</select></label>';
    echo '<label>Date from <input type="date" name="dashboard_date_from" value="'.esc_attr($filters['date_from']).'"/></label><label>Date to <input type="date" name="dashboard_date_to" value="'.esc_attr($filters['date_to']).'"/></label><label>Donation type <select name="dashboard_type"><option value="">All</option><option value="one_off" '.selected($filters['type'],'one_off',false).'>One-off</option><option value="recurring" '.selected($filters['type'],'recurring',false).'>Recurring</option></select></label><label>Currency <input name="dashboard_currency" value="'.esc_attr($filters['currency']).'" placeholder="GBP"/></label><button class="button button-primary">Filter</button></form>';
    echo '<p class="description">'.esc_html($filter_mode === 'test' ? __('Sandbox payments only. No money was collected.','plugin-ui-suite') : __('Live payments only. Sandbox activity does not count towards these totals.','plugin-ui-suite')).' '.esc_html__('Older transactions without confirmed payment environment remain visible in Transactions, but are excluded from totals.','plugin-ui-suite').'</p>';
    foreach ([['Today',$today],['This month',$month],['This year',$year],['Recorded recurring donations',$recurring],['Average donation',$avg],['Payment success rate',$success_rate],['Refund rate',$refund_rate]] as $card) echo '<div class="ssp-card"><span>'.esc_html($card[0]).'</span><strong>'.esc_html(is_numeric($card[1])?self::report_money((float)$card[1],$currency):$card[1]).'</strong></div>';
    echo '<div class="ssp-dashboard-charts"><div class="ssp-chart"><h3>Campaign progress</h3>'.self::dashboard_campaign_progress_chart($settings['campaigns']??[],$currency,$filter_mode).'</div><div class="ssp-chart"><h3>Top campaigns</h3>'.self::dashboard_chart(self::dashboard_top($paid,'campaign'),$currency).'</div><div class="ssp-chart"><h3>Top payment methods</h3>'.self::dashboard_chart(self::dashboard_top($paid,'provider'),$currency).'</div></div></div>';
  }
  private static function dashboard_campaign_progress_chart($campaigns, $currency, $mode){ $items=[]; foreach((array)$campaigns as $slug=>$campaign){ if(!empty($campaign['goal'])){ $campaign=self::campaign_with_metrics((array)$campaign,$currency,$mode); $items[$slug]=['progress'=>(float)($campaign['amount_raised']??0),'goal'=>(float)$campaign['goal']]; }} if(empty($items)) return '<p>'.esc_html__('No campaign goals configured.','plugin-ui-suite').'</p>'; $html=''; foreach($items as $slug=>$data){ $pct=$data['goal']>0?min(100,($data['progress']/$data['goal'])*100):0; $html.='<div class="ssp-chart-row"><span>'.esc_html($slug).'</span><div class="ssp-bar"><span style="width:'.esc_attr($pct).'%"></span></div><strong>'.esc_html(self::money($data['progress'],$currency).' / '.self::money($data['goal'],$currency)).'</strong></div>'; } return $html; }
  private static function dashboard_chart($items,$currency){ if(empty($items)) return '<p>'.esc_html__('No data yet.','plugin-ui-suite').'</p>'; $max=max($items); $html=''; foreach($items as $label=>$value){ $pct=$max>0?($value/$max)*100:0; $html.='<div class="ssp-chart-row"><span>'.esc_html($label).'</span><div class="ssp-bar"><span style="width:'.esc_attr($pct).'%"></span></div><strong>'.esc_html(self::money($value,$currency)).'</strong></div>'; } return $html; }

  private static function render_payments_embed_page($settings) {
    $tag = self::SHORTCODE;
    $gallery_tag = self::GALLERY_SHORTCODE;
    $available = array_filter($settings['campaigns'] ?? [], static fn($campaign, $slug)=>self::available_campaign($settings, (string)$slug), ARRAY_FILTER_USE_BOTH);
    $selected_slug = self::default_campaign_slug($settings) ?: (key($available) ?? '');
    $code_for = static fn($slug) => '['.$tag.' campaign="'.$slug.'"]';
    ?>
    <section class="plugin-payments-section active" id="payments-embed">
      <h2><?php esc_html_e('Donation Widget Embed','plugin-ui-suite'); ?></h2>
      <p class="description"><?php esc_html_e('Paste a shortcode into a WordPress Shortcode block or a page-builder shortcode field. Keep using the standard widget if you do not need a campaign gallery.','plugin-ui-suite'); ?></p>
      <div class="plugin-suite-grid">
        <div class="plugin-suite-card">
          <h3><?php esc_html_e('Standard donation widget','plugin-ui-suite'); ?></h3>
          <p><?php esc_html_e('Shows your default campaign if one is selected. Otherwise, this is a general donation widget.','plugin-ui-suite'); ?></p>
          <label for="ssp-donation-shortcode" class="screen-reader-text"><?php esc_html_e('Standard donation shortcode','plugin-ui-suite'); ?></label>
          <input id="ssp-donation-shortcode" class="large-text code" readonly value="<?php echo esc_attr('['.$tag.']'); ?>" />
          <p><button type="button" class="button" data-ssp-copy-shortcode="ssp-donation-shortcode"><?php esc_html_e('Copy standard shortcode','plugin-ui-suite'); ?></button></p>
          <p class="description"><code><?php echo esc_html('['.$tag.' default="recurring"]'); ?></code> <?php esc_html_e('starts on monthly giving if your provider supports it.','plugin-ui-suite'); ?></p>
        </div>
        <div class="plugin-suite-card">
          <h3><?php esc_html_e('Single campaign','plugin-ui-suite'); ?></h3>
          <p><?php esc_html_e('Use this on a page dedicated to one appeal.','plugin-ui-suite'); ?></p>
          <?php if ($available): ?>
            <p><label for="ssp-donation-embed-campaign"><?php esc_html_e('Choose a campaign','plugin-ui-suite'); ?></label>
            <select id="ssp-donation-embed-campaign"><?php foreach ($available as $slug=>$campaign): ?>
              <option value="<?php echo esc_attr($code_for($slug)); ?>" <?php selected($slug,$selected_slug); ?>><?php echo esc_html($campaign['name'] ?: $slug); ?></option>
            <?php endforeach; ?></select></p>
            <label for="ssp-donation-campaign-shortcode" class="screen-reader-text"><?php esc_html_e('Single campaign shortcode','plugin-ui-suite'); ?></label>
            <input id="ssp-donation-campaign-shortcode" class="large-text code" readonly value="<?php echo esc_attr($code_for($selected_slug)); ?>" />
            <p><button type="button" class="button button-primary" data-ssp-copy-shortcode="ssp-donation-campaign-shortcode"><?php esc_html_e('Copy campaign shortcode','plugin-ui-suite'); ?></button></p>
          <?php else: ?>
            <p><a href="<?php echo esc_url(add_query_arg(['page'=>'plugin-ui-suite','tab'=>'payments','payments_section'=>'campaigns'],admin_url('admin.php'))); ?>"><?php esc_html_e('Set up an active campaign first','plugin-ui-suite'); ?></a></p>
          <?php endif; ?>
        </div>
        <div class="plugin-suite-card">
          <h3><?php esc_html_e('Campaign gallery','plugin-ui-suite'); ?></h3>
          <p><?php esc_html_e('Shows all active campaigns as cards. Visitors can open the donation form without leaving the gallery page.','plugin-ui-suite'); ?></p>
          <label for="ssp-donation-gallery-shortcode" class="screen-reader-text"><?php esc_html_e('Campaign gallery shortcode','plugin-ui-suite'); ?></label>
          <input id="ssp-donation-gallery-shortcode" class="large-text code" readonly value="<?php echo esc_attr('['.$gallery_tag.']'); ?>" />
          <p><button type="button" class="button button-primary" data-ssp-copy-shortcode="ssp-donation-gallery-shortcode"><?php esc_html_e('Copy gallery shortcode','plugin-ui-suite'); ?></button></p>
        </div>
      </div>
      <p id="ssp-donation-copy-status" role="status" aria-live="polite"></p>
      <script>
      (function(){
        var choices = document.getElementById("ssp-donation-embed-campaign");
        if (choices) choices.addEventListener("change", function(){
          document.getElementById("ssp-donation-campaign-shortcode").value = this.value;
        });
        document.querySelectorAll("#payments-embed [data-ssp-copy-shortcode]").forEach(function(button){
          button.addEventListener("click", function(){
            var input = document.getElementById(button.dataset.sspCopyShortcode);
            var status = document.getElementById("ssp-donation-copy-status");
            input.focus();
            input.select();
            function say(copied) {
              status.textContent = copied ? <?php echo wp_json_encode(__('Shortcode copied.','plugin-ui-suite')); ?> : <?php echo wp_json_encode(__('Shortcode selected. Use your keyboard to copy it.','plugin-ui-suite')); ?>;
            }
            if (navigator.clipboard) navigator.clipboard.writeText(input.value).then(function(){say(true);},function(){say(false);});
            else say(false);
          });
        });
      }());
      </script>
    </section>
    <?php
  }

  private static function render_transactions_page($settings) {
    $events = array_reverse((array)get_option(self::PAYMENT_EVENTS_KEY, []));
    echo '<section class="plugin-payments-section active" id="payments-transactions"><h2>'.esc_html__('Transactions','plugin-ui-suite').'</h2><p class="description">'.esc_html__('Older transactions with an unverified payment environment are shown for reference. Check the provider before using them for reconciliation.','plugin-ui-suite').'</p>';
    echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Reference</th><th>Status</th><th>Provider</th><th>Campaign</th><th>Type</th><th>Environment</th><th>Amount</th></tr></thead><tbody>';
    if (!$events) echo '<tr><td colspan="8">'.esc_html__('No transactions recorded yet.','plugin-ui-suite').'</td></tr>';
    foreach ($events as $event) {
      if (!is_array($event)) continue;
      $row = self::payment_row($event);
      $mode = ['live'=>__('Live','plugin-ui-suite'),'test'=>__('Sandbox','plugin-ui-suite'),'unverified'=>__('Unverified','plugin-ui-suite')][$row['mode']];
      $type = $row['type'] === 'recurring'
        ? (Plugin_Stripe_Payment_Provider::donation_intervals()[$row['recurring_interval']] ?? __('Recurring','plugin-ui-suite'))
        : ($row['type'] === 'one_off' ? __('One-time','plugin-ui-suite') : '—');
      $amount = $row['amount'] === null ? '—' : self::report_money($row['amount'], $row['currency']);
      echo '<tr><td>'.esc_html($row['date']).'</td><td><code>'.esc_html($row['id']).'</code></td><td>'.esc_html($row['status']).'</td><td>'.esc_html($row['provider']).'</td><td>'.esc_html($row['campaign']).'</td><td>'.esc_html($type).'</td><td>'.esc_html($mode).'</td><td>'.esc_html($amount).'</td></tr>';
    }
    echo '</tbody></table></section>';
  }

  private static function render_reports_page($settings, $providers) {
    echo '<section class="plugin-payments-section active" id="payments-reports">';
    self::render_dashboard($settings, $providers);
    if (!get_option(self::PAYMENT_EVENTS_KEY, []) && !get_option(self::GIFT_AID_KEY, [])) echo '<div class="plugin-suite-card"><h3>'.esc_html__('Reports are ready for live donation data','plugin-ui-suite').'</h3><p>'.esc_html__('There is no payment data to chart yet. After checkout events are recorded, this page will show campaign progress, top providers, recurring income, success rate, refund rate and Gift Aid export activity.','plugin-ui-suite').'</p></div>';
    echo '</section>';
  }

  private static function render_payment_diagnostics_page($settings, $providers) {
    $gift_rows = get_option(self::GIFT_AID_KEY, []);
    echo '<section class="plugin-payments-section active" id="payments-diagnostics"><h2>'.esc_html__('Diagnostics','plugin-ui-suite').'</h2>';
    echo '<div class="plugin-suite-card"><h3>'.esc_html__('Payment provider checks','plugin-ui-suite').'</h3><table class="widefat striped"><thead><tr><th>Provider</th><th>Status</th><th>Message</th><th>Webhook URL</th></tr></thead><tbody>';
    foreach($providers as $id=>$provider){ $status=$provider->validate_configuration($settings['provider_settings'][$id]??[]); echo '<tr><td>'.esc_html($provider->get_name()).'</td><td>'.esc_html($status['connected']?__('Ready','plugin-ui-suite'):__('Needs configuration','plugin-ui-suite')).'</td><td>'.esc_html($status['message']).'</td><td><code>'.esc_html(rest_url('plugin-payments/v1/'.$id.'-webhook')).'</code></td></tr>'; }
    echo '</tbody></table></div><div class="plugin-suite-card"><h3>'.esc_html__('System information','plugin-ui-suite').'</h3><p><button type="button" class="button" data-ssp-copy-system>'.esc_html__('Copy System Information','plugin-ui-suite').'</button></p><textarea id="ssp-payment-system-info" class="large-text code" rows="7" readonly>'.esc_textarea(wp_json_encode(['plugin_version'=>PLUGIN_SUITE_VERSION,'wordpress'=>get_bloginfo('version'),'php'=>PHP_VERSION,'rest_base'=>rest_url('plugin-payments/v1/'),'active_provider'=>$settings['active_provider'],'providers'=>array_keys($providers),'payment_events'=>count((array)get_option(self::PAYMENT_EVENTS_KEY, [])),'webhook_events'=>count((array)get_option(self::WEBHOOK_EVENTS_KEY, [])),'gift_aid_declarations'=>count((array)$gift_rows)], JSON_PRETTY_PRINT)).'</textarea></div>';
    echo '<div class="plugin-suite-card"><h3>'.esc_html__('Gift Aid export','plugin-ui-suite').'</h3><p><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=plugin_payments_export_gift_aid'),'plugin_payments_export_gift_aid')).'">'.esc_html__('Export Gift Aid CSV','plugin-ui-suite').'</a></p><p class="description">Exports all stored Gift Aid declarations. If there are no declarations yet, the CSV contains only headers.</p></div>';
    echo '<div class="plugin-suite-card"><h3>'.esc_html__('Recent logs','plugin-ui-suite').'</h3><pre>'.esc_html(wp_json_encode(['last_payment'=>array_slice((array)get_option(self::PAYMENT_EVENTS_KEY, []), -1),'last_webhook'=>array_slice((array)get_option(self::WEBHOOK_EVENTS_KEY, []), -1),'audit'=>array_slice((array)get_option(self::AUDIT_KEY, []), -10)], JSON_PRETTY_PRINT)).'</pre></div><script>document.querySelector("[data-ssp-copy-system]")?.addEventListener("click",function(){var t=document.getElementById("ssp-payment-system-info");t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}this.textContent="Copied";});</script></section>';
  }

  private static function render_registry_admin_page($section) {
    if (!class_exists('Plugin_UI_Suite_Registry')) return false;
    $section = sanitize_key($section ?: 'dashboard');
    $settings = self::settings();
    echo '<div class="wrap"><h1>'.esc_html__('Payments', 'plugin-ui-suite').' · '.esc_html(ucwords(str_replace('-',' ', $section))).'</h1>';
    echo '<nav class="plugin-suite-subnav plugin-payments-subnav" aria-label="Payments settings sections">';
    foreach (Plugin_UI_Suite_Registry::navigation_items('payments') as $item) {
      $url = add_query_arg(['page'=>'plugin-ui-suite-payments-'.$item['slug']], admin_url('admin.php'));
      printf('<a class="%s" href="%s" %s>%s</a>', $section === $item['slug'] ? 'active' : '', esc_url($url), $section === $item['slug'] ? 'aria-current="page"' : '', esc_html($item['label']));
    }
    echo '</nav>';
    if ($section === 'dashboard') { self::render_dashboard($settings, self::gateway_manager()->all()); echo '</div>'; return true; }
    if ($section === 'embed') { self::render_payments_embed_page($settings); echo '</div>'; return true; }
    if ($section === 'transactions') { self::render_transactions_page($settings); echo '</div>'; return true; }
    if ($section === 'reports') { self::render_reports_page($settings, self::gateway_manager()->all()); echo '</div>'; return true; }
    if ($section === 'diagnostics') { self::render_payment_diagnostics_page($settings, self::gateway_manager()->all()); echo '</div>'; return true; }
    if ($section === 'help') { echo '<div class="plugin-suite-grid">'; foreach (Plugin_UI_Suite_Registry::help_items() as $guide) if (in_array('payments', (array)($guide['modules'] ?? ['payments']), true) || preg_match('/Stripe|PayPal|Square|GoCardless|SumUp|Gift Aid|Fees/i', $guide['title'] ?? '')) echo '<div class="plugin-suite-card"><h2>'.esc_html($guide['title']).'</h2><p>'.esc_html($guide['content'] ?? '').'</p></div>'; echo '</div></div>'; return true; }
    if ($section === 'providers') { echo '<div class="plugin-suite-card"><p>'.esc_html__('Payment provider connections now live in Integrations.', 'plugin-ui-suite').'</p></div>'; }
    else self::render_registry_payment_settings_section($section, $settings);
    echo '</div>'; return true;
  }

  private static function render_registry_payment_settings_section($section, $settings) {
    $fields = class_exists('Plugin_UI_Suite_Registry') ? Plugin_UI_Suite_Registry::settings_for_page($section) : [];
    $current_section = sanitize_key($_GET['payments_section'] ?? 'general');
    echo '<form method="post" action="options.php">'; settings_fields('plugin_payments_settings'); echo '<input type="hidden" name="_wp_http_referer" value="'.esc_url(add_query_arg(['page'=>'plugin-ui-suite','tab'=>'payments','payments_section'=>$current_section], admin_url('admin.php'))).'" />';
    if (empty($fields)) { echo '<div class="plugin-suite-card"><p>'.esc_html__('This payments page is managed by the main Payments screen. Use the navigation above to open the matching production settings, embed guidance, reports or diagnostics view.', 'plugin-ui-suite').'</p></div>'; submit_button(__('Save payments settings', 'plugin-ui-suite')); echo '</form>'; return; }
    echo '<div class="plugin-suite-grid"><div class="plugin-suite-card"><table class="form-table" role="presentation">';
    foreach ($fields as $field) {
      $registry_id = str_replace('payments_', '', $field['id']);
      $parts = explode('_', $registry_id, 2); $group = $parts[0] === 'gift' ? 'gift_aid' : ($parts[0] === 'fee' ? 'fee_recovery' : ($parts[0] === 'appearance' ? 'appearance' : 'general'));
      $field_id = $field['field_id']; $value = $settings[$group][$field_id] ?? $field['default'] ?? '';
      $name = self::OPTION_KEY.'['.$group.']['.$field_id.']'; $html = '';
      if (($field['field_type'] ?? 'text') === 'checkbox') $html = '<label><input type="checkbox" name="'.esc_attr($name).'" value="1" '.checked($value,1,false).' /> '.esc_html($field['description'] ?? '').'</label>';
      elseif (($field['field_type'] ?? 'text') === 'select') { $html = '<select name="'.esc_attr($name).'">'; foreach ((array)($field['options'] ?? []) as $k=>$label) $html .= '<option value="'.esc_attr($k).'" '.selected($value,$k,false).'>'.esc_html($label).'</option>'; $html .= '</select>'; }
      elseif (($field['field_type'] ?? 'text') === 'color') $html = '<input type="color" name="'.esc_attr($name).'" value="'.esc_attr($value).'" />';
      else $html = '<input class="regular-text" type="text" name="'.esc_attr($name).'" value="'.esc_attr($value).'" />';
      echo '<tr><th scope="row">'.esc_html($field['label']).'</th><td>'.$html.'</td></tr>';
    }
    echo '</table></div></div>'; submit_button(__('Save payments settings', 'plugin-ui-suite')); echo '</form>';
  }

  private static function render_registry_provider_page($settings) {
    $current_section = sanitize_key($_GET['payments_section'] ?? 'general');
    echo '<form method="post" action="options.php">'; settings_fields('plugin_payments_settings'); echo '<input type="hidden" name="_wp_http_referer" value="'.esc_url(add_query_arg(['page'=>'plugin-ui-suite','tab'=>'payments','payments_section'=>$current_section], admin_url('admin.php'))).'" />'; echo '<input type="hidden" name="'.esc_attr(self::OPTION_KEY).'[active_provider]" value="'.esc_attr($settings['active_provider']).'">';
    echo '<div class="plugin-suite-grid"><div class="plugin-suite-card"><h2>'.esc_html__('Choose provider','plugin-ui-suite').'</h2><select name="'.esc_attr(self::OPTION_KEY).'[active_provider]" data-registry-controller="active_provider">'; foreach (self::gateway_manager()->all() as $id=>$provider) echo '<option value="'.esc_attr($id).'" '.selected($settings['active_provider'],$id,false).'>'.esc_html($provider->get_name()).'</option>'; echo '</select></div>';
    foreach (Plugin_UI_Suite_Registry::integration_items('payment_provider') as $integration) { $id = str_replace('payment_', '', $integration['id']); if ($id !== $settings['active_provider']) continue; echo '<div class="plugin-suite-card"><h2>'.esc_html($integration['name']).'</h2><table class="form-table">'; foreach ((array)$integration['configuration_fields'] as $field=>$meta) { $type = ($meta['type'] ?? 'text') === 'password' ? 'password' : 'text'; $value = $settings['provider_settings'][$id][$field] ?? ''; echo '<tr><th>'.esc_html($meta['label'] ?? $field).'</th><td><input class="regular-text" type="'.esc_attr($type).'" name="'.esc_attr(self::OPTION_KEY).'[provider_settings]['.$id.']['.$field.']" value="'.esc_attr($value).'" /></td></tr>'; } echo '</table><p><strong>'.esc_html__('Supported features:', 'plugin-ui-suite').'</strong> '.esc_html(implode(', ', (array)$integration['supported_features'])).'</p></div>'; }
    echo '</div>'; submit_button(__('Save provider settings', 'plugin-ui-suite')); echo '</form>';
  }

  public static function integration_provider_labels() {
    $labels = [];
    foreach (self::gateway_manager()->all() as $id=>$provider) $labels['payment-'.$id] = $provider->get_name();
    return $labels;
  }

  public static function render_integration_provider_panel($integration_id) {
    if (!current_user_can(self::admin_capability())) return;
    $id = str_replace('payment-', '', sanitize_key($integration_id));
    $providers = self::gateway_manager()->all();
    if (empty($providers[$id])) { echo '<div class="plugin-suite-card"><p>'.esc_html__('Payment provider not found.', 'plugin-ui-suite').'</p></div>'; return; }
    $settings = self::settings();
    $name = self::OPTION_KEY;
    $provider = $providers[$id];
    $enabled = !empty($settings['provider_settings'][$id]['enabled']);
    $webhook = in_array($id, ['stripe','paypal','gocardless'], true) ? rest_url('plugin-payments/v1/'.$id.'-webhook') : '';
    $provider_settings = is_array($settings['provider_settings'][$id] ?? null) ? $settings['provider_settings'][$id] : [];
    $status = $provider->validate_configuration($provider_settings);
    echo '<form method="post" action="options.php">'; settings_fields('plugin_payments_settings');
    echo '<input type="hidden" name="_wp_http_referer" value="'.esc_url(add_query_arg(['page'=>'plugin-ui-suite','tab'=>'data-source','subtab'=>'payment-'.$id], admin_url('admin.php'))).'" />';
    echo '<input type="hidden" name="'.esc_attr($name).'[_integration_provider]" value="'.esc_attr($id).'" />';
    echo '<input type="hidden" name="'.esc_attr($name).'[active_provider]" value="'.esc_attr($settings['active_provider']).'">';
    echo '<div class="plugin-suite-grid"><div class="plugin-suite-card"><h2>'.esc_html($provider->get_name()).' integration</h2><p class="description">Connect this payment service here. Payments only controls donation behaviour, campaigns, widget wording and reports.</p><table class="form-table" role="presentation">';
    echo '<tr><th>'.esc_html__('Enable integration','plugin-ui-suite').'</th><td><label><input type="checkbox" name="'.esc_attr($name).'[provider_settings]['.esc_attr($id).'][enabled]" value="1" '.checked($enabled, true, false).'/> '.esc_html__('Allow this provider to take donations','plugin-ui-suite').'</label></td></tr>';
    if ($webhook !== '') echo '<tr><th>'.esc_html__('Webhook URL','plugin-ui-suite').'</th><td><code>'.esc_html($webhook).'</code><p class="description">Copy this URL into the provider dashboard when webhooks are required.</p></td></tr>';
    else echo '<tr><th>'.esc_html__('Checkout','plugin-ui-suite').'</th><td><p class="description">This provider uses hosted checkout. The suite does not provide a webhook endpoint for this adapter.</p></td></tr>';
    echo '<tr><th>'.esc_html__('Connection status','plugin-ui-suite').'</th><td><strong>'.esc_html($status['connected']?'Configuration ready':'Needs configuration').'</strong><p class="description">'.esc_html($status['message']).'</p></td></tr>';
    foreach($provider->get_configuration_fields() as $key=>$f){
      $val=$provider_settings[$key]??'';
      echo '<tr><th><label for="ssp-integration-'.esc_attr($id.'-'.$key).'">'.esc_html($f['label']).'</label></th><td>';
      if(($f['type'] ?? 'text')==='checkbox') echo '<input id="ssp-integration-'.esc_attr($id.'-'.$key).'" type="checkbox" name="'.esc_attr($name).'[provider_settings]['.esc_attr($id).']['.esc_attr($key).']" value="1" '.checked($val,1,false).'/>';
      else { $display_val = ($f['type'] ?? 'text')==='password' ? '' : $val; echo '<input id="ssp-integration-'.esc_attr($id.'-'.$key).'" class="regular-text" type="'.esc_attr($f['type'] ?? 'text').'" name="'.esc_attr($name).'[provider_settings]['.esc_attr($id).']['.esc_attr($key).']" value="'.esc_attr($display_val).'" autocomplete="off"/>'; if(($f['type'] ?? '')==='password' && $val !== '') echo '<p class="description">'.esc_html__('Saved. Leave blank to keep the existing value.','plugin-ui-suite').'</p>'; }
      echo '</td></tr>';
    }
    echo '<tr><th>'.esc_html__('Provider cache','plugin-ui-suite').'</th><td><p class="description">Payment provider configuration is read from saved settings at checkout. Donation history, webhook audit and Gift Aid exports remain under Payments → Diagnostics and Reports.</p></td></tr>';
    echo '<tr><th>'.esc_html__('Test connection','plugin-ui-suite').'</th><td><a class="button" href="'.esc_url(add_query_arg(['page'=>'plugin-ui-suite','tab'=>'payments','payments_section'=>'diagnostics'], admin_url('admin.php'))).'">'.esc_html__('Review diagnostics','plugin-ui-suite').'</a><p class="description">Saved credentials are validated immediately for required fields and key format. Use Payments → Diagnostics to review provider readiness, REST routes, webhook history and checkout audit records.</p></td></tr>';
    echo '<tr><th>'.esc_html__('Documentation','plugin-ui-suite').'</th><td>'.esc_html__('Open your provider dashboard documentation for API keys and webhook setup, then return here to save the connection.','plugin-ui-suite').'</td></tr>';
    echo '</table></div></div>'; submit_button(__('Save integration', 'plugin-ui-suite')); echo '</form>';
  }

  /** Add accessible names to legacy admin matrices without changing their inputs or values. */
  private static function label_admin_controls($html) {
    return preg_replace_callback('/<(input|select|textarea)\\b[^>]*>/i', static function($match) use ($html) {
      $control = $match[0][0]; $offset = $match[0][1];
      if (preg_match('/aria-label(?:ledby)?=|type=["\'](?:hidden|button|submit|reset)["\']/i', $control)) return $control;
      $prefix = substr($html, 0, $offset);
      $open_label = strripos($prefix, '<label'); $close_label = strripos($prefix, '</label>');
      if ($open_label !== false && ($close_label === false || $open_label > $close_label)) return $control;
      if (preg_match('/\\bid=["\']([^"\']+)["\']/i', $control, $id)
        && preg_match('/<label\\b[^>]*\\bfor=["\']'.preg_quote($id[1], '/').'["\']/i', $html)) return $control;
      $label = '';
      if (preg_match('/\\bname=["\']([^"\']+)["\']/i', $control, $name)) {
        $field = html_entity_decode($name[1], ENT_QUOTES, 'UTF-8');
        $field = preg_replace('/^'.preg_quote(self::OPTION_KEY, '/').'/', '', $field);
        $field = preg_replace_callback('/\\[(\\d+)\\]/', static function($row) { return ' row ' . ((int)$row[1] + 1) . ' '; }, $field);
        $label = 'Payments: ' . ucwords(trim(preg_replace('/[\\[\\]_\\-]+/', ' ', $field)));
      } elseif (!empty($id[1])) {
        $label = ucwords(str_replace(['ssp-', '-'], ['', ' '], $id[1]));
      }
      if ($label === '') return $control;
      return preg_replace('/^<(input|select|textarea)/i', '<$1 aria-label="'.esc_attr($label).'"', $control);
    }, $html, -1, $count, PREG_OFFSET_CAPTURE);
  }

  public static function render_admin_page($embedded=false) {
    ob_start();
    try {
      self::render_admin_page_content($embedded);
      $html = ob_get_clean();
    } catch (Throwable $error) {
      ob_end_clean();
      throw $error;
    }
    echo self::label_admin_controls($html);
  }

  private static function render_admin_page_content($embedded=false) {

    if(!current_user_can(self::admin_capability())) return;
    $s=self::settings();
    $providers=self::gateway_manager()->all();
    $name=self::OPTION_KEY;
    if (!$embedded) echo '<div class="wrap"><h1>'.esc_html__('Payments','plugin-ui-suite').'</h1>';
    else echo '<h2>'.esc_html__('Payments','plugin-ui-suite').'</h2><p class="description">Set up donations step by step: enable donations, choose the saved provider from Integrations, create campaigns, configure the widget, then review reports before launch.</p>';
    $payments_tabs=['dashboard'=>'Dashboard','general'=>'Donation Settings','campaigns'=>'Campaigns','widget'=>'Donation Widget','gift-aid'=>'Gift Aid','fees'=>'Cover Fees','appearance'=>'Appearance','embed'=>'Embed','transactions'=>'Transactions','reports'=>'Reports','diagnostics'=>'Diagnostics','help'=>'Help'];
    $current_section = sanitize_key($_GET['payments_section'] ?? 'dashboard'); if (!isset($payments_tabs[$current_section])) $current_section='dashboard';
    echo '<nav class="plugin-suite-subnav plugin-payments-subnav" aria-label="Payments settings sections">'; foreach($payments_tabs as $tab_id=>$tab_label) { $url = add_query_arg(['page'=>'plugin-ui-suite','tab'=>'payments','payments_section'=>$tab_id], admin_url('admin.php')); echo '<a class="'.($current_section===$tab_id?'active':'').'" href="'.esc_url($url).'" '.($current_section===$tab_id?'aria-current="page"':'').'>'.esc_html($tab_label).'</a>'; } echo '</nav>';
    echo '<style>.plugin-payments-section{display:none}.plugin-payments-section.active{display:block}</style>';
    echo '<section class="plugin-payments-section '.($current_section==='dashboard'?'active':'').'" id="payments-dashboard">'; self::render_dashboard($s, $providers); echo '</section>'; 
    if (isset($_GET['settings-updated'])) echo '<div class="notice notice-success is-dismissible"><p>'.esc_html__('Payments settings saved.','plugin-ui-suite').'</p></div>';
    if ($current_section === 'embed') { self::render_payments_embed_page($s); echo '<hr/><h2>'.esc_html__('Preview','plugin-ui-suite').'</h2><p class="description">'.esc_html__('This preview renders the saved donation widget exactly as WordPress will render it from the shortcode.','plugin-ui-suite').'</p><div class="ssp-payments-preview">'.self::render_shortcode().'</div>'; if (!$embedded) echo '</div>'; return; }
    if ($current_section === 'transactions') { self::render_transactions_page($s); if (!$embedded) echo '</div>'; return; }
    if ($current_section === 'reports') { self::render_reports_page($s, $providers); if (!$embedded) echo '</div>'; return; }
    if ($current_section === 'diagnostics') { self::render_payment_diagnostics_page($s, $providers); if (!$embedded) echo '</div>'; return; }
    echo '<form method="post" action="'.esc_url(admin_url('options.php')).'">';
    settings_fields('plugin_payments_settings'); echo '<input type="hidden" name="_wp_http_referer" value="'.esc_url(add_query_arg(['page'=>'plugin-ui-suite','tab'=>'payments','payments_section'=>$current_section], admin_url('admin.php'))).'" />';
    echo '<section class="plugin-payments-section '.($current_section==='general'?'active':'').'" id="payments-general"><h2>'.esc_html__('General','plugin-ui-suite').'</h2><p class="description">Turn donations on, set the currency and choose a connected provider. Stripe uses the environment of its configured integration key.</p><table class="form-table" role="presentation">';
    if (($s['active_provider'] ?? '') === 'stripe') {
      $key = trim((string)($s['provider_settings']['stripe']['secret_key'] ?? ''));
      $environment = preg_match('/^(?:sk|rk)_test_/', $key) ? __('Sandbox (test)', 'plugin-ui-suite')
        : (preg_match('/^(?:sk|rk)_live_/', $key) ? __('Live', 'plugin-ui-suite') : __('Not identified', 'plugin-ui-suite'));
      echo '<tr><th scope="row">'.esc_html__('Stripe Checkout environment','plugin-ui-suite').'</th><td><strong>'.esc_html($environment).'</strong><p class="description">'.esc_html__('Check Payments in the same Stripe account and sandbox as the connected key. Sandbox donations do not count towards public campaign totals.','plugin-ui-suite').'</p></td></tr>';
    }
    foreach(['enabled'=>'Enable payments','test_mode'=>'Test mode','live_mode'=>'Live mode'] as $k=>$label) echo '<tr><th>'.esc_html($label).'</th><td><input type="checkbox" name="'.esc_attr($name).'[general]['.esc_attr($k).']" value="1" '.checked($s['general'][$k]??0,1,false).'/></td></tr>';
    echo '<tr><th>'.esc_html__('Currency','plugin-ui-suite').'</th><td><input class="small-text" name="'.esc_attr($name).'[general][currency]" value="'.esc_attr($s['general']['currency']).'"/></td></tr><tr><th>'.esc_html__('Donation provider','plugin-ui-suite').'</th><td><select name="'.esc_attr($name).'[active_provider]">'; foreach($providers as $id=>$p) echo '<option value="'.esc_attr($id).'" '.selected($s['active_provider'],$id,false).'>'.esc_html($p->get_name()).'</option>'; echo '</select><p class="description">Choose from providers connected in Integrations. Credentials and webhooks are no longer managed on the Payments page.</p></td></tr></table></section>';
    if ($current_section === 'providers') $current_section = 'general';
    echo '<section class="plugin-payments-section '.($current_section==='widget'?'active':'').'" id="payments-widget"><h2>'.esc_html__('Donation Widget','plugin-ui-suite').'</h2><table class="form-table" role="presentation">';
    foreach(['enable_campaigns'=>'Enable campaigns'] as $k=>$label) echo '<tr><th>'.esc_html($label).'</th><td><input type="checkbox" name="'.esc_attr($name).'[general]['.esc_attr($k).']" value="1" '.checked($s['general'][$k],1,false).'/></td></tr>';
    foreach(['title','subtitle','intro_text','success_url','cancel_url','button_text','learn_more_url'] as $k) echo '<tr><th>'.esc_html(ucwords(str_replace('_',' ',$k))).'</th><td><input class="regular-text" name="'.esc_attr($name).'[general]['.esc_attr($k).']" value="'.esc_attr($s['general'][$k]).'"/></td></tr>';
    echo '<tr><th>'.esc_html__('Default selection','plugin-ui-suite').'</th><td><select name="'.esc_attr($name).'[general][default_type]"><option value="one_off" '.selected($s['general']['default_type'],'one_off',false).'>One-off</option><option value="recurring" '.selected($s['general']['default_type'],'recurring',false).'>Monthly</option></select></td></tr></table><h3>'.esc_html__('Presets and amount limits','plugin-ui-suite').'</h3>';
    foreach(['one_off'=>'One-off Donations','recurring'=>'Recurring Donations'] as $section=>$label){
      echo '<h3>'.esc_html($label).'</h3><p><label><input type="checkbox" name="'.esc_attr($name).'['.esc_attr($section).'][enabled]" value="1" '.checked($s[$section]['enabled'],1,false).'/> Enabled</label> <label><input type="checkbox" name="'.esc_attr($name).'['.esc_attr($section).'][allow_custom]" value="1" '.checked($s[$section]['allow_custom'],1,false).'/> Allow custom amount</label></p>';
      foreach(['min','max','default'] as $k) echo '<label style="margin-right:12px">'.esc_html(ucfirst($k)).' <input class="small-text" name="'.esc_attr($name).'['.esc_attr($section).']['.esc_attr($k).']" value="'.esc_attr($s[$section][$k]).'"/></label>';
      echo '<table class="widefat striped"><thead><tr><th>Amount</th><th>Description</th></tr></thead><tbody>';
      $rows=array_pad($s[$section]['presets'],8,[]);
      foreach($rows as $i=>$r) echo '<tr><td><input name="'.esc_attr($name).'['.esc_attr($section).'][presets]['.(int)$i.'][amount]" value="'.esc_attr($r['amount']??'').'"/></td><td><input class="regular-text" name="'.esc_attr($name).'['.esc_attr($section).'][presets]['.(int)$i.'][description]" value="'.esc_attr($r['description']??'').'"/></td></tr>';
      echo '</tbody></table>';
    }
    echo '</section><section class="plugin-payments-section '.($current_section==='campaigns'?'active':'').'" id="payments-campaigns"><h2>'.esc_html__('Campaigns','plugin-ui-suite').'</h2><p class="description">'.esc_html__('Use a campaign’s shortcode on its own page, or mark it as the default for the plain donation widget. Leave the short name blank to generate one. Suggested amount lines use: amount | impact description.','plugin-ui-suite').'</p><div id="ssp-campaigns">';
    $campaign_rows = array_values($s['campaigns'] ?? []); $campaign_rows[] = [];
    foreach($campaign_rows as $i=>$campaign){
      echo '<details class="ssp-campaign" '.(!empty($campaign['slug'])?'open':'').'><summary>'.esc_html(!empty($campaign['slug']) ? $campaign['slug'] : __('New campaign','plugin-ui-suite')).'</summary><table class="form-table" role="presentation">';
      foreach(['slug'=>'Short name (used in shortcode)','name'=>'Campaign Name','featured_image'=>'Featured image (gallery card)','end_date'=>'End date'] as $k=>$label) echo '<tr><th>'.esc_html($label).'</th><td><input class="regular-text" name="'.esc_attr($name).'[campaigns]['.(int)$i.']['.esc_attr($k).']" value="'.esc_attr($campaign[$k]??'').'"/></td></tr>';
      echo '<tr><th scope="row">'.esc_html__('Modal photo gallery','plugin-ui-suite').'</th><td><div data-rps-campaign-photo-editor><p><button type="button" class="button" data-rps-campaign-photo-picker>'.esc_html__('Choose photos from media library','plugin-ui-suite').'</button></p><ol data-rps-campaign-photo-order></ol><details><summary>'.esc_html__('Edit photo URLs directly','plugin-ui-suite').'</summary><textarea class="large-text code" rows="4" aria-label="'.esc_attr__('Modal photo URLs, in order','plugin-ui-suite').'" data-rps-campaign-photo-urls name="'.esc_attr($name).'[campaigns]['.(int)$i.'][campaign_photos]">'.esc_textarea(implode("\n", $campaign['campaign_photos'] ?? [])).'</textarea></details><p class="description">'.esc_html__('Add up to 12 photos in the order you want them shown. The first photo opens in the modal. Leave empty to use the featured image. This does not change the gallery card image.','plugin-ui-suite').'</p></div></td></tr>';
      echo '<tr><th>'.esc_html__('Description','plugin-ui-suite').'</th><td><textarea class="large-text" rows="3" name="'.esc_attr($name).'[campaigns]['.(int)$i.'][description]">'.esc_textarea($campaign['description']??'').'</textarea></td></tr>';
      echo '<tr><th>'.esc_html__('Goal','plugin-ui-suite').'</th><td><input class="small-text" name="'.esc_attr($name).'[campaigns]['.(int)$i.'][goal]" value="'.esc_attr($campaign['goal']??'').'"/><p class="description">Amount raised is calculated automatically from successful donations assigned to this campaign.</p></td></tr><tr><th>'.esc_html__('Status','plugin-ui-suite').'</th><td><select name="'.esc_attr($name).'[campaigns]['.(int)$i.'][status]"><option value="active" '.selected($campaign['status']??'active','active',false).'>Active</option><option value="archived" '.selected($campaign['status']??'active','archived',false).'>Archived</option></select> <label><input type="checkbox" name="'.esc_attr($name).'[campaigns]['.(int)$i.'][default_campaign]" value="1" '.checked($campaign['default_campaign']??0,1,false).'/> '.esc_html__('Default Campaign','plugin-ui-suite').'</label></td></tr>';
      foreach(['primary'=>'Colour'] as $k=>$label) echo '<tr><th>'.esc_html($label).'</th><td><input type="color" name="'.esc_attr($name).'[campaigns]['.(int)$i.']['.esc_attr($k).']" value="'.esc_attr($campaign[$k]??'#ffffff').'"/></td></tr>';
      $metrics = !empty($campaign['slug']) ? self::campaign_with_metrics($campaign, $s['general']['currency'])['_metrics'] : ['raised'=>0,'goal'=>(float)($campaign['goal']??0),'remaining'=>(float)($campaign['goal']??0),'percentage'=>0,'donor_count'=>0,'recurring_monthly'=>0,'recent'=>[]]; echo '<tr><th>'.esc_html__('Live campaign totals','plugin-ui-suite').'</th><td><strong>'.esc_html(self::money($metrics['raised'],$s['general']['currency'])).'</strong> raised · '.esc_html(self::money($metrics['remaining'],$s['general']['currency'])).' remaining · '.esc_html(round($metrics['percentage'])).'% complete · '.esc_html($metrics['donor_count']).' donors · '.esc_html(self::money($metrics['recurring_monthly'],$s['general']['currency'])).' in recurring donations</td></tr>';
      echo '<tr><th>'.esc_html__('One-off suggested amounts','plugin-ui-suite').'</th><td><textarea class="large-text" rows="4" name="'.esc_attr($name).'[campaigns]['.(int)$i.'][one_off_presets]">'.esc_textarea(self::campaign_presets_text($campaign['one_off_presets']??[])).'</textarea></td></tr>';
      echo '<tr><th>'.esc_html__('Recurring suggested amounts','plugin-ui-suite').'</th><td><textarea class="large-text" rows="4" name="'.esc_attr($name).'[campaigns]['.(int)$i.'][recurring_presets]">'.esc_textarea(self::campaign_presets_text($campaign['recurring_presets']??[])).'</textarea></td></tr>';
      if (!empty($campaign['slug'])) {
        $sandbox = self::campaign_metrics($campaign['slug'], $s['general']['currency'], 'test');
        echo '<tr><th>'.esc_html__('Sandbox totals','plugin-ui-suite').'</th><td>'.esc_html(self::money($sandbox['raised'], $s['general']['currency'])).' · '.esc_html__('Test donations only; not included in public campaign progress.','plugin-ui-suite').'</td></tr>';
      }
      if (!empty($campaign['slug'])) {
        echo '<tr><th>'.esc_html__('Campaign shortcode','plugin-ui-suite').'</th><td><code>'.esc_html('['.self::SHORTCODE.' campaign="'.$campaign['slug'].'"]').'</code></td></tr>';
        $public_url = Plugin_Donation_Campaign_Permalinks::url($campaign['slug']);
        if ($public_url && !empty($s['general']['enabled']) && !empty($s['general']['enable_campaigns'])) {
          echo '<tr><th>'.esc_html__('Campaign modal link','plugin-ui-suite').'</th><td><a href="'.esc_url($public_url).'">'.esc_html($public_url).'</a></td></tr>';
        }
      }
      echo '</table></details>';
    }
    echo '</div><p><button type="button" class="button" id="ssp-add-campaign">'.esc_html__('Add another campaign','plugin-ui-suite').'</button></p><script>document.getElementById("ssp-add-campaign").addEventListener("click",function(){var c=document.querySelector("#ssp-campaigns .ssp-campaign:last-child"),n=c.cloneNode(true),i=document.querySelectorAll("#ssp-campaigns .ssp-campaign").length;n.querySelector("summary").textContent="New campaign";n.querySelectorAll("[name]").forEach(function(el){el.name=el.name.replace(/\\[campaigns\\]\\[\\d+\\]/,"[campaigns]["+i+"]");var label=el.getAttribute("aria-label");if(label)el.setAttribute("aria-label",label.replace(/ row \d+ /i," row "+(i+1)+" "));if(el.type==="checkbox"){el.checked=false;el.value="1";}else if(el.tagName==="SELECT"){el.value="active";}else if(el.type==="color"){el.value="#ffffff";}else{el.value="";}});n.open=true;c.parentNode.appendChild(n);});document.getElementById("ssp-campaigns").addEventListener("change",function(event){var field=event.target;if(field.type==="checkbox"&&field.checked&&field.name.endsWith("[default_campaign]")){this.querySelectorAll("input[type=checkbox]").forEach(function(box){if(box!==field&&box.name.endsWith("[default_campaign]"))box.checked=false;});}});</script>';
    echo '</section><section class="plugin-payments-section '.($current_section==='gift-aid'?'active':'').'" id="payments-gift-aid"><h2>'.esc_html__('Gift Aid','plugin-ui-suite').'</h2><table class="form-table" role="presentation"><tr><th>Enable</th><td><input type="checkbox" name="'.esc_attr($name).'[gift_aid][enabled]" value="1" '.checked($s['gift_aid']['enabled']??0,1,false).'/></td></tr><tr><th>Consent wording</th><td><input class="regular-text" name="'.esc_attr($name).'[gift_aid][wording]" value="'.esc_attr($s['gift_aid']['wording']??'').'"/></td></tr><tr><th>Declaration text</th><td><textarea class="large-text" rows="3" name="'.esc_attr($name).'[gift_aid][declaration]">'.esc_textarea($s['gift_aid']['declaration']??'').'</textarea></td></tr><tr><th>Behaviour</th><td><label><input type="checkbox" name="'.esc_attr($name).'[gift_aid][required]" value="1" '.checked($s['gift_aid']['required']??0,1,false).'/> Required</label> <label><input type="checkbox" name="'.esc_attr($name).'[gift_aid][store_declaration]" value="1" '.checked($s['gift_aid']['store_declaration']??0,1,false).'/> Store declaration</label></td></tr></table></section><section class="plugin-payments-section '.($current_section==='fees'?'active':'').'" id="payments-fees"><h2>'.esc_html__('Cover Processing Fees','plugin-ui-suite').'</h2><table class="form-table" role="presentation"><tr><th>Enable</th><td><input type="checkbox" name="'.esc_attr($name).'[fee_recovery][enabled]" value="1" '.checked($s['fee_recovery']['enabled']??0,1,false).'/></td></tr><tr><th>Who covers fees?</th><td><select name="'.esc_attr($name).'[fee_recovery][payer]"><option value="rescue" '.selected($s['fee_recovery']['payer']??'rescue','rescue',false).'>Rescue absorbs fees</option><option value="donor" '.selected($s['fee_recovery']['payer']??'rescue','donor',false).'>Donor covers fees</option></select><p class="description">Fees are calculated automatically from the active provider profile.</p></td></tr><tr><th>Advanced override</th><td><label><input type="checkbox" name="'.esc_attr($name).'[fee_recovery][override_defaults]" value="1" '.checked($s['fee_recovery']['override_defaults']??0,1,false).'/> Override provider defaults</label> <input class="small-text" placeholder="%" name="'.esc_attr($name).'[fee_recovery][percentage]" value="'.esc_attr($s['fee_recovery']['percentage']??'').'"/> <input class="small-text" placeholder="fixed" name="'.esc_attr($name).'[fee_recovery][fixed]" value="'.esc_attr($s['fee_recovery']['fixed']??'').'"/></td></tr><tr><th>Custom wording</th><td><input class="regular-text" name="'.esc_attr($name).'[fee_recovery][wording]" value="'.esc_attr($s['fee_recovery']['wording']??'').'"/></td></tr></table></section>';
    echo '<section class="plugin-payments-section '.($current_section==='appearance'?'active':'').'" id="payments-appearance"><h2>'.esc_html__('Appearance','plugin-ui-suite').'</h2><table class="form-table" role="presentation">';
    foreach (['hide_widget_title'=>'Hide title','hide_widget_header'=>'Hide header','transparent_widget_background'=>'Transparent background','hide_campaign_filter_container'=>'Hide campaign status toggle container','hide_campaign_embed_title'=>'Hide title on individual campaign embeds'] as $key=>$label) {
      $field = esc_attr($name).'[appearance]['.esc_attr($key).']';
      echo '<tr><th scope="row">'.esc_html($label).'</th><td><input type="hidden" name="'.$field.'" value="0" /><label><input type="checkbox" name="'.$field.'" value="1" '.checked(!empty($s['appearance'][$key]),true,false).' /> '.esc_html($label).'</label></td></tr>';
    }
    foreach (['campaign_card_button_alignment'=>'Campaign card button alignment','campaign_status_button_alignment'=>'Campaign status buttons alignment'] as $key=>$label) {
      $field = esc_attr($name).'[appearance]['.esc_attr($key).']';
      echo '<tr><th scope="row"><label for="ssp-'.esc_attr($key).'">'.esc_html($label).'</label></th><td><select id="ssp-'.esc_attr($key).'" name="'.$field.'">';
      foreach (['left'=>'Left','centre'=>'Centre','right'=>'Right'] as $value=>$caption) echo '<option value="'.esc_attr($value).'" '.selected($s['appearance'][$key],$value,false).'>'.esc_html($caption).'</option>';
      echo '</select></td></tr>';
    }
    echo '<tr><td colspan="2"><p class="description">Hiding an embedded campaign title leaves the photos, payment controls, fees and Gift Aid visible.</p></td></tr>';
    foreach(['primary'=>'Primary colour','background'=>'Background colour','text'=>'Text colour'] as $k=>$label) echo '<tr><th>'.esc_html($label).'</th><td><input type="color" name="'.esc_attr($name).'[appearance]['.esc_attr($k).']" value="'.esc_attr($s['appearance'][$k]).'"/></td></tr>';
    $continue_accent=sanitize_hex_color($s['appearance']['continue_accent'] ?? '');
    $accent_input=$continue_accent ?: $s['appearance']['primary'];
    if (strlen($accent_input)===4) $accent_input='#'.$accent_input[1].$accent_input[1].$accent_input[2].$accent_input[2].$accent_input[3].$accent_input[3];
    echo '<tr><th scope="row"><label for="ssp-continue-accent">'.esc_html__('Continue button accent colour','plugin-ui-suite').'</label></th><td><input type="hidden" name="'.esc_attr($name).'[appearance][custom_continue_accent]" value="0" /><label><input type="checkbox" name="'.esc_attr($name).'[appearance][custom_continue_accent]" value="1" '.checked((bool)$continue_accent,true,false).' /> '.esc_html__('Use a custom colour','plugin-ui-suite').'</label> <input id="ssp-continue-accent" type="color" name="'.esc_attr($name).'[appearance][continue_accent]" value="'.esc_attr($accent_input).'" /><p class="description">'.esc_html__('Uses the primary colour unless you enable this. Button text colour is chosen for readability.','plugin-ui-suite').'</p></td></tr>';
    echo '<tr><th>Corner radius</th><td><input type="number" min="0" max="48" name="'.esc_attr($name).'[appearance][radius]" value="'.esc_attr($s['appearance']['radius']).'"/></td></tr><tr><th>Mode</th><td><select name="'.esc_attr($name).'[appearance][mode]"><option value="light" '.selected($s['appearance']['mode'],'light',false).'>Light</option><option value="dark" '.selected($s['appearance']['mode'],'dark',false).'>Dark</option></select></td></tr></table></section><section class="plugin-payments-section '.($current_section==='diagnostics'?'active':'').'" id="payments-diagnostics">';
    $gift_rows = get_option(self::GIFT_AID_KEY, []);
    echo '<h2>'.esc_html__('Payment history and Gift Aid','plugin-ui-suite').'</h2><p><a class="button" href="'.esc_url(wp_nonce_url(admin_url('admin-post.php?action=plugin_payments_export_gift_aid'),'plugin_payments_export_gift_aid')).'">'.esc_html__('Export Gift Aid CSV','plugin-ui-suite').'</a></p>';
    echo '<table class="widefat striped"><thead><tr><th>Checkout</th><th>Status</th><th>Date</th><th>Provider</th><th>Campaign</th><th>Amount</th><th>Gift Aid</th></tr></thead><tbody>';
    if (empty($gift_rows)) echo '<tr><td colspan="7">'.esc_html__('No Gift Aid declarations recorded yet.','plugin-ui-suite').'</td></tr>';
    foreach(array_reverse($gift_rows) as $row) echo '<tr><td>'.esc_html($row['checkout_id']??'').'</td><td>'.esc_html($row['status']??'').'</td><td>'.esc_html($row['declaration_date']??'').'</td><td>'.esc_html($row['provider']??'').'</td><td>'.esc_html($row['campaign']??'').'</td><td>'.esc_html(($row['currency']??'').' '.($row['amount']??'')).'</td><td>'.esc_html(($row['status']??'')==='declared' ? __('Yes','plugin-ui-suite') : __('No','plugin-ui-suite')).'</td></tr>';
    echo '</tbody></table>';
    echo '<h2>'.esc_html__('Diagnostics','plugin-ui-suite').'</h2><table class="widefat striped"><tbody><tr><th>Registered payment providers</th><td>'.esc_html(implode(', ', array_keys($providers))).'</td></tr><tr><th>Plugin version</th><td>'.esc_html(PLUGIN_SUITE_VERSION).'</td></tr><tr><th>REST endpoint status</th><td>'.esc_html(rest_url('plugin-payments/v1/')).'</td></tr><tr><th>Last payment</th><td>'.esc_html(wp_json_encode(array_slice((array)get_option(self::PAYMENT_EVENTS_KEY, []), -1))).'</td></tr><tr><th>Last webhook received</th><td>'.esc_html(wp_json_encode(array_slice((array)get_option(self::WEBHOOK_EVENTS_KEY, []), -1))).'</td></tr><tr><th>Debug log</th><td><pre>'.esc_html(wp_json_encode(array_slice((array)get_option(self::AUDIT_KEY, []), -10), JSON_PRETTY_PRINT)).'</pre></td></tr></tbody></table></section>';
    echo '<section class="plugin-payments-section '.($current_section==='help'?'active':'').'" id="payments-help"><h2>'.esc_html__('Help','plugin-ui-suite').'</h2><p>'.esc_html__('Use Donation Settings for payment behaviour, Integrations for provider account connections, Donation Widget for public form text and amounts, Campaigns for appeal details, and Diagnostics for donation records and troubleshooting.','plugin-ui-suite').'</p></section>';
    submit_button('Save Payments Settings');
    echo '</form><hr/><h2>'.esc_html__('Preview','plugin-ui-suite').'</h2><p class="description">'.esc_html__('This preview renders the saved donation widget exactly as WordPress will render it from the shortcode.','plugin-ui-suite').'</p><div class="ssp-payments-preview">'.self::render_shortcode().'</div>';
    if (!$embedded) echo '</div>';
    echo '<script>document.querySelectorAll("input[name=\"'.esc_js($name).'[active_provider]\"]").forEach(function(r){function u(){var c=document.querySelector("input[name=\"'.esc_js($name).'[active_provider]\"]:checked");document.querySelectorAll(".ssp-provider-fields").forEach(function(e){var card=e.closest(".ssp-provider-card"),enabled=card&&card.querySelector(".ssp-provider-enabled")&&card.querySelector(".ssp-provider-enabled").checked;e.style.display=enabled?"block":"none"})}r.addEventListener("change",u);document.querySelectorAll(".ssp-provider-enabled").forEach(function(c){c.addEventListener("change",u);});u();});</script>';
  }
}
Plugin_Payments_Module::init();
