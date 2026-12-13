<?php
if (!defined('WP_CLI') || !WP_CLI || DB_NAME !== 'fixture' || wp_parse_url(home_url(),PHP_URL_HOST) !== '127.0.0.1') throw new RuntimeException('Fixture only.');
foreach ([false=>700,true=>350] as $live=>$amount) {
    $id = $live ? 'fixture_live' : 'fixture_test';
    $meta = ['source'=>'plugin_payments','donation_type'=>'recurring','recurring_interval'=>'week','campaign'=>'vet-appeal'];
    $body = wp_json_encode(['id'=>'evt_'.$id,'type'=>'invoice.paid','created'=>time(),'livemode'=>(bool)$live,'data'=>['object'=>[
        'id'=>'in_'.$id,'currency'=>'gbp','amount_paid'=>$amount,'status'=>'paid',
        'parent'=>['type'=>'subscription_details','subscription_details'=>['subscription'=>'sub_'.$id,'metadata'=>$meta]],
    ]]]);
    $time = time();
    $_SERVER['HTTP_STRIPE_SIGNATURE'] = 't='.$time.',v1='.hash_hmac('sha256',$time.'.'.$body,'whsec_campaign_fixture');
    $request = new WP_REST_Request('POST','/plugin-payments/v1/stripe-webhook'); $request->set_body($body);
    if (rest_do_request($request)->get_status() !== 200) throw new RuntimeException('Fixture invoice rejected.');
}
