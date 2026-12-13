<?php
/** Disposable WordPress only; the transport below handles every HTTP request. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI
    || DB_NAME !== 'fixture' || DB_USER !== 'fixture'
    || !preg_match('/^127\.0\.0\.1:[0-9]+$/D',DB_HOST)
    || parse_url(home_url(),PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Use a disposable loopback WordPress.');
}
$baseline = getenv('RPS_STRIPE_CHECKOUT_BASELINE') === '1';
$return_url_baseline = getenv('RPS_STRIPE_RETURN_URL_BASELINE') === '1';
$check = static function($ok, $message) { if (!$ok) throw new RuntimeException($message); };
$seen = [];
$mock = static function($pre,$args,$url) use (&$seen,$check) {
    $check(parse_url($url,PHP_URL_HOST)==='api.stripe.com','Unexpected outbound host in fixture');
    $check(($args['headers']['Authorization']??'')==='Bearer sk_test_fixture','Non-fixture Stripe key is forbidden');
    $path = parse_url($url,PHP_URL_PATH);
    if ($path==='/v1/prices' && ($args['method']??'')==='GET') {
        parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
        $check(($query['lookup_keys'][0]??'')==='plugin_donation_monthly_gbp_1250','Monthly lookup key changed');
        $body=['data'=>[['id'=>'price_fixture_monthly','unit_amount'=>1250,'currency'=>'gbp','recurring'=>['interval'=>'month']]]];
        $status=200;
    } elseif ($path==='/v1/checkout/sessions' && ($args['method']??'')==='POST') {
        parse_str((string)$args['body'],$payload);
        $seen[]=$payload;
        $invalid=array_key_exists('automatic_payment_methods',$payload);
        $missing_url = empty($payload['success_url']) ? 'success_url' : (empty($payload['cancel_url']) ? 'cancel_url' : '');
        $status=($invalid || $missing_url !== '')?400:200;
        $body=$invalid?['error'=>['message'=>'Received unknown parameter: automatic_payment_methods']]
            :($missing_url !== '' ? ['error'=>['message'=>"You passed an empty string for '$missing_url'."]]
            :['id'=>'cs_test_fixture','url'=>'https://checkout.stripe.com/c/pay/fixture-only']);
    } else {
        throw new RuntimeException('Unexpected Stripe request in checkout fixture');
    }
    return ['headers'=>[],'body'=>wp_json_encode($body),'response'=>['code'=>$status,'message'=>'Fixture'],'cookies'=>[]];
};
add_filter('pre_http_request',$mock,PHP_INT_MIN,3);
try {
    $provider=Plugin_Payments_Module::gateway_manager()->get('stripe');
    $settings=['publishable_key'=>'pk_test_fixture','secret_key'=>'sk_test_fixture'];
    foreach (['one_off','recurring'] as $type) {
        $request=['amount'=>12.50,'currency'=>'GBP','type'=>$type,'success_url'=>home_url('/thanks/'),'cancel_url'=>home_url('/donate/')];
        $result=$provider->create_checkout($request,$settings);
        $payload=$seen[count($seen)-1];
        if ($baseline) {
            $check(is_wp_error($result)&&$result->get_error_message()==='Received unknown parameter: automatic_payment_methods','Baseline failed to reproduce reported error');
            echo "Reproduced Stripe Checkout error in v15.3.17 ($type).\n";
            continue;
        }
        $check(!array_key_exists('automatic_payment_methods',$payload)&&!array_key_exists('payment_method_types',$payload),'Hosted Checkout should select eligible options from Stripe settings');
        $check(!is_wp_error($result)&&($result['url']??'')==='https://checkout.stripe.com/c/pay/fixture-only','No simulated hosted Checkout URL');
        $check($payload['success_url']===$request['success_url']&&$payload['cancel_url']===$request['cancel_url'],'Return URLs changed');
        $check($payload['mode']===($type==='recurring'?'subscription':'payment'),'Wrong Stripe Checkout mode');
        $check(($payload['line_items'][0]['quantity']??'')==='1','Invalid quantity');
        if ($type==='recurring') {
            $check(($payload['line_items'][0]['price']??'')==='price_fixture_monthly'&&($payload['subscription_data']['metadata']['donation_type']??'')==='recurring','Monthly price or subscription metadata changed');
        } else {
            $check(($payload['line_items'][0]['price_data']['unit_amount']??'')==='1250'&&($payload['payment_intent_data']['metadata']['donation_type']??'')==='one_off','One-off amount or metadata changed');
        }
        echo "PASS: $type hosted Checkout request accepted by the local Stripe fixture.\n";
    }
    if (!$baseline) {
        $site_home = home_url('/');
        $success = home_url('/donation-thanks/?source=website');
        $cancel = home_url('/donate/?source=website');
        foreach (['one_off','recurring'] as $type) {
            $input = ['amount'=>12.50,'currency'=>'GBP','type'=>$type];
            if ($return_url_baseline) {
                $result=$provider->create_checkout($input + ['success_url'=>'','cancel_url'=>''],$settings);
                $check(is_wp_error($result) && $result->get_error_message()==="You passed an empty string for 'success_url'.",'Blank URL error was not reproduced on the baseline');
                echo "Reproduced blank Stripe success URL on previous release ($type).\n";
                continue;
            }
            $cases = [
                [[], $site_home, $site_home],
                [['success_url'=>'','cancel_url'=>''], $site_home, $site_home],
                [['success_url'=>' ','cancel_url'=>$cancel], $site_home, $cancel],
                [['success_url'=>$success,'cancel_url'=>''], $success, $site_home],
                [['success_url'=>'/not-absolute/','cancel_url'=>'https://'], $site_home, $site_home],
                [['success_url'=>[], 'cancel_url'=>''], $site_home, $site_home],
            ];
            foreach ($cases as [$urls, $expected_success, $expected_cancel]) {
                $result=$provider->create_checkout($input+$urls,$settings);
                $payload=$seen[count($seen)-1];
                $check(!is_wp_error($result),'Stripe fixture rejected the return URLs');
                $check(($payload['success_url']??'')===$expected_success,'Wrong Stripe success return destination');
                $check(($payload['cancel_url']??'')===$expected_cancel,'Wrong Stripe cancellation return destination');
            }
            echo "PASS: $type return URLs fall back independently and preserve configured destinations.\n";
        }
    }
} finally {
    remove_filter('pre_http_request',$mock,PHP_INT_MIN);
}
