<?php
if (!defined('ABSPATH') || !class_exists('Plugin_UI_Suite_Plugin')) throw new RuntimeException('Disposable WordPress required');
$s=Plugin_UI_Suite_Plugin::get_settings();
foreach (['adoptables'=>'/adopt/','adopted'=>'/happy-tails/'] as $module=>$path) {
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
$s['adoptables']['brand_color']='#401268';
$s['adoptables']['bonded_label_bg_color']='#ec4899';
$s['adoptables']['bonded_label_text_color']='#ffffff';
$s['adoptables']['indoor_only_label_bg_color']='#0f766e';
$s['adoptables']['indoor_only_label_text_color']='#ffffff';
$s['adoptables']['detect_bonded_from_description']=1;
$s['adoptables']['detect_indoor_only_from_description']=1;
$s['featured']['enabled']=1;
$s['featured']['mode']='manual';
$s['featured']['manual_ids']='42,43,44';
$s['featured']['count']=3;
if (!get_page_by_path('featured')) wp_insert_post(['post_title'=>'Featured','post_name'=>'featured','post_type'=>'page','post_status'=>'publish','post_content'=>'[featured_animal]']);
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
update_option(Plugin_UI_Suite_Plugin::SCHEMA_VERSION_KEY,'1.2.2');
delete_transient('plugin_ui_suite_migration_lock');
Plugin_UI_Suite_Plugin::maybe_run_migrations();
$m=Plugin_UI_Suite_Plugin::get_settings();
foreach (['bonded_label_bg_color'=>'#ffbd59','bonded_label_text_color'=>'#000000','indoor_only_label_bg_color'=>'#eadcf1','indoor_only_label_text_color'=>'#401268'] as $k=>$v) {
 if (strtolower($m['adoptables'][$k]) !== $v) throw new RuntimeException('Badge migration mismatch: '.$k.' '.$m['adoptables'][$k]);
}
echo "PASS legacy badge settings migrated to rendered brand colours\n";
update_option('rps_fixture_state','available');
flush_rewrite_rules();
echo "Fixture pages and options configured\n";
