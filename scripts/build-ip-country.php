<?php
/* Baut server/data/ip-country.bin (Format: siehe server/lib/geoip.php) aus
 * den CSV-Dateien von DB-IP "IP to Country Lite" (CC BY 4.0), z.B. aus dem
 * npm-Paket @ip-location-db/dbip-country:
 *
 *   npm pack @ip-location-db/dbip-country && tar xzf ip-location-db-dbip-country-*.tgz
 *   php scripts/build-ip-country.php package/dbip-country-ipv4.csv \
 *       package/dbip-country-ipv6.csv "dbip 2026-06" server/data/ip-country.bin
 *
 * CSV-Zeilen: erste_ip,letzte_ip,LAND (aufsteigend sortiert). Nur per CLI.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

[$self, $v4Csv, $v6Csv, $version, $out] = array_pad($argv, 5, null);
if ($out === null) {
  fwrite(STDERR, "Aufruf: php $self <ipv4.csv> <ipv6.csv> <Datenstand> <ausgabe.bin>\n");
  exit(1);
}

// Liest die Bereiche, schneidet IPv6 auf die oberen 64 Bit, füllt Lücken
// mit "--" und fasst benachbarte Bereiche desselben Landes zusammen.
function build_records(string $csv, int $keyLen): array {
  $fh = fopen($csv, 'rb');
  if ($fh === false) throw new RuntimeException("Kann $csv nicht lesen");
  $records = []; // [start(binary), cc]
  $nextFree = str_repeat("\0", $keyLen); // erster noch nicht abgedeckter Schlüssel
  $exhausted = false;
  while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if (count($row) < 3) continue;
    $a = inet_pton($row[0]); $b = inet_pton($row[1]);
    if ($a === false || $b === false) continue;
    $cc = strtoupper(trim($row[2]));
    if (!preg_match('/^[A-Z]{2}$/', $cc)) $cc = '--';
    $start = substr($a, 0, $keyLen); $end = substr($b, 0, $keyLen);
    if ($exhausted || strcmp($end, $nextFree) < 0) continue; // feiner als /64: schon abgedeckt
    if (strcmp($start, $nextFree) < 0) $start = $nextFree;
    if (strcmp($start, $nextFree) > 0) append_record($records, $nextFree, '--');
    append_record($records, $start, $cc);
    [$nextFree, $exhausted] = increment($end);
  }
  fclose($fh);
  if (!$exhausted) append_record($records, $nextFree, '--');
  return $records;
}

function append_record(array &$records, string $start, string $cc): void {
  $last = count($records) - 1;
  if ($last >= 0 && $records[$last][1] === $cc) return;
  $records[] = [$start, $cc];
}

// Binärer Schlüssel + 1; [neuer Schlüssel, Überlauf?]
function increment(string $key): array {
  for ($i = strlen($key) - 1; $i >= 0; $i--) {
    $byte = ord($key[$i]);
    if ($byte < 255) { $key[$i] = chr($byte + 1); return [$key, false]; }
    $key[$i] = "\0";
  }
  return [$key, true];
}

$v4 = build_records($v4Csv, 4);
$v6 = build_records($v6Csv, 8);

$data = "RJGEO1\0\0" . pack('N', count($v4)) . pack('N', count($v6)) . str_pad(substr($version, 0, 16), 16, "\0");
foreach ($v4 as [$start, $cc]) $data .= $start . $cc;
foreach ($v6 as [$start, $cc]) $data .= $start . $cc;
if (!is_dir(dirname($out))) mkdir(dirname($out), 0775, true);
file_put_contents($out, $data);
printf("%s: %d IPv4- und %d IPv6-Bereiche, %.1f MB\n", $out, count($v4), count($v6), strlen($data) / 1048576);
