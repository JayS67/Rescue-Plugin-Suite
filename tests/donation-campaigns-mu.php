<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if (DB_NAME !== 'fixture' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') return $pre;
    if (wp_parse_url($url,PHP_URL_HOST) !== 'api.stripe.com' || wp_parse_url($url,PHP_URL_PATH) !== '/v1/checkout/sessions' ||
        ($args['method']??'')!=='POST') return $pre;
    parse_str($args['body'] ?? '',$body);
    if (($body['metadata']['campaign']??'')!=='vet-appeal' || ($body['payment_intent_data']['metadata']['campaign']??'')!=='vet-appeal') {
        wp_die('Fixture Checkout did not carry the campaign into Stripe.');
    }
    return $pre;
}, 9, 3);
