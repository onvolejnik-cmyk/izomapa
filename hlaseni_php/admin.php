<?php
// Administrace hlášení: /api/admin.php. První návštěva (bez data/config.php) nabídne nastavení hesla.
declare(strict_types=1);
require __DIR__ . '/lib.php';
init_data();
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_name('hlaseni_admin');
session_save_path(DATA_DIR); // vlastní složka, na sdíleném hostingu bývá výchozí nezapisovatelná
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
$cfg = config();
$a = $_GET['a'] ?? '';
$page = fn(string $body) => print('<!doctype html><html lang="cs"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Administrace hlášení</title><body style="font:16px system-ui;background:#1b2333;color:#e9e6dc;max-width:420px;margin:60px auto;padding:0 16px">' . $body . '</body></html>');
$input = 'style="display:block;width:100%;box-sizing:border-box;margin:6px 0 14px;padding:8px;font:inherit"';
$btn = 'style="padding:8px 16px;font:inherit;cursor:pointer"';

if (!$cfg) {                                           // první spuštění: nastavení hesla
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $p = (string)($_POST['p1'] ?? '');
        if (strlen($p) >= 10 && hash_equals($p, (string)($_POST['p2'] ?? ''))) {
            save_config(['hash' => password_hash($p, PASSWORD_DEFAULT), 'salt' => bin2hex(random_bytes(16))]);
            header('Location: admin.php'); exit;
        }
        $err = '<p style="color:#e27a5c">Hesla se neshodují nebo jsou kratší než 10 znaků.</p>';
    }
    $page('<h1>Nastavení hesla</h1><p>Zvolte heslo do administrace hlášení (aspoň 10 znaků).</p>' . ($err ?? '') . '<form method="post"><label>Heslo<input type="password" name="p1" ' . $input . '></label><label>Heslo znovu<input type="password" name="p2" ' . $input . '></label><button ' . $btn . '>Uložit</button></form>');
    exit;
}
if ($a === 'logout') { session_destroy(); header('Location: admin.php'); exit; }
if (empty($_SESSION['ok'])) {                           // přihlášení
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === '') {
        if (password_verify((string)($_POST['p'] ?? ''), $cfg['hash'])) { session_regenerate_id(true); $_SESSION['ok'] = 1; header('Location: admin.php'); exit; }
        sleep(2); $err = '<p style="color:#e27a5c">Špatné heslo.</p>';
    }
    if ($a !== '') jout(['err' => 'auth'], 401);
    $page('<h1>Administrace hlášení</h1>' . ($err ?? '') . '<form method="post"><label>Heslo<input type="password" name="p" autofocus ' . $input . '></label><button ' . $btn . '>Přihlásit</button></form>');
    exit;
}
if ($a === 'list') {
    $min = max(1, (int)($_GET['min'] ?? 1)); $st = (string)($_GET['status'] ?? 'nove');
    $rows = with_reports(function (&$r) { return $r; });
    $g = [];
    foreach ($rows as $r) {
        if ($r['status'] !== $st) continue;
        $k = $r['target'];
        $g[$k] ??= ['target' => $k, 'title' => '', 'n' => 0, 'last' => '', 'lon' => 0, 'lat' => 0, 'note' => '', 'c' => 0];
        $x = &$g[$k]; $x['n']++;
        if ($r['title'] !== '') $x['title'] = $r['title'];
        if ($r['created'] >= $x['last']) { $x['last'] = $r['created']; $x['note'] = $r['note']; }
        if ($r['lat'] !== null) { $x['lon'] += $r['lon']; $x['lat'] += $r['lat']; $x['c']++; }
        unset($x);
    }
    $g = array_values(array_filter($g, fn($x) => $x['n'] >= $min));
    foreach ($g as &$x) { $x['lon'] = $x['c'] ? $x['lon'] / $x['c'] : null; $x['lat'] = $x['c'] ? $x['lat'] / $x['c'] : null; unset($x['c']); }
    unset($x);
    usort($g, fn($p, $q) => [$q['n'], $q['last']] <=> [$p['n'], $p['last']]);
    jout(['groups' => array_slice($g, 0, 500)]);
}
if ($a === 'detail') {
    $t = (string)($_GET['target'] ?? '');
    $rows = with_reports(function (&$r) { return $r; });
    $items = array_values(array_filter($rows, fn($r) => $r['target'] === $t));
    usort($items, fn($p, $q) => strcmp($q['created'], $p['created']));
    jout(['items' => array_map(fn($r) => ['id' => $r['id'], 'created' => $r['created'], 'kind' => 'text', 'note' => $r['note'], 'status' => $r['status']], $items)]);
}
if ($a === 'status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';                 // ochrana proti CSRF: Origin musí být tento web
    if ($o !== '' && parse_url($o, PHP_URL_HOST) !== ($_SERVER['HTTP_HOST'] ?? '') && $o !== (($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? ''))) jout(['ok' => false, 'err' => 'origin'], 403);
    $d = json_decode((string)file_get_contents('php://input', false, null, 0, 4096), true);
    if (!in_array($d['status'] ?? '', ['nove', 'vyreseno', 'zamitnuto'], true)) jout(['ok' => false], 400);
    with_reports(function (&$rows) use ($d) { foreach ($rows as &$r) if ($r['target'] === (string)($d['target'] ?? '')) $r['status'] = $d['status']; });
    jout(['ok' => true]);
}
if ($a === 'stats') {                                  // statistika návštěv
    $d = with_visits(function (&$d) { return $d; });
    $days = $d['days']; krsort($days);
    $sum = fn(int $n, string $k) => array_sum(array_map(fn($x) => $x[$k], array_slice($days, 0, $n)));
    $ref = [];
    foreach (array_slice($days, 0, 30) as $x) foreach ($x['r'] as $h => $n) $ref[$h] = ($ref[$h] ?? 0) + $n;
    arsort($ref);
    $e = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES);
    $o = '<!doctype html><html lang="cs"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Statistika návštěv</title><style>body{font:15px system-ui;background:#1b2333;color:#e9e6dc;max-width:760px;margin:0 auto;padding:16px}a{color:#f2c66d}table{border-collapse:collapse;width:100%}td,th{text-align:left;padding:6px;border-bottom:1px solid #3a4660}</style><body><p><a href="admin.php">Hlášení</a> | <a href="../#heat=30">Heatmapa za 30 dní</a> | <a href="admin.php?a=logout">Odhlásit</a></p><h1>Statistika návštěv</h1><p>Počítají se jen návštěvy z prohlížečů, roboty program vynechává. Unikátní znamená jeden návštěvník za den, zjištěný z nevratného otisku, který se po půlnoci maže.</p><table><tr><th>Období</th><th>Návštěvy</th><th>Unikátní</th><th>Mobil</th><th>Počítač</th></tr>';
    foreach ([['Dnes', 1], ['Posledních 7 dní', 7], ['Posledních 30 dní', 30], ['Celkem', 400]] as [$l, $n])
        $o .= '<tr><td>' . $l . '</td><td>' . $sum($n, 'v') . '</td><td>' . $sum($n, 'u') . '</td><td>' . $sum($n, 'm') . '</td><td>' . $sum($n, 'p') . '</td></tr>';
    $o .= '</table><h2>Podle dní</h2><table><tr><th>Den</th><th>Návštěvy</th><th>Unikátní</th></tr>';
    foreach (array_slice($days, 0, 30, true) as $dd => $x) $o .= '<tr><td>' . $e($dd) . '</td><td>' . $x['v'] . '</td><td>' . $x['u'] . '</td></tr>';
    $o .= '</table><h2>Odkud lidé přišli (30 dní)</h2><table>';
    foreach (array_slice($ref, 0, 15, true) as $h => $n) $o .= '<tr><td>' . $e($h) . '</td><td>' . $n . '</td></tr>';
    if (!$ref) $o .= '<tr><td>zatím nic, nebo přímý vstup</td></tr>';
    echo $o . '</table><p>Dny jsou podle času UTC.</p></body></html>'; exit;
}
// přihlášený uživatel: stránka s přehledem
header('Content-Type: text/html; charset=utf-8');
echo str_replace('<main>', '<main><div style="text-align:right"><a href="admin.php?a=stats">Statistika návštěv</a> | <a href="../#heat=30">Heatmapa</a> | <a href="admin.php?a=logout">Odhlásit</a></div>', file_get_contents(__DIR__ . '/admin_ui.html'));
