<?php
// Only for disposable WordPress, after rps-ci-seed.php.
require __DIR__ . '/shop-page-scroll-seed.php';
$id = get_page_by_path('rps-scroll-fixture-gift-1', OBJECT, Rescue_Shop_Engine::POST_TYPE)->ID;
foreach(get_posts(['post_type'=>Rescue_Shop_Engine::POST_TYPE,'numberposts'=>-1]) as $product){
    wp_update_post(['ID'=>$product->ID,'post_content'=>'A fictional gift with a long enough description to check text.']);
}
foreach ([
    'shop-scroll-fixture'=>'<p id="shop-host-control">Unrelated Divi-like text</p>[rescue_shop]',
    'shop-type-basket'=>'[rescue_shop_basket]',
    'shop-type-product'=>'[rescue_shop_product id="'.(int)$id.'"]',
] as $slug=>$content) {
    $previous=get_page_by_path($slug);
    $page=['post_type'=>'page','post_status'=>'publish','post_name'=>$slug,'post_title'=>'Fictional '.str_replace('-',' ',$slug),'post_content'=>$content];
    $previous?wp_update_post($page+['ID'=>$previous->ID]):wp_insert_post($page);
}
