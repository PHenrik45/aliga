<?php
// Kun til include: direkte kald giver 404.
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }
// Supplerende landsholdsdata for spillere, som ingen Wikipedia-udgave har (engelsk, dansk, islandsk, norsk, svensk, hollandsk).
// Disse oplysninger vinder over de automatisk hentede.
//   navn:     spillerens navn (matches mod truppen; små stavemåder og mellemnavne er ok)
//   land:     landsholdet på dansk, fx 'Island' eller 'Danmark U19' for et ungdomslandshold
//   kampe/mål: antal, eller null hvis ukendt
//   periode:  fx '2025–' for en aktiv landsholdsspiller, '2019–2023' for en tidligere
//   født:     valgfri fødselsdato 'ÅÅÅÅ-MM-DD', bruges hvis A-Ligaen og Wikipedia mangler den
return [
    // Eksempel: ['navn'=>'Fornavn Efternavn', 'land'=>'Island', 'kampe'=>3, 'mål'=>0, 'periode'=>'2025–', 'født'=>'2006-03-05'],
];
