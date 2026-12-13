<?php
/** Disposable loopback WordPress CLI fixture; no money, real records or remote requests. */
if (!defined('ABSPATH') || !defined('WP_CLI') || !WP_CLI || DB_NAME !== 'fixture' || DB_USER !== 'fixture'
    || !preg_match('/^127\.0\.0\.1:[0-9]+$/D', DB_HOST) || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('Use a disposable loopback WordPress.');
}
$baseline = getenv('RPS_STRIPE_DASHBOARD_BASELINE') === '1';
$secret = 'whsec_local_reporting_fixture';
$now = time();
$check = static function ($ok, $why) { if (!$ok) throw new RuntimeException($why); };
$send = static function ($id, $type, $object, $live=false, $time=null, $valid=true) use ($secret,$now) {
    $body = wp_json_encode(['id'=>$id,'type'=>$type,'created'=>$time ?? $now,'livemode'=>$live,'data'=>['object'=>$object]]);
    $timestamp = time();
    $_SERVER['HTTP_STRIPE_SIGNATURE'] = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $valid ? $secret : 'wrong');
    $req = new WP_REST_Request('POST', '/plugin-payments/v1/stripe-webhook');
    $req->set_body($body);
    return rest_do_request($req);
};
$options = [
    Plugin_Payments_Module::OPTION_KEY, Plugin_Payments_Module::PAYMENT_EVENTS_KEY,
    Plugin_Payments_Module::SUBSCRIPTION_EVENTS_KEY, Plugin_Payments_Module::WEBHOOK_EVENTS_KEY,
    Plugin_Payments_Module::GIFT_AID_KEY, Plugin_Payments_Module::AUDIT_KEY,
];
$previous = [];
$http_guard = static function () { throw new RuntimeException('Unexpected provider HTTP in offline dashboard test'); };
add_filter('pre_http_request', $http_guard, PHP_INT_MIN);
foreach ($options as $option) { $previous[$option] = get_option($option, null); delete_option($option); }
$call = static function ($method, ...$args) { return (new ReflectionMethod(Plugin_Payments_Module::class, $method))->invoke(null, ...$args); };
$dashboard = static function ($mode, $currency='GBP') use ($call) {
    $_GET = ['dashboard_mode'=>$mode, 'dashboard_currency'=>$currency];
    ob_start();
    $call('render_dashboard', Plugin_Payments_Module::settings(), Plugin_Payments_Module::gateway_manager()->all());
    return ob_get_clean();
};
$card = static function ($html, $label, $value) use ($check) {
    $check(str_contains($html, '<span>'.$label.'</span><strong>'.$value.'</strong>'), 'Missing Dashboard card: '.$label.' = '.$value);
};
try {
    update_option(Plugin_Payments_Module::OPTION_KEY, [
        'provider_settings'=>['stripe'=>['secret_key'=>'sk_test_fixture','publishable_key'=>'pk_test_fixture','webhook_secret'=>$secret]],
    ]);
    $weekly_meta = ['source'=>'plugin_payments','donation_type'=>'recurring','recurring_interval'=>'week','campaign'=>'weekly-fixture'];
    $modern = [
        'id'=>'in_fixtureWeekly','currency'=>'gbp','amount_paid'=>350,'amount_due'=>350,'status'=>'paid','customer'=>'cus_fixtureWeekly',
        'parent'=>['type'=>'subscription_details','subscription_details'=>['subscription'=>'sub_fixtureWeekly','metadata'=>$weekly_meta]],
        'status_transitions'=>['paid_at'=>$now-2],
    ];
    $unattributed_intent = ['id'=>'pi_fixtureUntagged','currency'=>'gbp','amount'=>300,'amount_received'=>300];
    $check($send('evt_fixtureInvalid','invoice.paid',$modern,false,null,false)->get_status()===400,'Invalid signature accepted');
    $check($send('evt_fixtureInvoice','invoice.paid',$modern)->get_status()===200,'Invoice webhook rejected');
    $check($send('evt_fixtureIntent','payment_intent.succeeded',$unattributed_intent)->get_status()===200,'Untagged webhook rejected');
    if ($baseline) {
        $old = $dashboard('test');
        $card($old,'Today','£650');
        $card($old,'Recorded recurring donations','£0');
        $card($old,'Average donation','£325');
        echo "Reproduced report symptom from a modern invoice containing 350 minor units and a second 300-minor-unit intent.\n";
        return;
    }
    $check(($send('evt_fixtureInvoice','invoice.paid',$modern)->get_data()['duplicate']??false)===true,'Identical Stripe event not deduplicated');
    $check($send('evt_fixtureInvoiceAlias','invoice.payment_succeeded',$modern)->get_status()===200,'Second Stripe event for same invoice rejected');
    $failed = array_replace($modern,['amount_paid'=>0,'status'=>'open','status_transitions'=>[]]);
    $check($send('evt_fixtureLateFailure','invoice.payment_failed',$failed,false,$now-10)->get_status()===200,'Older failure webhook rejected');
    $partial = array_replace($modern,['id'=>'in_fixturePartial','amount_paid'=>175,'status'=>'open']);
    $send('evt_fixturePartial','invoice.payment_succeeded',$partial);
    $shop = array_replace($unattributed_intent,['id'=>'pi_fixtureShop','metadata'=>['source'=>'plugin_shop','donation_type'=>'one_off']]);
    $send('evt_fixtureShop','payment_intent.succeeded',$shop);
    $invoice_intent = array_replace($unattributed_intent,['id'=>'pi_fixtureRecurringMirror','amount_received'=>350,'metadata'=>$weekly_meta]);
    $send('evt_fixtureMirror','payment_intent.succeeded',$invoice_intent);
    $events = get_option(Plugin_Payments_Module::PAYMENT_EVENTS_KEY);
    $invoice = $events['in_fixtureWeekly'] ?? null;
    $check(count($events)===1 && $invoice['event_id']==='evt_fixtureInvoice','Stripe recurring/secondary events were counted more than once');
    $check($invoice['status']==='invoice_paid' && $invoice['data']['mode']==='test'
        && $invoice['data']['recorded_at']===wp_date('Y-m-d H:i:s',$now-2)
        && $invoice['data']['amount']==='350' && $invoice['data']['type']==='recurring'
        && $invoice['data']['amount_unit']==='stripe_minor' && $invoice['data']['recurring_interval']==='week', 'Incorrect recurring invoice classification');
    update_option(Plugin_Payments_Module::GIFT_AID_KEY, [
        ['checkout_id'=>'cs_unpaidFixture','amount'=>'400.00','currency'=>'GBP','declaration_date'=>current_time('mysql')],
    ]);
    $card($dashboard('test'),'Today','£3.50');
    $card($dashboard('test'),'Recorded recurring donations','£3.50');
    $card($dashboard('test'),'Average donation','£3.50');
    $card($dashboard('live'),'Today','£0.00');
    echo "PASS modern weekly Stripe invoice counts £3.50 once in sandbox and £0.00 live; ignored mirrored, unrelated, incomplete and late failure events and Gift Aid.\n";

    $legacy_invoice = [
        'id'=>'in_fixtureLegacy','currency'=>'gbp','amount_paid'=>256,'amount_due'=>256,'paid'=>true,
        'subscription'=>'sub_fixtureLegacy','subscription_details'=>['metadata'=>['source'=>'plugin_payments','donation_type'=>'recurring']],
    ];
    $inherited_webhooks = get_option(Plugin_Payments_Module::WEBHOOK_EVENTS_KEY);
    $inherited_webhooks['evt_fixtureLegacyInvoice'] = ['type'=>'invoice.payment_succeeded','processed_at'=>current_time('mysql')];
    update_option(Plugin_Payments_Module::WEBHOOK_EVENTS_KEY,$inherited_webhooks);
    $send('evt_fixtureLegacyInvoice','invoice.payment_succeeded',$legacy_invoice,true);
    $card($dashboard('live'),'Today','£2.56');
    $card($dashboard('live'),'Recorded recurring donations','£2.56');
    $card($dashboard('test'),'Today','£3.50');
    echo "PASS legacy Stripe invoice payload and signed redelivery recover attribution without mixing test and live.\n";

    $one_off = ['source'=>'plugin_payments','donation_type'=>'one_off'];
    $intent = ['id'=>'pi_fixtureOneOff','currency'=>'gbp','amount'=>120000,'amount_received'=>120000,'metadata'=>$one_off];
    $session = ['id'=>'cs_test_fixtureDuplicate','payment_intent'=>'pi_fixtureOneOff','mode'=>'payment','payment_status'=>'paid','currency'=>'gbp','amount_total'=>120000,'metadata'=>$one_off];
    $send('evt_fixtureOneOff','payment_intent.succeeded',$intent,true);
    $send('evt_fixtureOneOffCheckout','checkout.session.completed',$session,true);
    $card($dashboard('live'),'Today','£1,202.56');
    $yen = array_replace($intent,['id'=>'pi_fixtureYen','currency'=>'jpy','amount'=>1200,'amount_received'=>1200]);
    $send('evt_fixtureYen','payment_intent.succeeded',$yen,true);
    $card($dashboard('live','JPY'),'Today','JPY 1,200');
    $card($dashboard('live'),'Today','£1,202.56');
    echo "PASS one-off Checkout and PaymentIntent count once; GBP and zero-decimal JPY do not mix.\n";

    $historical = ['id'=>'pi_fixtureOld','event_id'=>'evt_fixtureOld','status'=>'succeeded','updated_at'=>current_time('mysql'),'data'=>['amount'=>'650','currency'=>'gbp']];
    $old_events = get_option(Plugin_Payments_Module::PAYMENT_EVENTS_KEY);
    $old_events['pi_fixtureOld'] = $historical;
    update_option(Plugin_Payments_Module::PAYMENT_EVENTS_KEY, $old_events);
    for ($i=0;$i<3;$i++) $card($dashboard('test'),'Today','£3.50');
    ob_start();
    $call('render_transactions_page',Plugin_Payments_Module::settings());
    $table = ob_get_clean();
    $check(str_contains($table,'<code>pi_fixtureOld</code>') && str_contains($table,'Unverified') && str_contains($table,'£6.50') && str_contains($table,'Weekly') && str_contains($table,'Sandbox'), 'Missing accurate historical or weekly transaction labels');
    $check(get_option(Plugin_Payments_Module::PAYMENT_EVENTS_KEY)['pi_fixtureOld'] === $historical, 'Historical record rewritten by reports');
    echo "PASS historical record remains unchanged, is labelled Unverified, and is excluded from totals.\n";
} finally {
    unset($_SERVER['HTTP_STRIPE_SIGNATURE']);
    remove_filter('pre_http_request',$http_guard,PHP_INT_MIN);
    foreach ($previous as $name=>$value) { if ($value===null) delete_option($name); else update_option($name,$value); }
}
