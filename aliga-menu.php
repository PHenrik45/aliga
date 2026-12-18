<?php
// Projektmenu som JSON til ikonet øverst til højre på siden.
// Selve siden er offentlig; kun menuen kræver det fælles adgangssystem (public_html/Web/admin).
// adgang_kraev() sender ikke-tilmeldte enheder til tilmeldingen (303) og giver 403 uden adgang.
// JavaScript henter med redirect:'manual' og skjuler blot menuen i de tilfælde.
require dirname(__DIR__, 2) . '/Web/admin/adgang.php';
$bruger = adgang_kraev();

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');

$projekter = [];
foreach (adgang_projekter() as $p) {
    $projekter[] = [
        'titel' => (string)($p['titel'] ?? ''),
        'url'   => (string)($p['url'] ?? ''),
        'aktiv' => !empty($p['aktiv']),
    ];
}
echo json_encode([
    'navn'      => (string)($bruger['navn'] ?? ''),
    'projekter' => $projekter,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
