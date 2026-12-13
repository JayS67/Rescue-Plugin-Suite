<?php
/** Exact verified Checkout API returns before webhooks. Disposable WordPress only. */
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'fixture' || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') throw new RuntimeException('Fixture only.');
function verify_return($ok, $description) {
    if (!$ok) throw new RuntimeException($description);
    echo "PASS: $description\n";
}
$actual = [
    ['test', 'one_off', 'pi_fixture_sandbox', 500],
    ['test', 'recurring', 'in_fixture_sandbox', 600],
    ['live', 'one_off', 'pi_fixture_live', 700],
];
$secret='whsec_checkout_fixture';
$s=Plugin_Payments_Module::settings();
$s['provider_settings']['stripe']['webhook_secret']=$secret;
update_option(Plugin_Payments_Module::OPTION_KEY,$s);
$provider=Plugin_Payments_Module::gateway_manager()->get('stripe');
foreach ($actual as [$mode,$kind,$payment_id,$amount]) {
    $live=$mode==='live';
    $recurring=$kind==='recurring';
    $return=Plugin_Stripe_Donation_Return::begin(home_url('/'), '1','vet-appeal','Thank you.');
    parse_str(wp_parse_url($return['url'],PHP_URL_QUERY),$args);
    $token=$args[Plugin_Stripe_Donation_Return::QUERY_ARG];
    $session_id='cs_'.$mode.'_fixture_'.bin2hex(random_bytes(4));
    $metadata=['source'=>'plugin_payments','campaign'=>'vet-appeal','donation_type'=>$kind,'return_ref'=>$return['reference']];
    if ($recurring) $metadata['recurring_interval']='week';
    Plugin_Stripe_Donation_Return::remember($return,$session_id);
    $object=['id'=>$payment_id,'livemode'=>$live,'currency'=>'gbp','metadata'=>$metadata];
    $session=['id'=>$session_id,'livemode'=>$live,'currency'=>'gbp','metadata'=>$metadata,'amount_total'=>$amount,'status'=>'complete','payment_status'=>'paid','mode'=>$recurring?'subscription':'payment'];
    if ($recurring) {
        $session['subscription']='sub_fixture_return';
        $object+=['amount_paid'=>$amount,'status'=>'paid','parent'=>['subscription_details'=>['subscription'=>$session['subscription'],'metadata'=>$metadata]]];
        $session['invoice']=$object;
    } else {
        $object+=['amount_received'=>$amount,'status'=>'succeeded'];
        $session['payment_intent']=$object;
    }
    $mock = static function ($pre,$request,$url) use ($session,$session_id) {
        parse_str(wp_parse_url($url,PHP_URL_QUERY) ?: '',$q);
        if (wp_parse_url($url,PHP_URL_HOST) !== 'api.stripe.com' || wp_parse_url($url,PHP_URL_PATH) !== '/v1/checkout/sessions/'.$session_id || ($q['expand']??[])!==['payment_intent','invoice']) {
            return new WP_Error('fixture_denied','Unexpected outbound request.');
        }
        return ['response'=>['code'=>200], 'body'=>wp_json_encode($session)];
    };
    add_filter('pre_http_request',$mock,999,3);
    $before=Plugin_Payments_Module::public_campaign_progress('vet-appeal');
    $result=Plugin_Stripe_Donation_Return::status($token,$provider,$s['provider_settings']['stripe']);
    remove_filter('pre_http_request',$mock,999);
    $events=get_option(Plugin_Payments_Module::PAYMENT_EVENTS_KEY,[]);
    $row=$events[$payment_id]??null;
    verify_return(($result['state']??'')==='paid' && ($row['data']['amount']??null)===(string)$amount &&
        ($row['data']['mode']??'')===$mode && ($row['data']['campaign']??'')==='vet-appeal' && !isset($events[$session_id]),"$mode $kind records exact payment before webhook");
    if ($live) {
        verify_return(($result['progress']['percent']??-1)>($before['percent']??-1),'Live return reports the current public progress.');
    } else {
        verify_return(strpos($result['message'],'test donation')!==false && !isset($result['progress']) &&
            Plugin_Payments_Module::public_campaign_progress('vet-appeal')===$before,'Sandbox confirmation cannot increase public progress.');
    }
    $type=$recurring?'invoice.paid':'payment_intent.succeeded';
    $body=wp_json_encode(['id'=>'evt_'.$payment_id,'type'=>$type,'livemode'=>$live,'created'=>time(),'data'=>['object'=>$object]]);
    $ts=time();
    $_SERVER['HTTP_STRIPE_SIGNATURE']='t='.$ts.',v1='.hash_hmac('sha256',$ts.'.'.$body,$secret);
    $webhook=new WP_REST_Request('POST','/plugin-payments/v1/stripe-webhook');
    $webhook->set_body($body);
    verify_return(rest_do_request($webhook)->get_status()===200 && get_option(Plugin_Payments_Module::PAYMENT_EVENTS_KEY,[])===$events,
        "$mode $kind webhook uses the same record without double counting");
}
