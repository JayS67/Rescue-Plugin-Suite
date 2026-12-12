<?php
/** Fictional year data for the pre-JavaScript layout test. */
add_filter('rest_pre_dispatch', static function($previous, $server, $request) {
  if ($request->get_route() !== '/plugin/v1/adoptions') return $previous;
  $year = (int) $request->get_param('year') ?: (int) current_time('Y');
  $animals = [];
  foreach ([2, 4, 1, 8, 3, 7, 6, 5] as $day) {
    $animals[] = ['ID'=>900+$day, 'ANIMALID'=>900+$day, 'ANIMALNAME'=>"Fictional story $day", 'SPECIESID'=>2, 'SPECIESNAME'=>'Cat', 'CODE'=>"T-$day", 'MOVEMENTDATE'=>sprintf('%02d/02/%04d',$day,$year), 'WEBSITEIMAGECOUNT'=>1];
  }
  return rest_ensure_response($animals);
}, 15, 3);
add_action('wp_head', static function() {
  echo '<style>#asm-successstories-widget{width:min(1100px,calc(100vw - 36px));max-width:none!important}</style>';
});
