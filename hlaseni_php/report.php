<?php
// POST /api/report.php: uloží hlášení z mapy (stejné vstupy a odpovědi jako hlaseni/worker.js)
declare(strict_types=1);
require __DIR__ . '/lib.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') jout(['ok' => false, 'err' => 'method'], 405);
$raw = file_get_contents('php://input', false, null, 0, 8192);
$d = json_decode((string)$raw, true);
if (!is_array($d)) jout(['ok' => false, 'err' => 'bad json'], 400);
$target = mb_substr((string)($d['target'] ?? ''), 0, 80);
$note = trim(mb_substr((string)($d['note'] ?? ''), 0, 500));
if (!preg_match('/^(b:[0-9a-f-]{36}|c-?\d+_-?\d+:\d+|pt:-?[\d.]+,-?[\d.]+)$/', $target)) jout(['ok' => false, 'err' => 'bad input', 'msg' => 'Hlášení nejde přiřadit k místu na mapě.'], 400);
if (mb_strlen($note) < 3) jout(['ok' => false, 'err' => 'short', 'msg' => 'Napište prosím, co tu nesedí (aspoň pár slov).'], 400);
$cfg = config(); $salt = $cfg['salt'] ?? 'izo';
$ip = ip_key($_SERVER['REMOTE_ADDR'] ?? 'local');
$who = sha($ip . '|' . gmdate('Y-m-d') . '|' . $salt);
$dev = sha($ip . '|dev|' . $salt);
$now = time();
$res = with_reports(function (&$rows) use ($target, $note, $d, $who, $dev, $now) {
    foreach ($rows as &$r) if (!empty($r['dev']) && $r['t'] <= $now - 3600) $r['dev'] = null;   // otisk jen na hodinu (limit)
    unset($r);
    foreach ($rows as $r) if ($r['target'] === $target && $r['who'] === $who) return 'dup';
    $n = 0; foreach ($rows as $r) if (($r['dev'] ?? null) === $dev && $r['t'] > $now - 3600) $n++;
    if ($n >= 3) return 'limit';
    if (count($rows) >= MAX_REPORTS) return 'full';
    $rows[] = ['id' => (end($rows)['id'] ?? 0) + 1, 't' => $now, 'created' => gmdate('Y-m-d H:i:s', $now), 'target' => $target,
        'title' => mb_substr((string)($d['title'] ?? ''), 0, 120), 'note' => $note,
        'lon' => isset($d['lon']) ? (float)$d['lon'] : null, 'lat' => isset($d['lat']) ? (float)$d['lat'] : null,
        'who' => $who, 'dev' => $dev, 'status' => 'nove'];
    return 'ok';
});
match ($res) {
    'dup' => jout(['ok' => false, 'err' => 'dup', 'msg' => 'Tohle místo jste dnes už nahlásili, děkuji.'], 409),
    'limit' => jout(['ok' => false, 'err' => 'limit', 'msg' => 'Z tohoto zařízení přišla za poslední hodinu už 3 hlášení. Zkuste to prosím později.'], 429),
    'full' => jout(['ok' => false, 'err' => 'full', 'msg' => 'Hlášení teď nejde přijmout. Zkuste to prosím později.'], 503),
    default => jout(['ok' => true]),
};
