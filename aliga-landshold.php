<?php
// Supplerende landsholdsdata for spillere, som Wikipedia mangler (fx uden engelsk artikel).
// Disse oplysninger vinder over de automatisk hentede.
//   navn:     spillerens navn (matches mod truppen; små stavemåder og mellemnavne er ok)
//   land:     landsholdet på dansk, fx 'Island' eller 'Danmark U19' for et ungdomslandshold
//   kampe/mål: antal, eller null hvis ukendt
//   periode:  fx '2025–' for en aktiv landsholdsspiller, '2019–2023' for en tidligere
//   født:     valgfri fødselsdato 'ÅÅÅÅ-MM-DD', bruges hvis A-Ligaen og Wikipedia mangler den
return [
    ['navn'=>'Emelía Óskarsdóttir', 'land'=>'Island', 'kampe'=>null, 'mål'=>null, 'periode'=>'', 'født'=>'2006-03-05'],
];
