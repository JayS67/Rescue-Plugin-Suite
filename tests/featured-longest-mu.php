<?php
/** Fictional available records for the isolated Featured selection browser check. */
add_filter('rest_pre_dispatch', static function($previous, $server, $request) {
  if ($request->get_route() !== '/plugin/v1/adoptables') return $previous;
  $animal = static function($id, $name, $species) { return ['ANIMALID'=>$id,'ANIMALNAME'=>$name,'SPECIESID'=>$species,'CODE'=>'TEST-'.$id]; };
  return rest_ensure_response([
    $animal(91, 'New fictional cat', 2) + ['DAYSONSHELTER'=>3],
    $animal(92, 'Longest fictional cat', 2) + ['DAYSONSHELTER'=>'215'],
    $animal(93, 'Unknown fictional cat', 2),
    $animal(94, 'Second fictional cat', 2) + ['DaysOnShelter'=>150],
    $animal(95, 'Fictional dog', 1) + ['DAYSONSHELTER'=>400],
  ]);
}, 20, 3);
