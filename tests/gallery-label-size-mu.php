<?php
// Only install on the disposable WordPress gallery test site.
if (!defined('ABSPATH')) exit;
add_filter('rest_pre_dispatch', function ($response, $server, $request) {
  $route = $request->get_route();
  if (!in_array($route, ['/plugin/v1/adoptables', '/plugin/v1/adoptions'], true)) return $response;
  $adopted = $route === '/plugin/v1/adoptions';
  return rest_ensure_response([[
    'ID' => $adopted ? 901 : 42, 'ANIMALID' => $adopted ? 43 : 42,
    'ANIMALNAME' => $adopted ? 'Daisy' : 'Mittens', 'CODE' => $adopted ? 'R43' : 'R42',
    'ANIMALAGE' => '2 years', 'SEXNAME' => 'Female', 'SPECIESID' => 2,
    'SPECIESNAME' => 'Cat', 'BREEDNAME' => 'Domestic shorthair', 'DAYSONSHELTER' => 80,
    'WEBSITEIMAGECOUNT' => 3, 'MOVEMENTDATE' => wp_date('Y-m-d'),
    'ANIMALCOMMENTS' => 'Fictional gallery profile for the WordPress fixture.',
    'primary_reservation_status' => $adopted ? '' : 'Pending Adoption',
    'has_active_reservation' => !$adopted,
  ]]);
}, 20, 3);
