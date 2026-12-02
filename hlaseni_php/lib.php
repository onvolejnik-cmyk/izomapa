<?php
// Hlášení nepřesností v PHP (alternativa k hlaseni/worker.js pro běžný webhosting s PHP 8+).
// Data jsou v data/reports.php (první řádek je exit, takže se obsah nikdy nezobrazí), nepotřebuje databázi.
declare(strict_types=1);
const DATA_DIR = __DIR__ . '/data';
const REPORTS = DATA_DIR . '/reports.php';
const CONFIG = DATA_DIR . '/config.php';
const MAX_REPORTS = 20000;

function init_data(): void {
    if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0775, true);
    $wc = DATA_DIR . '/web.config';
    if (!file_exists($wc)) file_put_contents($wc, '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><security><requestFiltering><fileExtensions allowUnlisted="false"><add fileExtension=".php" allowed="false" /></fileExtensions></requestFiltering></security></system.webServer></configuration>');
    if (!file_exists(DATA_DIR . '/.htaccess')) file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");
}
function jout(array $d, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE); exit;
}
function config(): ?array { return file_exists(CONFIG) ? (include CONFIG) : null; }
function save_config(array $c): void {
    init_data();
    file_put_contents(CONFIG, "<?php\nreturn " . var_export($c, true) . ";\n", LOCK_EX);
}
/** přečte všechna hlášení, zavolá $fn(&$rows) a výsledek uloží (vše pod zámkem) */
function with_reports(callable $fn): mixed {
    init_data();
    $lock = fopen(DATA_DIR . '/lock', 'c'); flock($lock, LOCK_EX);
    $rows = [];
    if (file_exists(REPORTS)) {
        $txt = file_get_contents(REPORTS);
        $txt = substr($txt, strpos($txt, "\n") + 1);
        $rows = json_decode($txt, true) ?: [];
    }
    $res = $fn($rows);
    file_put_contents(REPORTS, "<?php exit; ?>\n" . json_encode($rows, JSON_UNESCAPED_UNICODE), LOCK_EX);
    flock($lock, LOCK_UN); fclose($lock);
    return $res;
}
function ip_key(string $ip): string {
    if (!str_contains($ip, ':') || str_contains($ip, '.')) return $ip;       // IPv4 i ::ffff:1.2.3.4
    $b = @inet_pton($ip); if ($b === false) return $ip;
    return bin2hex(substr($b, 0, 8)) . '::/64';                              // IPv6 jako celá /64
}
function sha(string $s): string { return substr(hash('sha256', $s), 0, 24); }

/** počítadlo návštěv: data/visits.php, jen součty po dnech (otisk návštěvníka se drží jen do konce dne) */
function with_visits(callable $fn): mixed {
    init_data();
    $f = DATA_DIR . '/visits.php';
    $lock = fopen(DATA_DIR . '/lock', 'c'); flock($lock, LOCK_EX);
    $d = ['days' => [], 'seen' => ['day' => '', 'h' => []]];
    if (file_exists($f)) { $t = file_get_contents($f); $d = json_decode(substr($t, strpos($t, "\n") + 1), true) ?: $d; }
    $res = $fn($d);
    file_put_contents($f, "<?php exit; ?>\n" . json_encode($d, JSON_UNESCAPED_UNICODE), LOCK_EX);
    flock($lock, LOCK_UN); fclose($lock);
    return $res;
}
