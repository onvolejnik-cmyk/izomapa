<?php
// Anonymní souhrnná statistika ("statistika": true, "stat_api": "api/stat.php" v mesto.json): PHP obdoba functions/api/stat.js.
// POST: součty jedné návštěvy (bez ID, bez IP) se přičtou k dennímu souhrnu v data/stat.php.
// GET ?dni=30: součty za období, jen pro přihlášeného správce (stejné heslo a přihlášení jako admin.php).
declare(strict_types=1);
require __DIR__ . '/lib.php';
const STAT = DATA_DIR . '/stat.php';
const MAX_DEN = 20000;
$VOLNY = '/^[^\x{0000}-\x{001f}]{1,80}$/u'; $ZAR = '/^(mobil|počítač)$/u'; $MRIZ = '/^-?\d{1,5}_-?\d{1,5}$/';
$TYPY = [
  'a' => [30, $VOLNY, 1, 3600], 'b' => [30, $VOLNY, 1, 3600], 's' => [30, $VOLNY, 1, 3600], 'r' => [30, '/^[a-z0-9.-]{1,80}$/', 1, 3600],
  'n' => [1, $ZAR, 1, 1], 'h' => [1, '/^(1?\d|2[0-3])$/', 1, 1], 'c' => [2, $ZAR, 1, 3600],
  'd' => [2, '/^(0–30 s|30 s–2 min|2–10 min|přes 10 min)$/u', -1, 1],
  'v' => [120, $MRIZ, 1, 3600], 'k' => [120, $MRIZ, 1, 3600],
];
function cisti($d, array $TYPY): ?array {
  if (!is_array($d) || array_is_list($d)) return null;
  $out = [];
  foreach ($d as $t => $o) {
    if (!isset($TYPY[$t]) || !is_array($o) || ($o && array_is_list($o))) return null;
    [$max, $tvar, $od, $do] = $TYPY[$t];
    if (count($o) > $max) return null;
    foreach ($o as $k => $n) if (!preg_match($tvar, (string)$k) || !is_int($n) || $n < $od || $n > $do || $n === 0) return null;
    $out[$t] = $o;
  }
  return $out ?: null;
}
function with_stat(callable $fn): mixed {
  init_data();
  $lock = fopen(DATA_DIR . '/lock_stat', 'c'); flock($lock, LOCK_EX);
  $d = [];
  if (file_exists(STAT)) { $t = file_get_contents(STAT); $d = json_decode(substr($t, strpos($t, "\n") + 1), true) ?: []; }
  [$res, $zmena] = $fn($d);
  if ($zmena) file_put_contents(STAT, "<?php exit; ?>\n" . json_encode($d, JSON_UNESCAPED_UNICODE), LOCK_EX);
  flock($lock, LOCK_UN); fclose($lock);
  return $res;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $o = $_SERVER['HTTP_ORIGIN'] ?? '';
  $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
  $oh = strtolower((string)parse_url($o, PHP_URL_HOST)) . (parse_url($o, PHP_URL_PORT) ? ':' . parse_url($o, PHP_URL_PORT) : '');
  if ($o !== '' && $oh !== $host) jout(['ok' => false], 403);
  $txt = (string)file_get_contents('php://input', false, null, 0, 16001);
  if (strlen($txt) > 16000) jout(['ok' => false], 413);
  $d = cisti(json_decode($txt, true), $TYPY);
  if (!$d) jout(['ok' => false], 400);
  $den = gmdate('Y-m-d');
  $ok = with_stat(function (&$S) use ($den, $d) {
    $x = &$S[$den]; $x ??= ['pocet' => 0, 'sum' => []];
    if ($x['pocet'] >= MAX_DEN) return [false, false];
    $x['pocet']++;
    foreach ($d as $t => $o) foreach ($o as $k => $n) {
      $x['sum'][$t][$k] = ($x['sum'][$t][$k] ?? 0) + $n;
      if ($x['sum'][$t][$k] === 0) unset($x['sum'][$t][$k]);
    }
    krsort($S); $S = array_slice($S, 0, 800, true);
    return [true, true];
  });
  jout(['ok' => $ok], $ok ? 200 : 429);
}
// čtení: správce přihlášený v admin.php (stejná session), nebo heslo přes HTTP Basic
$cfg = config();
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_name('hlaseni_admin'); session_save_path(DATA_DIR);
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
$ok = !empty($_SESSION['ok']);
if (!$ok && $cfg && isset($_SERVER['PHP_AUTH_PW'])) $ok = password_verify((string)$_SERVER['PHP_AUTH_PW'], $cfg['hash']);
if (!$ok) { header('WWW-Authenticate: Basic realm="izomapa admin", charset="UTF-8"'); jout(['ok' => false, 'err' => 'Přihlaste se nejdřív v api/admin.php'], 401); }
$dni = min(3650, max(0, (int)($_GET['dni'] ?? 0)));
$od = $dni ? gmdate('Y-m-d', time() - $dni * 86400) : '0000';
$res = with_stat(function (&$S) use ($od) {
  $sum = []; $navstev = 0;
  foreach ($S as $den => $x) {
    if ($den < $od) continue;
    foreach ($x['sum'] as $t => $o) foreach ($o as $k => $n) $sum[$t][$k] = ($sum[$t][$k] ?? 0) + $n;
  }
  foreach (($sum['n'] ?? []) as $n) $navstev += $n;
  return [['navstev' => $navstev, 'sum' => (object)array_map(fn($o) => (object)$o, $sum)], false];
});
jout($res);
