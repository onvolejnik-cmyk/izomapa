<?php
// POST /api/visit.php: anonymní počítadlo návštěv (bez cookies, ukládá se jen součet za den)
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
$ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|headless|curl|wget|python|monitor|facebookexternalhit/i', $ua)) { http_response_code(204); exit; }
$cfg = config(); $salt = $cfg['salt'] ?? 'izo';
$day = gmdate('Y-m-d');
$h = sha(ip_key($_SERVER['REMOTE_ADDR'] ?? 'local') . '|' . $ua . '|' . $day . '|' . $salt);
$mobile = (bool)preg_match('/mobile|android|iphone|ipad/i', $ua);
$ref = strtolower(trim(mb_substr((string)file_get_contents('php://input', false, null, 0, 300), 0, 100)));
$host = $ref !== '' ? (string)parse_url(str_contains($ref, '://') ? $ref : "https://$ref", PHP_URL_HOST) : '';
$host = preg_replace('/^www\./', '', $host);
$own = preg_replace('/^www\./', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
if (!preg_match('/^[a-z0-9.-]{1,80}$/', $host) || $host === $own) $host = '';
with_visits(function (&$d) use ($day, $h, $mobile, $host) {
    if (($d['seen']['day'] ?? '') !== $day) $d['seen'] = ['day' => $day, 'h' => []];
    $x = &$d['days'][$day]; $x ??= ['v' => 0, 'u' => 0, 'm' => 0, 'p' => 0, 'r' => []];
    $x['v']++;
    if (!in_array($h, $d['seen']['h'], true)) {
        if (count($d['seen']['h']) < 50000) $d['seen']['h'][] = $h;
        $x['u']++; $mobile ? $x['m']++ : $x['p']++;
        if ($host !== '' && (isset($x['r'][$host]) || count($x['r']) < 40)) $x['r'][$host] = ($x['r'][$host] ?? 0) + 1;
    }
    krsort($d['days']); $d['days'] = array_slice($d['days'], 0, 400, true);
});
http_response_code(204);
