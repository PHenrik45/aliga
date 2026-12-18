<?php
// Menuen øverst til højre som JSON: hvem der er logget ind og links fra adgang_projekter().
// Selve siden er offentlig; kun menuen kræver det fælles adgangssystem (public_html/Web/admin).
// adgang_kraev() sender ikke-tilmeldte enheder til tilmeldingen (303) og giver 403 uden adgang.
// JavaScript henter med redirect:'manual' og skjuler blot menuen i de tilfælde.
require dirname(__DIR__, 2) . '/Web/admin/adgang.php';
$bruger = adgang_kraev();

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');

// Links vises præcis som adgang_projekter() leverer dem: projekterne, så 'admin' (kun admin) og til sidst 'enhed'.
$links = [];
foreach (adgang_projekter() as $p) {
    $links[] = [
        'type'        => (string)($p['type'] ?? 'projekt'),
        'titel'       => (string)($p['titel'] ?? ''),
        'beskrivelse' => (string)($p['beskrivelse'] ?? ''),
        'url'         => (string)($p['url'] ?? ''),
        'aktiv'       => !empty($p['aktiv']),
    ];
}
echo json_encode([
    'navn'  => (string)($bruger['navn'] ?? ''),
    'email' => (string)($bruger['email'] ?? ''),
    'enhed' => (string)($bruger['enhed'] ?? ''),
    'admin' => !empty($bruger['admin']),
    'links' => $links,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
