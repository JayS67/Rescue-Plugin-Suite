<?php
if (!defined('ABSPATH')) exit(2);
wp_set_current_user(1);
$tab=$args[0]??'global';
$old=Plugin_UI_Suite_Plugin::get_settings();
$change = [
'global'=>['widget_card_override'=>1,'widget_card_background'=>'#f3f8fc','widget_wave_style'=>'minimal'],
'adoptables'=>['home_to_home_trigger'=>'Direct placement','home_to_home_label_text'=>'Direct','home_to_home_label_bg_color'=>'#123456','home_to_home_label_text_color'=>'#ffffff','bonded_trigger'=>'Together','indoor_only_trigger'=>'Inside only','text_muted_color'=>'#275456','hide_widget_title'=>1,'hide_widget_header'=>1,'hide_widget_footer'=>1,'transparent_widget_background'=>1,'toolbar_alignment'=>'centre','toolbar_container'=>0,'modal_photo_shape'=>'square','show_exit_tip'=>1,'enable_general_apply'=>0,'general_apply_button_text'=>'Changed label','bonded_label_bg_color'=>'#112233','bonded_label_text_color'=>'#ffffff','indoor_only_label_bg_color'=>'#445566','indoor_only_label_text_color'=>'#ffffff'],
'adopted'=>['hide_widget_title'=>1,'hide_widget_header'=>1,'hide_widget_footer'=>1,'transparent_widget_background'=>1,'modal_photo_shape'=>'square','show_exit_tip'=>1],
'featured'=>['hide_widget_title'=>1,'transparent_background'=>1,'hide_header'=>1],
][$tab];
add_filter('wp_redirect', '__return_false');
register_shutdown_function(function()use($old,$tab,$change){
  $new=Plugin_UI_Suite_Plugin::get_settings();
  foreach($change as $k=>$v) if((string)$new[$tab][$k] !== (string)$v) {fwrite(STDERR,"FAIL $tab.$k\n");exit(1);}
  foreach(['global','adoptables','adopted','featured'] as $module) {
    if($module===$tab)continue;
    foreach(['widget_wave_style','widget_show_titles','hide_widget_title','hide_widget_header','hide_widget_footer','transparent_widget_background','show_exit_tip','enable_general_apply','brand_color','cols_mobile'] as $k)
      if(isset($old[$module][$k]) && $old[$module][$k]!==$new[$module][$k]){fwrite(STDERR,"Unrelated setting changed: $module.$k\n");exit(1);}
  }
  update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$old);
  Plugin_UI_Suite_Plugin::sync_legacy_options($old);
  echo "PASS $tab new options saved without changing unrelated module options\n";
});
$_POST=['active_tab'=>$tab,'active_subtab'=>$tab==='global'?'appearance':'modal','suite'=>[$tab=>$change],'_wpnonce'=>wp_create_nonce('plugin_ui_suite_save')];
if ($tab === 'global') $_POST['suite']['global']['widget_card_override'] = 0;
$_REQUEST=$_POST;
Plugin_UI_Suite_Plugin::handle_save();
