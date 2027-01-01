<?php
// ONLY for the disposable CI WordPress site. No real ASM requests are made.
if (!defined('ABSPATH')) exit;
function rps_ci_animals($adopted = false) {
  $state = get_option('rps_fixture_state', 'available');
  $rows = [];
  if (($state === 'adopted') === $adopted) $rows[] = ['ID'=>$adopted?901:42,'ANIMALID'=>42,'ANIMALNAME'=>get_option('rps_fixture_name','Mittens'),'CODE'=>'TEST-42','ANIMALAGE'=>'2 years 4 months','SEXNAME'=>'Female','SPECIESID'=>2,'SPECIESNAME'=>'Cat','BREEDNAME'=>'Domestic shorthair','DAYSONSHELTER'=>90,'WEBSITEIMAGECOUNT'=>1,'MOVEMENTDATE'=>date('Y-m-d'),'ANIMALCOMMENTS'=>'Fixture animal. Bonded with another cat. Indoor only. HOME-TO-HOME rehome.'];
  if (!$adopted) for ($i=43;$i<=49;$i++) $rows[] = ['ID'=>$i,'ANIMALID'=>$i,'ANIMALNAME'=>'Cat '.$i,'CODE'=>$i===43?'F43':($i===44?'43':''),'SPECIESID'=>2,'SPECIESNAME'=>'Cat','ANIMALAGE'=>'3 years','SEXNAME'=>'Male','BREEDNAME'=>'Domestic shorthair','WEBSITEIMAGECOUNT'=>1,'DAYSONSHELTER'=>30];
  if ($adopted && $state === 'adopted') {
    $rows[] = array_replace($rows[0], ['ID'=>902,'ANIMALID'=>50,'ANIMALNAME'=>'Luna','CODE'=>'L50','ANIMALCOMMENTS'=>'Settled in well.']);
  }
  return $rows;
}
add_filter('pre_http_request', function($pre, $args, $url) {
  if (parse_url($url, PHP_URL_HOST) !== 'fixture.invalid') return $pre;
  parse_str((string)parse_url($url, PHP_URL_QUERY),$query);
  $method=$query['method']??'';
  $body = $method === 'json_adoptable_animals' ? rps_ci_animals() : ($method === 'json_adopted_animals' ? rps_ci_animals(true) : []);
  return ['headers'=>[],'body'=>wp_json_encode($body),'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[],'filename'=>null];
},10,3);
// Keep REST fixture values deterministic, while running the real WP shortcodes.
add_filter('rest_pre_dispatch', function($result,$server,$request) {
  if ($request->get_route()==='/plugin/v1/adoptables') return rest_ensure_response(rps_ci_animals());
  if ($request->get_route()==='/plugin/v1/adoptions') return rest_ensure_response(rps_ci_animals(true));
  return $result;
},10,3);
