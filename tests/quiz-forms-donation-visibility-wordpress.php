<?php
/** Run in a disposable WordPress fixture with an ASM_ACCOUNT, not on a live site.
 * wp eval-file tests/quiz-forms-donation-visibility-wordpress.php
 */
if (!defined('ABSPATH') || !class_exists('Plugin_UI_Suite_Plugin')) throw new RuntimeException('Active suite required.');
if (!function_exists('plugin_asm_account') || !plugin_asm_account()) throw new RuntimeException('Set a fictional ASM account.');
$check = static function ($pass, $message) {
  if (!$pass) throw new RuntimeException($message);
  echo "ok: $message\n";
};
$has = static fn($html, $value) => strpos($html, $value) !== false;
$flags = static fn($html, $title, $subtitle, $transparent) =>
  strpos($html, 'data-rps-show-titles="'.$title.'"') !== false
  && strpos($html, 'data-rps-show-subtitles="'.$subtitle.'"') !== false
  && strpos($html, 'data-rps-transparent="'.$transparent.'"') !== false;
$base = Plugin_UI_Suite_Plugin::get_settings();
$base['global']['widget_show_titles'] = 1;
$base['global']['widget_show_subtitles'] = 1;
$base['global']['widget_transparent_background'] = 0;
$local = ['hide_widget_title'=>0,'hide_widget_header'=>0,'transparent_widget_background'=>0];
$base['quiz'] = array_merge($base['quiz'], $local, ['quiz_enabled'=>1,'quiz_shortcode'=>'rps_visibility_quiz']);
$base['forms'] = array_merge($base['forms'], $local, ['items'=>[['shortcode'=>'rps_visibility_form','form_id'=>'59']]]);
$opt = Plugin_UI_Suite_Plugin::OPT_KEY;
update_option($opt, $base, false);
Plugin_UI_Suite_Plugin::register_quiz_shortcode();
Plugin_UI_Suite_Plugin::register_form_shortcodes();
$paid = Plugin_Payments_Module::defaults();
$paid['gift_aid']['enabled'] = 1;
$paid['gift_aid']['required'] = 1;
$paid['fee_recovery']['enabled'] = 1;
$paid['fee_recovery']['payer'] = 'donor';
$paid['general']['learn_more_url'] = home_url('/fixture-learn-more/');
$paid['general']['intro_text'] = 'Fixture campaign information';
$baseline_payments = static function ($s) use (&$paid) { return $paid; };
add_filter('plugin_payments_settings', $baseline_payments);
$quizTag = '[rps_visibility_quiz]';
$formTag = '[rps_visibility_form]';
$donationTag = '[donation_widget]';
foreach ([$quizTag, $formTag, $donationTag] as $tag) {
  $check($flags(do_shortcode($tag), 'true', 'true', 'false'), "$tag defaults preserve current global appearance");
}
$base['quiz']['hide_widget_title'] = 1;
$base['forms']['hide_widget_header'] = 1;
$base['forms']['transparent_widget_background'] = 1;
update_option($opt, $base, false);
$quiz = do_shortcode($quizTag);
$check($flags($quiz, 'false', 'true', 'false') && $has($quiz, 'Show matches')
  && $has($quiz, 'role="status"') && $has($quiz, 'aria-labelledby='), 'Quiz title setting preserves the named landmark, questions, action and results');
$check(substr_count($quiz, '<select ') === 7, 'All quiz questions remain');
$form = do_shortcode($formTag);
$check($flags($form, 'false', 'false', 'true') && !$has($form, 'rps-form-heading')
  && $has($form, 'aria-label="Rps Visibility Form"') && $has($form, 'asm3-onlineform')
  && $has($form, '<noscript>') && $has($form, 'online_form'), 'Forms header setting removes only its wrapper header and preserves the actual embed and help');
$legacy = do_shortcode('[plugin_adoption_form]');
$check($flags($legacy, 'false', 'false', 'true') && $has($legacy, 'asm3-onlineform'), 'Legacy Forms alias uses the same appearance controls');
$base['forms']['hide_widget_header'] = 0;
$base['forms']['hide_widget_title'] = 1;
$base['quiz']['hide_widget_header'] = 1;
$base['quiz']['transparent_widget_background'] = 1;
update_option($opt, $base, false);
$formTitleOnly = do_shortcode($formTag);
$check($flags($formTitleOnly, 'false', 'true', 'true') && $has($formTitleOnly, 'rps-widget-subtitle'), 'Forms title and header can be hidden separately');
$check($flags(do_shortcode($quizTag), 'false', 'false', 'true'), 'Quiz header and transparent background settings apply to the quiz only');

$appearance_only = ['hide_widget_header'=>1,'transparent_widget_background'=>1];
$sanitised = Plugin_Payments_Module::sanitize_settings(['appearance'=>$appearance_only]);
$check($sanitised['appearance']['hide_widget_header'] === 1
  && $sanitised['appearance']['transparent_widget_background'] === 1
  && $sanitised['gift_aid'] === $paid['gift_aid']
  && $sanitised['fee_recovery'] === $paid['fee_recovery'], 'Donation appearance save leaves payment, Gift Aid and fee settings intact');
$paid['appearance'] = $sanitised['appearance'];
$donation = do_shortcode($donationTag);
$check($flags($donation, 'false', 'false', 'true') && $has($donation, 'aria-labelledby=')
  && $has($donation, 'Fixture campaign information') && $has($donation, 'fixture-learn-more')
  && $has($donation, 'data-payment-continue') && $has($donation, 'data-payment-custom')
  && $has($donation, 'data-payment-gift-aid') && $has($donation, 'data-payment-fee-recovery')
  && $has($donation, 'data-payment-error'), 'Donation decoration can be hidden without hiding links, fees, Gift Aid, amounts, checkout action or status');
$check($flags(do_blocks('<!-- wp:asm-suite/donation-widget /-->'), 'false', 'false', 'true'), 'The donation block uses the same settings');
$paid['appearance']['hide_widget_header'] = 0;
$paid['appearance']['hide_widget_title'] = 1;
$check($flags(do_shortcode($donationTag), 'false', 'true', 'true'), 'Donation title-only setting retains the subtitle');
