<?php
/** Render actual adoptables shortcode with fixture settings, no live WordPress or ASM. */
define('ABSPATH', __DIR__);
define('PLUGIN_SUITE_SCHEMA_VERSION','1.2.2');
define('PLUGIN_SUITE_VERSION','15.3.1');
define('PLUGIN_SUITE_URL','https://fixture.test/plugin/');
function get_option($key,$fallback=false){if($key===Plugin_UI_Suite_Plugin::OPT_KEY) return $GLOBALS['options'] ?? [];if($key==='plugin_adopted_ui_options')return $GLOBALS['adopted_options'] ?? [];return $fallback;}
function wp_enqueue_style(...$args){} function wp_enqueue_script(...$args){} function wp_add_inline_style(...$args){} function add_action(...$args){} function add_shortcode(...$args){} function wp_style_is(...$args){return false;}
function wp_unique_id($p){static $i=0;return $p.(++$i);} function wp_create_nonce($a){return 'fixture';}
function wp_json_encode($v){return json_encode($v,JSON_HEX_TAG);}
function sanitize_hex_color($v){return preg_match('/^#[a-f0-9]{3}(?:[a-f0-9]{3})?$/iD',$v)?$v:'';}
function esc_attr($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');} function esc_html($v){return esc_attr($v);} function esc_url($v){return $v;} function esc_url_raw($v){return $v;}
function rest_url($p=''){return 'https://fixture.test/wp-json/'.$p;} function admin_url($p=''){return 'https://fixture.test/wp-admin/'.$p;} function home_url($p=''){return 'https://fixture.test'.$p;}
function sanitize_text_field($v){return trim(strip_tags((string)$v));}
require __DIR__.'/../includes/core/class-plugin.php';
require __DIR__.'/../includes/modules/adoptables/class-module.php';
$GLOBALS['options']=['global'=>['widget_theme'=>'editorial','widget_fit_screen'=>1,'widget_show_titles'=>1,'widget_show_subtitles'=>1,'widget_show_footers'=>1],
 'adoptables'=>['brand_color'=>'#401268','background_color'=>'#fcf5fd','title_text'=>'Meet our adoptable cats','subtitle_text'=>'Longest in our care are shown first','footer_text'=>'Every adoption changes a life. Thank you for supporting rescue work.','cols_mobile'=>2,'rows_mobile'=>3,'cols_tablet'=>3,'rows_tablet'=>3,'cols_desktop'=>4,'rows_desktop'=>3,'enable_filters'=>1,'show_top_navigation'=>0,'enable_favourites'=>0,'enable_modals'=>1,'enable_apply_button'=>1,'apply_form_shortcode'=>'[adoption_application]','builder_card_order'=>"image\nreservation_badge\nname_meta\nfavourite_button",'reservation_label_halign'=>'left','reservation_label_valign'=>'top','card_border_enabled'=>1,'card_border_weight'=>2,'card_border_color'=>'#401268','card_radius'=>14,'reservation_pending_label'=>'Pending Adoption','show_reservation_label'=>1,'show_pending_reservation_label'=>1,'paw_count'=>10,'paw_opacity'=>.08]];
if(in_array('--breed',$argv,true))$GLOBALS['options']['adoptables']['builder_card_order'].="\nbreed_line";
if(in_array('--classic',$argv,true))$GLOBALS['options']['global']['widget_theme']='classic';
if(in_array('--custom',$argv,true)){
  $GLOBALS['options']['adoptables']['apply_button_bg_color']='#411769';
  $GLOBALS['options']['adoptables']['apply_button_text_color']='#ffffff';
  $GLOBALS['options']['adoptables']['apply_button_border_color']='#411769';
  $GLOBALS['options']['adoptables']['fs_modal_name_mobile']=23;
  $GLOBALS['options']['adoptables']['enable_favourites']=1;
}
if(in_array('--adopted',$argv,true)){
  require __DIR__.'/../includes/modules/adopted/class-module.php';
  $GLOBALS['options']['global']['adoptables_page_url']='https://fixture.test/adopt/';
  $GLOBALS['adopted_options']=['brand_color'=>'#401268','background_color'=>'#fcf5fd','title_text'=>'Happy endings','subtitle_text'=>'A new chapter for the cats in our care','enable_modals'=>1,'enable_deep_links'=>1,'show_top_navigation'=>0,'cols_mobile'=>2,'rows_mobile'=>3,'adoptables_cta_enabled'=>1,'adoptables_cta_url'=>'https://fixture.test/adopt/'];
  echo Plugin_Adopted_UI_Shortcode::render_shortcode();
}else echo Plugin_Adoptables_UI_Shortcode::render_shortcode();
