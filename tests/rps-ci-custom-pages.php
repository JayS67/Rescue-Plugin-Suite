<?php
// Disposable integration fixture only: exercise actual published nested WP pages.
$parent = wp_insert_post(['post_title'=>'Rescue','post_name'=>'rescue','post_type'=>'page','post_status'=>'publish']);
$s = Plugin_UI_Suite_Plugin::get_settings();
foreach (['adoptables'=>'find-a-cat','adopted'=>'success-stories'] as $module=>$slug) {
  $id = wp_insert_post(['post_title'=>$slug,'post_name'=>$slug,'post_parent'=>$parent,'post_type'=>'page','post_status'=>'publish','post_content'=>'['.$module.']']);
  $s['global'][$module.'_page_url'] = get_permalink($id);
  $s[$module]['modal_photo_shape']='square';
}
$s['adoptables']['toolbar_container']=0;
$s['adoptables']['toolbar_alignment']='centre';
update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);
flush_rewrite_rules();
