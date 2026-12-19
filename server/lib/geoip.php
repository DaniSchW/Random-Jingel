<?php
/* IP-Adresse -> Land (ISO-3166-Alpha-2), komplett lokal: keine Anfrage an
 * einen Dritten, die IP verlässt den Server nicht. Gespeichert wird beim
 * Login nur das Ergebnis (users.last_login_country), nie die IP selbst.
 *
 * Daten: "IP to Country Lite" von DB-IP.com (CC BY 4.0, Namensnennung mit
 * Link zu https://db-ip.com ist Pflicht - steht in der Verwaltung neben dem
 * Land und in der Datenschutzerklärung). Erzeugt mit
 * scripts/build-ip-country.php als server/data/ip-country.bin:
 *
 *   Header (32 Byte): "RJGEO1\0\0" | uint32 BE Anzahl IPv4 | uint32 BE Anzahl
 *                     IPv6 | 16 Byte Datenstand (ASCII, mit \0 aufgefüllt)
 *   IPv4-Einträge:    4 Byte Bereichsanfang (BE) + 2 Byte Land
 *   IPv6-Einträge:    8 Byte Bereichsanfang (obere 64 Bit) + 2 Byte Land
 *
 * Die Einträge sind aufsteigend sortiert und lückenlos ("--" = kein Land,
 * z.B. private Netze); gesucht wird binär direkt in der Datei (~20
 * fseek/fread), es wird also nie die ganze Datei in den Speicher geladen.
 */

const RJ_GEOIP_MAGIC = "RJGEO1\0\0";
const RJ_GEOIP_HEADER = 32;

function rj_geoip_default_file(): string {
  return __DIR__ . '/../data/ip-country.bin';
}

// Liefert z.B. "DE" oder null (unbekannt, privat/reserviert, Datei fehlt).
function rj_ip_country(string $ip, ?string $file = null): ?string {
  $packed = @inet_pton(trim($ip));
  if ($packed === false) return null;
  // IPv4-mapped IPv6 (::ffff:1.2.3.4) wie IPv4 behandeln.
  if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
    $packed = substr($packed, 12);
  }

  $fh = @fopen($file ?? rj_geoip_default_file(), 'rb');
  if ($fh === false) return null;
  try {
    $header = fread($fh, RJ_GEOIP_HEADER);
    if ($header === false || strlen($header) !== RJ_GEOIP_HEADER || substr($header, 0, 8) !== RJ_GEOIP_MAGIC) return null;
    $v4Count = unpack('N', substr($header, 8, 4))[1];
    $v6Count = unpack('N', substr($header, 12, 4))[1];

    if (strlen($packed) === 4) {
      $key = $packed; $keyLen = 4; $count = $v4Count; $offset = RJ_GEOIP_HEADER;
    } else {
      $key = substr($packed, 0, 8); $keyLen = 8; $count = $v6Count; $offset = RJ_GEOIP_HEADER + $v4Count * 6;
    }
    $recLen = $keyLen + 2;

    // Größter Bereichsanfang <= $key.
    $lo = 0; $hi = $count - 1; $found = -1;
    while ($lo <= $hi) {
      $mid = intdiv($lo + $hi, 2);
      fseek($fh, $offset + $mid * $recLen);
      $start = fread($fh, $keyLen);
      if ($start === false || strlen($start) !== $keyLen) return null;
      if (strcmp($start, $key) <= 0) { $found = $mid; $lo = $mid + 1; } else { $hi = $mid - 1; }
    }
    if ($found < 0) return null;
    fseek($fh, $offset + $found * $recLen + $keyLen);
    $cc = fread($fh, 2);
    return ($cc !== false && preg_match('/^[A-Z]{2}$/', $cc)) ? $cc : null;
  } finally {
    fclose($fh);
  }
}

// Datenstand der Datei (z.B. "dbip 2026-06"), für die Anzeige.
function rj_geoip_data_version(?string $file = null): ?string {
  $fh = @fopen($file ?? rj_geoip_default_file(), 'rb');
  if ($fh === false) return null;
  $header = fread($fh, RJ_GEOIP_HEADER);
  fclose($fh);
  if ($header === false || strlen($header) !== RJ_GEOIP_HEADER || substr($header, 0, 8) !== RJ_GEOIP_MAGIC) return null;
  return rtrim(substr($header, 16, 16), "\0");
}
