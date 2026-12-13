<?php
/**
 * Disposable WordPress fixture for donation-frequency-browser.py.
 */
add_filter('pre_http_request', static function ($response, $args, $url) {
    $mode = preg_replace('/[^a-z_]/', '', $_SERVER['HTTP_X_RPS_DONATION_FIXTURE'] ?? '');
    $mock = static function ($payload) {
        return ['response'=>['code'=>200], 'body'=>wp_json_encode($payload)];
    };
    if (!str_starts_with($url, 'https://api.stripe.com/v1/') || $mode === '') {
        return new WP_Error('fixture_blocked', 'Outbound HTTP is disabled in this fixture.');
    }
    if (($args['headers']['Authorization'] ?? '') !== 'Bearer sk_test_fixture') {
        return new WP_Error('unexpected_fixture_stripe_key', 'Expected the sandbox fixture credential.');
    }
    $campaign = ($_SERVER['HTTP_X_RPS_DONATION_CAMPAIGN'] ?? '') === 'yes' ? 'vet-appeal' : '';
    $endpoint = wp_parse_url($url, PHP_URL_PATH);
    $body = [];
    parse_str($args['method'] === 'GET' ? wp_parse_url($url, PHP_URL_QUERY) : ($args['body'] ?? ''), $body);
    $intervals = ['monthly'=>'month', 'weekly'=>'week', 'yearly'=>'year', 'legacy_monthly'=>'month', 'bad_price'=>'week'];
    $interval = $intervals[$mode] ?? null;
    $key = 'plugin_donation_' . ($mode === 'legacy_monthly' ? 'monthly' : ($mode === 'bad_price' ? 'weekly' : $mode)) . '_gbp_500';
    $valid_price = ['id'=>'price_fixture_'.$interval, 'currency'=>'gbp', 'unit_amount'=>500, 'recurring'=>['interval'=>$interval, 'interval_count'=>1,'usage_type'=>'licensed']];
    if ($endpoint === '/v1/prices' && $args['method'] === 'GET') {
        if (($body['lookup_keys'][0] ?? '') === $key) {
            if (in_array($mode, ['weekly','legacy_monthly'], true)) return $mock(['data'=>[]]);
            if ($mode === 'bad_price') $valid_price['recurring']['interval_count'] = 2;
            if ($interval !== null) return $mock(['data'=>[$valid_price]]);
        }
        if ($mode === 'legacy_monthly' && ($body['currency'] ?? '') === 'gbp') return $mock(['data'=>[$valid_price]]);
    }
    if ($endpoint === '/v1/prices' && $args['method'] === 'POST' && $mode === 'weekly' &&
        ($body['lookup_key'] ?? '') === $key && $body['recurring']['interval'] === 'week' &&
        $body['unit_amount'] === '500' && $body['currency'] === 'gbp') return $mock($valid_price);
    if ($endpoint === '/v1/checkout/sessions' && $args['method'] === 'POST' && !isset($body['automatic_payment_methods'])) {
        if ($mode === 'one_off' && $body['mode'] === 'payment' && !isset($body['metadata']['recurring_interval']) && !isset($body['subscription_data']) &&
            ($body['line_items'][0]['price_data']['unit_amount'] ?? '') === '500') return $mock(['id'=>'cs_test_fixture_one_off','url'=>home_url('/fixture-one-off/')]);
        if ($interval !== null && $mode !== 'bad_price' && $body['mode'] === 'subscription' &&
            ($body['line_items'][0]['price'] ?? '') === $valid_price['id'] &&
            ($body['metadata']['recurring_interval'] ?? '') === $interval &&
            ($body['subscription_data']['metadata']['recurring_interval'] ?? '') === $interval &&
            ($body['metadata']['campaign'] ?? '') === $campaign &&
            ($body['subscription_data']['metadata']['campaign'] ?? '') === $campaign) return $mock(['id'=>'cs_test_fixture_'.$interval,'url'=>home_url('/fixture-'.$interval.'/')]);
    }
    return new WP_Error('unexpected_fixture_stripe_request', 'Unexpected Stripe fixture request: '.$endpoint);
}, 10, 3);

add_filter('plugin_payments_settings', static function ($settings) {
    if (($_SERVER['HTTP_X_RPS_DONATION_FIXTURE'] ?? '') === 'switched_provider') $settings['active_provider'] = 'paypal';
    return $settings;
});
