<?php
/* Öffentlich: aktueller Preis von "Werbefrei" und ob gekauft werden kann -
 * damit die App den Preis überall aus dem Backend anzeigt (auch vor der
 * Anmeldung) statt ihn fest im Text zu haben.
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/billing.php';

rj_require_method('GET');
$db = rj_db();
header('Cache-Control: public, max-age=300');
rj_json_response([
  'purchasable' => rj_adfree_purchasable($db),
  'price_cents' => rj_adfree_price_cents($db),
  'currency' => 'eur',
]);
