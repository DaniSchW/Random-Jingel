<?php
/* Verwaltung > Nutzer: every account with role, signup date, non-deleted
 * category/jingle counts, and how much upload storage they use (summed
 * directly off server/uploads/<user_id>/ - jingles don't store a file
 * size column, and re-deriving it from disk here keeps that true even for
 * files uploaded before this endpoint existed).
 */
require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/response.php';
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/billing.php';
require_once __DIR__ . '/../../lib/admin_users.php';

rj_require_method('GET');
rj_require_admin();

$db = rj_db();
$stmt = $db->query(
  "SELECT u.id AS user_id, u.email, u.role, u.created_at,
          u.subscription_status, u.subscription_current_period_end, u.manual_ad_free_until,
          u.adfree_paid_until, u.adfree_cancelled_at,
          u.last_login_at, u.last_login_country,
          COUNT(DISTINCT c.id) AS category_count,
          COUNT(DISTINCT j.id) AS jingle_count
   FROM users u
   LEFT JOIN categories c ON c.user_id = u.id AND c.deleted = 0
   LEFT JOIN jingles j ON j.user_id = u.id AND j.deleted = 0
   GROUP BY u.id, u.email, u.role, u.created_at,
            u.subscription_status, u.subscription_current_period_end, u.manual_ad_free_until,
            u.adfree_paid_until, u.adfree_cancelled_at,
            u.last_login_at, u.last_login_country
   ORDER BY u.created_at DESC"
);

$uploadsRoot = __DIR__ . '/../../uploads';
$rows = array_map(function (array $row) use ($uploadsRoot): array {
  return [
    'user_id' => $row['user_id'],
    'email' => $row['email'],
    'role' => $row['role'],
    'created_at' => rj_datetime_to_iso($row['created_at']),
    'category_count' => (int) $row['category_count'],
    'jingle_count' => (int) $row['jingle_count'],
    'storage_bytes' => rj_admin_dir_size($uploadsRoot . '/' . $row['user_id']),
    'ad_free' => rj_user_ad_free($row),
    'subscription_status' => $row['subscription_status'],
    'subscription_current_period_end' => rj_datetime_to_iso($row['subscription_current_period_end'] ?? null),
    'manual_ad_free_until' => rj_datetime_to_iso($row['manual_ad_free_until'] ?? null),
    'adfree_paid_until' => rj_datetime_to_iso($row['adfree_paid_until'] ?? null),
    'adfree_cancelled' => $row['adfree_cancelled_at'] !== null,
    'last_login_at' => rj_datetime_to_iso($row['last_login_at'] ?? null),
    'last_login_country' => $row['last_login_country'] ?? null,
  ];
}, $stmt->fetchAll());

rj_json_response($rows);
