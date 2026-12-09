<?php
if (!defined('ABSPATH') || !class_exists('Plugin_UI_Suite_Plugin')) throw new RuntimeException('Disposable WordPress required');
$s=Plugin_UI_Suite_Plugin::get_settings();
foreach (['adoptables'=>'/adopt/','adopted'=>'/stories/'] as $module=>$path) {
  $slug=trim($path,'/');
  $existing=get_page_by_path($slug);
  if (!$existing) wp_insert_post(['post_title'=>ucfirst($slug),'post_name'=>$slug,'post_type'=>'page','post_status'=>'publish','post_content'=>'['.$module.']']);
  $s['global'][$module.'_page_url']=home_url($path);
  $s[$module]['enable_modals']=1;
  $s[$module]['enable_deep_links']=1;
  $s[$module]['show_exit_tip']=0;
  $s[$module]['cols_mobile']=2;
  $s[$module]['rows_mobile']=3;
  $s[$module]['show_top_navigation']=0;
}
$s['global']['widget_theme']='editorial';
$s['global']['widget_wave_style']='layered';
$s['global']['widget_fit_screen']=1;
$s['global']['widget_show_titles']=0;
$s['global']['widget_show_subtitles']=0;
$s['global']['bypass_plugin_cache']=1;
$s['adoptables']['enable_adoptables_modals']=1;
$s['adoptables']['enable_general_apply']=1;
$s['adoptables']['general_apply_button_text']='Apply without choosing a cat';
$s['adoptables']['enable_apply_button']=1;
$s['adoptables']['apply_form_shortcode']='adoption_form';
$s['forms']['items']=[['shortcode'=>'adoption_form','form_id'=>'59']];
update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);
Plugin_UI_Suite_Plugin::sync_legacy_options($s);
update_option('rps_fixture_state','available');
flush_rewrite_rules();
echo "Fixture pages and options configured\n";
