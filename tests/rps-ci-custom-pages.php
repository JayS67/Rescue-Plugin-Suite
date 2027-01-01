<?php
// Disposable integration fixture only: exercise actual published nested WP pages.
$existing = get_page_by_path('rescue');
$parent = $existing ? $existing->ID : wp_insert_post(['post_title'=>'Rescue','post_name'=>'rescue','post_type'=>'page','post_status'=>'publish']);
$s = Plugin_UI_Suite_Plugin::get_settings();
foreach (['adoptables'=>'find-a-cat','adopted'=>'success-stories'] as $module=>$slug) {
  $existing = get_page_by_path('rescue/'.$slug);
  $id = $existing ? $existing->ID : wp_insert_post(['post_title'=>$slug,'post_name'=>$slug,'post_parent'=>$parent,'post_type'=>'page','post_status'=>'publish','post_content'=>'['.$module.']']);
  $s['global'][$module.'_page_url'] = get_permalink($id);
  $s[$module]['modal_photo_shape']='square';
}
$s['global']['widget_card_override']=1;
$s['global']['widget_card_background']='#f3f8fc';
$s['adoptables']['toolbar_container']=0;
$s['adoptables']['toolbar_alignment']='centre';
update_option(Plugin_UI_Suite_Plugin::OPT_KEY,$s);
foreach (['impact'=>'[stats]','match'=>'[adoption_match_quiz]','shop'=>'[straysafe_shop]'] as $slug=>$content) {
  if (!get_page_by_path($slug)) wp_insert_post(['post_title'=>$slug,'post_name'=>$slug,'post_type'=>'page','post_status'=>'publish','post_content'=>$content]);
}
if (!get_page_by_path('fixture-card', OBJECT, 'ssshop_product')) {
  $id=wp_insert_post(['post_title'=>'Fixture card','post_name'=>'fixture-card','post_type'=>'ssshop_product','post_status'=>'publish','post_content'=>'A fixture greeting card.']);
  update_post_meta($id,'_ssshop_visibility','catalogue');
  update_post_meta($id,'_ssshop_type','digital');
  update_post_meta($id,'_ssshop_digital_kind','ecard');
  update_post_meta($id,'_ssshop_price_pence',100);
}
flush_rewrite_rules();
