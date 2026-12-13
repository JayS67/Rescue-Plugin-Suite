<?php
/** Disposable WordPress only. All outbound HTTP is intercepted. */
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (DB_NAME !== 'fixture' || parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
        return new WP_Error('fixture_required', 'Disposable loopback WordPress required.');
    }
    if (parse_url($url, PHP_URL_HOST) !== 'api.stripe.com' || ($args['headers']['Authorization'] ?? '') !== 'Bearer sk_test_fixture') {
        return new WP_Error('fixture_offline', 'Outbound HTTP disabled.');
    }
    $mock = static function ($body) { return ['response'=>['code'=>200], 'body'=>wp_json_encode($body)]; };
    $path = parse_url($url, PHP_URL_PATH);
    if ($path === '/v1/prices' && $args['method'] === 'GET') {
        parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
        if (($query['lookup_keys'][0] ?? '') !== 'plugin_donation_weekly_gbp_500') return new WP_Error('mock_invalid_price', 'Wrong weekly Price.');
        return $mock(['data'=>[['id'=>'price_fixture_week','unit_amount'=>500,'currency'=>'gbp','recurring'=>['interval'=>'week','interval_count'=>1]]]]);
    }
    if ($path === '/v1/checkout/sessions' && $args['method'] === 'POST') {
        parse_str($args['body'], $body);
        $return = $body['success_url'] ?? '';
        parse_str(parse_url($return, PHP_URL_QUERY) ?: '', $query);
        $token = $query['rps_donation_return'] ?? '';
        $reference = $body['metadata']['return_ref'] ?? '';
        $weekly = ($_SERVER['HTTP_X_RPS_RETURN_STATUS'] ?? '') === 'paid_weekly';
        $expected_checkout = $weekly ? ($body['mode'] === 'subscription' && ($body['line_items'][0]['price'] ?? '') === 'price_fixture_week'
            && ($body['subscription_data']['metadata']['recurring_interval'] ?? '') === 'week')
            : ($body['mode'] === 'payment' && ($body['line_items'][0]['price_data']['unit_amount'] ?? '') === '500');
        $campaign_page = preg_match('~^/(?:donation-campaigns|donate)/[a-z0-9_-]+/?$~D', parse_url($return, PHP_URL_PATH) ?: '') || !empty($query['rps_donation_campaign']);
        if ($return !== ($body['cancel_url'] ?? '') || parse_url($return, PHP_URL_HOST) !== '127.0.0.1' ||
            ($query['utm_source'] ?? '') !== 'fixture' || (empty($query['page_id']) && !$campaign_page) ||
            !preg_match('/^[a-f0-9]{48}$/D', $token) || hash('sha256', $token) !== $reference ||
            !$expected_checkout) {
            return new WP_Error('mock_invalid_return', 'Unexpected fixture checkout request.');
        }
        set_transient('fixture_session_' . $token, ['metadata'=>$body['metadata'],'mode'=>$body['mode']], HOUR_IN_SECONDS);
        $id = 'cs_test_fixture_' . $token;
        return $mock(['id'=>$id,'url'=>add_query_arg('next', rawurlencode($return), home_url('/fixture-stripe/'))]);
    }
    if ($args['method'] === 'GET' && preg_match('~^/v1/checkout/sessions/cs_test_fixture_([a-f0-9]{48})$~D', $path, $parts)) {
        $mode = $_SERVER['HTTP_X_RPS_RETURN_STATUS'] ?? '';
        if ($mode === 'paid_weekly') $mode = 'paid';
        parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $query);
        if (($query['expand'] ?? []) !== ['payment_intent','invoice']) return new WP_Error('fixture_expand', 'Exact objects must be requested.');
        $fixture = get_transient('fixture_session_' . $parts[1]);
        if (!is_array($fixture)) return new WP_Error('fixture_missing_session', 'Unknown fictional Checkout.');
        if ($mode === 'unverified') return new WP_Error('fictional_gateway_error', 'Private fixture details never shown to donor.');
        $session = ['id'=>'cs_test_fixture_'.$parts[1], 'status'=>in_array($mode,['paid','pending'],true) ? 'complete' : ($mode === 'expired' ? 'expired' : 'open'),
            'payment_status'=>$mode === 'paid' ? 'paid' : 'unpaid', 'metadata'=>$fixture['metadata'], 'mode'=>$fixture['mode'], 'livemode'=>false, 'currency'=>'gbp', 'amount_total'=>500,
            'customer_details'=>['email'=>'not-for-display@example.invalid']];
        if ($mode === 'paid' && $fixture['mode'] === 'payment') {
            $session['payment_intent'] = ['id'=>'pi_return_'.$parts[1], 'status'=>'succeeded','livemode'=>false,'currency'=>'gbp','amount_received'=>500];
        } elseif ($mode === 'paid' && $fixture['mode'] === 'subscription') {
            $session['subscription'] = 'sub_return_'.$parts[1];
            $session['invoice'] = ['id'=>'in_return_'.$parts[1], 'status'=>'paid','livemode'=>false,'currency'=>'gbp','amount_paid'=>500,'subscription'=>$session['subscription']];
        }
        if ($mode === 'mismatch') {
            $session['payment_status'] = 'paid'; $session['metadata']['return_ref'] = str_repeat('0',64);
        }
        if ($mode === 'failed') $session['payment_intent'] = ['status'=>'requires_payment_method','last_payment_error'=>['message'=>'Private failure details.']];
        return $mock($session);
    }
    return new WP_Error('fixture_unknown', 'Unexpected Stripe fixture request.');
}, 10, 3);

add_action('template_redirect', static function () {
    if (DB_NAME !== 'fixture' || parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1' ||
        parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== '/fixture-stripe/') return;
    $target = isset($_GET['next']) && is_string($_GET['next']) ? wp_unslash($_GET['next']) : '';
    $parts = wp_parse_url($target);
    if (!is_array($parts) || ($parts['host'] ?? '') !== '127.0.0.1' || ($parts['port'] ?? null) !== parse_url(home_url(), PHP_URL_PORT)) {
        wp_die('Unexpected fixture return target.');
    }
    wp_safe_redirect($target);
    exit;
}, 1);
