<?php
function aligaFetchDirect($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>true, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>30, CURLOPT_USERAGENT=>'Mozilla/5.0', CURLOPT_HTTPHEADER=>['Cache-Control: no-cache','Pragma: no-cache']]);
    $html = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ($html !== false && $status == 200) ? $html : false;
}
function aligaFetchUefaDirect($url) {
    $ch=curl_init($url);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>true,
        CURLOPT_CONNECTTIMEOUT=>12,
        CURLOPT_TIMEOUT=>35,
        CURLOPT_USERAGENT=>'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124 Safari/537.36',
        CURLOPT_HTTPHEADER=>[
            'Accept: application/json, text/plain, */*',
            'Origin: https://www.uefa.com',
            'Referer: https://www.uefa.com/'
        ]
    ]);
    $body=curl_exec($ch);
    $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($body!==false && $http>=200 && $http<300) ? $body : false;
}

// ---------------------------------------------------------------------------
// Fil-cache for eksterne kilder. Hver URL gemmes i cache/ med en levetid pr. kilde.
// Fejler en hentning, bruges den seneste gemte kopi (op til 7 dage) og siden viser en note.
// ?refresh=1 tvinger en frisk hentning: for godkendte IP'er altid, for andre kun når
// kopien er ældre end ALIGA_CACHE_MIN_FORCE sekunder, så kilderne ikke kan overbelastes.
// ---------------------------------------------------------------------------
const ALIGA_CACHE_STALE_MAX=604800;   // 7 dage
const ALIGA_CACHE_MIN_FORCE=60;       // sekunder
$GLOBALS['aligaCacheForce']=false;    // false | 'user' | 'admin' – sættes efter IP-tjek
$GLOBALS['aligaCacheTimes']=[];       // kildenøgle => ['time'=>ældste anvendte data, 'stale'=>bool]
function aligaCacheTtl($url) {
    $host=strtolower((string)parse_url($url,PHP_URL_HOST));
    if(strpos($host,'bold.dk')!==false) return 60;
    if(strpos($host,'a-liga.dk')!==false) { $path=(string)parse_url($url,PHP_URL_PATH);
        if(strpos($path,'/spiller/')!==false || strpos($path,'/klub/')!==false) return 86400; // trup og spillerprofiler: 1 døgn
        return strpos($path,'/kamp/')!==false?21600:600; } // kampsider: 6 timer
    if(strpos($host,'dbu.dk')!==false) return 1800;
    if(strpos($host,'hbkogewomen.dk')!==false) return 86400;            // klubbens egen side (trup og profiler): 1 døgn
    if(strpos($host,'wikipedia.org')!==false || strpos($host,'wikidata.org')!==false) return 604800; // Wikipedia (trupper og spillerartikler): 7 døgn
    if($host==='fsp-draw-service.uefa.com') return 21600;
    if($host==='comp.uefa.com') return 21600;          // ranglister og deltagende hold
    return 600;                                        // UEFA-kampe og -stilling m.m.
}
// Kildenøgle til visning af dataalder. UEFA er delt op, så ranglister (6 t) ikke
// får kampsiderne til at se forældede ud.
function aligaCacheKey($url) {
    $host=strtolower((string)parse_url($url,PHP_URL_HOST)); $path=(string)parse_url($url,PHP_URL_PATH);
    if(strpos($host,'bold.dk')!==false) return 'bold';
    if(strpos($host,'a-liga.dk')!==false) return strpos($path,'stilling')!==false?'aligaStandings':'aligaMatches';
    if(strpos($host,'dbu.dk')!==false) return 'dbu';
    if($host==='comp.uefa.com' && strpos($path,'coefficients')!==false) return 'uefaRank';
    if($host==='comp.uefa.com' || $host==='fsp-draw-service.uefa.com') return 'uefaTeams';
    if(strpos($host,'uefa.com')!==false) return 'uefaMatches';
    return $host;
}
// Husk, hvor gamle de anvendte data er (den ældste kopi pr. kilde tæller).
function aligaCacheRecord($url,$time,$stale=false) {
    $key=aligaCacheKey($url); $cur=$GLOBALS['aligaCacheTimes'][$key]??null;
    if($cur===null || $time<$cur['time']) $GLOBALS['aligaCacheTimes'][$key]=['time'=>$time,'stale'=>$stale||($cur['stale']??false)];
    elseif($stale) $GLOBALS['aligaCacheTimes'][$key]['stale']=true;
}
function aligaCacheDir() {
    static $dir=null; if($dir!==null) return $dir;
    $dir=__DIR__.'/cache';
    if(!is_dir($dir) && !@mkdir($dir,0755,true)) return $dir=false;
    if(!is_file($dir.'/.htaccess')) @file_put_contents($dir.'/.htaccess',"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    if(!is_file($dir.'/index.html')) @file_put_contents($dir.'/index.html','');
    if(!is_writable($dir)) return $dir=false;
    // Ryd lejlighedsvis gamle filer op (fx livescore for tidligere datoer).
    if(mt_rand(1,100)===1) foreach(array_merge((array)glob($dir.'/*.cache'),(array)glob($dir.'/*.lock')) as $old) if(is_file($old) && filemtime($old)<time()-3*ALIGA_CACHE_STALE_MAX) @unlink($old);
    return $dir;
}
function aligaCached($url,$fetcher) {
    $dir=aligaCacheDir();
    if($dir===false) { $body=$fetcher($url); if($body!==false) aligaCacheRecord($url,time()); return $body; } // ingen skriveadgang: hent direkte
    $file=$dir.'/'.sha1($url).'.cache';
    clearstatcache(true,$file);
    $mtime=is_file($file)?filemtime($file):0;
    $age=$mtime?time()-$mtime:PHP_INT_MAX;
    $force=$GLOBALS['aligaCacheForce'];
    $wantFresh=$age>=aligaCacheTtl($url) || $force==='admin' || ($force==='user' && $age>=ALIGA_CACHE_MIN_FORCE);
    if(!$wantFresh) { $body=@file_get_contents($file); if($body!==false) { aligaCacheRecord($url,$mtime); return $body; } }
    // Kun én anmodning henter ad gangen; de øvrige bruger den eksisterende kopi imens.
    $lock=@fopen($file.'.lock','c');
    if($lock && !flock($lock,LOCK_EX|LOCK_NB)) {
        fclose($lock);
        if($mtime) { $body=@file_get_contents($file); if($body!==false) { aligaCacheRecord($url,$mtime); return $body; } }
        $body=$fetcher($url); if($body!==false) aligaCacheRecord($url,time()); return $body;
    }
    $body=$fetcher($url);
    if($body!==false) {
        $tmp=$file.'.'.getmypid().'.tmp';
        if(@file_put_contents($tmp,$body)!==false) @rename($tmp,$file); else @unlink($tmp);
        aligaCacheRecord($url,time());
    } elseif($mtime && $age<max(ALIGA_CACHE_STALE_MAX,2*aligaCacheTtl($url))) {
        $body=@file_get_contents($file);
        if($body!==false) aligaCacheRecord($url,$mtime,true);
    }
    if($lock) { flock($lock,LOCK_UN); fclose($lock); }
    return $body;
}
function aligaFetch($url) { return aligaCached($url,'aligaFetchDirect'); }
// Hent mange sider parallelt ind i cachen (bruges til kampsiderne i statistikken).
// Kun sider, hvis kopi er udløbet, hentes; godkendte IP'er kan tvinge alle med Opdater.
function aligaPrefetch(array $urls,$concurrency=8) {
    $dir=aligaCacheDir(); if($dir===false||!function_exists('curl_multi_init')) return;
    $todo=[];
    foreach(array_unique($urls) as $url) {
        $file=$dir.'/'.sha1($url).'.cache'; clearstatcache(true,$file);
        $age=is_file($file)?time()-filemtime($file):PHP_INT_MAX;
        if($age>=aligaCacheTtl($url) || $GLOBALS['aligaCacheForce']==='admin') $todo[]=$url;
    }
    foreach(array_chunk($todo,$concurrency) as $chunk) {
        $mh=curl_multi_init(); $handles=[];
        foreach($chunk as $url) {
            $ch=curl_init($url);
            curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>25,CURLOPT_USERAGENT=>'Mozilla/5.0']);
            curl_multi_add_handle($mh,$ch); $handles[$url]=$ch;
        }
        do { $status=curl_multi_exec($mh,$running); if($running) curl_multi_select($mh,1.0); } while($running && $status===CURLM_OK);
        foreach($handles as $url=>$ch) {
            $body=curl_multi_getcontent($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE);
            if($body!==false && $body!=='' && $code==200) {
                $file=$dir.'/'.sha1($url).'.cache'; $tmp=$file.'.'.getmypid().'.tmp';
                if(@file_put_contents($tmp,$body)!==false) @rename($tmp,$file); else @unlink($tmp);
            }
            curl_multi_remove_handle($mh,$ch); curl_close($ch);
        }
        curl_multi_close($mh);
    }
}
function aligaFetchUefa($url) { return aligaCached($url,'aligaFetchUefaDirect'); }

function aligaDom($html) { libxml_use_internal_errors(true); $d=new DOMDocument(); $d->loadHTML('<?xml encoding="UTF-8">'.$html); return new DOMXPath($d); }
function aligaText($xp,$q,$ctx) { $n=$xp->query($q,$ctx); return $n->length ? trim($n->item(0)->textContent) : ''; }
function aligaClass($el,$name) { return preg_match('/(?:^|\s)'.preg_quote($name,'/').'(?:\s|$)/',$el->getAttribute('class'))===1; }
function aligaAbs($href) { return strpos($href,'http')===0 ? $href : 'https://www.a-liga.dk'.$href; }
function boldAbs($href) { return strpos($href,'http')===0 ? $href : 'https://bold.dk'.$href; }
function boldTeamName($team) { return isset($team['name']) ? (string)$team['name'] : ''; }

// Databasekonfiguration og administration af LivescoreIDs.
// Wikipedia (en) som supplerende kilde til trupperne: nummer, position, nationalitet, anfører og udlejede.
// Nøgle: A-Ligaens clubid. Tilføj en linje her, hvis et nyt hold rykker op.
function aligaWikiTitles() {
    return ['1066'=>'HB Køge (women)','1008'=>'FC Nordsjælland (women)','981'=>'Brøndby IF (women)','47'=>'Fortuna Hjørring',
            '431'=>'AGF Fodbold (women)','380'=>'FC Midtjylland (women)','567'=>'Kolding IF Women','3938'=>'Odense Boldklub Q',
            '1547'=>'F.C. Copenhagen (women)','423'=>'ASA Fodbold (women)'];
}
function aligaFetchWikiDirect($url) {
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_USERAGENT=>'aliga-results/1.0 (dansk kvindefodbold-oversigt)']);
    $body=curl_exec($ch); $status=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    return ($body!==false && $status==200 && strpos($body,'{{')!==false) ? $body : false;
}
function aligaWikiNat($code) {
    $m=['DEN'=>'Dansker','SWE'=>'Svensker','NOR'=>'Nordmand','ISL'=>'Islænding','FAR'=>'Færing','FRO'=>'Færing','FIN'=>'Finne','GER'=>'Tysker','NED'=>'Hollænder','BEL'=>'Belgier',
        'ENG'=>'Englænder','SCO'=>'Skotte','WAL'=>'Waliser','IRL'=>'Irer','NIR'=>'Nordirer','USA'=>'Amerikaner','CAN'=>'Canadier','MEX'=>'Mexicaner','JPN'=>'Japaner','KOR'=>'Sydkoreaner',
        'CHN'=>'Kineser','AUS'=>'Australier','NZL'=>'Newzealænder','BRA'=>'Brasilianer','ARG'=>'Argentiner','COL'=>'Colombianer','CHI'=>'Chilener','JAM'=>'Jamaicaner','ESP'=>'Spanier',
        'POR'=>'Portugiser','ITA'=>'Italiener','FRA'=>'Franskmand','SUI'=>'Schweizer','AUT'=>'Østriger','POL'=>'Polak','CZE'=>'Tjekke','SVK'=>'Slovak','HUN'=>'Ungarer','ROU'=>'Rumæner',
        'SRB'=>'Serber','SER'=>'Serber','CRO'=>'Kroat','SVN'=>'Slovener','ALB'=>'Albaner','GRE'=>'Græker','TUR'=>'Tyrker','UKR'=>'Ukrainer','EST'=>'Estlænder','LVA'=>'Lette','LTU'=>'Litauer',
        'ISR'=>'Israeler','CIV'=>'Ivorianer','NGA'=>'Nigerianer','GHA'=>'Ghaneser','RSA'=>'Sydafrikaner','SAF'=>'Sydafrikaner','EGY'=>'Egypter','UGA'=>'Ugander','KEN'=>'Kenyaner',
        'ZAM'=>'Zambier','MWI'=>'Malawier','CMR'=>'Camerounier','SEN'=>'Senegaleser','MAR'=>'Marokkaner','TUN'=>'Tunesier','PHI'=>'Filippiner','THA'=>'Thailænder','HAI'=>'Haitianer'];
    return $m[strtoupper($code)]??strtoupper($code);
}
function aligaNameTokens($name) {
    $n=mb_strtolower(trim((string)$name),'UTF-8');
    $n=strtr($n,['æ'=>'ae','ø'=>'oe','å'=>'aa','ß'=>'ss','ð'=>'d','þ'=>'th','ł'=>'l']);
    if(class_exists('Normalizer')) $n=preg_replace('/\p{Mn}/u','',Normalizer::normalize($n,Normalizer::FORM_D));
    else $n=strtr($n,['á'=>'a','à'=>'a','ä'=>'a','â'=>'a','é'=>'e','è'=>'e','ë'=>'e','í'=>'i','ï'=>'i','ó'=>'o','ö'=>'o','ô'=>'o','ú'=>'u','ü'=>'u','ý'=>'y','ñ'=>'n','ç'=>'c','š'=>'s','ž'=>'z','č'=>'c','ć'=>'c','ś'=>'s','ń'=>'n','ę'=>'e','ą'=>'a']);
    preg_match_all('/[a-z]+/',$n,$m); return $m[0];
}
// Spillere fra klubbens Wikipedia-side: [['number','name','nat','pos','loan','note']], plus datoen for seneste opdatering.
function aligaWikiSquad($clubId) {
    $titles=aligaWikiTitles(); if(!isset($titles[$clubId])) return null;
    $url='https://en.wikipedia.org/w/index.php?title='.rawurlencode(str_replace(' ','_',$titles[$clubId])).'&action=raw';
    $raw=aligaCached($url,'aligaFetchWikiDirect'); if($raw===false) return null;
    $players=[]; $heading=''; $seen=[];
    foreach(preg_split('/\R/',$raw) as $line) {
        if(preg_match('/^(=+)\s*(.*?)\s*\1\s*$/',$line,$h)) { $heading=$h[2]; continue; }
        if(!preg_match('/\{\{\s*fs player\s*\|(.*)\}\}/i',$line,$m)) continue;
        $article=preg_match('/\bname\s*=\s*\[\[([^|\]#]+)/u',$m[1],$am)?trim($am[1]):'';   // spillerens egen artikel
        $body=preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/u','$1',$m[1]);   // [[Mål|Tekst]] -> Tekst
        $body=preg_replace('/\{\{[^{}]*\}\}/u','',$body);
        $f=[]; foreach(explode('|',$body) as $part) if(strpos($part,'=')!==false) { [$k,$v]=explode('=',$part,2); $f[strtolower(trim($k))]=trim($v); }
        if(empty($f['name'])) continue;
        $other=$f['other']??''; $note='';
        if(preg_match('/^vice/i',$other)) $note='Viceanfører'; elseif(preg_match('/^captain/i',$other)) $note='Anfører';
        elseif(preg_match('/^on loan from (.+)/i',$other,$o)) $note='Lejet fra '.preg_replace('/\s*\((women|kvinder)\)/i','',$o[1]);
        elseif(preg_match('/^at (.+)/i',$other,$o)) $note='Udlejet til '.preg_replace('/\s*\((women|kvinder)\)/i','',$o[1]);
        $note=preg_replace('/\s+until\s+/i',' indtil ',$note);
        $key=implode(' ',aligaNameTokens($f['name'])); if(isset($seen[$key])) continue; $seen[$key]=true; // samme spiller to gange
        $players[]=['number'=>preg_replace('/\D/','',$f['no']??''),'name'=>$f['name'],'nat'=>$f['nat']??'','pos'=>strtoupper($f['pos']??''),'loan'=>stripos($heading,'loan')!==false,'note'=>$note,'article'=>$article];
    }
    $months=['January'=>'januar','February'=>'februar','March'=>'marts','April'=>'april','May'=>'maj','June'=>'juni','July'=>'juli','August'=>'august','September'=>'september','October'=>'oktober','November'=>'november','December'=>'december'];
    foreach($players as &$pl) $pl['note']=preg_replace('/\b(\d{1,2}) /','$1. ',strtr($pl['note'],$months)); unset($pl);
    $updated=preg_match('/\{\{\s*updated\s*\|\s*([^}|]+)/i',$raw,$u)?trim($u[1]):'';
    if($updated!=='') $updated=strtr($updated,['January'=>'januar','February'=>'februar','March'=>'marts','April'=>'april','May'=>'maj','June'=>'juni','July'=>'juli','August'=>'august','September'=>'september','October'=>'oktober','November'=>'november','December'=>'december']);
    $updated=preg_replace('/^(\d{1,2}) /','$1. ',$updated);
    $page='https://en.wikipedia.org/wiki/'.rawurlencode(str_replace(' ','_',$titles[$clubId]));
    return ['players'=>$players,'updated'=>$updated,'url'=>$page];
}
// Wikipedia-API (JSON). Kun gyldige svar caches, så en fejl- eller "for mange forespørgsler"-side aldrig gemmes.
function aligaFetchWikiApiDirect($url) {
    $body=aligaFetchWikiDirectRaw($url); if($body===false) return false;
    $data=json_decode($body,true);
    return (is_array($data) && isset($data['query'])) ? $body : false;
}
function aligaFetchWikiDirectRaw($url) {
    // Har Wikipedia for nylig svaret "for mange forespørgsler", holdes en kort pause i stedet for at prøve igen ved hver visning.
    $dir=aligaCacheDir(); $pause=$dir!==false?$dir.'/wikipedia-pause':'';
    if($pause!=='' && is_file($pause) && filemtime($pause)>time()-120) return false;
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_USERAGENT=>'aliga-results/1.0 (dansk kvindefodbold-oversigt)']);
    $body=curl_exec($ch); $status=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($pause!=='' && ($status==429 || ($body!==false && stripos($body,'too many requests')!==false))) @touch($pause);
    return ($body!==false && $status==200) ? $body : false;
}
// Landsholdsfelter i spillerens infoboks pr. sprog.
// idx: nummererede felter (hold1, år1, kampe1, mål1); list: ét felt pr. kolonne med <br> mellem holdene, kampe og mål som "12 (3)".
function aligaWikiLangConfig() {
    return [
        'en'=>['idx',['national_team','national_years','national_caps','national_goals'],'national_team_update'],
        'da'=>['idx',['national_team','national_years','national_caps','national_goals'],'national_team_update'],
        'no'=>['idx',['landslag','landslagår','landslagkamper','landslagmål'],'landslagoppdatert'],
        'is'=>['list',['landslið','landsliðsár','landsliðsleikir (mörk)'],''],
        'sv'=>['list',['landslag','landslagsår','antallandskamper(mål)'],'landslagsuppdatering'],
        'nl'=>['list',['interlandteam','interlandjaren','interlandwedstrijden(goals)'],'landupdate'],
    ];
}
// Sprog, der prøves for spillere uden artikel på engelsk Wikipedia (i denne rækkefølge).
function aligaWikiExtraLangs() { return ['da','is','no','sv','nl']; }
// Landenavne på dansk ud fra engelsk, dansk, norsk, svensk, islandsk og hollandsk.
function aligaCountryDa($name) {
    $m=['Denmark'=>'Danmark','Sweden'=>'Sverige','Norway'=>'Norge','Iceland'=>'Island','Faroe Islands'=>'Færøerne','Finland'=>'Finland','Germany'=>'Tyskland','Netherlands'=>'Holland',
        'Belgium'=>'Belgien','England'=>'England','Scotland'=>'Skotland','Wales'=>'Wales','Republic of Ireland'=>'Irland','Ireland'=>'Irland','Northern Ireland'=>'Nordirland',
        'United States'=>'USA','Canada'=>'Canada','Mexico'=>'Mexico','Japan'=>'Japan','South Korea'=>'Sydkorea','China'=>'Kina','Australia'=>'Australien','New Zealand'=>'New Zealand',
        'Brazil'=>'Brasilien','Argentina'=>'Argentina','Colombia'=>'Colombia','Chile'=>'Chile','Jamaica'=>'Jamaica','Spain'=>'Spanien','Portugal'=>'Portugal','Italy'=>'Italien',
        'France'=>'Frankrig','Switzerland'=>'Schweiz','Austria'=>'Østrig','Poland'=>'Polen','Czech Republic'=>'Tjekkiet','Czechia'=>'Tjekkiet','Slovakia'=>'Slovakiet','Hungary'=>'Ungarn',
        'Romania'=>'Rumænien','Serbia'=>'Serbien','Croatia'=>'Kroatien','Slovenia'=>'Slovenien','Albania'=>'Albanien','Kosovo'=>'Kosovo','Greece'=>'Grækenland','Turkey'=>'Tyrkiet',
        'Ukraine'=>'Ukraine','Estonia'=>'Estland','Latvia'=>'Letland','Lithuania'=>'Litauen','Israel'=>'Israel','Ivory Coast'=>'Elfenbenskysten',"Côte d'Ivoire"=>'Elfenbenskysten',
        'Nigeria'=>'Nigeria','Ghana'=>'Ghana','South Africa'=>'Sydafrika','Egypt'=>'Egypten','Uganda'=>'Uganda','Kenya'=>'Kenya','Zambia'=>'Zambia','Malawi'=>'Malawi',
        'Cameroon'=>'Cameroun','Senegal'=>'Senegal','Morocco'=>'Marokko','Tunisia'=>'Tunesien','Philippines'=>'Filippinerne','Thailand'=>'Thailand','Haiti'=>'Haiti',
        // dansk/norsk/svensk
        'Danmark'=>'Danmark','Norge'=>'Norge','Sverige'=>'Sverige','Island'=>'Island','Færøerne'=>'Færøerne','Færøyene'=>'Færøerne','Färöarna'=>'Færøerne','Tyskland'=>'Tyskland',
        'Nederland'=>'Holland','Nederländerna'=>'Holland','Holland'=>'Holland','Skottland'=>'Skotland','Skotland'=>'Skotland','Irland'=>'Irland','Nord-Irland'=>'Nordirland','Nordirland'=>'Nordirland',
        'USA'=>'USA','Polen'=>'Polen','Frankrike'=>'Frankrig','Frankrig'=>'Frankrig','Spania'=>'Spanien','Spanien'=>'Spanien','Italia'=>'Italien','Italien'=>'Italien','Sveits'=>'Schweiz','Schweiz'=>'Schweiz',
        'Østerrike'=>'Østrig','Österrike'=>'Østrig','Østrig'=>'Østrig','Belgia'=>'Belgien','Belgien'=>'Belgien','Kanada'=>'Canada','Sør-Korea'=>'Sydkorea','Sydkorea'=>'Sydkorea','Australia'=>'Australien',
        'Australien'=>'Australien','Tsjekkia'=>'Tjekkiet','Tjeckien'=>'Tjekkiet','Tjekkiet'=>'Tjekkiet','Ungarn'=>'Ungarn','Ungern'=>'Ungarn','Romania'=>'Rumænien','Rumänien'=>'Rumænien','Rumænien'=>'Rumænien',
        // islandsk
        'Ísland'=>'Island','Danmörk'=>'Danmark','Noregur'=>'Norge','Svíþjóð'=>'Sverige','Finnland'=>'Finland','Færeyjar'=>'Færøerne','Þýskaland'=>'Tyskland','Skotland'=>'Skotland',
        'Bandaríkin'=>'USA','Pólland'=>'Polen','Írland'=>'Irland','Holland'=>'Holland',
        // hollandsk
        'IJsland'=>'Island','Denemarken'=>'Danmark','Noorwegen'=>'Norge','Zweden'=>'Sverige','Duitsland'=>'Tyskland','België'=>'Belgien','Engeland'=>'England','Schotland'=>'Skotland',
        'Ierland'=>'Irland','Noord-Ierland'=>'Nordirland','Verenigde Staten'=>'USA','Frankrijk'=>'Frankrig','Spanje'=>'Spanien','Italië'=>'Italien','Zwitserland'=>'Schweiz','Oostenrijk'=>'Østrig',
        'Roemenië'=>'Rumænien','Tsjechië'=>'Tjekkiet','Hongarije'=>'Ungarn','Faeröer'=>'Færøerne','Nieuw-Zeeland'=>'New Zealand','Australië'=>'Australien','Zuid-Afrika'=>'Sydafrika','Ivoorkust'=>'Elfenbenskysten'];
    $name=trim(preg_replace('/\s+/u',' ',(string)$name));
    uksort($m,function($a,$b){return strlen($b)<=>strlen($a);});   // længste navn først (fx "Northern Ireland" før "Ireland")
    foreach($m as $from=>$da) if(mb_stripos($name,$from,0,'UTF-8')===0) return $da.substr($name,strlen($from));
    return $name;
}
// Holdnavn fra infoboksen -> dansk navn og alderstrin, fx "IJsland -17" / "Norge J17" / "Ísland U-17" -> "Island U17".
function aligaNationalTeamDa($team) {
    $team=trim(preg_replace('/\s+/u',' ',(string)$team)); $age='';
    if(preg_match('/(?:\b[UJP]\s?-?\s?|\s-\s?|under-?\s?)(\d{2})\b/iu',' '.$team,$m)) $age=$m[1];
    $team=preg_replace('/(?:\b[UJP]\s?-?\s?|\s-\s?|under-?\s?)\d{2}\b/iu','',' '.$team);
    $team=preg_replace("/\s*(\((vrouwen|women|kvinder|damer)\)|women's|national|football|soccer|team|kvinnelandslag|landslag|i fotball|vrouwen)\b/iu",'',$team);
    $team=trim($team,' -');
    return trim(aligaCountryDa($team).($age!==''?' U'.$age:''));
}
// Del en skabelon i parametre (respekterer indlejrede {{ }} og [[ ]]).
function aligaTplParams($body) {
    $parts=[]; $depth=0; $cur=''; $len=strlen($body);
    for($i=0;$i<$len;$i++) {
        $two=substr($body,$i,2);
        if($two==='{{'||$two==='[[') { $depth++; $cur.=$two; $i++; continue; }
        if(($two==='}}'||$two===']]') && $depth>0) { $depth--; $cur.=$two; $i++; continue; }
        if($body[$i]==='|' && $depth===0) { $parts[]=$cur; $cur=''; continue; }
        $cur.=$body[$i];
    }
    $parts[]=$cur; $out=[];
    foreach($parts as $p) if(strpos($p,'=')!==false) { [$k,$v]=explode('=',$p,2); $out[mb_strtolower(trim($k),'UTF-8')]=trim($v); }
    return $out;
}
function aligaWikiClean($v) {
    $v=preg_replace('/<ref[^>]*\/>|<ref[^>]*>.*?<\/ref>|<!--.*?-->/is','',(string)$v);
    $v=preg_replace_callback('/\{\{\s*dff\s*\|([^|}]+)((?:\|[^}]*)?)\}\}/iu',function($m){ return trim($m[1]).(preg_match('/\bu\s*=\s*(\d+)/',$m[2],$u)?' U'.$u[1]:''); },$v); // sv: {{dff|Sverige|u=17}}
    $v=preg_replace_callback('/\{\{\s*fhold\s*\|([^|}]+)((?:\|[^}]*)?)\}\}/iu',function($m){ return trim($m[1]).(preg_match('/\|\s*(\d{2})\s*$/',$m[2],$u)?' U'.$u[1]:''); },$v); // da: {{fhold|Danmark|k|17}}
    $v=preg_replace('/<br\s*\/?>/i',"\n",$v);
    $v=preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/u','$1',$v);
    for($i=0;$i<4;$i++) $v=preg_replace('/\{\{[^{}]*\}\}/u','',$v);
    $v=str_replace(['&nbsp;','&#160;'],' ',strip_tags($v));
    return trim(preg_replace('/[ \t]+/u',' ',$v));
}
function aligaWikiBirth($raw) {
    if(preg_match('/\{\{[^{}|]*\|\s*(?:[a-z]+\s*=\s*[^|}]*\|\s*)*(\d{4})\s*\|\s*(\d{1,2})\s*\|\s*(\d{1,2})/iu',$raw,$m) && checkdate((int)$m[2],(int)$m[3],(int)$m[1])) return sprintf('%04d-%02d-%02d',$m[1],$m[2],$m[3]);
    $t=mb_strtolower(aligaWikiClean($raw),'UTF-8');
    $months=['januar'=>1,'january'=>1,'janúar'=>1,'januari'=>1,'februar'=>2,'february'=>2,'febrúar'=>2,'februari'=>2,'februar'=>2,'marts'=>3,'march'=>3,'mars'=>3,'maart'=>3,
        'april'=>4,'apríl'=>4,'maj'=>5,'may'=>5,'mai'=>5,'maí'=>5,'mei'=>5,'juni'=>6,'june'=>6,'júní'=>6,'juli'=>7,'july'=>7,'júlí'=>7,'august'=>8,'ágúst'=>8,'augusti'=>8,'augustus'=>8,
        'september'=>9,'oktober'=>10,'october'=>10,'október'=>10,'november'=>11,'nóvember'=>11,'december'=>12,'desember'=>12,'desember'=>12,'december'=>12];
    if(preg_match('/(\d{1,2})\.?\s+([a-zæøåáéíóúýþðö]+)\s+(\d{4})/u',$t,$m) && isset($months[$m[2]]) && checkdate($months[$m[2]],(int)$m[1],(int)$m[3])) return sprintf('%04d-%02d-%02d',$m[3],$months[$m[2]],$m[1]);
    if(preg_match('/\b(19|20)\d{2}\b/',$t,$m)) return $m[0];
    return '';
}
// Fødselsdato og landsholdskarriere fra en spillerartikel på det givne sprog.
function aligaParseWikiPlayer($text,$lang='en') {
    $res=['birth'=>'','senior'=>null,'youth'=>null,'update'=>'','infobox'=>false];
    if(!preg_match('/\{\{\s*(?:infobox football biography|infoboks fodboldbiografi|infobox voetballer|infobox fotbollsspelare|infoboks\s+(?:lag|fodbold|fotball)?spiller|infoboks fodboldspiller|knattspyrnuma[ðd]ur)\b/iu',$text,$mm,PREG_OFFSET_CAPTURE)) return $res;
    // Find skabelonens slutning ved at tælle {{ og }}.
    $start=$mm[0][1]; $depth=0; $len=strlen($text); $end=$len;
    for($i=$start;$i<$len-1;$i++) { $two=substr($text,$i,2); if($two==='{{') { $depth++; $i++; } elseif($two==='}}') { $depth--; $i++; if($depth===0) { $end=$i-1; break; } } }
    $inner=substr($text,$start+2,$end-$start-2); $inner=substr($inner,strpos($inner,'|')!==false?strpos($inner,'|')+1:strlen($inner));
    $f=aligaTplParams($inner); $res['infobox']=true;
    foreach(['birth_date','fødselsdato','født','geboortedatum','födelsedatum','fæðingardagur'] as $k) if(!empty($f[$k])) { $res['birth']=aligaWikiBirth($f[$k]); if($res['birth']!=='') break; }
    $cfg=aligaWikiLangConfig()[$lang]??null; if(!$cfg) return $res;
    [$mode,$keys,$updKey]=$cfg; $entries=[];
    $num=function($v){ return preg_match('/^\s*(\d+)/',(string)$v,$m)?(int)$m[1]:null; };
    if($mode==='idx') {
        // Felterne findes både med og uden understreg (national_team1 / nationalteam1).
        $get=function($k,$i) use ($f){ return aligaWikiClean($f[$k.$i]??$f[str_replace('_','',$k).$i]??''); };
        for($i=1;$i<=12;$i++) { $team=$get($keys[0],$i); if($team==='') continue;
            $entries[]=[$team,$get($keys[1],$i),$num($get($keys[2],$i)),$num($get($keys[3],$i))]; }
    } else {
        $teams=explode("\n",aligaWikiClean($f[$keys[0]]??'')); $years=explode("\n",aligaWikiClean($f[$keys[1]]??'')); $apps=explode("\n",aligaWikiClean($f[$keys[2]]??''));
        foreach($teams as $i=>$team) { $team=trim($team); if($team==='') continue; $a=trim($apps[$i]??'');
            $entries[]=[$team,trim($years[$i]??''),$num($a),preg_match('/\((\d+)\)/',$a,$g)?(int)$g[1]:null]; }
    }
    foreach($entries as [$team,$years,$caps,$goals]) {
        $isYouth=preg_match('/(?:\b[UJP]\s?-?\s?|\s-\s?|under-?\s?)\d{2}\b|olympi/iu',' '.$team)===1;
        $e=['team'=>aligaNationalTeamDa($team),'years'=>$years,'caps'=>$caps,'goals'=>$goals,'active'=>$years==='' || preg_match('/[–-]\s*$/u',$years)===1];
        if($isYouth) $res['youth']=$e; else $res['senior']=$e;
    }
    foreach([$updKey,'nationalteam-update','ntupdate'] as $k) if($k!=='' && !empty($f[$k])) { $res['update']=aligaWikiClean($f[$k]); break; }
    return $res;
}
// Hent artikler (op til 50 pr. kald) på et sprog. Returnerer [anmodet titel => ['title','text']].
function aligaWikiArticles(array $titles,$lang) {
    $titles=array_values(array_unique(array_filter($titles))); $out=[];
    foreach(array_chunk($titles,50) as $chunk) {
        $url='https://'.$lang.'.wikipedia.org/w/api.php?'.http_build_query(['action'=>'query','prop'=>'revisions','rvprop'=>'content','rvslots'=>'main','format'=>'json','formatversion'=>2,'redirects'=>1,'titles'=>implode('|',$chunk)]);
        $body=aligaCached($url,'aligaFetchWikiApiDirect'); $data=$body!==false?json_decode($body,true):null; if(!is_array($data)) continue;
        $q=$data['query']??[]; $map=[]; foreach($chunk as $t) $map[$t]=$t;
        foreach(['normalized','redirects'] as $k) foreach($q[$k]??[] as $r) foreach($map as $req=>$cur) if($cur===$r['from']) $map[$req]=$r['to'];
        $pages=[]; foreach($q['pages']??[] as $p) if(empty($p['missing'])) $pages[$p['title']]=(string)($p['revisions'][0]['slots']['main']['content']??'');
        foreach($map as $req=>$final) if(isset($pages[$final])) $out[$req]=['title'=>$final,'text'=>$pages[$final]];
    }
    return $out;
}
function aligaWikiUrl($lang,$title) { return 'https://'.$lang.'.wikipedia.org/wiki/'.rawurlencode(str_replace(' ','_',$title)); }
// Søgeord, der skal stå i en artikel på et andet sprog, før den regnes for at handle om netop denne spiller.
function aligaClubKeywords($clubId) {
    $k=['1066'=>['Køge','Koge'],'1008'=>['Nordsjælland'],'981'=>['Brøndby','Brondby'],'47'=>['Hjørring','Hjorring'],'431'=>['AGF','Aarhus GF'],'380'=>['Midtjylland'],
        '567'=>['Kolding'],'3938'=>['Odense','OB Q'],'1547'=>['København','Copenhagen','Köpenhamn','Kopenhagen','Kaupmannahöfn','FCK'],'423'=>['ASA']];
    return $k[$clubId]??[];
}
// Dansk dato fra A-Ligaen ("21. april 2008 (18 ÅR)") -> ÅÅÅÅ-MM-DD, så den kan sammenlignes med Wikipedia.
function aligaBirthIso($text) { return aligaWikiBirth((string)$text); }

function aligaBirthDa($iso) {
    if(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$iso,$m)) return $iso!==''?'År '.$iso:'';
    $months=[1=>'januar','februar','marts','april','maj','juni','juli','august','september','oktober','november','december'];
    $age=(new DateTime($iso))->diff(new DateTime('today'))->y;
    return (int)$m[3].'. '.$months[(int)$m[2]].' '.$m[1].' ('.$age.' år)';
}
// Klubbernes egne hjemmesider som ekstra kilde til truppen (nøgle: A-Ligaens clubid).
// Indtil videre HB Køge; en ny klub kræver sin egen fortolkning af siden.
function aligaClubSites() {
    return ['1066'=>['name'=>'hbkogewomen.dk','base'=>'https://www.hbkogewomen.dk','squad'=>'/truppen']];
}
function aligaClubSiteSquad($clubId) {
    $site=aligaClubSites()[$clubId]??null; if(!$site) return null;
    $html=aligaFetch($site['base'].$site['squad']); if($html===false) return null;
    $xp=aligaDom($html); $players=[]; $seen=[];
    foreach($xp->query("//a[contains(concat(' ',normalize-space(@class),' '),' team-slide ')]") as $a) {
        $href=$a->getAttribute('href'); if($href==='' || isset($seen[$href])) continue; $seen[$href]=true;
        $name=trim(preg_replace('/\s+/u',' ',aligaText($xp,".//span[contains(@class,'team-slide-name')]",$a))); if($name==='') continue;
        $img=$xp->query(".//img[contains(@class,'team-slide-image')]",$a)->item(0);
        $abs=function($u) use ($site){ return $u===''||strpos($u,'http')===0?$u:$site['base'].$u; };
        $players[]=['name'=>$name,'number'=>preg_replace('/\D/','',aligaText($xp,".//span[contains(@class,'team-slide-number')]",$a)),
                    'pos'=>aligaText($xp,".//span[contains(@class,'team-slide-pos')]",$a),'photo'=>$img?$abs($img->getAttribute('src')):'','url'=>$abs($href),'facts'=>[]];
    }
    aligaPrefetch(array_column($players,'url'));
    foreach($players as &$p) {
        $ph=aligaFetch($p['url']); if($ph===false) continue;
        $px=aligaDom($ph);
        foreach($px->query("//div[contains(@class,'player-hero-info')]//p[strong]") as $para) {
            $label=trim(preg_replace('/\s+/u',' ',$px->query('.//strong',$para)->item(0)->textContent));
            $val=trim(preg_replace('/\s+/u',' ',str_replace("\xC2\xA0",' ',$para->textContent)));
            $val=trim(preg_replace('/^'.preg_quote($label,'/').'\s*:?\s*/u','',$val));
            if($label!=='' && $val!=='') $p['facts'][$label]=$val;
        }
    }
    unset($p);
    return ['name'=>$site['name'],'url'=>$site['base'].$site['squad'],'players'=>$players];
}
// Fritekst som "1 A-landskamp, U16, U17 og U19 landskampe for Island." -> landsholdsdata.
function aligaClubSiteNational($text) {
    $text=trim(preg_replace('/\s+/u',' ',(string)$text)); if($text==='' || preg_match('/^ingen\b/iu',$text)) return null;
    $adj=['dansk'=>'Danmark','norsk'=>'Norge','svensk'=>'Sverige','islandsk'=>'Island','finsk'=>'Finland','færøsk'=>'Færøerne','tysk'=>'Tyskland','hollandsk'=>'Holland',
          'engelsk'=>'England','skotsk'=>'Skotland','irsk'=>'Irland','amerikansk'=>'USA','canadisk'=>'Canada','polsk'=>'Polen','japansk'=>'Japan','angolsk'=>'Angola',
          'kenyansk'=>'Kenya','zambisk'=>'Zambia','albansk'=>'Albanien','nigeriansk'=>'Nigeria','ghanesisk'=>'Ghana','sydafrikansk'=>'Sydafrika'];
    $countryIn=function($s){ return preg_match_all('/\bfor\s+([A-ZÆØÅÁÉÍÓÚ][\p{L}\-]+(?:\s+[A-ZÆØÅ][\p{L}\-]+)?)/u',$s,$m)?end($m[1]):''; };
    $sentences=preg_split('/(?<=[.;])\s+/u',$text); $last=$countryIn($text);
    $senior=null; $youth=null; $youthAge=0;
    foreach($sentences as $sen) {
        $c=$countryIn($sen)?:$last;
        if(preg_match('/(\d+)\s*A-landskamp\w*(?:\s*(?:,|og)\s*(\d+)\s*mål)?/iu',$sen,$m)) {
            $senior=['team'=>$c!==''?$c:'A-landshold','years'=>'','caps'=>(int)$m[1],'goals'=>isset($m[2])&&$m[2]!==''?(int)$m[2]:null,'active'=>true];
        } elseif(!$senior && preg_match('/(\p{L}+)\s+A-landsholdsspiller/iu',$sen,$m)) {
            $senior=['team'=>$adj[mb_strtolower($m[1],'UTF-8')]??($c!==''?$c:'A-landshold'),'years'=>'','caps'=>null,'goals'=>null,'active'=>true];
        }
        if(preg_match_all('/U\s?[\/-]?\s?(\d{2})\b/u',$sen,$u)) foreach($u[1] as $age) if((int)$age>$youthAge) {
            $youthAge=(int)$age;
            $caps=preg_match('/(\d+)\s*(?:landskampe?\s*(?:,\s*\d+\s*mål\s*)?(?:for|på)\s*)?U\s?[\/-]?\s?'.$age.'\b/u',$sen,$cm)?(int)$cm[1]:null;
            $youth=['team'=>preg_replace('/s( U\d{2})$/u','$1',trim(($c!==''?$c:'Ungdomslandshold').' U'.$age)),'years'=>'','caps'=>$caps,'goals'=>null,'active'=>false];
        }
    }
    return ($senior||$youth)?['senior'=>$senior,'youth'=>$youth,'update'=>'','lang'=>'club']:null;
}
// Find den A-Liga-spiller, der svarer til et Wikipedia-navn (kun entydige match).
function aligaMatchPlayer(array $w,array $aligaTokens) {
    if(!$w) return null;
    $wf=$w[0]; $wl=end($w); $ws=$w; sort($ws);
    $rules=[
        function($t) use ($w){ return $t===$w; },                                            // samme navn
        function($t) use ($ws){ sort($t); return $t===$ws; },                               // omvendt navnefølge
        function($t) use ($w,$wf){ return $t[0]===$wf && !array_diff($w,$t); },             // A-Ligaen har ekstra mellemnavne
        function($t) use ($w,$wf){ return $t[0]===$wf && count($t)>1 && !array_diff($t,$w); }, // den anden kilde har ekstra navne
        function($t) use ($w,$wl){ return count($w)>1 && end($t)===$wl && !array_diff($w,$t); },
        function($t) use ($wf,$wl){ return $t[0]===$wf && end($t)===$wl; },
        function($t) use ($wf,$wl){ return $t[0]===$wf && levenshtein(end($t),$wl)<=1; },   // stavefejl i efternavn
        function($t) use ($wf,$wl){ return end($t)===$wl && $t[0][0]===$wf[0] && levenshtein($t[0],$wf)<=2; }, // stavefejl i fornavn
        function($t) use ($w,$wl){ return count($w)===1 && end($t)===$wl; },                // kun ét navn på Wikipedia
    ];
    foreach($rules as $rule) {
        $hits=[]; foreach($aligaTokens as $i=>$t) if($t && $rule($t)) $hits[]=$i;
        if(count($hits)===1) return $hits[0];
        if(count($hits)>1) return null;
    }
    return null;
}
// Spillertrup for en A-Liga-klub som JSON: index.php?aligaSquad=<clubid>.
// Henter klubsiden og alle spillersider (parallelt, cachet i et døgn) fra a-liga.dk.
function aligaSquad($clubId) {
    $clubUrl='https://www.a-liga.dk/klub/?clubid='.$clubId;
    $html=aligaFetch($clubUrl); if($html===false) return ['error'=>'Truppen kunne ikke hentes fra A-Ligaen.','players'=>[]];
    $xp=aligaDom($html); $players=[];
    foreach($xp->query("//div[contains(concat(' ',normalize-space(@class),' '),' playerlist-wrap ')]/h3") as $h) {
        $group=trim($h->textContent); $list=$xp->query("following-sibling::div[1][contains(@class,'position-list')]/div[contains(concat(' ',normalize-space(@class),' '),' player ')]",$h);
        foreach($list as $p) {
            $a=$xp->query('.//a[contains(@href,"playerId=")]',$p)->item(0); if(!$a) continue;
            $href=aligaAbs(html_entity_decode($a->getAttribute('href'))); parse_str((string)parse_url($href,PHP_URL_QUERY),$q);
            $img=$xp->query(".//div[contains(@class,'img-wrap')]",$p)->item(0); $photo='';
            if($img && !aligaClass($img,'no-img') && preg_match('/url\(\s*[\'"]?([^\'")]+)/',$img->getAttribute('style'),$m)) $photo=$m[1];
            $num=aligaText($xp,".//div[@class='player-number']",$p);
            $num=preg_replace('/\D/','',$num);
            $players[]=['id'=>(string)($q['playerId']??''),'name'=>trim(preg_replace('/\s+/u',' ',aligaText($xp,".//div[@class='player-name']",$p))),'number'=>$num,'group'=>$group,'photo'=>$photo,'url'=>$href];
        }
    }
    aligaPrefetch(array_column($players,'url'));
    foreach($players as &$pl) {
        $pl['info']=[]; $ph=aligaFetch($pl['url']); if($ph===false) continue;
        $px=aligaDom($ph);
        foreach($px->query("//div[contains(concat(' ',normalize-space(@class),' '),' player-info-item ')]") as $item) {
            $label=aligaText($px,".//div[@class='label']",$item); $infoEl=$px->query(".//div[contains(concat(' ',normalize-space(@class),' '),' info ')]",$item)->item(0);
            if($label===''||!$infoEl) continue;
            foreach($px->query('.//br',$infoEl) as $br) $br->parentNode->replaceChild($px->document->createTextNode(' '),$br);
            $val=trim(preg_replace('/\s+/u',' ',$infoEl->textContent)); if($val===''||strcasecmp($val,'Ikke oplyst')===0) continue;
            $pl['info'][$label]=$val;
        }
    }
    unset($pl);
    // Supplér med Wikipedia: nummer, position og nationalitet, hvor A-Ligaen mangler dem, samt spillere der kun står der.
    $wiki=aligaWikiSquad($clubId); $groups=['GK'=>'Keepere','DF'=>'Forsvar','MF'=>'Midtbane','FW'=>'Angreb'];
    if($wiki) {
        $tokens=array_map(function($p){return aligaNameTokens($p['name']);},$players);
        foreach($wiki['players'] as $w) {
            $i=aligaMatchPlayer(aligaNameTokens($w['name']),$tokens);
            if($i===null) {
                $players[]=['id'=>'','name'=>$w['name'],'number'=>$w['number'],'group'=>$w['loan']?'Udlejet':($groups[$w['pos']]??'Øvrige spillere'),'photo'=>'','url'=>$wiki['url'],
                            'info'=>array_filter(['Nationalitet'=>$w['nat']!==''?aligaWikiNat($w['nat']):'']),'note'=>$w['note'],'wikiOnly'=>true,'article'=>$w['article']];
                continue;
            }
            $tokens[$i]=null; $pl=&$players[$i];
            if($pl['number']==='') $pl['number']=$w['number'];
            if($w['loan']) $pl['group']='Udlejet'; elseif(strpos($pl['group'],'Øvrige')===0 && isset($groups[$w['pos']])) $pl['group']=$groups[$w['pos']];
            if(empty($pl['info']['Nationalitet']) && $w['nat']!=='') $pl['info']['Nationalitet']=aligaWikiNat($w['nat']);
            if($w['note']!=='') $pl['note']=$w['note'];
            if($w['article']!=='') $pl['article']=$w['article'];
            $pl['wikiName']=$w['name'];
            unset($pl);
        }
    }
    // Klubbens egen hjemmeside (fx hbkogewomen.dk): nummer, position, billede, fødselsdato, kampe/mål for klubben og landskampe.
    $club=aligaClubSiteSquad($clubId); $clubPos=['keeper'=>'Keepere','målmand'=>'Keepere','forsvar'=>'Forsvar','midtbane'=>'Midtbane','angreb'=>'Angreb'];
    if($club) {
        $tokens=array_map(function($p){return aligaNameTokens($p['name']);},$players);
        foreach($club['players'] as $c) {
            $facts=[]; foreach($c['facts'] as $k=>$v) {
                $k=rtrim($k,': ');
                if(preg_match('/^født/iu',$k)) { $facts['born']=$v; }
                elseif(preg_match('/clean sheet.*sæsonen/iu',$k)) $facts['cs']=$v;
                elseif(preg_match('/clean sheet.*i alt/iu',$k)) $facts['csTotal']=$v;
                elseif(preg_match('/kampe.*sæsonen/iu',$k)) $facts['apps']=$v;
                elseif(preg_match('/mål.*sæsonen/iu',$k)) $facts['goals']=$v;
                elseif(preg_match('/kampe i alt/iu',$k)) $facts['appsTotal']=$v;
                elseif(preg_match('/mål i alt/iu',$k)) $facts['goalsTotal']=$v;
                elseif(preg_match('/^tidligere klubber/iu',$k)) $facts['former']=$v;
                elseif(preg_match('/^debut/iu',$k)) $facts['debut']=$v;
                elseif(preg_match('/^internationale kampe/iu',$k)) $facts['intl']=$v;
                elseif(preg_match('/værd at vide/iu',$k)) $facts['trivia']=$v;
            }
            $i=aligaMatchPlayer(aligaNameTokens($c['name']),$tokens);
            if($i===null) {
                $players[]=['id'=>'','name'=>$c['name'],'number'=>$c['number'],'group'=>$clubPos[mb_strtolower($c['pos'],'UTF-8')]??'Øvrige spillere','photo'=>$c['photo'],'url'=>$c['url'],'info'=>[],'clubOnly'=>true];
                $i=count($players)-1; $tokens[$i]=null;
            } else $tokens[$i]=null;
            $pl=&$players[$i];
            if($pl['number']==='') $pl['number']=$c['number'];
            if(strpos($pl['group'],'Øvrige')===0 && isset($clubPos[mb_strtolower($c['pos'],'UTF-8')])) $pl['group']=$clubPos[mb_strtolower($c['pos'],'UTF-8')];
            if($pl['photo']==='') $pl['photo']=$c['photo'];
            $pl['clubUrl']=$c['url'];
            if(empty($pl['info']['Født']) && !empty($facts['born'])) { $iso=aligaWikiBirth($facts['born']); if($iso!=='') $pl['info']['Født']=aligaBirthDa($iso); }
            if(empty($pl['info']['Kampe i sæsonen']) && isset($facts['apps'])) $pl['info']['Kampe i sæsonen']=preg_replace('/\D.*/u','',$facts['apps']);
            if(empty($pl['info']['Mål i sæsonen']) && isset($facts['goals'])) $pl['info']['Mål i sæsonen']=preg_replace('/\D.*/u','',$facts['goals']);
            $pl['club']=array_filter(['cs'=>$facts['cs']??'','appsTotal'=>$facts['appsTotal']??'','goalsTotal'=>$facts['goalsTotal']??'','csTotal'=>$facts['csTotal']??'',
                                      'former'=>$facts['former']??'','debut'=>$facts['debut']??'','trivia'=>$facts['trivia']??'','intl'=>$facts['intl']??'']);
            unset($pl);
        }
    }
    // Fødselsdato og landshold fra spillernes egne artikler: først engelsk Wikipedia (linket fra truppen),
    // derefter dansk, islandsk, norsk, svensk og hollandsk for spillere uden engelsk artikel.
    $apply=function(&$pl,$d,$lang,$title) {
        if(empty($pl['info']['Født']) && $d['birth']!=='') $pl['info']['Født']=aligaBirthDa($d['birth']);
        if($d['senior']||$d['youth']) $pl['national']=['senior'=>$d['senior'],'youth'=>$d['youth'],'update'=>$d['update'],'lang'=>$lang];
        $pl['wikiUrl']=aligaWikiUrl($lang,$title); $pl['wikiLang']=$lang;
    };
    $langCount=[]; $pending=[];
    $en=aligaWikiArticles(array_column($players,'article'),'en');
    foreach($players as $i=>&$pl) {
        $a=$en[$pl['article']??'']??null;
        if($a) { $d=aligaParseWikiPlayer($a['text'],'en'); if($d['infobox']) { $apply($pl,$d,'en',$a['title']); $langCount['en']=($langCount['en']??0)+1; continue; } }
        // Kandidattitler: navnet fra Wikipedia-truppen, A-Ligaens navn og for- + efternavn.
        $names=array_filter([$pl['wikiName']??'',$pl['name']]); $words=preg_split('/\s+/u',trim($pl['name']));
        if(count($words)>2) $names[]=$words[0].' '.end($words);
        $pending[$i]=array_values(array_unique($names));
    }
    unset($pl);
    $keywords=aligaClubKeywords($clubId);
    foreach(aligaWikiExtraLangs() as $lang) {
        if(!$pending) break;
        $arts=aligaWikiArticles(array_merge(...array_values($pending)),$lang);
        foreach($pending as $i=>$titles) foreach($titles as $t) {
            if(!isset($arts[$t])) continue;
            $d=aligaParseWikiPlayer($arts[$t]['text'],$lang); if(!$d['infobox']) continue;
            // Samme navn kan være en anden person: artiklen skal nævne klubben, eller fødselsdatoen skal passe med A-Ligaens.
            $known=aligaBirthIso($players[$i]['info']['Født']??'');
            $mentions=false; foreach($keywords as $k) if(mb_stripos($arts[$t]['text'],$k,0,'UTF-8')!==false) { $mentions=true; break; }
            if(!$mentions && !($known!=='' && $known===$d['birth'])) continue;
            $apply($players[$i],$d,$lang,$arts[$t]['title']); $langCount[$lang]=($langCount[$lang]??0)+1; unset($pending[$i]); break;
        }
    }
    // Landskampe fra klubbens side: bruges, hvor Wikipedia intet har, og opdaterer antal A-landskampe, hvis klubben har flere (nyere tal).
    foreach($players as &$pl) {
        $cn=aligaClubSiteNational($pl['club']['intl']??''); if(!$cn) continue;
        $wn=$pl['national']??null;
        if(!$wn) { $pl['national']=$cn; continue; }
        if($cn['senior']) {
            if(!$wn['senior']) $wn['senior']=$cn['senior'];
            elseif($cn['senior']['caps']!==null && ($wn['senior']['caps']===null || $cn['senior']['caps']>$wn['senior']['caps'])) {
                $wn['senior']['caps']=$cn['senior']['caps']; if($cn['senior']['goals']!==null) $wn['senior']['goals']=$cn['senior']['goals'];
            }
        }
        if(!$wn['youth'] && $cn['youth']) $wn['youth']=$cn['youth'];
        $pl['national']=$wn;
    }
    unset($pl);
    // Manuelle landsholdsdata (aliga-landshold.php) vinder over Wikipedia.
    $manual=is_file(__DIR__.'/aliga-landshold.php')?require __DIR__.'/aliga-landshold.php':[];
    if(is_array($manual) && $manual) {
        $tokens=array_map(function($p){return aligaNameTokens($p['name']);},$players);
        foreach($manual as $mn) {
            $i=aligaMatchPlayer(aligaNameTokens($mn['navn']??''),$tokens); if($i===null) continue;
            $team=trim((string)($mn['land']??'')); $years=(string)($mn['periode']??'');
            $e=['team'=>$team,'years'=>$years,'caps'=>isset($mn['kampe'])?(int)$mn['kampe']:null,'goals'=>isset($mn['mål'])?(int)$mn['mål']:null,'active'=>$years===''||preg_match('/[–-]\s*$/u',$years)===1];
            if($team!=='') {
                $nat=$players[$i]['national']??['senior'=>null,'youth'=>null,'update'=>''];
                if(preg_match('/\bU\d{2}\b/',$team)) $nat['youth']=$e; else $nat['senior']=$e;
                $players[$i]['national']=$nat;
            }
            if(empty($players[$i]['info']['Født']) && !empty($mn['født'])) $players[$i]['info']['Født']=aligaBirthDa((string)$mn['født']);
        }
    }
    foreach($players as &$pl) $pl['info']=(object)$pl['info']; unset($pl);
    // Faste gruppeorden og sortering efter trøjenummer.
    $order=array_flip(['Keepere','Forsvar','Midtbane','Angreb','Øvrige spillere','Udlejet']);
    usort($players,function($a,$b) use ($order){ return [$order[$a['group']]??4,$a['number']===''?999:(int)$a['number'],$a['name']]<=>[$order[$b['group']]??4,$b['number']===''?999:(int)$b['number'],$b['name']]; });
    return ['clubId'=>$clubId,'url'=>$clubUrl,'players'=>$players,'wiki'=>$wiki?['url'=>$wiki['url'],'updated'=>$wiki['updated'],'count'=>count($wiki['players']),'articles'=>array_sum($langCount),'langs'=>$langCount]:null,'club'=>$club?['name'=>$club['name'],'url'=>$club['url'],'count'=>count($club['players'])]:null];
}
if(isset($_GET['aligaSquad'])) {
    $squadId=preg_replace('/\D/','',(string)$_GET['aligaSquad']);
    while(ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($squadId===''?['error'=>'Ukendt klub.','players'=>[]]:aligaSquad($squadId),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

$config=is_file(__DIR__.'/config.php')?require __DIR__.'/config.php':[];
$liveIds=[]; $liveIdsError=''; $pdo=null; $liveAdminAllowed=false;
// REMOTE_ADDR bruges bevidst frem for X-Forwarded-For, som klienten selv kan forfalske.
$clientIp=trim((string)($_SERVER['REMOTE_ADDR']??'')); $actualTable=(string)($config['tables']['LivescoreIDs']??'');
if (!empty($config['db']) && $actualTable!=='' && preg_match('/^[A-Za-z0-9_]+$/',$actualTable)) {
 try {
  $db=$config['db']; $pdo=new PDO('mysql:host='.$db['host'].';dbname='.$db['database'].';charset='.($db['charset']??'utf8mb4'),$db['user'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
  // Kun godkendte IP'er (tabellen med synonymet 'IP' i config.php) må administrere livescore-turneringer.
  $ipTable=(string)($config['tables']['IP']??'');
  if($ipTable!=='' && preg_match('/^[A-Za-z0-9_]+$/',$ipTable) && $clientIp!=='') {
   // En fejl i IP-opslaget giver blot ingen adgang og må ikke stoppe livescoren.
   try { $q=$pdo->prepare("SELECT 1 FROM `{$ipTable}` WHERE TRIM(IP)=? LIMIT 1"); $q->execute([$clientIp]); $liveAdminAllowed=(bool)$q->fetchColumn(); }
   catch(Throwable $e) { $liveAdminAllowed=false; }
  }
  $loadIds=function() use($pdo,$actualTable){return $pdo->query("SELECT ID,TurneringsID,GruppeID,StageID,Turnering,Beskrivelse FROM `{$actualTable}` ORDER BY ID DESC")->fetchAll();};
  if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['live_ids_action'])) {
   if(!$liveAdminAllowed){http_response_code(403);exit('Din IP-adresse har ikke adgang til at ændre livescore-turneringer.');}
   $action=(string)$_POST['live_ids_action']; $id=(int)($_POST['ID']??0);
   if($action==='delete'){$q=$pdo->prepare("DELETE FROM `{$actualTable}` WHERE ID=?");$q->execute([$id]);}
   else {
    $tid=(int)($_POST['TurneringsID']??-1);$gid=(int)($_POST['GruppeID']??-1);$sid=(int)($_POST['StageID']??-1);$name=trim((string)($_POST['Turnering']??''));$description=trim((string)($_POST['Beskrivelse']??''));
    if($tid===0)$tid=-1;if($gid===0)$gid=-1;if($sid===0)$sid=-1;
    if($description===''){$description=$name!==''?$name:($tid>0?'TurneringsID':($gid>0?'GruppeID':'StageID'));}
    if($tid < -1 || $gid < -1 || $sid < -1)throw new RuntimeException('ID-felter skal være -1 eller et positivt ID.');
    if($action==='add'){$q=$pdo->prepare("SELECT ID FROM `{$actualTable}` WHERE TurneringsID=? AND GruppeID=? AND StageID=? AND Turnering=? LIMIT 1");$q->execute([$tid,$gid,$sid,$name]);if(!$q->fetch()){$q=$pdo->prepare("INSERT INTO `{$actualTable}` (TurneringsID,GruppeID,StageID,Turnering,Beskrivelse) VALUES (?,?,?,?,?)");$q->execute([$tid,$gid,$sid,$name,$description]);}}
    elseif($action==='update'){$q=$pdo->prepare("UPDATE `{$actualTable}` SET TurneringsID=?,GruppeID=?,StageID=?,Turnering=?,Beskrivelse=? WHERE ID=?");$q->execute([$tid,$gid,$sid,$name,$description,$id]);}
   }
   header('Location: '.$_SERVER['PHP_SELF'].'?view=live#aligaViewLive');exit;
  }
  $liveIds=$loadIds();
 } catch(Throwable $e){$liveIdsError=$e->getMessage();}
} else {$liveIdsError='Kontrollér databaseoplysningerne og tables["LivescoreIDs"] i config.php.';}

// Manuel opdatering (?refresh=1) – se aligaCached().
if(isset($_GET['refresh'])) $GLOBALS['aligaCacheForce']=$liveAdminAllowed?'admin':'user';

// Livescore fra Bold.dk – filtreret via tabellen LivescoreIDs
$liveMatches=[]; $allLiveMatches=[]; $liveScoreError=false;
$boldNow=new DateTime('now',new DateTimeZone('Europe/Copenhagen'));
$boldDate=$boldNow->format('Y-m-d');
$boldDisplayDate=$boldNow->format('d.m.Y');
$boldUrl='https://api.bold.dk/aggregator/v1/apps/page/matches?date='.rawurlencode($boldDate).'&limit=1001&page=1&has_pagination=0';
$boldJson=aligaFetch($boldUrl);
if ($boldJson===false) {
    $liveScoreError=true;
} else {
    $boldData=json_decode($boldJson,true);
    if (!is_array($boldData) || !isset($boldData['matches']) || !is_array($boldData['matches'])) {
        $liveScoreError=true;
    } else {
        foreach ($boldData['matches'] as $entry) {
            $match=$entry['match']??[]; $tournament=$entry['tournament']??[];
            $home=$match['home_team']??[]; $away=$match['away_team']??[];
            // Gem alle dagens kampe separat, så turnerings- og gruppe-ID'er kan ses i fejlsøgning.
            $group=$match['group']??$entry['group']??$tournament['group']??[];
            $stage=$match['stage']??$entry['stage']??$tournament['stage']??[];
            $allLiveMatches[]=[
                'matchId'=>(string)($match['id']??$entry['id']??''),
                'tournamentId'=>(string)($tournament['id']??$match['tournament_id']??$entry['tournament_id']??''),
                'tournament'=>(string)($tournament['name']??$tournament['title']??$tournament['short_name']??''),
                'groupId'=>(string)($group['id']??$match['group_id']??$entry['group_id']??$match['groupId']??''),
                'group'=>(string)($group['name']??$group['title']??$group['short_name']??''),
                'stageId'=>(string)($stage['id']??$match['stage_id']??$entry['stage_id']??''),
                'stage'=>(string)($stage['name']??$stage['title']??''),
                'round'=>(string)($match['round']??$match['round_name']??''),
                'home'=>boldTeamName($home),'away'=>boldTeamName($away),
                'date'=>(string)($match['date']??''),
                'status'=>(string)($match['status_type']??''),
                'homeScore'=>$home['score']??null,'awayScore'=>$away['score']??null
            ];
            $tid=(int)($tournament['id']??$match['tournament_id']??$entry['tournament_id']??0); $gid=(int)($group['id']??$match['group_id']??$entry['group_id']??$match['groupId']??0); $sid=(int)($stage['id']??$match['stage_id']??$entry['stage_id']??0); $allowed=false;
            foreach($liveIds as $saved){if(((int)$saved['TurneringsID']===-1||(int)$saved['TurneringsID']===$tid) && ((int)$saved['GruppeID']===-1||(int)$saved['GruppeID']===$gid) && ((int)$saved['StageID']===-1||(int)$saved['StageID']===$sid)){$allowed=true;break;}}
            if(!$allowed) continue;
            $status=(string)($match['status_type']??'');
            $statusShort=(string)($match['status_short']??'');
            $date=(string)($match['date']??'');
            $timestamp=$date!==''?strtotime($date):false;
            $liveMatches[]=[
                'home'=>boldTeamName($home),'away'=>boldTeamName($away),
                'homeScore'=>$home['score']??null,'awayScore'=>$away['score']??null,
                'status'=>$status,'statusShort'=>$statusShort,
                'time'=>$match['time']??null,'estimatedTime'=>(bool)($match['estimatedTime']??false),
                'date'=>$date,'kickoff'=>$timestamp!==false?date('H:i',$timestamp):'',
                'link'=>boldAbs((string)($match['url']??'')),
                'round'=>(string)($match['round']??'')
            ];
        }
        usort($liveMatches,function($a,$b){ return strcmp($a['date'],$b['date']); });
    }
}

// UEFA ranking for kvindernes nationale forbund (sæson 2026/27 / år 2027)
$uefaRows=[]; $uefaDenmark=null; $uefaRankingError=false; $uefaValueHeaders=[]; $uefaLastUpdate='';
$uefaUrl='https://comp.uefa.com/v2/coefficients?coefficientRange=OVERALL&coefficientType=WOMEN_ASSOCIATION&language=EN&page=1&pagesize=100&seasonYear=2027';
$uefaJson=aligaFetch($uefaUrl);
if ($uefaJson===false) {
    $uefaRankingError=true;
} else {
    $uefaData=json_decode($uefaJson,true);
    $uefaMembers=$uefaData['data']['members']??null;
    if (!is_array($uefaMembers)) {
        $uefaRankingError=true;
    } else {
        $uefaLastUpdate=(string)($uefaData['data']['lastUpdateDate']??'');
        // API'et leverer sæsonerne i faldende rækkefølge (2027 = 2026/27).
        $uefaValueHeaders=['Samlet'];
        foreach ([2027,2026,2025,2024,2023] as $seasonYear) {
            $uefaValueHeaders[]=($seasonYear-1).'/'.substr((string)$seasonYear,-2);
        }
        foreach ($uefaMembers as $item) {
            $member=$item['member']??[];
            $overall=$item['overallRanking']??[];
            $country=trim((string)($member['countryName']??''));
            if ($country==='') continue;
            $seasonPoints=[];
            foreach (($item['seasonRankings']??[]) as $season) {
                $year=(int)($season['seasonYear']??0);
                if ($year>=2023 && $year<=2027) {
                    $seasonPoints[$year]=$season['nationalAssociationPoints']??null;
                }
            }
            $values=[isset($overall['totalPoints'])?number_format((float)$overall['totalPoints'],3,'.',''):''];
            foreach ([2027,2026,2025,2024,2023] as $year) {
                $values[]=array_key_exists($year,$seasonPoints) && $seasonPoints[$year]!==null
                    ? number_format((float)$seasonPoints[$year],3,'.','') : '—';
            }
            $entry=[
                'rank'=>(int)($overall['position']??0),
                'country'=>$country,
                'countryCode'=>(string)($member['countryCode']??''),
                'values'=>$values,
                'total'=>isset($overall['totalPoints'])?(float)$overall['totalPoints']:null
            ];
            $uefaRows[]=$entry;
            if (strcasecmp($country,'Denmark')===0 || strtoupper($entry['countryCode'])==='DEN') $uefaDenmark=$entry;
        }
        usort($uefaRows,function($a,$b){ return $a['rank']<=>$b['rank']; });
        if (!$uefaRows) $uefaRankingError=true;
    }
}
// UEFA club ranking for kvindeklubber (sæson 2026/27 / år 2027)
$uefaClubRows=[]; $uefaClubDanish=[]; $uefaClubRankingError=false; $uefaClubValueHeaders=[]; $uefaClubLastUpdate='';
$uefaClubUrl='https://comp.uefa.com/v2/coefficients?coefficientRange=OVERALL&coefficientType=WOMEN_CLUB&language=EN&page=1&pagesize=200&seasonYear=2027';
$uefaClubJson=aligaFetch($uefaClubUrl);
if ($uefaClubJson===false) {
    $uefaClubRankingError=true;
} else {
    $uefaClubData=json_decode($uefaClubJson,true);
    $uefaClubMembers=$uefaClubData['data']['members']??null;
    if (!is_array($uefaClubMembers)) {
        $uefaClubRankingError=true;
    } else {
        $uefaClubLastUpdate=(string)($uefaClubData['data']['lastUpdateDate']??'');
        $uefaClubValueHeaders=['Samlet'];
        foreach ([2027,2026,2025,2024,2023] as $seasonYear) {
            $uefaClubValueHeaders[]=($seasonYear-1).'/'.substr((string)$seasonYear,-2);
        }
        foreach ($uefaClubMembers as $item) {
            $member=$item['member']??[];
            $overall=$item['overallRanking']??[];
            $club=trim((string)($member['displayName']??$member['displayOfficialName']??''));
            if ($club==='') continue;
            $seasonPoints=[];
            foreach (($item['seasonRankings']??[]) as $season) {
                $year=(int)($season['seasonYear']??0);
                if ($year>=2023 && $year<=2027) $seasonPoints[$year]=$season['totalPoints']??null;
            }
            $values=[isset($overall['totalPoints'])?number_format((float)$overall['totalPoints'],3,'.',''):''];
            foreach ([2027,2026,2025,2024,2023] as $year) {
                $values[]=array_key_exists($year,$seasonPoints) && $seasonPoints[$year]!==null
                    ? number_format((float)$seasonPoints[$year],3,'.','') : '—';
            }
            $entry=[
                'rank'=>(int)($overall['position']??0),
                'club'=>$club,
                'country'=>trim((string)($member['countryName']??'')),
                'countryCode'=>strtoupper((string)($member['countryCode']??'')),
                'logo'=>(string)($member['logoUrl']??''),
                'competition'=>(string)($item['competition']['displayName']??''),
                'values'=>$values,
                'total'=>isset($overall['totalPoints'])?(float)$overall['totalPoints']:null
            ];
            $uefaClubRows[]=$entry;
            if ($entry['countryCode']==='DEN') $uefaClubDanish[]=$entry;
        }
        usort($uefaClubRows,function($a,$b){ return $a['rank']<=>$b['rank']; });
        usort($uefaClubDanish,function($a,$b){ return $a['rank']<=>$b['rank']; });
        if (!$uefaClubRows) $uefaClubRankingError=true;
    }
}


// UEFA Women's Champions League – ligafase / grundspil (sæson 2026/27)
$clRows=[]; $clDanish=[]; $clRankingError=false; $clRoundName=''; $clStatus=''; $clDateFrom=''; $clDateTo='';
$clUrl='https://standings.uefa.com/v1/standings?competitionId=28&seasonYear=2027';
$clJson=aligaFetch($clUrl);
if ($clJson===false) {
    $clRankingError=true;
} else {
    $clData=json_decode($clJson,true);
    $clGroup=$clData[0]['group']??[];
    $clRound=$clData[0]['round']??[];
    $clItems=$clData[0]['items']??null;
    if (!is_array($clItems)) {
        $clRankingError=true;
    } else {
        $clRoundName=(string)($clRound['metaData']['name']??'');
        $clStatus=(string)($clData[0]['status']??'');
        $clDateFrom=(string)($clRound['dateFrom']??'');
        $clDateTo=(string)($clRound['dateTo']??'');
        $clLabels=[];
        foreach (($clData[0]['qualificationLabels']??[]) as $label) {
            $id=(string)($label['labelId']??'');
            $name=(string)($label['translations']['labelName']['EN']??'');
            if ($id!=='') $clLabels[$id]=$name;
        }
        foreach ($clItems as $item) {
            $team=$item['team']??[];
            $name=trim((string)($team['translations']['displayName']['EN']??$team['internationalName']??''));
            if ($name==='') continue;
            $entry=[
                'id'=>(string)($team['id']??$item['teamId']??''), 'rank'=>(int)($item['rank']??0), 'name'=>$name,
                'country'=>trim((string)($team['translations']['countryName']['EN']??'')),
                'countryCode'=>strtoupper((string)($team['countryCode']??'')),
                'logo'=>(string)($team['logoUrl']??$team['mediumLogoUrl']??''),
                'played'=>(int)($item['played']??0), 'won'=>(int)($item['won']??0),
                'drawn'=>(int)($item['drawn']??0), 'lost'=>(int)($item['lost']??0),
                'gf'=>(int)($item['goalsFor']??0), 'ga'=>(int)($item['goalsAgainst']??0),
                'gd'=>(int)($item['goalDifference']??0), 'points'=>(float)($item['points']??0),
                'qualification'=>(string)($clLabels[(string)($item['qualificationLabelId']??'')]??''),
                'qualified'=>(bool)($item['qualified']??false), 'live'=>(bool)($item['isLive']??false)
            ];
            $clRows[]=$entry;
            if ($entry['countryCode']==='DEN') $clDanish[]=$entry;
        }
        usort($clRows,function($a,$b){ return $a['rank']<=>$b['rank']; });
        usort($clDanish,function($a,$b){ return $a['rank']<=>$b['rank']; });
        if (!$clRows) $clRankingError=true;
    }
}

// UEFA Women's Champions League – holdoversigt og kampe (sæson 2026/27).
$clHoldTeams=[]; $clHoldMatches=[]; $clHoldError=false; $clHoldMatchError=false;
// Hent samtlige klubber, der er registreret som deltagere i Champions League 2026/27.
$clTeamsUrl='https://comp.uefa.com/v2/teams?competitionId=28&limit=100&offset=0&phase=ALL&seasonYear=2027';
$clTeamsBody=aligaFetchUefa($clTeamsUrl);
$clTeamsData=$clTeamsBody!==false?json_decode($clTeamsBody,true):null;
if(is_array($clTeamsData)) {
    $clTeamList=$clTeamsData['data']??$clTeamsData['teams']??$clTeamsData;
    if(is_array($clTeamList)&&isset($clTeamList['teams'])&&is_array($clTeamList['teams'])) $clTeamList=$clTeamList['teams'];
    if(is_array($clTeamList)) foreach($clTeamList as $t) {
        if(!is_array($t)||empty($t['id'])) continue; $id=(string)$t['id'];
        $clHoldTeams[$id]=[
            'id'=>$id,'name'=>(string)($t['internationalName']??$t['translations']['displayName']['EN']??''),
            'country'=>(string)($t['translations']['countryName']['EN']??''),
            'countryCode'=>strtoupper((string)($t['countryCode']??'')),
            'logo'=>(string)($t['logoUrl']??$t['mediumLogoUrl']??''),'rank'=>null,'played'=>0,
            'active'=>false,'progress'=>'Status afventer'
        ];
    }
}
// Brug stillingsdata som supplement, hvis hold-endpointet ikke leverer en klub.
foreach($clRows as $team) {
    if(($team['id']??'')==='') continue; $id=(string)$team['id'];
    if(!isset($clHoldTeams[$id])) $clHoldTeams[$id]=[
        'id'=>$id,'name'=>$team['name'],'country'=>$team['country']??'',
        'countryCode'=>$team['countryCode']??'','logo'=>$team['logo']??'',
        'rank'=>$team['rank']??null,'played'=>$team['played']??0,'active'=>false,'progress'=>'Ligafase'
    ];
    else { $clHoldTeams[$id]['rank']=$team['rank']??null; $clHoldTeams[$id]['played']=$team['played']??0; }
}
// Hent kampene i sæsonens datointerval. UEFA returnerer højst 50 pr. side.
$clMatchSeen=[];
foreach([0,50,100,150] as $offset) {
    $clMatchesUrl='https://match.uefa.com/v5/matches?competitionId=28&fromDate=2026-07-01&limit=50&offset='.$offset.'&order=ASC&phase=ALL&seasonYear=2027&toDate=2027-06-30&utcOffset=1';
    $clMatchesBody=aligaFetchUefa($clMatchesUrl);
    if($clMatchesBody===false) { if($offset===0) $clHoldMatchError=true; continue; }
    $clMatchesData=json_decode($clMatchesBody,true);
    if(!is_array($clMatchesData)) { if($offset===0) $clHoldMatchError=true; continue; }
    $clMatchList=$clMatchesData['data']??$clMatchesData['matches']??$clMatchesData;
    if(is_array($clMatchList)&&isset($clMatchList['matches'])&&is_array($clMatchList['matches'])) $clMatchList=$clMatchList['matches'];
    if(!is_array($clMatchList)) continue;
    foreach($clMatchList as $m) {
        if(!is_array($m)) continue;
        $home=$m['homeTeam']??[]; $away=$m['awayTeam']??[];
        if(!is_array($home)||!is_array($away)) continue;
        $homeId=(string)($home['id']??''); $awayId=(string)($away['id']??'');
        $date=(string)($m['kickOffTime']['dateTime']??$m['kickOffTime']['date']??'');
        $matchId=(string)($m['id']??'');
        if($matchId==='' ) $matchId=implode('|',[$homeId,$awayId,$date]);
        if(isset($clMatchSeen[$matchId])) continue; $clMatchSeen[$matchId]=true;
        $score=$m['score']['regular']??$m['score']['total']??[]; if(!is_array($score)) $score=[];
        $round=$m['round']['metaData']['name']??$m['round']['translations']['name']['EN']??$m['round']['name']??'';
        $clHoldMatches[]=[
            'id'=>$matchId,'homeId'=>$homeId,'awayId'=>$awayId,
            'home'=>(string)($home['internationalName']??$home['translations']['displayName']['EN']??''),
            'away'=>(string)($away['internationalName']??$away['translations']['displayName']['EN']??''),
            'homeLogo'=>(string)($home['logoUrl']??$home['mediumLogoUrl']??''),
            'awayLogo'=>(string)($away['logoUrl']??$away['mediumLogoUrl']??''),
            'date'=>$date,'status'=>strtoupper((string)($m['status']??'')),
            'homeScore'=>$score['home']??null,'awayScore'=>$score['away']??null,
            'round'=>(string)$round
        ];
    }
    if(count($clMatchList)<50) break;
}
usort($clHoldMatches,function($a,$b){return strcmp($a['date'],$b['date']);});
// Udled status og senest nåede runde ud fra kampene: hold med en kommende kamp står øverst.
$clTeamProgress=[]; $clNow=time();
foreach($clHoldMatches as $m) {
    foreach(['homeId','awayId'] as $side) {
        $id=(string)($m[$side]??''); if($id==='') continue;
        if(!isset($clTeamProgress[$id])) $clTeamProgress[$id]=['active'=>false,'round'=>'','latestDate'=>''];
        $dateTs=!empty($m['date'])?strtotime($m['date']):false;
        $isPlayed=in_array($m['status'],['FINISHED','AWARDED','ABANDONED'],true) || (($m['homeScore']!==null&&$m['awayScore']!==null)&&$dateTs!==false&&$dateTs<$clNow);
        if(!$isPlayed && $dateTs!==false && $dateTs>=$clNow) $clTeamProgress[$id]['active']=true;
        if($dateTs!==false && ($clTeamProgress[$id]['latestDate']==='' || $dateTs>=strtotime($clTeamProgress[$id]['latestDate']))) {
            $clTeamProgress[$id]['latestDate']=$m['date']; if($m['round']!=='') $clTeamProgress[$id]['round']=$m['round'];
        }
    }
}
foreach($clHoldTeams as $id=>$team) {
    $progress=$clTeamProgress[$id]??null;
    if($progress) {
        $clHoldTeams[$id]['active']=$progress['active'];
        $stage=$progress['round']!==''?$progress['round']:'Deltaget';
        $clHoldTeams[$id]['progress']=$progress['active']?'Fortsat med · '.$stage:'Slået ud · '.$stage;
    } elseif(($team['played']??0)>0) $clHoldTeams[$id]['progress']='Ligafase';
}
// Aktive hold først; derefter øvrige deltagere alfabetisk.
usort($clHoldTeams,function($a,$b){
    if(($a['active']??false)!==($b['active']??false)) return ($a['active']??false)?-1:1;
    if(($a['countryCode']??'')==='DEN' && ($b['countryCode']??'')!=='DEN') return -1;
    if(($b['countryCode']??'')==='DEN' && ($a['countryCode']??'')!=='DEN') return 1;
    return strcasecmp($a['name'],$b['name']);
});
$clHoldError=empty($clHoldTeams);

// Kampe
$rounds=[]; $selectedRound=null; $matchesHtml=aligaFetch('https://www.a-liga.dk/kampe/');
if ($matchesHtml!==false) {
    $xp=aligaDom($matchesHtml); $lists=$xp->query("//div[contains(concat(' ',normalize-space(@class),' '),' match-program-list ')]"); $rid=0;
    foreach ($lists as $list) {
        $current=null;
        foreach ($list->childNodes as $node) {
            if (!($node instanceof DOMElement)) continue;
            if ($node->tagName==='h3') { $rid++; $label=trim($node->textContent); preg_match('/(\d+)/',$label,$num); $rounds[$rid]=['label'=>$label,'games'=>[],'hasResult'=>false]; $current=$rid; continue; }
            if ($node->tagName!=='div' || !aligaClass($node,'match') || $current===null) continue;
            $home=aligaText($xp,".//div[contains(@class,'team') and not(contains(@class,'away'))]/div[contains(@class,'teamname')]",$node);
            $away=aligaText($xp,".//div[contains(@class,'team') and contains(@class,'away')]/div[contains(@class,'teamname')]",$node);
            $score=aligaText($xp,".//div[contains(concat(' ',normalize-space(@class),' '),' score ')]",$node);
            $date=aligaText($xp,".//div[contains(@class,'datetime')]",$node);
            $hi=$xp->query(".//div[contains(@class,'team') and not(contains(@class,'away'))]/img",$node); $ai=$xp->query(".//div[contains(@class,'team') and contains(@class,'away')]/img",$node);
            $hl=$hi->length?$hi->item(0)->getAttribute('src'):''; $al=$ai->length?$ai->item(0)->getAttribute('src'):'';
            $li=$xp->query(".//div[contains(@class,'matchinfo')]/a",$node); $link=$li->length?aligaAbs($li->item(0)->getAttribute('href')):'';
            $played=preg_match('/^\s*\d+\s*[-–]\s*\d+\s*$/u',$score)===1;
            $rounds[$current]['games'][]=['home'=>$home,'away'=>$away,'score'=>$score,'date'=>$date,'homeLogo'=>$hl,'awayLogo'=>$al,'link'=>$link,'played'=>$played];
            if ($played) $rounds[$current]['hasResult']=true;
        }
    }
    foreach ($rounds as $id=>$round) if ($round['hasResult']) $selectedRound=$id;
    if ($selectedRound===null && $rounds) $selectedRound=array_key_last($rounds);
}

// Stilling. Siden kan have flere tabeller: i grundspillet én, efter vinterpausen mesterskabsspil og kvalifikations-/nedrykningsspil.
// Grundspillets stilling forsvinder fra a-liga.dk ved faseskiftet, så den gemmes løbende (cache/grundspil.json) og bruges bagefter
// som listen over sæsonens 10 A-Liga-hold.
$clubs=[]; $leagueTitle='Stilling'; $standingTables=[]; $grundspilSaved=null; $aligaLeagueIds=[];
$standingsHtml=aligaFetch('https://www.a-liga.dk/stilling/');
$standingPhase=function($title){ $t=mb_strtolower($title,'UTF-8');
    if(strpos($t,'grundspil')!==false) return 'grundspil';
    if(strpos($t,'mesterskab')!==false) return 'mesterskab';
    if(preg_match('/kvalifikation|nedrykning|oprykning|playoff/u',$t)) return 'kvalifikation';
    return 'andet'; };
$standingShort=['grundspil'=>'Grundspil','mesterskab'=>'Mesterskabsspil','kvalifikation'=>'Kvalifikationsspil','andet'=>''];
$standingSeason=function($title){ return preg_match('/(\d{4}\/\d{2})/',$title,$m)?$m[1]:''; };
if ($standingsHtml!==false) {
    $xp=aligaDom($standingsHtml);
    $col=function($row,$name) use ($xp){ return aligaText($xp,".//div[contains(concat(' ',normalize-space(@class),' '),' tr-col ') and contains(concat(' ',normalize-space(@class),' '),' ".$name." ')]",$row); };
    foreach($xp->query("//div[contains(concat(' ',normalize-space(@class),' '),' pool-score-wrap ')]") as $wrap) {
        $title=aligaText($xp,'./h2',$wrap); $rowsOut=[];
        foreach($xp->query(".//div[contains(concat(' ',normalize-space(@class),' '),' league-table ')]/div[contains(concat(' ',normalize-space(@class),' '),' table-row ')]",$wrap) as $row) {
            $cell=$xp->query(".//div[contains(concat(' ',normalize-space(@class),' '),' tr-col ') and contains(concat(' ',normalize-space(@class),' '),' club ')]",$row); $name=''; $logo='';
            if ($cell->length) { $name=trim($cell->item(0)->textContent); $img=$xp->query('.//img',$cell->item(0)); if ($img->length) { $logo=$img->item(0)->getAttribute('src'); $alt=trim($img->item(0)->getAttribute('alt')); if ($alt!=='') $name=$alt; } }
            $a=$xp->query('preceding-sibling::a[1]',$row); $url=$a->length?aligaAbs($a->item(0)->getAttribute('href')):'';
            if ($name!=='') $rowsOut[]=['rank'=>$col($row,'rank'),'name'=>$name,'logo'=>$logo,'matches'=>$col($row,'matches'),'goals'=>$col($row,'goals'),'vtu'=>$col($row,'vtu'),'points'=>$col($row,'points'),'url'=>$url,'line'=>aligaClass($row,'regular-line')];
        }
        if($rowsOut) $standingTables[]=['title'=>$title!==''?$title:'Stilling','phase'=>$standingPhase($title),'season'=>$standingSeason($title),'rows'=>$rowsOut];
    }
    // Ældre opbygning uden pool-score-wrap: alle rækker i én tabel.
    if(!$standingTables) {
        $rowsOut=[];
        foreach($xp->query("//div[contains(concat(' ',normalize-space(@class),' '),' league-table ')]/div[contains(concat(' ',normalize-space(@class),' '),' table-row ')]") as $row) {
            $cell=$xp->query(".//div[contains(concat(' ',normalize-space(@class),' '),' tr-col ') and contains(concat(' ',normalize-space(@class),' '),' club ')]",$row); $name=''; $logo='';
            if ($cell->length) { $name=trim($cell->item(0)->textContent); $img=$xp->query('.//img',$cell->item(0)); if ($img->length) { $logo=$img->item(0)->getAttribute('src'); $alt=trim($img->item(0)->getAttribute('alt')); if ($alt!=='') $name=$alt; } }
            $a=$xp->query('preceding-sibling::a[1]',$row); $url=$a->length?aligaAbs($a->item(0)->getAttribute('href')):'';
            if ($name!=='') $rowsOut[]=['rank'=>$col($row,'rank'),'name'=>$name,'logo'=>$logo,'matches'=>$col($row,'matches'),'goals'=>$col($row,'goals'),'vtu'=>$col($row,'vtu'),'points'=>$col($row,'points'),'url'=>$url,'line'=>aligaClass($row,'regular-line')];
        }
        if($rowsOut) $standingTables[]=['title'=>'Stilling','phase'=>'andet','season'=>'','rows'=>$rowsOut];
    }
}
$grundspilFile=aligaCacheDir()!==false?aligaCacheDir().'/grundspil.json':'';
$currentGrundspil=null; foreach($standingTables as $t) if($t['phase']==='grundspil') { $currentGrundspil=$t; break; }
if($currentGrundspil && $grundspilFile!=='') {
    // Gem grundspillet ved hver hentning, så den sidste udgave før faseskiftet er bevaret.
    $tmp=$grundspilFile.'.'.getmypid().'.tmp';
    if(@file_put_contents($tmp,json_encode($currentGrundspil+['saved'=>time()],JSON_UNESCAPED_UNICODE))!==false) @rename($tmp,$grundspilFile); else @unlink($tmp);
} elseif(!$currentGrundspil && $grundspilFile!=='' && is_file($grundspilFile)) {
    $g=json_decode((string)@file_get_contents($grundspilFile),true);
    $season=''; foreach($standingTables as $t) if($t['season']!=='') { $season=$t['season']; break; }
    if(is_array($g) && !empty($g['rows']) && ($season==='' || ($g['season']??'')==='' || $g['season']===$season)) $grundspilSaved=$g;
}
$clubIdOf=function($url){ return preg_match('/clubid=(\d+)/',(string)$url,$m)?$m[1]:''; };
if($currentGrundspil || count($standingTables)===1) {
    // Grundspil (eller kun én tabel): som hidtil.
    $first=$currentGrundspil?:$standingTables[0]; $clubs=$first['rows']; $leagueTitle=$first['title'];
} elseif($grundspilSaved) {
    // Efter faseskiftet: sæsonens A-Liga-hold fra det gemte grundspil, med placering i den nye fase.
    $leagueTitle=$standingTables[0]['title']??'Stilling';
    foreach($grundspilSaved['rows'] as $r) {
        $id=$clubIdOf($r['url']); $r['grundspilRank']=$r['rank'];
        foreach($standingTables as $t) foreach($t['rows'] as $pr) if(($id!=='' && $clubIdOf($pr['url'])===$id) || ($id==='' && $pr['name']===$r['name'])) {
            $r['phase']=$standingShort[$t['phase']]?:$t['title']; $r['rank']=$pr['rank']; $r['points']=$pr['points']; $r['matches']=$pr['matches']; $r['goals']=$pr['goals']; $r['vtu']=$pr['vtu']; break 2;
        }
        $clubs[]=$r;
    }
} else {
    // Ingen gemt grundspil: alle tabellers hold (kan omfatte 1. divisionshold i kvalifikationsspillet).
    $seen=[]; foreach($standingTables as $t) foreach($t['rows'] as $r) { $k=$clubIdOf($r['url'])?:$r['name']; if(isset($seen[$k])) continue; $seen[$k]=true; $r['phase']=$standingShort[$t['phase']]?:$t['title']; $clubs[]=$r; }
    $leagueTitle=$standingTables[0]['title']??'Stilling';
}
foreach($clubs as $c) { $id=$clubIdOf($c['url']); if($id!=='') $aligaLeagueIds[$id]=true; }
// Statistik: topscorere (A-Ligaens officielle liste), røde kort (optalt fra kampforløbene)
// og historik over mestre og pokalvindere (aliga-historik.php).
$statClubs=[];   // A-Ligaens clubid => ['name','logo'] fra stillingen
foreach($clubs as $club) if(preg_match('/clubid=(\d+)/',(string)$club['url'],$cm)) $statClubs[$cm[1]]=['name'=>$club['name'],'logo'=>$club['logo']];
$statClub=function($clubId) use ($statClubs){ return $statClubs[(string)$clubId]??['name'=>'','logo'=>'']; };
$statTopscorers=[]; $statTopError=false;
$statFrontHtml=aligaFetch('https://www.a-liga.dk/');
if($statFrontHtml===false) $statTopError=true;
else {
    $sx=aligaDom($statFrontHtml);
    $statIds=function($el){ return preg_match('/pressPlayerPageLink\((\d+)\s*,\s*\d+\s*,\s*(\d+)\)/',$el->getAttribute('onclick'),$m)?[$m[1],$m[2]]:['','']; };
    $rank=0;
    foreach($sx->query("//div[contains(concat(' ',normalize-space(@class),' '),' top3 ')]/div[contains(concat(' ',normalize-space(@class),' '),' topscorer ')]") as $el) {
        $rank++; [$pid,$cid]=$statIds($el);
        $statTopscorers[]=['rank'=>$rank,'name'=>aligaText($sx,".//div[@class='name']",$el),'clubId'=>$cid,'club'=>aligaText($sx,".//div[@class='club']",$el),'goals'=>(int)aligaText($sx,".//div[contains(@class,'goals')]",$el)];
    }
    foreach($sx->query("//div[contains(concat(' ',normalize-space(@class),' '),' topscorer-table ')]/div[contains(concat(' ',normalize-space(@class),' '),' table-row ')]") as $el) {
        [$pid,$cid]=$statIds($el);
        $statTopscorers[]=['rank'=>(int)aligaText($sx,".//div[contains(@class,'rank')]",$el),'name'=>trim(preg_replace('/\s+/u',' ',aligaText($sx,".//div[contains(@class,'player')]",$el))),'clubId'=>$cid,'club'=>'','goals'=>(int)aligaText($sx,".//div[contains(@class,'goals')]",$el)];
    }
    foreach($statTopscorers as &$ts) { $c=$statClub($ts['clubId']); if($ts['club']==='') $ts['club']=$c['name']; $ts['logo']=$c['logo']; }
    unset($ts);
    if(!$statTopscorers) $statTopError=true;
}
// Røde kort: gennemgå kampforløbet for alle spillede A-Liga-kampe i sæsonen.
$statRedPlayers=[]; $statTeamCards=[]; $statGoalPlayers=[]; $statMatchUrls=[]; $statMatchesRead=0;
foreach($rounds as $round) foreach($round['games'] as $g) if(!empty($g['played']) && $g['link']!=='') $statMatchUrls[]=$g['link'];
$statMatchUrls=array_values(array_unique($statMatchUrls));
aligaPrefetch($statMatchUrls);
$statCardTypes=['icon_card_red'=>'red','icon_card_yellowred'=>'yellowred','icon_card_yellow'=>'yellow'];
foreach($statMatchUrls as $url) {
    $html=aligaFetch($url); if($html===false) continue; $statMatchesRead++;
    $mx=aligaDom($html);
    foreach($mx->query("//div[contains(@class,'match-events-table')]/div[contains(concat(' ',normalize-space(@class),' '),' table-row ')]") as $row) {
        $img=$mx->query(".//div[@class='icon']/img",$row)->item(0); if(!$img) continue;
        $icon=basename($img->getAttribute('src'),'.svg');
        $type=$statCardTypes[$icon]??(in_array($icon,['icon_ball','icon_penalty'],true)?'goal':null); if(!$type) continue;
        $a=$mx->query(".//div[contains(concat(' ',normalize-space(@class),' '),' in ')]//a[contains(@href,'playerId=')]",$row)->item(0); if(!$a) continue;
        parse_str((string)parse_url(html_entity_decode($a->getAttribute('href')),PHP_URL_QUERY),$q);
        $pid=(string)($q['playerId']??''); $cid=(string)($q['clubid']??''); $name=trim(preg_replace('/\s+/u',' ',$a->textContent));
        if($type==='goal') { // mål pr. spiller (selvmål tæller ikke), bruges til klubbens topscorer
            if(!isset($statGoalPlayers[$pid])) $statGoalPlayers[$pid]=['playerId'=>$pid,'name'=>$name,'clubId'=>$cid,'goals'=>0];
            $statGoalPlayers[$pid]['goals']++; continue;
        }
        if(!isset($statTeamCards[$cid])) $statTeamCards[$cid]=['clubId'=>$cid,'red'=>0,'yellow'=>0];
        if($type==='yellow') { $statTeamCards[$cid]['yellow']++; continue; }
        $statTeamCards[$cid]['red']++;
        if(!isset($statRedPlayers[$pid])) $statRedPlayers[$pid]=['name'=>$name,'clubId'=>$cid,'red'=>0,'yellowred'=>0];
        $statRedPlayers[$pid]['red']++; if($type==='yellowred') $statRedPlayers[$pid]['yellowred']++;
    }
}
foreach($statRedPlayers as &$rp) { $c=$statClub($rp['clubId']); $rp['club']=$c['name']; $rp['logo']=$c['logo']; } unset($rp);
// Alle A-Liga-hold med i holdtabellen, også dem uden kort.
foreach($statClubs as $cid=>$c) if(!isset($statTeamCards[$cid])) $statTeamCards[$cid]=['clubId'=>$cid,'red'=>0,'yellow'=>0];
foreach($statTeamCards as &$tc) { $c=$statClub($tc['clubId']); $tc['club']=$c['name']; $tc['logo']=$c['logo']; } unset($tc);
$statTeamCards=array_filter($statTeamCards,function($t){return $t['club']!=='';});
usort($statRedPlayers,function($a,$b){return [$b['red'],$a['name']]<=>[$a['red'],$b['name']];});
usort($statTeamCards,function($a,$b){return [$b['red'],$b['yellow'],$a['club']]<=>[$a['red'],$a['yellow'],$b['club']];});
// Historik
$statHistory=is_file(__DIR__.'/aliga-historik.php')?require __DIR__.'/aliga-historik.php':['mestre'=>[],'pokal'=>[]];
$statTitleCount=function($rows,$col){ $n=[]; foreach($rows as $r) $n[$r[$col]]=($n[$r[$col]]??0)+1; arsort($n); return $n; };
$statLeagueTitles=$statTitleCount($statHistory['mestre'],1); $statCupTitles=$statTitleCount($statHistory['pokal'],1);

// UEFA Women's Europa Cup – klubber, runder og kampe.
$europaTeams=[]; $europaMatches=[]; $europaActiveIds=[]; $europaStatusKnown=false; $europaError=false;
$europaTeamsUrl='https://comp.uefa.com/v2/teams?competitionId=2027&limit=50&offset=0&phase=ALL&seasonYear=2027';
$europaDrawsUrl='https://fsp-draw-service.uefa.com/v1/draws?competitionId=2027&optionalFields=CITY%2CROUNDS&seasonYear=2027';
$europaTeamsBody=aligaFetchUefa($europaTeamsUrl);
$europaDrawsBody=aligaFetchUefa($europaDrawsUrl);
$europaTeamsData=$europaTeamsBody!==false?json_decode($europaTeamsBody,true):null;
$europaDrawsData=$europaDrawsBody!==false?json_decode($europaDrawsBody,true):null;
if(is_array($europaTeamsData)) {
    $teamList=$europaTeamsData['data']??$europaTeamsData['teams']??$europaTeamsData;
    if(is_array($teamList)&&isset($teamList['teams'])&&is_array($teamList['teams'])) $teamList=$teamList['teams'];
    if(is_array($teamList)) foreach($teamList as $t) {
        if(!is_array($t)||empty($t['id'])) continue; $id=(string)$t['id'];
        $europaTeams[$id]=['id'=>$id,'name'=>(string)($t['internationalName']??$t['translations']['displayName']['EN']??''),'country'=>(string)($t['translations']['countryName']['EN']??''),'countryCode'=>(string)($t['countryCode']??''),'logo'=>(string)($t['logoUrl']??$t['mediumLogoUrl']??'')];
    }
}
$europaRounds=[];
if(is_array($europaDrawsData)) {
    $drawList=$europaDrawsData['data']??$europaDrawsData['draws']??$europaDrawsData;
    if(is_array($drawList)) foreach($drawList as $draw) if(is_array($draw)) foreach(($draw['rounds']??[]) as $dr) {
        if(!is_array($dr)) continue; $meta=$dr['round']??[]; if(!is_array($meta)) $meta=[];
        $order=(int)($meta['orderInCompetition']??$dr['orderInCompetition']??0); $status=strtoupper((string)($meta['status']??''));
        $teams=array_values(array_unique(array_map('strval',(array)($meta['teams']??[]))));
        $from=substr((string)($meta['dateFrom']??''),0,10); $to=substr((string)($meta['dateTo']??''),0,10);
        $name=(string)($meta['translations']['name']['EN']??$meta['metaData']['name']??'');
        if($order>0) { $europaRounds[]=['order'=>$order,'status'=>$status,'teams'=>$teams,'from'=>$from,'to'=>$to,'name'=>$name,'groups'=>(array)($dr['result']['groups']??[])]; $europaRoundDiagnostics[]=['order'=>$order,'name'=>$name,'status'=>$status,'teamCount'=>count($teams),'from'=>$from,'to'=>$to,'teamIds'=>$teams]; }
    }
}
usort($europaRounds,function($a,$b){return $a['order']<=>$b['order'];});
// Status er udledt fra den første fremtidige runde med hold. I draws.json er status på round.status.
foreach($europaRounds as $r) if($r['status']==='UPCOMING' && count($r['teams'])>0) { foreach($r['teams'] as $id) $europaActiveIds[$id]=true; $europaStatusKnown=true; break; }
// Hent kampe pr. runde, men log HTTP-status, JSON-form og antal for hver forespørgsel.
$europaMatchSeen=[];
foreach($europaRounds as $r) {
    if($r['from']===''||$r['to']==='') continue;
    $url='https://match.uefa.com/v5/matches?competitionId=2027&fromDate='.rawurlencode($r['from']).'&limit=50&offset=0&order=ASC&phase=ALL&seasonYear=2027&toDate='.rawurlencode($r['to']).'&utcOffset=1';
    $body=aligaFetchUefa($url);
    if($body===false) continue; $data=json_decode($body,true); if(!is_array($data)) continue;
    $ml=$data['data']??$data['matches']??$data; if(is_array($ml)&&isset($ml['matches'])&&is_array($ml['matches'])) $ml=$ml['matches']; if(!is_array($ml)) continue;
    foreach($ml as $m) {
        if(!is_array($m)) continue; $home=$m['homeTeam']??[]; $away=$m['awayTeam']??[]; if(!is_array($home)||!is_array($away)) continue;
        $date=(string)($m['kickOffTime']['dateTime']??$m['kickOffTime']['date']??''); $id=(string)($m['id']??''); if($id==='') $id=implode('|',[(string)($home['id']??''),(string)($away['id']??''),$date]); if(isset($europaMatchSeen[$id])) continue; $europaMatchSeen[$id]=true;
        $score=$m['score']['regular']??$m['score']['total']??[]; if(!is_array($score)) $score=[];
        $europaMatches[]=['homeId'=>(string)($home['id']??''),'awayId'=>(string)($away['id']??''),'home'=>(string)($home['internationalName']??$home['translations']['displayName']['EN']??''),'away'=>(string)($away['internationalName']??$away['translations']['displayName']['EN']??''),'homeLogo'=>(string)($home['logoUrl']??$home['mediumLogoUrl']??''),'awayLogo'=>(string)($away['logoUrl']??$away['mediumLogoUrl']??''),'date'=>$date,'status'=>strtoupper((string)($m['status']??'')),'homeScore'=>$score['home']??null,'awayScore'=>$score['away']??null,'round'=>(string)($m['round']['metaData']['name']??$m['round']['translations']['name']['EN']??$r['name']),'groupId'=>(string)($m['group']['id']??$m['groupId']??''),'roundId'=>(string)($m['round']['id']??$m['roundId']??'')];
    }
}
usort($europaMatches,function($a,$b){return strcmp($a['date'],$b['date']);});
// Udled kommende modstandere fra UEFA's bracket-data. Ingen klub-ID'er,
// navne eller kampparringer vedligeholdes manuelt.
$europaTeamUpcoming=[];
$europaTeamNameById=[];
foreach($europaTeams as $id=>$team) $europaTeamNameById[(string)$id]=$team['name'];

// Find vinderen af en afsluttet to-benet kamp ud fra UEFA's kampresultater.
$europaGroupWinner=function($group) use ($europaMatches) {
    $groupId=(string)($group['groupId']??'');
    $ids=[]; $goals=[]; $played=0;
    // Prefer the actual participants in UEFA's match feed. This also resolves
    // placeholder team IDs in future-round draw slots once fixtures are published.
    foreach($europaMatches as $match) {
        $sameGroup=($groupId!=='' && (string)($match['groupId']??'')===$groupId);
        if(!$sameGroup) continue;
        $home=(string)$match['homeId']; $away=(string)$match['awayId'];
        if($home===''||$away===''||!is_numeric($match['homeScore'])||!is_numeric($match['awayScore'])) continue;
        if(!in_array($match['status'],['FINISHED','AWARDED'],true)) continue;
        if(!isset($goals[$home])) $goals[$home]=0;
        if(!isset($goals[$away])) $goals[$away]=0;
        $goals[$home]+=(int)$match['homeScore']; $goals[$away]+=(int)$match['awayScore']; $played++;
    }
    // Older UEFA match responses may omit groupId; then use the actual team IDs
    // in the draw slots (works for rounds whose slots are already populated).
    if($played===0) {
        foreach(($group['teamSlots']??[]) as $slot) foreach(($slot['teamIds']??[]) as $id) {
            $id=(string)$id; if($id!=='') $ids[]=$id;
        }
        $ids=array_values(array_unique($ids));
        if(count($ids)!==2) return null;
        $goals=[$ids[0]=>0,$ids[1]=>0];
        foreach($europaMatches as $match) {
            $home=(string)$match['homeId']; $away=(string)$match['awayId'];
            if(!in_array($home,$ids,true)||!in_array($away,$ids,true)) continue;
            if(!is_numeric($match['homeScore'])||!is_numeric($match['awayScore'])) continue;
            if(!in_array($match['status'],['FINISHED','AWARDED'],true)) continue;
            $goals[$home]+=(int)$match['homeScore']; $goals[$away]+=(int)$match['awayScore']; $played++;
        }
    }
    if($played===0 || count($goals)!==2) return null;
    $teamIds=array_keys($goals);
    if($goals[$teamIds[0]]===$goals[$teamIds[1]]) return null;
    return $goals[$teamIds[0]]>$goals[$teamIds[1]]?$teamIds[0]:$teamIds[1];
};

// UEFA's draw order places the winners of each adjacent pair of ties in
// the next round's bracket group (groups 1+2, 3+4, etc.). The same rule
// applies from quarter-finals to semi-finals and from semi-finals to final.
foreach($europaRounds as $roundIndex=>$round) {
    if($round['status']!=='UPCOMING') continue;
    $previous=$europaRounds[$roundIndex-1]??null;
    foreach(($round['groups']??[]) as $group) {
        $groupOrder=(int)($group['numOrder']??0);
        $opponentId=null;
        if($previous && $groupOrder>0) {
            $previousGroups=array_values($previous['groups']??[]);
            $firstIndex=($groupOrder-1)*2;
            $winnerA=isset($previousGroups[$firstIndex])?$europaGroupWinner($previousGroups[$firstIndex]):null;
            $winnerB=isset($previousGroups[$firstIndex+1])?$europaGroupWinner($previousGroups[$firstIndex+1]):null;
            if($winnerA!==null && $winnerB!==null) {
                $opponentIdByTeam=[$winnerA=>$winnerB,$winnerB=>$winnerA];
                foreach([$winnerA,$winnerB] as $teamId) {
                    if(!isset($europaTeamUpcoming[$teamId])) {
                        $europaTeamUpcoming[$teamId]=[
                            'round'=>$round['name'],'from'=>$round['from'],'to'=>$round['to'],
                            'opponent'=>$europaTeamNameById[$opponentIdByTeam[$teamId]]??'',
                            'opponentId'=>$opponentIdByTeam[$teamId]
                        ];
                    }
                }
            }
        }
    }
    // If the previous-round winner cannot yet be established from final
    // UEFA scores, retain the official participant list but do not guess.
    foreach($round['teams'] as $teamId) {
        $teamId=(string)$teamId;
        if(!isset($europaTeamUpcoming[$teamId])) {
            $europaTeamUpcoming[$teamId]=[
                'round'=>$round['name'],'from'=>$round['from'],'to'=>$round['to'],
                'opponent'=>'','opponentId'=>null
            ];
        }
    }
}
// Dansk kluboversigt: vis seneste opnåede/næste runde ud fra UEFA's draw-data.
$europaDanishTeams=[];
foreach($europaTeams as $teamId=>$team) {
    if($team['countryCode']!=='DEN') continue;
    $lastRound=null; $nextRound=null;
    foreach($europaRounds as $round) {
        if(in_array((string)$teamId,$round['teams'],true)) {
            if($round['status']==='UPCOMING') { $nextRound=$round['name']; break; }
            $lastRound=$round['name'];
        }
    }
    $active=isset($europaActiveIds[$teamId]);
    $progress=$active ? ('Næste: '.($nextRound?:'Næste runde')) : ($lastRound ? ('Nåede: '.$lastRound) : 'Deltog');
    $europaDanishTeams[]=$team+['progress'=>$progress,'active'=>$active];
}

// Byg et komplet, dynamisk turneringstræ ud fra UEFA's draw-grupper og kampfeed.
// Ukendte pladser vises som vinderen af den foregående kamp – aldrig som gættede klubber.
$europaBracket=['left'=>[],'right'=>[],'final'=>null,'roundNames'=>[]];
$europaGroupsByRound=[];
foreach($europaRounds as $round) {
    // Women’s Europa Cup knockout tree: Round of 16 through the final.
    // Earlier qualifying rounds remain available in the club/match views.
    if(!in_array((int)($round['order']??0),[3,4,5,6],true)) continue;
    $groups=array_values($round['groups']??[]);
    usort($groups,function($a,$b){return (int)($a['numOrder']??0)<=>(int)($b['numOrder']??0);});
    $europaGroupsByRound[]=['round'=>$round,'groups'=>$groups];
}
foreach($europaGroupsByRound as $ri=>$roundPack) {
    $round=$roundPack['round']; $groups=$roundPack['groups'];
    if(!$groups) continue;
    $europaBracket['roundNames'][(string)$ri]=$round['name']?:('Runde '.($ri+1));
    foreach($groups as $gi=>$group) {
        $slots=array_values($group['teamSlots']??[]);
        usort($slots,function($a,$b){return (int)($a['positionInGroup']??0)<=>(int)($b['positionInGroup']??0);});
        $participants=[];
        if($ri===0) {
            foreach($slots as $slot) {
                $id=(string)(($slot['teamIds'][0]??''));
                $team=$europaTeams[$id]??null;
                $participants[]=['id'=>$id,'name'=>$team['name']??'Ukendt hold','logo'=>$team['logo']??'','countryCode'=>$team['countryCode']??''];
            }
        } else {
            $previous=$europaGroupsByRound[$ri-1]['groups']??[];
            $first=($gi)*2;
            foreach([$first,$first+1] as $prevIndex) {
                $winner=isset($previous[$prevIndex])?$europaGroupWinner($previous[$prevIndex]):null;
                if($winner!==null) {
                    $team=$europaTeams[(string)$winner]??null;
                    $participants[]=['id'=>(string)$winner,'name'=>$team['name']??'Vinder','logo'=>$team['logo']??'','countryCode'=>$team['countryCode']??''];
                } else {
                    $prevGroup=$previous[$prevIndex]??null;
                    $prevOrder=(int)($prevGroup['numOrder']??($prevIndex+1));
                    $prevRoundName=$europaGroupsByRound[$ri-1]['round']['name']??'forrige runde';
                    $participants[]=['id'=>'','name'=>'Vinder af '.($prevRoundName?:'kamp').' '.$prevOrder,'logo'=>'','countryCode'=>''];
                }
            }
        }
        $groupId=(string)($group['groupId']??'');
        // UEFA's match feed does not expose groupId consistently across all
        // match phases. For groups with known draw participants, also match
        // fixtures by the two team IDs; this is especially important for the
        // already-played Round of 16 ties.
        $groupTeamIds=[];
        foreach($slots as $slot) foreach(($slot['teamIds']??[]) as $slotTeamId) {
            $slotTeamId=(string)$slotTeamId;
            if($slotTeamId!=='' && !preg_match('/^26142[0-9]+$/',$slotTeamId)) $groupTeamIds[]=$slotTeamId;
        }
        $groupTeamIds=array_values(array_unique($groupTeamIds));
        $groupMatches=[];
        foreach($europaMatches as $match) {
            $sameGroup=($groupId!=='' && (string)($match['groupId']??'')===$groupId);
            $homeId=(string)($match['homeId']??''); $awayId=(string)($match['awayId']??'');
            $sameTeams=(count($groupTeamIds)===2 && in_array($homeId,$groupTeamIds,true) && in_array($awayId,$groupTeamIds,true));
            if($sameGroup || $sameTeams) $groupMatches[]=$match;
        }
        usort($groupMatches,function($a,$b){return strcmp((string)($a['date']??''),(string)($b['date']??''));});
        // Hvis UEFA allerede har offentliggjort de faktiske deltagere i matchfeedet,
        // brug dem frem for draw-pladsholderne.
        if($groupMatches) {
            $actual=[];
            foreach($groupMatches as $match) foreach([['id'=>$match['homeId'],'name'=>$match['home'],'logo'=>$match['homeLogo']],['id'=>$match['awayId'],'name'=>$match['away'],'logo'=>$match['awayLogo']]] as $part) {
                if($part['id']!=='' && !isset($actual[$part['id']])) { $teamInfo=$europaTeams[(string)$part['id']]??[]; $part['countryCode']=$teamInfo['countryCode']??''; $actual[$part['id']]=$part; }
            }
            if(count($actual)>=2) $participants=array_values(array_slice($actual,0,2,true));
        }
        $node=['round'=>$round['name'],'order'=>(int)($group['numOrder']??($gi+1)),'groupId'=>$groupId,'participants'=>$participants,'matches'=>$groupMatches];
        if($ri===count($europaGroupsByRound)-1) $europaBracket['final']=$node;
        elseif($ri===count($europaGroupsByRound)-2) { if($gi===0) $europaBracket['left']['semi']=$node; else $europaBracket['right']['semi']=$node; }
        elseif($ri===count($europaGroupsByRound)-3) { if($gi<2) $europaBracket['left']['quarter'][]=$node; else $europaBracket['right']['quarter'][]=$node; }
        elseif($ri===count($europaGroupsByRound)-4) { if($gi<4) $europaBracket['left']['round16'][]=$node; else $europaBracket['right']['round16'][]=$node; }
    }
}
// UEFA's draw group ordering is chronological; orient the right half toward the centre.
$europaBracket['right']['round16']=array_reverse($europaBracket['right']['round16']??[]);
$europaBracket['right']['quarter']=array_reverse($europaBracket['right']['quarter']??[]);
$europaError=empty($europaTeams);


// KvindePokalen 2026/27 – alle hold og kampe fra DBU's samlede kampprogram.
// DR-siden er den ønskede brugerreference; DBU's offentlige kampprogram bruges
// som struktureret kilde til kampene, da det indeholder kampnummer, runde og resultat.
$pokalTeams=[]; $pokalMatches=[]; $pokalError=false; $pokalSourceUrl='https://www.dr.dk/sporten/resultater/fodbold/kvinder-pokalturnering';
// DBU's aktuelle offentlige puljeside indeholder hele kampprogrammet.
// Prøv den nye DBU-adresse først og behold de ældre adresser som fallback.
$pokalDataUrls=[
    'https://dbu.dk/resultater/pulje/509043/kampprogramFuld',
    'https://www.dbu.dk/resultater/pulje/509043/kampprogramFuld',
    'https://dbu.dk/resultater/pulje/509043',
    'https://www.dbu.dk/resultater/pulje/509043',
    'https://dommer.dbu.dk/resultater/pulje/509043/kampprogramFuld',
    'https://dommer.dbu.dk/resultater/pulje/509043'
];
$pokalHtml=false; $pokalDataUrl='';
foreach($pokalDataUrls as $candidateUrl) {
    $candidateHtml=aligaFetch($candidateUrl);
    // DBU's page can have the competition title in the document title or page body.
    if($candidateHtml!==false && (stripos($candidateHtml,'KvindePokalen')!==false || stripos($candidateHtml,'509043')!==false)) {
        $pokalHtml=$candidateHtml; $pokalDataUrl=$candidateUrl; break;
    }
}
if($pokalHtml===false) { $pokalError=true; }
else {
    $pokalXp=aligaDom($pokalHtml); $currentRound='Runde'; $today=(new DateTime('today',new DateTimeZone('Europe/Copenhagen')))->format('Y-m-d');
    $rows=$pokalXp->query('//table//tr');
    foreach($rows as $tr) {
        $cells=$pokalXp->query('./th|./td',$tr);
        $vals=[]; foreach($cells as $cell) $vals[]=trim(preg_replace('/\\s+/u',' ',$cell->textContent));
        $rowText=trim(preg_replace('/\\s+/u',' ',$tr->textContent));
        if($rowText!=='' && preg_match('/^(Runde\\s*\\d+|1\\.?\\s*omgang|2\\.?\\s*omgang|3\\.?\\s*omgang|4\\.?\\s*omgang|Kvartfinale|Semifinale|Finale)/iu',$rowText)) {
            $currentRound=$rowText;
            continue;
        }
        if(count($vals)<5) continue;

        // DBU's current responsive markup may prepend empty cells or put the match number in a link.
        // Locate the match number, date and time instead of assuming fixed column indexes.
        $rowHtml=''; foreach($cells as $cell) $rowHtml.=' '.$cell->C14N();
        $matchId='';
        foreach($vals as $v) if(preg_match('/^\\s*(\\d{5,})\\s*$/u',$v,$im)) { $matchId=$im[1]; break; }
        if($matchId==='' && preg_match('/(?:kamp|match)[^0-9]{0,20}(\\d{5,})/iu',$rowHtml,$im)) $matchId=$im[1];
        if($matchId==='') continue;

        $dateIndex=-1; $dateText=''; $date='';
        foreach($vals as $i=>$v) {
            // DBU uses dates such as "ons.10-03 2027". Capture day/month/year
            // consistently, including the weekday prefix and optional dots.
            if(preg_match('/(?:^|[^0-9])(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})(?:\D|$)/u',$v,$dm)
                || preg_match('/(?:^|[^0-9])(\d{1,2})[.\/-](\d{1,2})\s+(\d{4})(?:\D|$)/u',$v,$dm)) {
                $dateIndex=$i; $dateText=$v;
                $day=(int)$dm[1]; $month=(int)$dm[2]; $year=(int)$dm[3];
                if(checkdate($month,$day,$year)) $date=sprintf('%04d-%02d-%02d',$year,$month,$day);
                break;
            }
        }
        if($dateIndex<0) continue;
        $time=''; $timeIndex=-1;
        for($i=$dateIndex+1;$i<count($vals);$i++) if(preg_match('/^\\s*(\\d{1,2}:\\d{2})\\s*$/u',$vals[$i],$tm)) { $time=$tm[1]; $timeIndex=$i; break; }
        // Normally the home and away columns immediately follow date and time.
        $teamCells=[];
        for($i=$dateIndex+1;$i<count($vals);$i++) {
            $v=trim($vals[$i]);
            if($v==='' || preg_match('/^\\d{1,2}:\\d{2}$/u',$v)) continue;
            if(preg_match('/^(HHT|UHT|AFB|TAB|AAB|W\\.?O\\.?|\\d+\\s*[-–:]\\s*\\d+)$/iu',$v)) continue;
            $teamCells[]=$v;
        }
        if(count($teamCells)<2) continue;
        $home=$teamCells[0]; $away=$teamCells[1];
        // The result is usually the final visible cell; fall back to the last score/status token in the row.
        $result='';
        // Kampstart (fx 15:00) må ikke læses som et resultat (15-0).
        for($i=count($vals)-1;$i>$dateIndex;$i--) {
            if($i===$timeIndex) continue;
            $cand=trim($vals[$i]);
            if(preg_match('/^\\d{1,2}:\\d{2}$/u',$cand)) continue;
            if(preg_match('/^(\\d+\\s*[-–]\\s*\\d+|HHT|UHT|AFB|TAB|AAB|W\\.?O\\.?)$/iu',$cand)) { $result=$cand; break; }
        }
        if($home===''||$away===''||strcasecmp($home,'Oversidder')===0||strcasecmp($away,'Oversidder')===0) continue;
        $scoreHome=null; $scoreAway=null;
        if(preg_match('/(\\d+)\\s*[-–]\\s*(\\d+)/u',$result,$sm)) { $scoreHome=(int)$sm[1]; $scoreAway=(int)$sm[2]; }
        // Fremtidige kampe må ikke klassificeres som spillede, selv hvis kildens scorefelt er udfyldt.
        $hasResult=($scoreHome!==null&&$scoreAway!==null)||preg_match('/^(HHT|UHT|AFB|TAB|AAB|W\\.?O\\.?)$/iu',$result);
        $played=($date!=='' && $date<=$today && $hasResult);
        $match=['id'=>$matchId,'date'=>$date,'dateText'=>$dateText,'time'=>$time,'home'=>$home,'away'=>$away,'homeScore'=>$scoreHome,'awayScore'=>$scoreAway,'result'=>$result,'played'=>(bool)$played,'round'=>$currentRound];
        $pokalMatches[]=$match;
        foreach([$home,$away] as $name) {
            if(!isset($pokalTeams[$name])) $pokalTeams[$name]=['id'=>$name,'name'=>$name,'matches'=>0,'lastRound'=>'','active'=>false,'progress'=>'Status afventer'];
            $pokalTeams[$name]['matches']++;
            if($played) $pokalTeams[$name]['lastRound']=$currentRound;
        }
    }
    if(!$pokalMatches) $pokalError=true;
    foreach($pokalTeams as $name=>&$team) {
        foreach($pokalMatches as $match) if(($match['home']===$name||$match['away']===$name)&&!$match['played']&&$match['date']!==''&&$match['date']>=$today) { $team['active']=true; break; }
        $team['progress']=$team['active']?'Fortsat med':($team['lastRound']!==''?'Nåede: '.$team['lastRound']:'Status afventer');
    }
    unset($team);
    uasort($pokalTeams,function($a,$b){ if($a['active']!==$b['active']) return $a['active']?-1:1; return strnatcasecmp($a['name'],$b['name']); });
    usort($pokalMatches,function($a,$b){return strcmp($a['date'].' '.$a['time'],$b['date'].' '.$b['time']);});
}


// Holdoversigt for A-Ligaen med kampe på tværs af turneringer.
$aligaTeamOverview=[]; $aligaTeamMatches=[];
$overviewToday=new DateTime('today',new DateTimeZone('Europe/Copenhagen'));
$overviewLimit=(clone $overviewToday)->modify('+3 months');
$overviewParseDate=function($raw) use ($overviewToday) {
    $raw=trim((string)$raw); if($raw==='') return '';
    if(preg_match('/(?:^|[^0-9])(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})(?:\D|$)/u',$raw,$m) || preg_match('/(?:^|[^0-9])(\d{1,2})[.\/-](\d{1,2})\s+(\d{4})(?:\D|$)/u',$raw,$m)) {
        $d=(int)$m[1];$mo=(int)$m[2];$y=(int)$m[3]; return checkdate($mo,$d,$y)?sprintf('%04d-%02d-%02d',$y,$mo,$d):'';
    }
    // A-Ligaens kampdato kan også stå med danske månedsnavne, fx "29. nov. 2026".
    if(preg_match('/(?:^|[^0-9])(\d{1,2})\.?\s*(jan(?:uar)?|feb(?:ruar)?|mar(?:ts)?|apr(?:il)?|maj|jun(?:i)?|jul(?:i)?|aug(?:ust)?|sep(?:tember)?|okt(?:ober)?|nov(?:ember)?|dec(?:ember)?)\.?\s+(\d{4})/iu',$raw,$m)) {
        $months=['jan'=>1,'feb'=>2,'mar'=>3,'apr'=>4,'maj'=>5,'jun'=>6,'jul'=>7,'aug'=>8,'sep'=>9,'okt'=>10,'nov'=>11,'dec'=>12];
        $mon=mb_strtolower(substr($m[2],0,3),'UTF-8');$d=(int)$m[1];$y=(int)$m[3];$mo=$months[$mon]??0;
        return $mo&&checkdate($mo,$d,$y)?sprintf('%04d-%02d-%02d',$y,$mo,$d):'';
    }
    $ts=strtotime($raw); return $ts!==false?date('Y-m-d',$ts):'';
};
$overviewAddMatch=function($m) use (&$aligaTeamMatches,$overviewToday,$overviewLimit) {
    if(empty($m['home'])||empty($m['away'])) return;
    $date=substr((string)($m['date']??''),0,10);
    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) return;
    $today=$overviewToday->format('Y-m-d'); $limit=$overviewLimit->format('Y-m-d');
    $hasScore=isset($m['homeScore'],$m['awayScore']) && $m['homeScore']!==null && $m['awayScore']!==null;
    $played=in_array(strtoupper((string)($m['status']??'')),['FINISHED','AWARDED'],true) || (!empty($m['played']) && $date<=$today);
    $aligaTeamMatches[]=[
      'id'=>(string)($m['id']??''),'date'=>$date,'time'=>(string)($m['time']??''),
      'home'=>(string)$m['home'],'away'=>(string)$m['away'],
      // Kommende kampe vises aldrig med score, uanset hvad kilden indeholder.
      'homeScore'=>$played?($m['homeScore']??null):null,'awayScore'=>$played?($m['awayScore']??null):null,
      'played'=>$played,'competition'=>(string)($m['competition']??''),'round'=>(string)($m['round']??''),
      'homeLogo'=>(string)($m['homeLogo']??''),'awayLogo'=>(string)($m['awayLogo']??'')
    ];
};
// A-Liga-kampe
foreach($rounds as $round) foreach($round['games'] as $g) {
    $date=$overviewParseDate($g['date']??''); $score=(string)($g['score']??''); $sh=null;$sa=null;
    // A-Ligaens scorefelt kan også indeholde kampstart som fx 15:00.
    // Kun et egentligt resultat med bindestreg må blive til målscore.
    if(preg_match('/^\s*(\d+)\s*[-–]\s*(\d+)\s*$/u',$score,$sm)) {$sh=(int)$sm[1];$sa=(int)$sm[2];}
    $isFinished=($date!=='' && $date<=$overviewToday->format('Y-m-d') && $sh!==null && !empty($g['played']));
    if($date!=='') $overviewAddMatch(['id'=>'liga|'.($g['home']??'').'|'.($g['away']??'').'|'.$date,'date'=>$date,'time'=>'','home'=>$g['home']??'','away'=>$g['away']??'','homeScore'=>$isFinished?$sh:null,'awayScore'=>$isFinished?$sa:null,'played'=>$isFinished,'competition'=>'A-Liga','round'=>$round['label']??'','homeLogo'=>$g['homeLogo']??'','awayLogo'=>$g['awayLogo']??'']);
}
// Pokal
foreach($pokalMatches as $m) {$m['competition']='KvindePokalen';$overviewAddMatch($m);}
// Champions League og Europa Cup
foreach($clHoldMatches as $m) {$m['competition']="UEFA Women's Champions League";$overviewAddMatch($m);}
foreach($europaMatches as $m) {$m['competition']="UEFA Women's Europa Cup";$overviewAddMatch($m);}
// Teamnavne fra stillingen er den autoritative liste over A-Liga-hold.
$overviewNorm=function($name) { $raw=trim((string)$name); $n=function_exists('mb_strtolower')?mb_strtolower($raw,'UTF-8'):strtolower($raw); $n=strtr($n,['æ'=>'ae','ø'=>'oe','å'=>'aa']); $n=preg_replace('/\b(women|women\x27s|kvinder|kvindefodbold|wfc|fc|if|bk|boldklub|fodbold)\b/u',' ',$n); return preg_replace('/[^a-z0-9]+/u','', $n); };
foreach($clubs as $club) {
    $name=(string)$club['name']; $key=$overviewNorm($name); if($key==='') continue;
    $aligaTeamOverview[$key]=['id'=>$key,'name'=>$name,'logo'=>(string)($club['logo']??''),'matches'=>0,'played'=>0,'upcoming'=>0];
}
foreach($aligaTeamOverview as $key=>&$team) {
    foreach($aligaTeamMatches as $m) {
        $homeKey=$overviewNorm($m['home']);$awayKey=$overviewNorm($m['away']);
        $isHome=($homeKey===$key || (strlen($key)>=5 && strlen($homeKey)>=5 && (strpos($homeKey,$key)!==false || strpos($key,$homeKey)!==false)));
        $isAway=($awayKey===$key || (strlen($key)>=5 && strlen($awayKey)>=5 && (strpos($awayKey,$key)!==false || strpos($key,$awayKey)!==false)));
        if($isHome||$isAway) { $team['matches']++; if($m['played']) $team['played']++; elseif($m['date']>=$overviewToday->format('Y-m-d') && $m['date']<=$overviewLimit->format('Y-m-d')) $team['upcoming']++; }
    }
}
unset($team);
// Status i Pokal, CL og EL for hvert A-Liga-hold (samme status som på de respektive faner).
// Eksakt navnematch foretrækkes, så fx et 2.-hold ikke forveksles med førsteholdet.
$overviewCompStatus=function($key,$entries) use ($overviewNorm) {
    $exact=[]; $fuzzy=[];
    foreach($entries as $e) {
        $k=$overviewNorm($e['name']); if($k==='') continue;
        if($k===$key) $exact[]=$e;
        elseif(strlen($key)>=5 && strlen($k)>=5 && (strpos($k,$key)!==false || strpos($key,$k)!==false)) $fuzzy[]=$e;
    }
    $hits=$exact?:$fuzzy; if(!$hits) return null;
    foreach($hits as $e) if($e['active']) return ['active'=>true,'text'=>$e['text']];
    return ['active'=>false,'text'=>$hits[0]['text']];
};
$overviewPokalEntries=[]; foreach($pokalTeams as $t) $overviewPokalEntries[]=['name'=>$t['name'],'active'=>!empty($t['active']),'text'=>$t['progress']];
$overviewClEntries=[]; foreach($clHoldTeams as $t) if(($t['countryCode']??'')==='DEN') $overviewClEntries[]=['name'=>$t['name'],'active'=>!empty($t['active']),'text'=>$t['progress']];
$overviewElEntries=[]; foreach($europaTeams as $id=>$t) if(($t['countryCode']??'')==='DEN') { $act=isset($europaActiveIds[$id]); $overviewElEntries[]=['name'=>$t['name'],'active'=>$act,'text'=>$act?'Fortsat med':($europaStatusKnown?'Slået ud':'Status afventer')]; }
foreach($aligaTeamOverview as $key=>&$team) {
    $team['comps']=[
        // P står længst til højre, da alle hold deltager i pokalen.
        'E'=>['label'=>"UEFA Women's Europa Cup",'status'=>$overviewCompStatus($key,$overviewElEntries)],
        'C'=>['label'=>"UEFA Women's Champions League",'status'=>$overviewCompStatus($key,$overviewClEntries)],
        'P'=>['label'=>'KvindePokalen','status'=>$overviewCompStatus($key,$overviewPokalEntries)],
    ];
}
unset($team);
uksort($aligaTeamOverview,function($a,$b) use ($aligaTeamOverview) {return strnatcasecmp($aligaTeamOverview[$a]['name'],$aligaTeamOverview[$b]['name']);});
usort($aligaTeamMatches,function($a,$b){return strcmp($a['date'].' '.$a['time'],$b['date'].' '.$b['time']);});
// Klubinfo pr. A-Liga-hold: UEFA-rangering, titler, ligaplaceringer, pokal, kort og topscorer.
$aligaHoldInfo=[];
$infoAlias=['koldingq'=>'kolding','odenseq'=>'obq','asa'=>'asaaarhus','copenhagen'=>'fckoebenhavn','koebenhavn'=>'fckoebenhavn'];
$infoKey=function($name) use ($overviewNorm,$infoAlias) { $k=$overviewNorm($name); return $infoAlias[$k]??$k; };
$infoSame=function($a,$b) { return $a!=='' && $b!=='' && ($a===$b || (strlen($a)>=5 && strlen($b)>=5 && (strpos($a,$b)===0 || strpos($b,$a)===0))); };
$infoCards=[]; foreach($statTeamCards as $tc) $infoCards[(string)$tc['clubId']]=$tc;
$infoScorers=[]; foreach($statGoalPlayers as $gp) $infoScorers[(string)$gp['clubId']][]=$gp;
// Pokalrunder: runden med 4 kampe er kvartfinalen, 2 kampe semifinalen og 1 kamp finalen.
$infoPokalRounds=[]; foreach($pokalMatches as $m) { $r=(string)($m['round']??''); if($r!=='') $infoPokalRounds[$r]=($infoPokalRounds[$r]??0)+1; }
$infoPokalStage=[4=>['Kvartfinale',1],2=>['Semifinale',2],1=>['Finale',3]];
$infoMestre=array_slice($statHistory['mestre'],-10); $infoPokal=array_slice($statHistory['pokal'],-10);
$infoPlaces=array_slice($statHistory['placeringer']??[],-10);
$infoSeason=(int)$overviewToday->format('n')>=7?(int)$overviewToday->format('Y'):(int)$overviewToday->format('Y')-1;
$infoSeasonLabel=$infoSeason.'–'.sprintf('%02d',($infoSeason+1)%100);
foreach($clubs as $club) {
    $key=$overviewNorm($club['name']); if(!isset($aligaTeamOverview[$key])) continue;
    $hk=$infoKey($club['name']); $cid=preg_match('/clubid=(\d+)/',(string)$club['url'],$cm)?$cm[1]:'';
    $info=['clubId'=>$cid,'url'=>(string)$club['url'],'rank'=>$club['rank'],'points'=>$club['points'],'matches'=>$club['matches'],'season'=>$infoSeasonLabel,'phase'=>(string)($club['phase']??''),'grundspilRank'=>(string)($club['grundspilRank']??'')];
    $info['uefa']=null;
    foreach($uefaClubRows as $u) if(($u['countryCode']??'')==='DEN' && $infoSame($hk,$infoKey($u['club']))) { $info['uefa']=['rank'=>$u['rank'],'total'=>$u['total'],'competition'=>$u['competition']]; break; }
    $info['titles']=[];
    foreach($infoMestre as $r) if($infoKey($r[1])===$hk) $info['titles'][]=['type'=>'Danmarksmester','season'=>$r[0]];
    foreach($infoPokal as $r) if($infoKey($r[1])===$hk) $info['titles'][]=['type'=>'Pokalvinder','season'=>$r[0]];
    $info['places']=[];
    foreach($infoPlaces as $r) { $pos=null; foreach($r[1] as $i=>$n) if($infoKey($n)===$hk) { $pos=$i+1; break; } $info['places'][]=['season'=>$r[0],'pos'=>$pos,'known'=>$pos!==null||count($r[1])>=8]; }
    $info['cup']=[];
    $best=null;
    foreach($pokalMatches as $m) {
        $stage=$infoPokalStage[$infoPokalRounds[$m['round']??'']??0]??null; if(!$stage) continue;
        if(!$infoSame($hk,$infoKey($m['home']??'')) && !$infoSame($hk,$infoKey($m['away']??''))) continue;
        if(!$best || $stage[1]>$best[1]) $best=$stage;
    }
    if($best) { $st=$aligaTeamOverview[$key]['comps']['P']['status']??null; $info['cup'][]=['season'=>$infoSeasonLabel,'result'=>$best[0].(!empty($st['active'])?' · fortsat med':'')]; }
    foreach(array_reverse($infoPokal) as $r) {
        if($infoKey($r[1])===$hk) $info['cup'][]=['season'=>$r[0],'result'=>'Vinder ('.$r[2].' mod '.$r[3].')'];
        elseif($infoKey($r[3])===$hk) $info['cup'][]=['season'=>$r[0],'result'=>'Finale ('.$r[2].' mod '.$r[1].')'];
    }
    $c=$infoCards[$cid]??null; $info['cards']=$c?['red'=>$c['red'],'yellow'=>$c['yellow']]:null;
    // Topscorer: A-Ligaens officielle liste, ellers optalt fra kampforløbene.
    $info['topscorer']=null;
    foreach($statTopscorers as $ts) if((string)$ts['clubId']===$cid) { $info['topscorer']=['name'=>$ts['name'],'goals'=>$ts['goals'],'official'=>true]; break; }
    if(!$info['topscorer'] && !empty($infoScorers[$cid])) { $l=$infoScorers[$cid]; usort($l,function($a,$b){return [$b['goals'],$a['name']]<=>[$a['goals'],$b['name']];}); $info['topscorer']=['name'=>$l[0]['name'],'goals'=>$l[0]['goals'],'official'=>false]; }
    $info['goals']=[]; foreach($infoScorers[$cid]??[] as $gp) if($gp['playerId']!=='') $info['goals'][$gp['playerId']]=$gp['goals'];
    $aligaHoldInfo[$key]=$info;
}

?>
<style>
.aliga-results{width:100%;max-width:850px;margin:12px auto;font-family:Arial,sans-serif;color:#222}.aliga-nav{display:flex;gap:5px;align-items:center;flex-wrap:wrap;border-bottom:2px solid #e5e5e5;margin-bottom:14px}.aliga-nav button{border:0;background:#f1f1f1;color:#555;padding:10px 22px;font-size:15px;font-weight:600;cursor:pointer;border-radius:6px 6px 0 0}.aliga-nav button.active{background:#222;color:#fff}.aliga-nav button.aliga-refresh{margin-left:auto;border:1px solid #ddd;background:#fff;border-radius:6px;padding:8px 12px;font-size:13px;white-space:nowrap}.aliga-nav button.aliga-refresh:hover{background:#f7f7f7}.aliga-view{display:none}.aliga-view.active{display:block}.aliga-results-header{display:flex;align-items:center;justify-content:space-between;gap:15px;margin-bottom:12px}.aliga-results-header h2{font-size:21px;margin:0}.aliga-round-controls{display:flex;align-items:center;gap:5px}.aliga-round-arrow{width:36px;height:36px;display:flex;align-items:center;justify-content:center;border:1px solid #ddd;border-radius:6px;background:#fff;color:#333;font-size:25px;line-height:1;cursor:pointer;padding:0}.aliga-round-arrow:hover{background:#f1f1f1}.aliga-round-arrow:disabled{opacity:.35;cursor:default}.aliga-round-select{min-width:160px;padding:8px 12px;border:1px solid #ddd;border-radius:6px;font-size:14px;background:#fff;cursor:pointer}.aliga-match{background:#fff;border:1px solid #e5e5e5;border-radius:6px;margin-bottom:5px;padding:7px 12px}.aliga-match-teams{display:grid;grid-template-columns:minmax(0,1fr) 65px minmax(0,1fr);align-items:center;gap:8px}.aliga-team{display:flex;align-items:center;gap:7px;min-width:0;font-size:13px;font-weight:600}.aliga-team.away{justify-content:flex-end;text-align:right}.aliga-team img{width:26px!important;height:26px!important;max-width:26px!important;max-height:26px!important;min-width:26px;object-fit:contain}.aliga-score{font-size:19px;font-weight:bold;text-align:center;white-space:nowrap;color:#111}.aliga-score.upcoming{font-size:13px;color:#888}.aliga-match-date{text-align:center;color:#888;font-size:10px;margin-top:3px}.aliga-match-link{display:none}.aliga-no-matches,.aliga-no-data{padding:12px;text-align:center;color:#777}.aliga-standings{width:100%;overflow-x:auto}.aliga-standings h2{font-size:19px;margin:0 0 10px}.aliga-table{width:100%;border-collapse:collapse;font-family:Arial,sans-serif;font-size:13px;background:#fff}.aliga-table th{background:#f1f1f1;color:#555;font-size:11px;font-weight:700;text-align:center;padding:9px 6px;white-space:nowrap}.aliga-table th.club-heading{text-align:left}.aliga-table td{border-bottom:1px solid #e8e8e8;padding:8px 6px;text-align:center;white-space:nowrap}.aliga-table tr:nth-child(even) td{background:#fafafa}.aliga-table td.rank{width:30px;font-weight:700;color:#555}.aliga-table td.club{text-align:left;font-weight:600;min-width:150px}.aliga-table td.club img{width:25px;height:25px;object-fit:contain;vertical-align:middle;margin-right:7px}.aliga-table td.points{font-weight:700}.aliga-table a{color:inherit;text-decoration:none}.aliga-table a:hover{text-decoration:underline}.aliga-links{display:flex;flex-direction:column;gap:10px}.aliga-links a{display:block;padding:13px 15px;border:1px solid #e5e5e5;border-radius:6px;background:#fff;color:#222;text-decoration:none;font-weight:600}.aliga-links a:hover{background:#f7f7f7;text-decoration:underline}

.aliga-all-live-filters{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:0 0 10px}.aliga-all-live-filters input,.aliga-all-live-filters select{min-height:34px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;padding:6px 9px;color:#24364b;font-size:12px}.aliga-all-live-filters input{flex:1;min-width:190px}.aliga-all-live-count{font-size:11px;color:#64748b;white-space:nowrap}
.aliga-live-tools{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:8px 0 12px}.aliga-live-all-toggle{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;padding:0;border:1px solid transparent;background:transparent;color:#a0aab6;border-radius:50%;cursor:pointer;transition:color .15s,background .15s}.aliga-live-all-toggle:hover,.aliga-live-all-toggle:focus-visible{color:#24364b;background:#eef3f8}.aliga-live-all-toggle[aria-expanded="true"]{color:#c82f62;background:#fff0f3;border-color:#f2c4d1}.aliga-live-refresh-note{font-size:11px;color:#8792a0}.aliga-all-live-scores{margin:0 0 14px;padding:12px;background:#f7f9fc;border:1px solid #dce4ed;border-radius:8px}.aliga-all-live-scores[hidden]{display:none}.aliga-all-live-heading{font-size:12px;color:#526174;margin-bottom:9px}.aliga-all-live-table-wrap{overflow-x:auto}.aliga-all-live-table{width:100%;border-collapse:collapse;font-size:11px;white-space:nowrap}.aliga-all-live-table th,.aliga-all-live-table td{padding:7px 8px;border-bottom:1px solid #e2e8f0;text-align:left}.aliga-all-live-table th{background:#edf2f7;color:#435269}.aliga-all-live-table .aliga-id-cell{font-family:monospace;font-weight:700;color:#173b63}.aliga-live-list{display:flex;flex-direction:column;gap:6px}.aliga-live-match{background:#fff;border:1px solid #e5e5e5;border-radius:6px;padding:10px 12px}.aliga-live-top{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:7px;color:#888;font-size:11px}.aliga-live-state{font-weight:700}.aliga-live-state.live{color:#d12b2b}.aliga-live-state.finished{color:#666}.aliga-live-teams{display:grid;grid-template-columns:minmax(0,1fr) 62px minmax(0,1fr);align-items:center;gap:8px}.aliga-live-team{font-size:13px;font-weight:600;min-width:0}.aliga-live-team.away{text-align:right}.aliga-live-score{text-align:center;font-size:20px;font-weight:700;white-space:nowrap}.aliga-live-score.live{background:#238b45;color:#fff;border-radius:5px;padding:3px 7px}.aliga-live-score.upcoming{font-size:13px;color:#888}.aliga-live-link{display:block;margin-top:6px;text-align:right;font-size:11px;color:#777;text-decoration:none}.aliga-live-link:hover{text-decoration:underline}
.aliga-uefa-denmark{border:2px solid #c8102e;background:#fff;border-radius:8px;padding:14px 16px;margin:0 0 16px;display:flex;align-items:center;justify-content:space-between;gap:12px}.aliga-uefa-denmark-label{font-size:12px;color:#777;text-transform:uppercase;font-weight:700;letter-spacing:.04em}.aliga-uefa-denmark-name{font-size:20px;font-weight:700;margin-top:3px}.aliga-uefa-denmark-rank{font-size:27px;font-weight:800;color:#c8102e;white-space:nowrap}.aliga-uefa-denmark-points{font-size:12px;color:#666;text-align:right}.aliga-uefa-table-wrap{width:100%;overflow-x:auto}.aliga-uefa-table{width:100%;border-collapse:collapse;font-size:12px;white-space:nowrap}.aliga-uefa-table th{background:#f1f1f1;color:#555;padding:9px 7px;text-align:right;font-size:11px}.aliga-uefa-table th:nth-child(2),.aliga-uefa-table td:nth-child(2){text-align:left}.aliga-uefa-table td{padding:8px 7px;border-bottom:1px solid #e8e8e8;text-align:right}.aliga-uefa-table tr:nth-child(even) td{background:#fafafa}.aliga-uefa-table tr.denmark td{background:#fbeaec;font-weight:700}.aliga-uefa-table td:first-child{font-weight:700;color:#666}
@media(max-width:500px){.aliga-nav button{flex:1;padding:10px 12px}.aliga-results-header h2{font-size:18px}.aliga-round-select{min-width:120px;font-size:12px;max-width:calc(100vw - 120px)}.aliga-round-arrow{width:32px;height:34px;font-size:23px}.aliga-match{padding:7px 5px}.aliga-match-teams{grid-template-columns:minmax(0,1fr) 48px minmax(0,1fr);gap:4px}.aliga-team{font-size:11px;gap:4px}.aliga-team img{width:22px!important;height:22px!important;min-width:22px}.aliga-score{font-size:17px}.aliga-table{font-size:11px}.aliga-table th{font-size:10px;padding:8px 4px}.aliga-table td{padding:7px 4px}.aliga-table td.club{min-width:125px}.aliga-table td.club img{width:21px;height:21px;margin-right:4px}}
/* Visuel opgradering – moderne kvindefodbold/stadion-tema */
.aliga-results{position:relative;isolation:isolate;max-width:1120px;margin:22px auto;padding:18px;border-radius:20px;overflow:hidden;background:linear-gradient(135deg,#071629 0%,#102b43 54%,#241b3b 100%);box-shadow:0 18px 55px rgba(5,16,32,.22);color:#172338}
.aliga-results:before{content:"";position:absolute;z-index:-1;inset:0;pointer-events:none;opacity:.23;background:radial-gradient(circle at 88% 8%,rgba(255,255,255,.28) 0 1px,transparent 2px),radial-gradient(circle at 88% 8%,transparent 0 88px,rgba(255,255,255,.28) 89px 90px,transparent 91px),linear-gradient(90deg,transparent 49.8%,rgba(255,255,255,.14) 50%,transparent 50.2%);background-size:18px 18px,auto,auto}
.aliga-hero{position:relative;display:flex;align-items:center;justify-content:space-between;gap:20px;min-height:112px;margin:0 0 16px;padding:23px 26px;border:1px solid rgba(255,255,255,.15);border-radius:15px;overflow:hidden;background:linear-gradient(105deg,rgba(8,23,41,.96),rgba(23,48,73,.88) 60%,rgba(111,38,75,.82));color:#fff}
.aliga-hero:after{content:"";position:absolute;right:38px;top:-58px;width:205px;height:205px;border:2px solid rgba(255,255,255,.13);border-radius:50%;background:radial-gradient(circle at 50% 50%,transparent 0 35%,rgba(255,255,255,.06) 36% 37%,transparent 38%);box-shadow:0 0 0 18px rgba(255,255,255,.025),0 0 0 38px rgba(255,255,255,.02)}
.aliga-hero-kicker{font-size:10px;font-weight:800;letter-spacing:.2em;text-transform:uppercase;color:#ff9bb2;margin-bottom:7px}
.aliga-hero h1{margin:0;font-size:clamp(23px,3vw,34px);line-height:1.08;letter-spacing:-.035em;color:#fff}
.aliga-hero p{margin:8px 0 0;color:rgba(255,255,255,.72);font-size:12px;letter-spacing:.02em}
.aliga-hero-mark{position:relative;z-index:1;flex:0 0 auto;display:flex;align-items:center;justify-content:center;width:62px;height:62px;border:1px solid rgba(255,255,255,.3);border-radius:50%;background:rgba(255,255,255,.08);font-size:29px;box-shadow:0 8px 24px rgba(0,0,0,.15)}
.aliga-nav{position:relative;display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin:0 0 16px;padding:8px;border:1px solid rgba(255,255,255,.13);border-radius:13px;background:rgba(3,15,29,.55);backdrop-filter:blur(8px)}
.aliga-nav button{flex:0 0 auto;border:1px solid transparent;background:transparent;color:rgba(255,255,255,.78);padding:10px 15px;font-size:13px;font-weight:700;letter-spacing:.01em;cursor:pointer;border-radius:8px;transition:background .18s ease,color .18s ease,transform .18s ease}
.aliga-nav button:hover{background:rgba(255,255,255,.11);color:#fff;transform:translateY(-1px)}
.aliga-nav button.active{background:linear-gradient(135deg,#ef557b,#c82f62);color:#fff;box-shadow:0 5px 15px rgba(200,47,98,.28)}
.aliga-nav button.aliga-refresh{margin-left:auto;border:1px solid rgba(255,255,255,.25);background:rgba(255,255,255,.08);color:#fff;border-radius:8px;padding:9px 13px}
.aliga-nav button.aliga-refresh:hover{background:rgba(255,255,255,.17)}
.aliga-view{padding:20px;border:1px solid #e7ebf1;border-radius:14px;background:#fff;box-shadow:0 8px 24px rgba(2,13,28,.12)}
.aliga-results-header h2,.aliga-standings h2{color:#10243a;font-size:22px;letter-spacing:-.025em}
.aliga-round-select,.aliga-round-arrow{border:1px solid #dce3eb;border-radius:8px;background:#fff;color:#1c3047;box-shadow:0 2px 5px rgba(15,35,60,.04)}
.aliga-round-arrow:hover{background:#f3f6fa;border-color:#bdc9d7}
.aliga-match,.aliga-live-match{border:1px solid #e6ebf1;border-radius:10px;padding:11px 14px;margin-bottom:7px;box-shadow:0 2px 8px rgba(18,40,66,.035);transition:box-shadow .18s ease,transform .18s ease}
.aliga-match:hover,.aliga-live-match:hover{box-shadow:0 7px 18px rgba(18,40,66,.09);transform:translateY(-1px)}
.aliga-score{color:#142b43}.aliga-score.upcoming{color:#8190a2}.aliga-live-state.live{color:#d52e61}.aliga-live-score.live{background:#d52e61}
.aliga-table,.aliga-uefa-table{border-radius:9px;overflow:hidden}.aliga-table th,.aliga-uefa-table th{background:#102a43;color:#fff;font-size:10px;letter-spacing:.07em;text-transform:uppercase;padding:12px 8px}.aliga-table td,.aliga-uefa-table td{padding:10px 8px;border-bottom:1px solid #edf0f4}.aliga-table tr:nth-child(even) td,.aliga-uefa-table tr:nth-child(even) td{background:#f7f9fc}.aliga-table tbody tr:hover td,.aliga-uefa-table tbody tr:hover td{background:#eef3f8}.aliga-uefa-table tr.denmark td{background:#fff0f3;color:#76223d;font-weight:700;border-bottom-color:#f5d7df}.aliga-uefa-denmark{border:1px solid #f2b7c6;border-left:5px solid #d83c68;background:linear-gradient(110deg,#fff5f7,#fff 75%);border-radius:10px;box-shadow:0 4px 12px rgba(120,28,61,.06)}.aliga-uefa-denmark-label{color:#a43b5c}.aliga-uefa-denmark-rank{color:#c82f62}
.aliga-links a{position:relative;padding:15px 48px 15px 17px;border:1px solid #e5eaf0;border-radius:10px;background:linear-gradient(100deg,#fff,#f8fafc);color:#17314b;box-shadow:0 2px 8px rgba(20,43,68,.04);transition:all .18s ease}.aliga-links a:after{content:"↗";position:absolute;right:17px;top:50%;transform:translateY(-50%);font-size:18px;color:#d23c68}.aliga-links a:hover{background:#fff1f5;border-color:#efb5c5;text-decoration:none;transform:translateX(3px)}
.aliga-no-data,.aliga-no-matches{border:1px dashed #d9e1ea;border-radius:9px;background:#f8fafc;color:#66768a;padding:18px}
@media(max-width:650px){.aliga-results{margin:8px auto;padding:9px;border-radius:13px}.aliga-hero{min-height:92px;padding:17px;border-radius:11px}.aliga-hero-mark{width:48px;height:48px;font-size:23px}.aliga-nav{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:thin;padding:6px}.aliga-nav button{padding:9px 12px;font-size:12px}.aliga-nav button.aliga-refresh{margin-left:0}.aliga-view{padding:13px;border-radius:11px}.aliga-results-header{align-items:flex-start;flex-wrap:wrap}.aliga-uefa-table,.aliga-table{font-size:11px}}

.aliga-europa-danish{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;margin:0 0 14px}.aliga-europa-danish-card{display:flex;align-items:center;gap:9px;width:100%;min-width:0;text-align:left;border:1px solid #ead6dc;border-radius:9px;background:#fff7f8;padding:9px;cursor:pointer;color:#24364b}.aliga-europa-danish-card:hover{background:#fcecef;border-color:#d9aab7}.aliga-europa-danish-card img{width:32px;height:32px;object-fit:contain;flex:0 0 32px}.aliga-europa-danish-info{min-width:0;flex:1}.aliga-europa-danish-info strong{display:block;font-size:12px}.aliga-europa-danish-info small{display:block;color:#687789;font-size:10px;margin-top:3px}.aliga-europa-layout{display:grid;grid-template-columns:minmax(230px,0.85fr) minmax(0,1.5fr);gap:14px;align-items:start}.aliga-europa-clubs,.aliga-europa-detail{background:#fff;border:1px solid #e5eaf0;border-radius:11px;padding:12px;min-width:0}.aliga-europa-clubs{max-height:620px;overflow-y:auto;overscroll-behavior:contain;scrollbar-gutter:stable}.aliga-europa-clubs::-webkit-scrollbar{width:9px}.aliga-europa-clubs::-webkit-scrollbar-thumb{background:#c5ced8;border-radius:8px;border:2px solid #fff}.aliga-europa-clubs::-webkit-scrollbar-track{background:#f3f5f7;border-radius:8px}.aliga-europa-section-title{font-size:13px;font-weight:800;color:#17314b;padding:3px 5px 10px}.aliga-europa-club{display:flex;align-items:center;gap:9px;width:100%;text-align:left;border:1px solid transparent;border-bottom-color:#edf0f4;background:#fff;padding:8px 6px;cursor:pointer;border-radius:7px;color:#24364b}.aliga-europa-club:hover,.aliga-europa-club.selected{background:#f1f6fb;border-color:#cbd9e8}.aliga-europa-club.denmark{background:#fff5f7}.aliga-europa-club img{width:29px;height:29px;object-fit:contain;flex:0 0 29px}.aliga-europa-club-name{font-size:12px;font-weight:700;flex:1;min-width:0}.aliga-europa-club-name small{display:block;font-size:10px;font-weight:400;color:#7b8794;margin-top:2px}.aliga-europa-status{font-size:9px;font-weight:700;white-space:nowrap;padding:4px 6px;border-radius:20px}.aliga-europa-status.active{background:#e5f5ec;color:#187044}.aliga-europa-status.out{background:#f1f3f5;color:#78828d}.aliga-europa-detail h3{font-size:18px;color:#17314b;margin:3px 0 4px}.aliga-europa-detail-sub{font-size:11px;color:#758397;margin-bottom:14px}.aliga-europa-match{display:grid;grid-template-columns:75px minmax(0,1fr) 55px;gap:8px;align-items:center;padding:10px 3px;border-bottom:1px solid #edf0f4}.aliga-europa-match-date{font-size:10px;color:#778397}.aliga-europa-match-teams{font-size:12px;font-weight:600}.aliga-europa-match-score{text-align:right;font-size:14px;font-weight:800;color:#17314b}.aliga-europa-round{font-size:10px;color:#8a96a5;margin-top:2px}.aliga-europa-group-title{font-size:12px;font-weight:800;color:#d23c68;margin:15px 0 3px}.aliga-europa-empty{font-size:12px;color:#7b8794;padding:10px 2px}@media(max-width:650px){.aliga-europa-layout{grid-template-columns:1fr}.aliga-europa-clubs{max-height:390px;overflow-y:auto}.aliga-europa-match{grid-template-columns:62px minmax(0,1fr) 45px;gap:5px}}


.aliga-bracket-note{font-size:11px;color:#748196;margin:-5px 0 12px}.aliga-bracket-scroll{overflow-x:auto;padding:5px 2px 14px}.aliga-bracket{display:grid;grid-template-columns:minmax(150px,1fr) minmax(150px,1fr) minmax(150px,.9fr) minmax(180px,1.15fr) minmax(150px,.9fr) minmax(150px,1fr) minmax(150px,1fr);gap:9px;align-items:stretch;min-width:1050px;min-height:680px}.aliga-bracket-column,.aliga-bracket-final{display:flex;flex-direction:column;min-width:0}.aliga-bracket-column-title{font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.06em;color:#d34b70;text-align:center;margin:0 0 8px;white-space:nowrap}.aliga-bracket-column-list{display:flex;flex:1;flex-direction:column;justify-content:space-around;gap:10px}.aliga-bracket-card{background:#fff;border:1px solid #dfe6ee;border-radius:8px;padding:8px 7px;box-shadow:0 2px 7px rgba(12,31,51,.05);min-width:0}.aliga-bracket-card.empty{border-style:dashed;color:#8895a5}.aliga-bracket-round{font-size:9px;color:#8290a0;margin-bottom:6px;font-weight:700}.aliga-bracket-team{display:flex;align-items:center;gap:5px;min-height:24px;font-size:10px;font-weight:700;color:#23374c;line-height:1.2;overflow-wrap:anywhere}.aliga-bracket-team.danish{background:#fff0f3;border:1px solid #efc3ce;border-radius:5px;padding:3px 4px;color:#9f2347}.aliga-bracket-team img{width:17px;height:17px;object-fit:contain;flex:0 0 17px}.aliga-bracket-placeholder{width:17px;flex:0 0 17px;text-align:center;color:#a2adba}.aliga-bracket-legs{border-top:1px solid #edf0f4;margin-top:5px;padding-top:4px}.aliga-bracket-leg{display:flex;justify-content:space-between;gap:4px;font-size:9px;color:#7c8998;padding:2px 0}.aliga-bracket-leg b{color:#263b51;white-space:nowrap}.aliga-bracket-leg.pending{display:block;font-style:italic}.aliga-bracket-final{justify-content:center}.aliga-bracket-final>.aliga-bracket-column-title{margin-bottom:12px}.aliga-bracket-final .aliga-bracket-card{border:2px solid #d34b70;background:linear-gradient(145deg,#fff,#fff7f9);box-shadow:0 8px 24px rgba(135,36,70,.12);padding:13px 10px}.aliga-bracket-final .aliga-bracket-team{font-size:12px;min-height:31px}.aliga-bracket-final .aliga-bracket-team img{width:21px;height:21px;flex-basis:21px}.aliga-bracket-final .aliga-bracket-round{font-size:10px;color:#c33b65}
@media(max-width:650px){.aliga-bracket{min-height:600px;gap:7px}.aliga-bracket-card{padding:7px 5px}.aliga-bracket-team{font-size:9px}}

.aliga-comp-badges{display:inline-flex;gap:3px;flex:0 0 auto}.aliga-comp-badge{display:inline-flex;align-items:center;justify-content:center;width:16px;height:16px;box-sizing:border-box;border:1px solid #17314b;border-radius:3px;font-size:9px;font-weight:800;line-height:1;color:#17314b;background:#fff;cursor:default}.aliga-comp-badge.out{border-color:#d3d9e0;color:#b4bdc7;background:transparent}
.aliga-upcoming-all{display:block;width:100%;box-sizing:border-box;margin:0 0 10px;padding:8px 10px;border:1px solid #cbd9e8;border-radius:7px;background:#f4f8fc;color:#17314b;font-size:12px;font-weight:700;text-align:left;cursor:pointer}.aliga-upcoming-all:hover{background:#eaf1f8}.aliga-upcoming-all.selected{background:#fff0f3;border-color:#efb5c5;color:#9f2347}.aliga-europa-match.danish .aliga-europa-match-teams{color:#9f2347}
.aliga-data-age{margin:-8px 2px 12px;font-size:11px;color:rgba(255,255,255,.62);text-align:right}.aliga-data-age:empty{display:none}.aliga-data-age .stale{color:#ffd166;font-weight:700}
/* EL Kampe: turneringstræet tilpasses feltets bredde i stedet for at kræve 1050 px */
.aliga-bracket{grid-template-columns:repeat(3,minmax(0,1fr)) minmax(0,1.2fr) repeat(3,minmax(0,1fr));gap:6px;min-width:0;min-height:600px}
.aliga-bracket-column-title{font-size:9px;letter-spacing:.03em;white-space:normal;line-height:1.2}
.aliga-bracket-card{padding:6px 5px}.aliga-bracket-team{font-size:9.5px;gap:4px;min-height:22px}.aliga-bracket-team img{width:15px;height:15px;flex-basis:15px}
.aliga-bracket-leg{font-size:8.5px}.aliga-bracket-round{font-size:8.5px;margin-bottom:4px}
.aliga-bracket-final .aliga-bracket-team{font-size:11px}
.aliga-bracket.stacked{display:block;min-height:0}.aliga-bracket-stage{margin:0 0 16px}.aliga-bracket-stage .aliga-bracket-column-title{text-align:left;font-size:11px}
.aliga-bracket-stage-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}.aliga-bracket.stacked .aliga-bracket-final{display:block;max-width:320px}
.aliga-bracket.stacked .aliga-bracket-team{font-size:11px}.aliga-bracket.stacked .aliga-bracket-leg{font-size:10px}
/* "Alle kommende kampe": plads til dato og klokkeslæt på én linje */
.aliga-europa-match.wide{grid-template-columns:105px minmax(0,1fr) 55px}.aliga-europa-match.wide .aliga-europa-match-date{white-space:nowrap}
/* Statistik */
.aliga-stats-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(400px,1fr));gap:12px}@media(max-width:650px){.aliga-stats-grid{grid-template-columns:1fr}}
.aliga-stats-card{background:#fff;border:1px solid #e5eaf0;border-radius:11px;padding:12px;min-width:0}
.aliga-stats-card h3{margin:0 0 9px;font-size:14px;color:#17314b}
.aliga-stats-table{width:100%;border-collapse:collapse;font-size:12px}
.aliga-stats-table th{background:#102a43;color:#fff;font-size:10px;letter-spacing:.05em;text-transform:uppercase;padding:7px 6px;text-align:left;position:sticky;top:0}
.aliga-stats-table td{padding:6px;border-bottom:1px solid #edf0f4;vertical-align:middle}
.aliga-stats-table tr:nth-child(even) td{background:#f7f9fc}
.aliga-stats-table td.num,.aliga-stats-table th.num{text-align:right;white-space:nowrap}.aliga-stats-table td.club{white-space:nowrap}.aliga-stats-table td.num{width:1%}
.aliga-stats-table td.strong{font-weight:700;color:#17314b}.aliga-stats-table td.name{font-weight:600}
.aliga-stats-table td.club img{width:18px;height:18px;object-fit:contain;vertical-align:middle;margin-right:5px}
.aliga-stats-table small{font-weight:400;color:#7b8794}
.aliga-stats-scroll{max-height:420px;overflow-y:auto;border-radius:6px}
.aliga-stats-note{font-size:10px;color:#8792a0;margin-top:7px}
.aliga-card{display:inline-block;width:8px;height:11px;border-radius:2px;margin-right:4px;vertical-align:-1px}.aliga-card.red{background:#d62839}.aliga-card.yellow{background:#f6c445}
.aliga-team-filter{display:block;width:100%;box-sizing:border-box;margin:0 0 5px;padding:8px 10px;border:1px solid #cbd5e1;border-radius:7px;font-size:12px;color:#24364b;background:#fff}.aliga-team-filter:focus{outline:2px solid #cbd9e8;outline-offset:1px}.aliga-team-filter-count{font-size:10px;color:#8792a0;margin:0 2px 5px}.aliga-team-filter-empty{font-size:11px;color:#7b8794;padding:10px 4px}
.aliga-live-admin{margin:0 0 12px;padding:12px;background:#f7f9fc;border:1px solid #e0e6ee;border-radius:9px}.aliga-live-admin h3{margin:4px 0 8px;font-size:13px}.aliga-live-admin p{font-size:11px;color:#687789;margin:10px 0 0}.aliga-id-edit{width:75px;max-width:100%;box-sizing:border-box;padding:5px;border:1px solid #ccd5df;border-radius:4px;font-size:11px}.aliga-name-edit{width:145px}.aliga-live-admin button,.aliga-id-add{border:0;border-radius:5px;padding:5px 7px;margin:2px;background:#e8eef6;color:#234365;cursor:pointer;font-size:10px}.aliga-live-admin button[value="delete"]{background:#f8e9e9;color:#9b3030}.aliga-id-add{padding:3px 5px;text-decoration:underline}.aliga-hold-tabs{display:flex;gap:4px;margin:6px 0 12px;border-bottom:1px solid #e5e7eb}.aliga-hold-tabs button{border:0;background:none;padding:7px 12px;font-size:13px;color:#64748b;cursor:pointer;border-bottom:2px solid transparent;margin-bottom:-1px}.aliga-hold-tabs button.active{color:#0f172a;font-weight:bold;border-bottom-color:#0f172a}
.aliga-hold-facts{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px;margin-bottom:8px}.aliga-hold-facts div{border:1px solid #e5e7eb;border-radius:6px;padding:8px 10px;background:#f8fafc}.aliga-hold-facts>div>span{display:block;font-size:11px;color:#64748b;margin-bottom:3px}.aliga-hold-facts strong{font-size:13px}
.aliga-hold-titles{display:flex;flex-wrap:wrap;gap:6px}.aliga-hold-title{border:1px solid #e5e7eb;border-radius:12px;padding:3px 9px;font-size:12px;background:#fffbeb}
.aliga-hold-places{display:grid;grid-template-columns:repeat(auto-fill,minmax(64px,1fr));gap:6px}.aliga-hold-place{text-align:center;border:1px solid #e5e7eb;border-radius:6px;padding:6px 2px}.aliga-hold-place strong{display:block;font-size:16px}.aliga-hold-place span{font-size:10px;color:#64748b}.aliga-hold-place.top{background:#f1f5f9}.aliga-hold-place.gold{background:#fef3c7;border-color:#f59e0b}
.aliga-hold-row{display:flex;gap:12px;padding:5px 0;border-bottom:1px solid #f1f5f9;font-size:13px}.aliga-hold-row span{width:62px;flex:none;color:#64748b}.aliga-hold-note{font-size:11px;color:#8792a0;margin-top:6px}
.aliga-squad{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px}.aliga-squad-player{display:flex;gap:10px;align-items:center;border:1px solid #e5e7eb;border-radius:6px;padding:7px;color:inherit;text-decoration:none}.aliga-squad-player:hover{border-color:#94a3b8;background:#f8fafc}
.aliga-squad-photo{position:relative;flex:none;width:52px;height:52px;border-radius:50%;overflow:hidden;background:#e2e8f0;display:flex;align-items:center;justify-content:center;font-weight:bold;color:#64748b}.aliga-squad-photo img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:top}
.aliga-squad-text{min-width:0}.aliga-squad-text strong{display:block;font-size:13px}.aliga-squad-text em{font-style:normal;color:#64748b}.aliga-squad-text small{display:block;font-size:11px;color:#64748b}
.aliga-squad-wikitag{display:inline-block;font-size:9px;font-weight:bold;color:#64748b;border:1px solid #cbd5e1;border-radius:3px;padding:0 3px;vertical-align:1px}.aliga-squad-text b{display:block;font-size:11px;color:#b45309;font-weight:normal}
.aliga-squad-nt{display:block;font-style:normal;font-size:11px;color:#1d4ed8}.aliga-squad-nt.former{color:#64748b}.aliga-squad-nt.youth{color:#0f766e}.aliga-nt-table tr.former td{color:#64748b}.aliga-nt-table small{font-size:10px}.aliga-nt-table a{color:inherit}
.aliga-squad-former{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.aliga-standings h2.aliga-standings-next{margin-top:26px}.aliga-standings h2 small{font-size:13px;color:#8792a0;font-weight:normal}.aliga-standings-div{display:inline-block;font-size:9px;font-weight:bold;color:#64748b;border:1px solid #cbd5e1;border-radius:3px;padding:0 3px;margin-left:5px;vertical-align:1px}
.aliga-pmenu{position:absolute;z-index:30;top:24px;right:24px}.aliga-pmenu[hidden]{display:none}
.aliga-results.aliga-has-pmenu .aliga-hero-mark{margin-right:52px}
.aliga-pmenu-btn{display:flex;align-items:center;justify-content:center;width:44px;height:44px;padding:0;border:1px solid rgba(255,255,255,.3);border-radius:11px;background:rgba(255,255,255,.1);color:#fff;cursor:pointer;transition:background .15s}
.aliga-pmenu-btn:hover,.aliga-pmenu-btn[aria-expanded="true"]{background:rgba(255,255,255,.22)}
.aliga-pmenu-btn:focus-visible{outline:3px solid #ff9bb2;outline-offset:2px}
.aliga-pmenu-panel{position:absolute;box-sizing:border-box;top:52px;right:0;width:280px;max-height:calc(100vh - 110px);overflow-y:auto;padding:8px;border:1px solid #dce4ed;border-radius:12px;background:#fff;box-shadow:0 14px 36px rgba(5,16,32,.28);color:#17314b;font-family:Arial,sans-serif;font-size:13px}
.aliga-pmenu-panel[hidden]{display:none}
.aliga-pmenu-who{padding:10px 10px 11px;margin-bottom:6px;border-radius:9px;background:#f4f7fb;border-bottom:1px solid #e3e9f1}
.aliga-pmenu-who-label{font-size:10px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;color:#8792a0}
.aliga-pmenu-who strong{display:block;margin-top:3px;font-size:14px;color:#102a43;overflow-wrap:anywhere}
.aliga-pmenu-admin{display:inline-block;margin-left:6px;padding:1px 6px;border-radius:999px;background:#c82f62;color:#fff;font-size:10px;font-weight:700;letter-spacing:.04em;vertical-align:2px}
.aliga-pmenu-who small{display:block;margin-top:3px;font-size:11px;color:#64748b;overflow-wrap:anywhere}
.aliga-pmenu-title{padding:8px 10px 6px;font-size:10px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;color:#8792a0}
.aliga-pmenu-panel ul{list-style:none;margin:0;padding:0}
.aliga-pmenu-panel li a{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px;border-radius:8px;color:#17314b;text-decoration:none;font-weight:600}
.aliga-pmenu-panel li a:hover{background:#eef3f8}
.aliga-pmenu-panel li a:focus-visible{outline:2px solid #c82f62;outline-offset:-2px;background:#eef3f8}
.aliga-pmenu-panel li.aktiv a{background:#fff0f3;color:#c82f62}.aliga-pmenu-panel li.aktiv a:after{content:"✓";font-weight:800}
.aliga-pmenu-panel li a small{display:block;font-size:11px;font-weight:normal;color:#64748b}
.aliga-pmenu-sys{margin-top:6px!important;padding-top:6px!important;border-top:1px solid #e8edf3}
@media(max-width:650px){.aliga-pmenu{top:13px;left:13px;right:13px;display:flex;justify-content:flex-end;pointer-events:none}.aliga-pmenu>*{pointer-events:auto}.aliga-pmenu-panel{top:52px;left:0;right:auto;width:calc(100vw - 42px);max-height:calc(100vh - 90px)}.aliga-results.aliga-has-pmenu .aliga-hero-mark{display:none}.aliga-results.aliga-has-pmenu .aliga-hero{padding-right:64px}}
</style>
<div class="aliga-results">
 <div class="aliga-pmenu" id="aligaPmenu" hidden><button type="button" class="aliga-pmenu-btn" id="aligaPmenuBtn" aria-haspopup="true" aria-expanded="false" aria-controls="aligaPmenuPanel" aria-label="Menu"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z"/></svg></button>
  <nav class="aliga-pmenu-panel" id="aligaPmenuPanel" aria-label="Menu" hidden><div class="aliga-pmenu-who"><div class="aliga-pmenu-who-label">Logget ind som</div><strong id="aligaPmenuName"></strong><small id="aligaPmenuMeta"></small></div><div id="aligaPmenuProjects"><div class="aliga-pmenu-title" id="aligaPmenuProjTitle">Projekter</div><ul id="aligaPmenuList" aria-labelledby="aligaPmenuProjTitle"></ul></div><ul class="aliga-pmenu-sys" id="aligaPmenuSys"></ul></nav></div>
 <div class="aliga-hero"><div><div class="aliga-hero-kicker">A-Liga · UEFA · Kvindefodbold</div><h1>Dansk kvindefodbold</h1><p>Resultater, stillinger og europæiske ranglister samlet ét sted</p></div><div class="aliga-hero-mark" aria-hidden="true">⚽</div></div>
 <div class="aliga-nav"><button type="button" class="active" id="aligaTabMatches" onclick="showAligaView('matches')">Kampe</button><button type="button" id="aligaTabLive" onclick="showAligaView('live')">Livescore</button><button type="button" id="aligaTabStandings" onclick="showAligaView('standings')">Stilling</button><button type="button" id="aligaTabHold" onclick="showAligaView('hold')">Hold</button><button type="button" id="aligaTabCl" onclick="showAligaView('cl')">CL Grundspil</button><button type="button" id="aligaTabClTeams" onclick="showAligaView('clTeams')">CL Hold</button><button type="button" id="aligaTabPokal" onclick="showAligaView('pokal')">Pokal</button><button type="button" id="aligaTabBracket" onclick="showAligaView('bracket')">EL Kampe</button><button type="button" id="aligaTabEuropa" onclick="showAligaView('europa')">EL Hold</button><button type="button" id="aligaTabUefa" onclick="showAligaView('uefa')">UEFA ranking lande</button><button type="button" id="aligaTabUefaClubs" onclick="showAligaView('uefaClubs')">UEFA ranking klubber</button><button type="button" id="aligaTabStats" onclick="showAligaView('stats')">Statistik</button><button type="button" id="aligaTabLinks" onclick="showAligaView('links')">Links</button><button type="button" class="aliga-refresh" onclick="refreshAligaPage()" title="Hent de nyeste data">↻ Opdater</button></div>
 <?php
 // Tekst pr. kilde til linjen "Data fra …", der vises under menuen for den aktive fane.
 $aligaAgeLabels=['aligaMatches'=>'A-Ligaen','aligaStandings'=>'A-Ligaen','bold'=>'Bold.dk','dbu'=>'DBU','uefaMatches'=>'UEFA','uefaRank'=>'UEFA','uefaTeams'=>'UEFA'];
 $aligaAgeToday=(new DateTime('now',new DateTimeZone('Europe/Copenhagen')))->format('Y-m-d'); $aligaAgeData=[];
 foreach($GLOBALS['aligaCacheTimes'] as $key=>$info) {
  $dt=(new DateTime('@'.$info['time']))->setTimezone(new DateTimeZone('Europe/Copenhagen'));
  $aligaAgeData[$key]=['label'=>$aligaAgeLabels[$key]??$key,'when'=>($dt->format('Y-m-d')===$aligaAgeToday?'':$dt->format('d.m').' ').'kl. '.$dt->format('H:i'),'stale'=>!empty($info['stale']),'ts'=>(int)$info['time']];
 }
 ?><div class="aliga-data-age" id="aligaDataAge" aria-live="polite"></div>
 <script type="application/json" id="aligaDataAgeData"><?= json_encode($aligaAgeData,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
 <div class="aliga-view active" id="aligaViewMatches">
  <div class="aliga-results-header"><h2>Kampresultater</h2>
  <?php if ($rounds): ?>
  <div class="aliga-round-controls">
   <button type="button" class="aliga-round-arrow" onclick="changeAligaRound(-1)" aria-label="Forrige spillerunde" title="Forrige spillerunde">&#8249;</button>
   <select class="aliga-round-select" id="aligaRoundSelect" onchange="showAligaRound(this.value)">
    <?php foreach($rounds as $id=>$round): ?><option value="<?= (int)$id ?>" <?= $id==$selectedRound?'selected':'' ?>><?= htmlspecialchars($round['label'],ENT_QUOTES,'UTF-8') ?><?= $round['hasResult']?' ✓':'' ?></option><?php endforeach; ?>
   </select>
   <button type="button" class="aliga-round-arrow" onclick="changeAligaRound(1)" aria-label="Næste spillerunde" title="Næste spillerunde">&#8250;</button>
  </div>
  <?php endif; ?></div>
  <?php if ($matchesHtml===false): ?><div class="aliga-no-data">Kunne ikke hente kampresultater fra A-Ligaens hjemmeside.</div><?php elseif (!$rounds): ?><div class="aliga-no-data">Der blev ikke fundet nogen kampe.</div><?php else: foreach($rounds as $id=>$round): ?>
  <div class="aliga-round" id="aliga-round-<?= (int)$id ?>" style="<?= $id==$selectedRound?'':'display:none;' ?>"><?php if (!$round['games']): ?><div class="aliga-no-matches">Ingen kampe i denne spillerunde.</div><?php else: foreach($round['games'] as $game): ?>
   <div class="aliga-match"><div class="aliga-match-teams"><div class="aliga-team"><?php if($game['homeLogo']): ?><img src="<?= htmlspecialchars($game['homeLogo'],ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?><span><?= htmlspecialchars($game['home'],ENT_QUOTES,'UTF-8') ?></span></div><div class="aliga-score <?= !$game['played']?'upcoming':'' ?>"><?= $game['played']?htmlspecialchars($game['score'],ENT_QUOTES,'UTF-8'):'VS' ?></div><div class="aliga-team away"><span><?= htmlspecialchars($game['away'],ENT_QUOTES,'UTF-8') ?></span><?php if($game['awayLogo']): ?><img src="<?= htmlspecialchars($game['awayLogo'],ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?></div></div><div class="aliga-match-date"><?= htmlspecialchars($game['date'],ENT_QUOTES,'UTF-8') ?></div><?php if($game['link']): ?><a class="aliga-match-link" href="<?= htmlspecialchars($game['link'],ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener">Se kampinfo</a><?php endif; ?></div>
  <?php endforeach; endif; ?></div><?php endforeach; endif; ?>
 </div>
 <div class="aliga-view" id="aligaViewLive">
  <div class="aliga-results-header"><h2>Livescore</h2><span style="font-size:11px;color:#888"><?= htmlspecialchars($boldDisplayDate,ENT_QUOTES,'UTF-8') ?> · opdateres automatisk hvert minut</span></div>
  <div class="aliga-live-tools"><span class="aliga-live-refresh-note">Data fra Bold.dk: <?= htmlspecialchars(isset($GLOBALS['aligaCacheTimes']['bold'])?(new DateTime('@'.$GLOBALS['aligaCacheTimes']['bold']['time']))->setTimezone(new DateTimeZone('Europe/Copenhagen'))->format('H:i:s'):'–',ENT_QUOTES,'UTF-8') ?></span><?php if($liveAdminAllowed): ?><button type="button" class="aliga-live-all-toggle" onclick="toggleAllLiveScores()" aria-expanded="false" aria-controls="aligaAllLiveScores" title="Vis samtlige kampe og ID'er (i dag) · <?= count($allLiveMatches) ?> kampe" aria-label="Vis samtlige kampe og ID'er (i dag)"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M19.4 13a7.6 7.6 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.4 7.4 0 0 0-1.7-1L15 3.3h-4l-.4 2.6a7.4 7.4 0 0 0-1.7 1l-2.5-1-2 3.5L6.6 11a7.6 7.6 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1a7.4 7.4 0 0 0 1.7 1l.4 2.6h4l.4-2.6a7.4 7.4 0 0 0 1.7-1l2.5 1 2-3.5zM13 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7z" transform="translate(-1 0)"/></svg></button><?php endif; ?></div>
  <?php if($liveAdminAllowed): ?>
  <div id="aligaAllLiveScores" class="aliga-all-live-scores" hidden>
  <div class="aliga-live-admin"><details class="aliga-live-admin-details"><summary>Administrér gemte turneringer og ID'er (<?= count($liveIds) ?>)</summary>
  <?php if($liveIdsError!==''): ?><div class="aliga-no-data">Database: <?= htmlspecialchars($liveIdsError,ENT_QUOTES,'UTF-8') ?></div><?php else: ?>
  <div class="aliga-all-live-table-wrap"><table class="aliga-all-live-table"><thead><tr><th>ID</th><th>TurneringsID</th><th>GruppeID</th><th>StageID</th><th>Turnering</th><th>Beskrivelse</th><th>Handling</th></tr></thead><tbody>
  <?php foreach($liveIds as $saved): ?><tr><td><?= (int)$saved['ID'] ?><form id="editLive<?= (int)$saved['ID'] ?>" method="post"><input type="hidden" name="ID" value="<?= (int)$saved['ID'] ?>"></form></td><td><input form="editLive<?= (int)$saved['ID'] ?>" class="aliga-id-edit" type="number" min="-1" name="TurneringsID" value="<?= (int)$saved['TurneringsID'] ?>" required></td><td><input form="editLive<?= (int)$saved['ID'] ?>" class="aliga-id-edit" type="number" min="-1" name="GruppeID" value="<?= (int)$saved['GruppeID'] ?>"></td><td><input form="editLive<?= (int)$saved['ID'] ?>" class="aliga-id-edit" type="number" min="-1" name="StageID" value="<?= (int)$saved['StageID'] ?>"></td><td><input form="editLive<?= (int)$saved['ID'] ?>" class="aliga-id-edit aliga-name-edit" name="Turnering" value="<?= htmlspecialchars($saved['Turnering'],ENT_QUOTES,'UTF-8') ?>"></td><td><input form="editLive<?= (int)$saved['ID'] ?>" class="aliga-id-edit aliga-name-edit" name="Beskrivelse" value="<?= htmlspecialchars($saved['Beskrivelse']??'',ENT_QUOTES,'UTF-8') ?>" placeholder="Beskrivende tekst"></td><td><button form="editLive<?= (int)$saved['ID'] ?>" name="live_ids_action" value="update">Gem</button> <button form="editLive<?= (int)$saved['ID'] ?>" name="live_ids_action" value="delete" onclick="return confirm('Vil du slette denne række?')">Slet</button></td></tr><?php endforeach; ?>
  <tr><td>Ny</td><td><input form="addManualLiveId" class="aliga-id-edit" type="number" name="TurneringsID" value="-1" min="-1"></td><td><input form="addManualLiveId" class="aliga-id-edit" type="number" name="GruppeID" value="-1" min="-1"></td><td><input form="addManualLiveId" class="aliga-id-edit" type="number" name="StageID" value="-1" min="-1"></td><td><input form="addManualLiveId" class="aliga-id-edit aliga-name-edit" name="Turnering" value=""></td><td><input form="addManualLiveId" class="aliga-id-edit aliga-name-edit" name="Beskrivelse" value="" placeholder="Beskrivende tekst"></td><td><form method="post" id="addManualLiveId"><input type="hidden" name="live_ids_action" value="add"><button type="submit">Tilføj</button></form></td></tr>
  </tbody></table></div><?php endif; ?>
  <p>Du kan tilføje rækker manuelt her eller åbne listen med alle kampe nedenfor og klikke på et ID eller turneringsnavnet.</p></details></div>
   <div class="aliga-all-live-heading">Alle kampe fra Bold.dk's kampfeed for <?= htmlspecialchars($boldDisplayDate,ENT_QUOTES,'UTF-8') ?>. Brug turnerings-ID'et – og gruppe-ID'et, hvis det er udfyldt – til at fortælle hvilke kampe der skal med på Livescore.</div>
   <?php if(!$allLiveMatches): ?><div class="aliga-no-data">Ingen kampe returneret fra kampfeedet.</div><?php else: ?>
   <div class="aliga-all-live-filters">
    <input type="search" id="aligaAllLiveSearch" placeholder="Søg på hold, turnering eller ID…" oninput="filterAllLiveScores()" aria-label="Søg i alle kampe">
    <select id="aligaAllLiveTournament" onchange="filterAllLiveScores()" aria-label="Filtrer på turnering"><option value="">Alle turneringer</option><?php $liveTournamentOptions=[]; foreach($allLiveMatches as $filterGame){$filterName=$filterGame['tournament']?:'Ukendt turnering';$filterId=$filterGame['tournamentId'];$filterKey=$filterId!==''?$filterId:$filterName;$liveTournamentOptions[$filterKey]=$filterName.($filterId!==''?' ('.$filterId.')':'');} asort($liveTournamentOptions,SORT_NATURAL|SORT_FLAG_CASE); foreach($liveTournamentOptions as $filterKey=>$filterLabel): ?><option value="<?= htmlspecialchars((string)$filterKey,ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($filterLabel,ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?></select>
    <select id="aligaAllLiveStatus" onchange="filterAllLiveScores()" aria-label="Filtrer på kampstatus"><option value="">Alle kampstatusser</option><option value="live">I gang</option><option value="upcoming">Kommende</option><option value="finished">Færdige</option></select>
    <span id="aligaAllLiveCount" class="aliga-all-live-count"><?= count($allLiveMatches) ?> kampe</span>
   </div>
   <div class="aliga-all-live-table-wrap"><table class="aliga-all-live-table"><thead><tr><th>Kamp</th><th>Stilling</th><th>Turnering</th><th>Turnerings-ID</th><th>Gruppe</th><th>Gruppe-ID</th><th>Stage-ID</th><th>Kamp-ID</th></tr></thead><tbody id="aligaAllLiveRows">
   <?php foreach($allLiveMatches as $allGame): $allStatus=$allGame['status']==='inprogress'?'live':($allGame['status']==='finished'?'finished':'upcoming'); $allTournamentKey=$allGame['tournamentId']!==''?$allGame['tournamentId']:($allGame['tournament']?:'Ukendt turnering'); ?><tr data-status="<?= $allStatus ?>" data-tournament="<?= htmlspecialchars($allTournamentKey,ENT_QUOTES,'UTF-8') ?>"><td><?= htmlspecialchars($allGame['home'].' – '.$allGame['away'],ENT_QUOTES,'UTF-8') ?></td><td><?= ($allGame['homeScore']!==null&&$allGame['awayScore']!==null)?(int)$allGame['homeScore'].' - '.(int)$allGame['awayScore']:htmlspecialchars($allGame['status']?:'–',ENT_QUOTES,'UTF-8') ?></td><td><button type="button" class="aliga-id-add" onclick="addLiveId(<?= (int)$allGame['tournamentId'] ?>,<?= (int)$allGame['groupId'] ?>,<?= (int)$allGame['stageId'] ?>,<?= htmlspecialchars(json_encode($allGame['tournament'],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT),ENT_QUOTES,'UTF-8') ?>,'Turnering')"><?= htmlspecialchars($allGame['tournament']?:'–',ENT_QUOTES,'UTF-8') ?> +</button></td><td class="aliga-id-cell"><button type="button" class="aliga-id-add" onclick="addLiveId(<?= (int)$allGame['tournamentId'] ?>,<?= (int)$allGame['groupId'] ?>,<?= (int)$allGame['stageId'] ?>,<?= htmlspecialchars(json_encode($allGame['tournament'],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT),ENT_QUOTES,'UTF-8') ?>,'TurneringsID')"><?= htmlspecialchars($allGame['tournamentId']?:'–',ENT_QUOTES,'UTF-8') ?> +</button></td><td><?= htmlspecialchars($allGame['group']?:$allGame['stage']?:$allGame['round']?:'–',ENT_QUOTES,'UTF-8') ?></td><td class="aliga-id-cell"><button type="button" class="aliga-id-add" onclick="addLiveId(<?= (int)$allGame['tournamentId'] ?>,<?= (int)$allGame['groupId'] ?>,<?= (int)$allGame['stageId'] ?>,<?= htmlspecialchars(json_encode($allGame['tournament'],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT),ENT_QUOTES,'UTF-8') ?>,'GruppeID')"><?= htmlspecialchars($allGame['groupId']?:'–',ENT_QUOTES,'UTF-8') ?> +</button></td><td class="aliga-id-cell"><button type="button" class="aliga-id-add" onclick="addLiveId(<?= (int)$allGame['tournamentId'] ?>,<?= (int)$allGame['groupId'] ?>,<?= (int)$allGame['stageId'] ?>,<?= htmlspecialchars(json_encode($allGame['tournament'],JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT),ENT_QUOTES,'UTF-8') ?>,'StageID')"><?= htmlspecialchars($allGame['stageId']?:'–',ENT_QUOTES,'UTF-8') ?> +</button></td><td class="aliga-id-cell"><?= htmlspecialchars($allGame['matchId']?:'–',ENT_QUOTES,'UTF-8') ?></td></tr><?php endforeach; ?>
   </tbody></table></div><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if($liveScoreError): ?><div class="aliga-no-data">Kunne ikke hente livescore fra Bold.dk.</div>
  <?php elseif(!$liveMatches): ?><div class="aliga-no-data">Der er ingen A-Liga-kampe i dag.</div>
  <?php else: ?><div class="aliga-live-list">
   <?php foreach($liveMatches as $game): $isLive=$game['status']==='inprogress'; $isFinished=$game['status']==='finished'; $hasScore=$game['homeScore']!==null && $game['awayScore']!==null; ?>
    <div class="aliga-live-match">
     <div class="aliga-live-top"><span><?= htmlspecialchars($game['round'],ENT_QUOTES,'UTF-8') ?></span><span class="aliga-live-state <?= $isLive?'live':($isFinished?'finished':'') ?>"><?php if($isLive): ?><?= htmlspecialchars($game['statusShort']!==''?$game['statusShort']:'LIVE',ENT_QUOTES,'UTF-8') ?><?php elseif($isFinished): ?><?= htmlspecialchars($game['statusShort']!==''?$game['statusShort']:'FT',ENT_QUOTES,'UTF-8') ?><?php else: ?><?= htmlspecialchars($game['kickoff'],ENT_QUOTES,'UTF-8') ?><?php endif; ?></span></div>
     <div class="aliga-live-teams"><div class="aliga-live-team"><?= htmlspecialchars($game['home'],ENT_QUOTES,'UTF-8') ?></div><div class="aliga-live-score <?= $isLive?'live':(!$isFinished?'upcoming':'') ?>"><?php if($hasScore && ($isLive||$isFinished)): ?><?= (int)$game['homeScore'] ?> - <?= (int)$game['awayScore'] ?><?php else: ?>VS<?php endif; ?></div><div class="aliga-live-team away"><?= htmlspecialchars($game['away'],ENT_QUOTES,'UTF-8') ?></div></div>
     <?php if($game['link']!=='https://bold.dk'): ?><a class="aliga-live-link" href="<?= htmlspecialchars($game['link'],ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener">Kampinfo hos Bold.dk ↗</a><?php endif; ?>
    </div>
   <?php endforeach; ?>
  </div><?php endif; ?>
  <?php if($liveAdminAllowed): ?><form method="post" id="aligaAddLiveIdForm" hidden><input type="hidden" name="live_ids_action" value="add"><input type="hidden" name="TurneringsID"><input type="hidden" name="GruppeID"><input type="hidden" name="StageID"><input type="hidden" name="Turnering"><input type="hidden" name="Beskrivelse"></form><?php endif; ?>
 </div>
 <div class="aliga-view" id="aligaViewStandings"><div class="aliga-standings">
 <?php
 $stE=function($v){ return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); };
 // Én tabel pr. fase. Hold, der ikke er med i A-Ligaen (1. division i kvalifikationsspillet), markeres.
 $stTable=function($rows,$markOthers) use ($stE,$aligaLeagueIds,$clubIdOf) {
     $h='<table class="aliga-table"><thead><tr><th>#</th><th class="club-heading">KLUB</th><th>KAMPE</th><th>MÅL</th><th>V/U/T</th><th>P</th></tr></thead><tbody>';
     foreach($rows as $club) {
         $other=$markOthers && $aligaLeagueIds && !isset($aligaLeagueIds[$clubIdOf($club['url'])]);
         $name=($club['logo']?'<img src="'.$stE($club['logo']).'" alt="'.$stE($club['name']).'">':'').$stE($club['name']).($other?' <span class="aliga-standings-div" title="Fra 1. division">1. div</span>':'');
         $h.='<tr><td class="rank">'.$stE($club['rank']).'</td><td class="club">'.($club['url']?'<a href="'.$stE($club['url']).'" target="_blank" rel="noopener">'.$name.'</a>':$name).'</td><td>'.$stE($club['matches']).'</td><td>'.$stE($club['goals']).'</td><td>'.$stE($club['vtu']).'</td><td class="points">'.$stE($club['points']).'</td></tr>';
     }
     return $h.'</tbody></table>';
 };
 ?>
 <?php if($standingsHtml===false): ?><h2><?= $stE($leagueTitle) ?></h2><div class="aliga-no-data">Kunne ikke hente stillingen fra A-Ligaens hjemmeside.</div>
 <?php elseif(!$standingTables): ?><h2><?= $stE($leagueTitle) ?></h2><div class="aliga-no-data">Der blev ikke fundet nogen hold i stillingen.</div>
 <?php else: foreach($standingTables as $ti=>$t): ?>
  <h2<?= $ti?' class="aliga-standings-next"':'' ?>><?= $stE($t['title']) ?></h2>
  <?= $stTable($t['rows'],$t['phase']!=='grundspil' && count($standingTables)>1) ?>
 <?php endforeach; if($grundspilSaved): ?>
  <h2 class="aliga-standings-next"><?= $stE($grundspilSaved['title']) ?> <small>· slutstilling</small></h2>
  <?= $stTable($grundspilSaved['rows'],false) ?>
 <?php endif; endif; ?>
 </div></div>
 <div class="aliga-view" id="aligaViewUefa">
  <div class="aliga-results-header"><h2>UEFA ranking lande – kvinder</h2><a href="https://www.uefa.com/nationalassociations/uefarankings/womenscountry/?year=2027" target="_blank" rel="noopener" style="font-size:11px;color:#777;text-decoration:none">Kilde: UEFA ↗</a></div>
  <?php if($uefaRankingError): ?><div class="aliga-no-data">UEFA-ranglisten kunne ikke hentes eller blev ikke genkendt. Se den officielle rangliste hos <a href="<?= htmlspecialchars($uefaUrl,ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener">UEFA</a>.</div>
  <?php else: ?>
   <?php if($uefaDenmark): ?><div class="aliga-uefa-denmark"><div><div class="aliga-uefa-denmark-label">Danmarks placering</div><div class="aliga-uefa-denmark-name">🇩🇰 Danmark</div><div class="aliga-uefa-denmark-points">Samlet koefficient: <?= htmlspecialchars((string)($uefaDenmark['total']!==null ? number_format($uefaDenmark['total'],3,',','.') : '—'),ENT_QUOTES,'UTF-8') ?></div></div><div class="aliga-uefa-denmark-rank">#<?= htmlspecialchars((string)$uefaDenmark['rank'],ENT_QUOTES,'UTF-8') ?></div></div>
   <?php else: ?><div class="aliga-no-data">Danmark blev ikke fundet i den hentede rangliste.</div><?php endif; ?>
   <h3 style="font-size:16px;margin:0 0 8px">Samlet rangliste – sæson 2026/27</h3><?php if($uefaLastUpdate!==''): ?><div style="font-size:11px;color:#777;margin:-3px 0 9px">Senest opdateret: <?= htmlspecialchars(gmdate('d.m.Y H:i',strtotime($uefaLastUpdate)),ENT_QUOTES,'UTF-8') ?> UTC</div><?php endif; ?>
   <div class="aliga-uefa-table-wrap"><table class="aliga-uefa-table"><thead><tr><th>Plac.</th><th>Land</th><?php foreach($uefaValueHeaders as $header): ?><th><?= htmlspecialchars($header,ENT_QUOTES,'UTF-8') ?></th><?php endforeach; ?><?php if(!$uefaValueHeaders): ?><th>Point / koefficient</th><?php endif; ?></tr></thead><tbody>
   <?php foreach($uefaRows as $country): ?><tr class="<?= preg_match('/^Denmark$/i',$country['country'])?'denmark':'' ?>"><td><?= htmlspecialchars((string)$country['rank'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars($country['country'],ENT_QUOTES,'UTF-8') ?></td><?php if($uefaValueHeaders): foreach($uefaValueHeaders as $i=>$header): ?><td><?= htmlspecialchars((string)($country['values'][$i]??''),ENT_QUOTES,'UTF-8') ?></td><?php endforeach; else: ?><td><?= htmlspecialchars(implode(' · ',$country['values']),ENT_QUOTES,'UTF-8') ?></td><?php endif; ?></tr><?php endforeach; ?>
   </tbody></table></div>
  <?php endif; ?>
 </div>
 <div class="aliga-view" id="aligaViewUefaClubs">
  <div class="aliga-results-header"><h2>UEFA ranking klubber – kvinder</h2><a href="https://www.uefa.com/nationalassociations/uefarankings/womensclub/?year=2027" target="_blank" rel="noopener" style="font-size:11px;color:#777;text-decoration:none">Kilde: UEFA ↗</a></div>
  <?php if($uefaClubRankingError): ?><div class="aliga-no-data">UEFA's klubrangliste kunne ikke hentes eller blev ikke genkendt. Se den officielle rangliste hos <a href="<?= htmlspecialchars($uefaClubUrl,ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener">UEFA</a>.</div>
  <?php else: ?>
   <?php if($uefaClubDanish): ?><div style="display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px">
    <?php foreach($uefaClubDanish as $danishClub): ?><div class="aliga-uefa-denmark" style="flex:1 1 220px;margin:0"><div><div class="aliga-uefa-denmark-label">Dansk klub</div><div class="aliga-uefa-denmark-name"><?php if($danishClub['logo']!==''): ?><img src="<?= htmlspecialchars($danishClub['logo'],ENT_QUOTES,'UTF-8') ?>" alt="" style="width:28px;height:28px;object-fit:contain;vertical-align:middle;margin-right:6px"><?php endif; ?><?= htmlspecialchars($danishClub['club'],ENT_QUOTES,'UTF-8') ?></div><div class="aliga-uefa-denmark-points">Samlet koefficient: <?= htmlspecialchars((string)($danishClub['total']!==null ? number_format($danishClub['total'],3,',','.') : '—'),ENT_QUOTES,'UTF-8') ?></div></div><div class="aliga-uefa-denmark-rank">#<?= htmlspecialchars((string)$danishClub['rank'],ENT_QUOTES,'UTF-8') ?></div></div><?php endforeach; ?>
   </div><?php endif; ?>
   <h3 style="font-size:16px;margin:0 0 8px">Samlet rangliste – sæson 2026/27</h3><?php if($uefaClubLastUpdate!==''): ?><div style="font-size:11px;color:#777;margin:-3px 0 9px">Senest opdateret: <?= htmlspecialchars(gmdate('d.m.Y H:i',strtotime($uefaClubLastUpdate)),ENT_QUOTES,'UTF-8') ?> UTC</div><?php endif; ?>
   <div class="aliga-uefa-table-wrap"><table class="aliga-uefa-table"><thead><tr><th>Plac.</th><th>Klub</th><th>Land</th><th>Turnering</th><?php foreach($uefaClubValueHeaders as $header): ?><th><?= htmlspecialchars($header,ENT_QUOTES,'UTF-8') ?></th><?php endforeach; ?></tr></thead><tbody>
   <?php foreach($uefaClubRows as $club): ?><tr class="<?= $club['countryCode']==='DEN'?'denmark':'' ?>"><td><?= htmlspecialchars((string)$club['rank'],ENT_QUOTES,'UTF-8') ?></td><td style="text-align:left;font-weight:600"><?php if($club['logo']!==''): ?><img src="<?= htmlspecialchars($club['logo'],ENT_QUOTES,'UTF-8') ?>" alt="" style="width:23px;height:23px;object-fit:contain;vertical-align:middle;margin-right:6px"><?php endif; ?><?= htmlspecialchars($club['club'],ENT_QUOTES,'UTF-8') ?></td><td style="text-align:left"><?= htmlspecialchars($club['country'],ENT_QUOTES,'UTF-8') ?></td><td style="text-align:left;font-size:11px"><?= htmlspecialchars($club['competition'],ENT_QUOTES,'UTF-8') ?></td><?php foreach($uefaClubValueHeaders as $i=>$header): ?><td><?= htmlspecialchars((string)($club['values'][$i]??''),ENT_QUOTES,'UTF-8') ?></td><?php endforeach; ?></tr><?php endforeach; ?>
   </tbody></table></div>
  <?php endif; ?>
 </div>

 <div class="aliga-view" id="aligaViewCl">
  <div class="aliga-results-header"><h2>Champions League – grundspil</h2><a href="https://www.uefa.com/womenschampionsleague/standings/" target="_blank" rel="noopener" style="font-size:11px;color:#777;text-decoration:none">Kilde: UEFA ↗</a></div>
  <?php if($clRankingError): ?><div class="aliga-no-data">UEFA's Champions League-stilling kunne ikke hentes eller blev ikke genkendt. Se <a href="<?= htmlspecialchars($clUrl,ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener">UEFA-data</a>.</div>
  <?php else: ?>
   <div style="font-size:12px;color:#777;margin:-4px 0 12px"><?= htmlspecialchars($clRoundName!==''?$clRoundName:'Ligafase',ENT_QUOTES,'UTF-8') ?> · Sæson 2026/27<?= $clStatus!==''?' · '.htmlspecialchars($clStatus,ENT_QUOTES,'UTF-8'):'' ?></div>
   <?php if($clDanish): ?><div style="display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px">
    <?php foreach($clDanish as $danishTeam): ?><div class="aliga-uefa-denmark" style="flex:1 1 220px;margin:0"><div><div class="aliga-uefa-denmark-label">Dansk klub</div><div class="aliga-uefa-denmark-name"><?php if($danishTeam['logo']!==''): ?><img src="<?= htmlspecialchars($danishTeam['logo'],ENT_QUOTES,'UTF-8') ?>" alt="" style="width:28px;height:28px;object-fit:contain;vertical-align:middle;margin-right:6px"><?php endif; ?><?= htmlspecialchars($danishTeam['name'],ENT_QUOTES,'UTF-8') ?></div><div class="aliga-uefa-denmark-points"><?= $danishTeam['played'] ?> kampe · <?= number_format($danishTeam['points'],0,',','.') ?> point</div></div><div class="aliga-uefa-denmark-rank">#<?= $danishTeam['rank'] ?></div></div><?php endforeach; ?>
   </div><?php endif; ?>
   <div class="aliga-uefa-table-wrap"><table class="aliga-uefa-table"><thead><tr><th>Plac.</th><th>Klub</th><th>Kampe</th><th>V</th><th>U</th><th>T</th><th>Mål</th><th>±</th><th>Point</th><th>Status</th></tr></thead><tbody>
   <?php foreach($clRows as $team): ?><tr class="<?= $team['countryCode']==='DEN'?'denmark':'' ?>"><td><?= $team['rank'] ?></td><td style="text-align:left;font-weight:600;white-space:nowrap"><?php if($team['logo']!==''): ?><img src="<?= htmlspecialchars($team['logo'],ENT_QUOTES,'UTF-8') ?>" alt="" style="width:23px;height:23px;object-fit:contain;vertical-align:middle;margin-right:6px"><?php endif; ?><?= htmlspecialchars($team['name'],ENT_QUOTES,'UTF-8') ?></td><td><?= $team['played'] ?></td><td><?= $team['won'] ?></td><td><?= $team['drawn'] ?></td><td><?= $team['lost'] ?></td><td><?= $team['gf'] ?>-<?= $team['ga'] ?></td><td><?= $team['gd']>0?'+':'' ?><?= $team['gd'] ?></td><td style="font-weight:700"><?= number_format($team['points'],0,',','.') ?></td><td style="text-align:left;font-size:11px"><?= htmlspecialchars($team['qualification'],ENT_QUOTES,'UTF-8') ?><?= $team['live']?' · LIVE':'' ?></td></tr><?php endforeach; ?>
   </tbody></table></div>
   <div style="font-size:11px;color:#777;margin-top:8px">Stillingen følger UEFA's officielle placering. Danske klubber er markeret med farve.</div>
  <?php endif; ?>
 </div>

 <div class="aliga-view" id="aligaViewClTeams">
  <div class="aliga-results-header"><h2>UEFA Women's Champions League · CL Hold</h2><a href="https://www.uefa.com/womenschampionsleague/clubs/" target="_blank" rel="noopener" style="font-size:11px;color:#777;text-decoration:none">Kilde: UEFA ↗</a></div>
  <?php if($clHoldError): ?><div class="aliga-no-data">UEFA's holdoversigt kunne ikke hentes fra stillingsdataene. Kontrollér CL Grundspil og prøv igen.</div><?php else: ?>
   <div class="aliga-europa-section-title" style="padding-left:0">Danske klubber – vælg et hold</div>
   <div class="aliga-europa-danish">
    <?php foreach($clHoldTeams as $danish): if(($danish['countryCode']??'')!=='DEN') continue; ?><button type="button" class="aliga-europa-danish-card" onclick="showClTeamById('<?= htmlspecialchars($danish['id'],ENT_QUOTES,'UTF-8') ?>')">
     <?php if($danish['logo']!==''): ?><img src="<?= htmlspecialchars($danish['logo'],ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?>
     <span class="aliga-europa-danish-info"><strong><?= htmlspecialchars($danish['name'],ENT_QUOTES,'UTF-8') ?></strong><small><?= (int)$danish['played'] ?> kampe spillet<?= $danish['rank']?' · Placering #'.(int)$danish['rank']:'' ?></small></span>
    </button><?php endforeach; ?>
   </div>
   <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:13px;font-size:12px;color:#64748b"><span><strong><?= count($clHoldTeams) ?></strong> deltagende klubber</span><span><strong><?= count(array_filter($clHoldTeams,function($t){return !empty($t['active']);})) ?></strong> fortsat med</span><span><strong><?= count($clHoldMatches) ?></strong> kampe i kampdata</span><?php if($clHoldMatchError): ?><span style="color:#b45309">Kampdata kunne ikke hentes</span><?php endif; ?></div>
   <div class="aliga-europa-layout">
    <div class="aliga-europa-clubs"><button type="button" class="aliga-upcoming-all" id="aligaClUpcomingAll" onclick="showClUpcomingAll()">📅 Alle kommende kampe</button><div class="aliga-europa-section-title">Alle deltagende klubber · tilbageværende hold øverst</div>
     <?php foreach($clHoldTeams as $team): $isActive=!empty($team['active']); ?><button type="button" class="aliga-europa-club <?= ($team['countryCode']??'')==='DEN'?'denmark':'' ?>" data-cl-team-id="<?= htmlspecialchars($team['id'],ENT_QUOTES,'UTF-8') ?>" onclick="showClTeam(this)"><?php if($team['logo']!==''): ?><img src="<?= htmlspecialchars($team['logo'],ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?><span class="aliga-europa-club-name"><?= htmlspecialchars($team['name'],ENT_QUOTES,'UTF-8') ?><small><?= htmlspecialchars($team['country'],ENT_QUOTES,'UTF-8') ?></small></span><span class="aliga-europa-status <?= $isActive?'active':($team['progress']!=='Status afventer'?'out':'') ?>"><?= htmlspecialchars($team['progress'],ENT_QUOTES,'UTF-8') ?></span></button><?php endforeach; ?>
    </div>
    <div class="aliga-europa-detail" id="aligaClTeamDetail"><div class="aliga-no-data">Vælg en klub for at se dens tidligere og kommende kampe.</div></div>
   </div>
   <script type="application/json" id="aligaClHoldMatchesData"><?= json_encode($clHoldMatches,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
  <?php endif; ?>
 </div>


 <div class="aliga-view" id="aligaViewPokal">
  <div class="aliga-results-header"><h2>KvindePokalen · Pokal</h2><a href="<?= htmlspecialchars($pokalSourceUrl,ENT_QUOTES,'UTF-8') ?>" target="_blank" rel="noopener" style="font-size:11px;color:#777;text-decoration:none">Kilde: DR ↗</a></div>
  <?php if($pokalError): ?><div class="aliga-no-data">Pokalturneringens kampprogram kunne ikke hentes. Prøv at opdatere siden senere.</div><?php else: ?>
   <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:13px;font-size:12px;color:#64748b"><span><strong><?= count($pokalTeams) ?></strong> deltagende hold</span><span><strong><?= count(array_filter($pokalTeams,function($t){return !empty($t['active']);})) ?></strong> fortsat med</span><span><strong><?= count($pokalMatches) ?></strong> kampe i kampprogrammet</span></div>
   <div class="aliga-europa-layout">
    <div class="aliga-europa-clubs"><div class="aliga-europa-section-title">Alle deltagende hold · tilbageværende hold øverst</div>
     <input type="search" id="aligaPokalTeamFilter" class="aliga-team-filter" placeholder="Søg efter hold..." oninput="filterPokalTeams()" aria-label="Søg efter hold i Pokalturneringen">
     <div class="aliga-team-filter-count" id="aligaPokalTeamFilterCount"><?= count($pokalTeams) ?> hold</div>
     <?php foreach($pokalTeams as $team): $active=!empty($team['active']); ?><button type="button" class="aliga-europa-club" data-pokal-team="<?= htmlspecialchars($team['id'],ENT_QUOTES,'UTF-8') ?>" data-pokal-search="<?= htmlspecialchars($team['name'].' '.$team['progress'],ENT_QUOTES,'UTF-8') ?>" onclick="showPokalTeam(this)"><span class="aliga-europa-club-name"><?= htmlspecialchars($team['name'],ENT_QUOTES,'UTF-8') ?><small><?= (int)$team['matches'] ?> kampe registreret</small></span><span class="aliga-europa-status <?= $active?'active':($team['lastRound']!==''?'out':'') ?>"><?= htmlspecialchars($team['progress'],ENT_QUOTES,'UTF-8') ?></span></button><?php endforeach; ?>
     <div class="aliga-team-filter-empty" id="aligaPokalTeamFilterEmpty" hidden>Ingen hold matcher søgningen.</div>
    </div>
    <div class="aliga-europa-detail" id="aligaPokalDetail"><div class="aliga-no-data">Vælg et hold for at se dets tidligere og kommende kampe.</div></div>
   </div>
   <script type="application/json" id="aligaPokalMatchesData"><?= json_encode($pokalMatches,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
  <?php endif; ?>
 </div>


 <div class="aliga-view" id="aligaViewHold">
  <div class="aliga-results-header"><h2>A-Liga · Holdoversigt</h2><span style="font-size:11px;color:#8792a0">Kampe på tværs af turneringer</span></div>
  <?php if(!$aligaTeamOverview): ?><div class="aliga-no-data">Holdene kunne ikke hentes fra A-Ligaens stilling.</div><?php else: ?>
   <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:13px;font-size:12px;color:#64748b"><span><strong><?= count($aligaTeamOverview) ?></strong> A-Liga-hold</span><span><strong><?= count($aligaTeamMatches) ?></strong> kampe hentet på tværs af turneringer</span><span>Viser de seneste 5 spillede og kommende kampe frem til <?= htmlspecialchars($overviewLimit->format('d.m.Y'),ENT_QUOTES,'UTF-8') ?></span></div>
   <div class="aliga-europa-layout">
    <div class="aliga-europa-clubs"><div class="aliga-europa-section-title">Alle hold i A-Ligaen</div>
     <input type="search" id="aligaHoldTeamFilter" class="aliga-team-filter" placeholder="Søg efter hold..." oninput="filterAligaHoldTeams()" aria-label="Søg efter hold i A-Ligaen">
     <div class="aliga-team-filter-count" id="aligaHoldTeamFilterCount"><?= count($aligaTeamOverview) ?> hold</div>
     <?php foreach($aligaTeamOverview as $team): ?><button type="button" class="aliga-europa-club" data-aliga-hold-id="<?= htmlspecialchars($team['id'],ENT_QUOTES,'UTF-8') ?>" data-aliga-hold-search="<?= htmlspecialchars($team['name'],ENT_QUOTES,'UTF-8') ?>" onclick="showAligaHoldTeam(this)"><?php if($team['logo']!==''): ?><img src="<?= htmlspecialchars($team['logo'],ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?><span class="aliga-europa-club-name"><?= htmlspecialchars($team['name'],ENT_QUOTES,'UTF-8') ?><small><?= (int)$team['played'] ?> spillede · <?= (int)$team['upcoming'] ?> kommende</small></span><span class="aliga-comp-badges"><?php foreach($team['comps'] as $letter=>$comp): if(!$comp['status']) continue; $tip=$comp['label'].': '.($comp['status']['active']?'Stadig med':'Ude').($comp['status']['text']!==''?' ('.$comp['status']['text'].')':''); ?><span class="aliga-comp-badge <?= $comp['status']['active']?'active':'out' ?>" title="<?= htmlspecialchars($tip,ENT_QUOTES,'UTF-8') ?>" aria-label="<?= htmlspecialchars($tip,ENT_QUOTES,'UTF-8') ?>"><?= $letter ?></span><?php endforeach; ?></span></button><?php endforeach; ?>
     <div class="aliga-team-filter-empty" id="aligaHoldTeamFilterEmpty" hidden>Ingen hold matcher søgningen.</div>
    </div>
    <div class="aliga-europa-detail" id="aligaHoldDetail"><div class="aliga-no-data">Vælg et hold for at se kampe, klubinfo og spillertrup.</div></div>
   </div>
   <script type="application/json" id="aligaHoldMatchesData"><?= json_encode($aligaTeamMatches,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
   <script type="application/json" id="aligaHoldInfoData"><?= json_encode($aligaHoldInfo,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
  <?php endif; ?>
 </div>

 <div class="aliga-view" id="aligaViewEuropa">
  <div class="aliga-results-header"><h2>UEFA Women's Europa Cup · EL Hold</h2><a href="https://www.uefa.com/womenseuropacup/clubs/" target="_blank" rel="noopener" style="font-size:11px;color:#777;text-decoration:none">Kilde: UEFA ↗</a></div>
  <?php if($europaError): ?><div class="aliga-no-data">UEFA's klubdata kunne ikke hentes. Prøv at opdatere siden senere.</div><?php else: ?>
   <?php if($europaDanishTeams): ?><div class="aliga-europa-section-title" style="padding-left:0">Danske klubber – deltagelse og status</div>
    <div class="aliga-europa-danish">
     <?php foreach($europaDanishTeams as $danish): ?><button type="button" class="aliga-europa-danish-card" onclick="showEuropaTeamById('<?= htmlspecialchars($danish['id'],ENT_QUOTES,'UTF-8') ?>')">
      <?php if($danish['logo']!==''): ?><img src="<?= htmlspecialchars($danish['logo'],ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?>
      <span class="aliga-europa-danish-info"><strong><?= htmlspecialchars($danish['name'],ENT_QUOTES,'UTF-8') ?></strong><small><?= htmlspecialchars($danish['progress'],ENT_QUOTES,'UTF-8') ?> · <?= $danish['active']?'Fortsat med':'Slået ud' ?></small></span>
     </button><?php endforeach; ?>
    </div>
   <?php endif; ?>
   <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:13px;font-size:12px;color:#64748b"><span><strong><?= count($europaTeams) ?></strong> deltagende klubber</span><span><strong><?= count($europaActiveIds) ?></strong> fortsat med</span><span><strong><?= count($europaMatches) ?></strong> kampe i kampdata</span></div>
   <div class="aliga-europa-layout">
    <div class="aliga-europa-clubs"><button type="button" class="aliga-upcoming-all" id="aligaEuropaUpcomingAll" onclick="showEuropaUpcomingAll()">📅 Alle kommende kampe</button><div class="aliga-europa-section-title">Deltagende klubber</div>
     <?php foreach($europaTeams as $team): $active=isset($europaActiveIds[$team['id']]); $statusText=$active?'Fortsat med':($europaStatusKnown?'Slået ud':'Status afventer'); ?><button type="button" class="aliga-europa-club <?= $team['countryCode']==='DEN'?'denmark':'' ?>" data-team-id="<?= htmlspecialchars($team['id'],ENT_QUOTES,'UTF-8') ?>" onclick="showEuropaTeam(this)"><?php if($team['logo']!==''): ?><img src="<?= htmlspecialchars($team['logo'],ENT_QUOTES,'UTF-8') ?>" alt=""><?php endif; ?><span class="aliga-europa-club-name"><?= htmlspecialchars($team['name'],ENT_QUOTES,'UTF-8') ?><small><?= htmlspecialchars($team['country'],ENT_QUOTES,'UTF-8') ?></small></span><span class="aliga-europa-status <?= $active?'active':($europaStatusKnown?'out':'') ?>"><?= $statusText ?></span></button><?php endforeach; ?>
    </div>
    <div class="aliga-europa-detail" id="aligaEuropaDetail"><div class="aliga-no-data">Vælg en klub for at se dens spillede og kommende kampe.</div></div>
   </div>
   <script type="application/json" id="aligaEuropaMatchesData"><?= json_encode($europaMatches,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
   <script type="application/json" id="aligaEuropaUpcomingData"><?= json_encode($europaTeamUpcoming,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
  <?php endif; ?>
 </div>

 <div class="aliga-view" id="aligaViewBracket">
  <div class="aliga-results-header"><h2>UEFA Women's Europa Cup · EL Kampe</h2><a href="https://www.uefa.com/womenseuropacup/" target="_blank" rel="noopener" style="font-size:11px;color:#777;text-decoration:none">Kilde: UEFA ↗</a></div>
  <div class="aliga-bracket-note">Turneringstræet følger UEFA's officielle lodtrækning. Ukendte deltagere vises som vinderen af den foregående kamp. Kampe og resultater opdateres fra UEFA.</div>
  <div class="aliga-bracket-scroll"><div class="aliga-bracket" id="aligaEuropaBracket"></div></div>
  <script type="application/json" id="aligaEuropaBracketData"><?= json_encode($europaBracket,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?></script>
 </div>

 <div class="aliga-view" id="aligaViewStats">
  <div class="aliga-results-header"><h2>Statistik</h2><span style="font-size:11px;color:#8792a0">A-Liga 2026/27 · historik siden 1973</span></div>
  <?php $statE=function($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}; $statLogo=function($src) use ($statE){return $src!==''?'<img src="'.$statE($src).'" alt="">':'';}; ?>
  <div class="aliga-stats-grid">
   <section class="aliga-stats-card">
    <h3>Topscorere</h3>
    <?php if($statTopError): ?><div class="aliga-no-data">Topscorerlisten kunne ikke hentes fra A-Ligaen.</div><?php else: ?>
    <table class="aliga-stats-table"><thead><tr><th class="num">#</th><th>Spiller</th><th>Klub</th><th class="num">Mål</th></tr></thead><tbody>
    <?php foreach($statTopscorers as $t): ?><tr><td class="num"><?= (int)$t['rank'] ?></td><td class="name"><?= $statE($t['name']) ?></td><td class="club"><?= $statLogo($t['logo']) ?><?= $statE($t['club']) ?></td><td class="num strong"><?= (int)$t['goals'] ?></td></tr><?php endforeach; ?>
    </tbody></table><div class="aliga-stats-note">Kilde: A-Ligaens officielle topscorerliste.</div><?php endif; ?>
   </section>
   <section class="aliga-stats-card">
    <h3>Røde kort – spillere</h3>
    <?php if(!$statMatchUrls): ?><div class="aliga-no-data">Ingen spillede kampe fundet.</div><?php elseif(!$statRedPlayers): ?><div class="aliga-no-data">Ingen røde kort i <?= (int)$statMatchesRead ?> spillede kampe.</div><?php else: ?>
    <table class="aliga-stats-table"><thead><tr><th>Spiller</th><th>Klub</th><th class="num" title="Røde kort i alt">Røde</th></tr></thead><tbody>
    <?php foreach($statRedPlayers as $r): ?><tr><td class="name"><?= $statE($r['name']) ?></td><td class="club"><?= $statLogo($r['logo']) ?><?= $statE($r['club']) ?></td><td class="num strong"><span class="aliga-card red"></span><?= (int)$r['red'] ?><?php if($r['yellowred']): ?><small> (<?= (int)$r['yellowred'] ?> × 2. gule)</small><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
    <div class="aliga-stats-note">Optalt fra kampforløbet i <?= (int)$statMatchesRead ?> af <?= count($statMatchUrls) ?> spillede kampe. 2. gule kort tæller som rødt.</div>
   </section>
   <section class="aliga-stats-card">
    <h3>Kort pr. hold</h3>
    <?php if(!$statTeamCards): ?><div class="aliga-no-data">Ingen data.</div><?php else: ?>
    <table class="aliga-stats-table"><thead><tr><th>Klub</th><th class="num"><span class="aliga-card red"></span>Røde</th><th class="num"><span class="aliga-card yellow"></span>Gule</th></tr></thead><tbody>
    <?php foreach($statTeamCards as $t): ?><tr><td class="club"><?= $statLogo($t['logo']) ?><?= $statE($t['club']) ?></td><td class="num strong"><?= (int)$t['red'] ?></td><td class="num"><?= (int)$t['yellow'] ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
    <div class="aliga-stats-note">Gule kort tæller ikke det 2. gule, der giver rødt.</div>
   </section>
   <section class="aliga-stats-card">
    <h3>Flest titler</h3>
    <table class="aliga-stats-table"><thead><tr><th>Klub</th><th class="num" title="Danske mesterskaber">DM</th><th class="num" title="Pokaltitler">Pokal</th></tr></thead><tbody>
    <?php $statAllClubs=array_unique(array_merge(array_keys($statLeagueTitles),array_keys($statCupTitles))); usort($statAllClubs,function($a,$b) use($statLeagueTitles,$statCupTitles){return [($statLeagueTitles[$b]??0)+($statCupTitles[$b]??0),$statLeagueTitles[$b]??0]<=>[($statLeagueTitles[$a]??0)+($statCupTitles[$a]??0),$statLeagueTitles[$a]??0];}); foreach($statAllClubs as $c): ?><tr><td class="name"><?= $statE($c) ?></td><td class="num strong"><?= (int)($statLeagueTitles[$c]??0) ?: '–' ?></td><td class="num"><?= (int)($statCupTitles[$c]??0) ?: '–' ?></td></tr><?php endforeach; ?>
    </tbody></table>
   </section>
   <section class="aliga-stats-card">
    <h3>Danske mestre</h3>
    <div class="aliga-stats-scroll"><table class="aliga-stats-table"><thead><tr><th class="num">Sæson</th><th>Mester</th><th>Nr. 2</th></tr></thead><tbody>
    <?php foreach(array_reverse($statHistory['mestre']) as $r): ?><tr><td class="num"><?= $statE($r[0]) ?></td><td class="name strong"><?= $statE($r[1]) ?></td><td><?= $statE($r[2]) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="aliga-stats-note">1973–1980 blev mesterskabet afgjort i en finale. Kilde: Wikipedia (DBU/RSSSF).</div>
   </section>
   <section class="aliga-stats-card">
    <h3>Pokalvindere</h3>
    <div class="aliga-stats-scroll"><table class="aliga-stats-table"><thead><tr><th class="num">År</th><th>Vinder</th><th class="num">Finale</th><th>Modstander</th></tr></thead><tbody>
    <?php foreach(array_reverse($statHistory['pokal']) as $r): ?><tr><td class="num"><?= $statE($r[0]) ?></td><td class="name strong"><?= $statE($r[1]) ?></td><td class="num"><?= $statE($r[2]) ?></td><td><?= $statE($r[3]) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="aliga-stats-note">Kilde: Wikipedia (DBU).</div>
   </section>
  </div>
 </div>

 <div class="aliga-view" id="aligaViewLinks"><div class="aliga-standings"><h2>Links</h2><div class="aliga-links"><a href="https://hbkogew.eventii.dk" target="_blank" rel="noopener">Billetter</a><a href="https://hbkogewomen.dk" target="_blank" rel="noopener">Klub hjemmeside</a><a href="https://www.a-liga.dk/" target="_blank" rel="noopener">A-Ligaen (a-liga.dk)</a><a href="https://bold.dk/livescore" target="_blank" rel="noopener">Bold.dk Livescore</a><a href="https://www.uefa.com/womenschampionsleague/standings/" target="_blank" rel="noopener">Champions league stilling</a><a href="https://www.uefa.com/nationalassociations/uefarankings/womenscountry/" target="_blank" rel="noopener">UEFA Lande rangliste</a><a href="https://www.uefa.com/nationalassociations/uefarankings/womensclub/" target="_blank" rel="noopener">UEFA klub rangliste</a></div></div></div>
</div>
<script>
var aligaViews=['matches','live','standings','cl','clTeams','pokal','hold','uefa','uefaClubs','europa','bracket','links','stats'];
function addLiveId(tid,gid,sid,name,description){var f=document.getElementById('aligaAddLiveIdForm');if(!f)return;var selected=description||'TurneringsID';f.elements['TurneringsID'].value=selected==='TurneringsID'?(parseInt(tid,10)||-1):-1;f.elements['GruppeID'].value=selected==='GruppeID'?(parseInt(gid,10)||-1):-1;f.elements['StageID'].value=selected==='StageID'?(parseInt(sid,10)||-1):-1;f.elements['Turnering'].value=selected==='Turnering'?(name||''):'';f.elements['Beskrivelse'].value=selected==='TurneringsID'?(name||'TurneringsID'):selected==='Turnering'?(name||'Turnering'):selected;f.submit();}

// Hvilke kilder hver fane bygger på – bruges til linjen "Data fra …".
var aligaViewSources={matches:['aligaMatches'],live:['bold'],standings:['aligaStandings'],hold:['aligaMatches','aligaStandings','dbu','uefaMatches'],cl:['uefaMatches'],clTeams:['uefaMatches'],pokal:['dbu'],bracket:['uefaMatches'],europa:['uefaMatches'],uefa:['uefaRank'],uefaClubs:['uefaRank'],stats:['aligaMatches','aligaStandings'],links:[]};
function updateAligaDataAge(view){
 var el=document.getElementById('aligaDataAge'),dataEl=document.getElementById('aligaDataAgeData');if(!el||!dataEl)return;
 var data={};try{data=JSON.parse(dataEl.textContent||'{}');}catch(e){}
 // Kilder med samme navn (fx A-Ligaens kampe og stilling) slås sammen; den ældste vises.
 var byLabel={},order=[];
 (aligaViewSources[view]||[]).forEach(function(k){var d=data[k];if(!d)return;var cur=byLabel[d.label];if(!cur){order.push(d.label);byLabel[d.label]={label:d.label,when:d.when,ts:d.ts,stale:d.stale};}else{if(d.ts<cur.ts){cur.ts=d.ts;cur.when=d.when;}cur.stale=cur.stale||d.stale;}});
 var parts=order.map(function(l){var d=byLabel[l];return d.stale?'<span class="stale" title="Kilden kunne ikke kontaktes – viser senest gemte data">⚠ '+escapeEuropa(d.label)+' '+escapeEuropa(d.when)+' (kunne ikke opdateres)</span>':escapeEuropa(d.label)+' '+escapeEuropa(d.when);});
 el.innerHTML=parts.length?'Data fra '+parts.join(' · '):'';
}
function showAligaView(view){
 if(aligaViews.indexOf(view)===-1)view='matches';
 updateAligaDataAge(view);
 aligaViews.forEach(function(v){var el=document.getElementById('aligaView'+v.charAt(0).toUpperCase()+v.slice(1));var tab=document.getElementById('aligaTab'+v.charAt(0).toUpperCase()+v.slice(1));if(el)el.classList.toggle('active',view===v);if(tab)tab.classList.toggle('active',view===v);});
 try{sessionStorage.setItem('aligaActiveView',view);}catch(e){}
 if(view==='bracket')renderEuropaBracket();
}

// Viser alle kommende Champions League-kampe i detaljefeltet, grupperet pr. runde.
function showClUpcomingAll(){
 var detail=document.getElementById('aligaClTeamDetail'),dataEl=document.getElementById('aligaClHoldMatchesData');
 if(!detail||!dataEl)return;
 document.querySelectorAll('.aliga-europa-club[data-cl-team-id]').forEach(function(b){b.classList.remove('selected');});
 var allBtn=document.getElementById('aligaClUpcomingAll');if(allBtn)allBtn.classList.add('selected');
 var matches=[];try{matches=JSON.parse(dataEl.textContent||'[]');}catch(e){}
 var danish={};document.querySelectorAll('.aliga-europa-club.denmark[data-cl-team-id]').forEach(function(b){danish[b.getAttribute('data-cl-team-id')]=true;});
 var now=new Date();
 var upcoming=matches.filter(function(m){var played=['FINISHED','AWARDED','ABANDONED'].indexOf(m.status)!==-1||(m.homeScore!==null&&m.awayScore!==null&&m.date&&new Date(m.date)<now);return !played;});
 upcoming.sort(function(a,b){return String(a.date||'').localeCompare(String(b.date||''));});
 var opts={day:'2-digit',month:'2-digit',year:'numeric'};
 function fmt(v){var d=v?new Date(v):null;return d&&!isNaN(d.getTime())?d.toLocaleDateString('da-DK',opts)+' · '+d.toLocaleTimeString('da-DK',{hour:'2-digit',minute:'2-digit'}):'Dato afventer';}
 var html='<h3>Alle kommende kampe</h3><div class="aliga-europa-detail-sub">UEFA Women’s Champions League 2026/27 · danske klubber er fremhævet</div>';
 if(upcoming.length){
  var lastRound=null;
  upcoming.forEach(function(m){
   var round=m.round||'Kommende kampe';
   if(round!==lastRound){html+='<div class="aliga-europa-group-title">'+escapeEuropa(round)+'</div>';lastRound=round;}
   var isDk=danish[m.homeId]||danish[m.awayId];
   html+='<div class="aliga-europa-match wide'+(isDk?' danish':'')+'"><div class="aliga-europa-match-date">'+escapeEuropa(fmt(m.date))+'</div><div><div class="aliga-europa-match-teams">'+escapeEuropa(m.home)+' – '+escapeEuropa(m.away)+'</div></div><div class="aliga-europa-match-score">–</div></div>';
  });
 } else html+='<div class="aliga-europa-empty">Ingen kommende kampe offentliggjort endnu.</div>';
 detail.innerHTML=html;
}
function showClTeamById(id){
 var button=document.querySelector('.aliga-europa-club[data-cl-team-id="'+String(id).replace(/["\\]/g,'')+'"]');
 if(button)showClTeam(button);
}
function showClTeam(button){
 var id=button.getAttribute('data-cl-team-id');
 var allBtn=document.getElementById('aligaClUpcomingAll');if(allBtn)allBtn.classList.remove('selected');
 document.querySelectorAll('.aliga-europa-club[data-cl-team-id]').forEach(function(b){b.classList.toggle('selected',b===button);});
 var dataEl=document.getElementById('aligaClHoldMatchesData'),detail=document.getElementById('aligaClTeamDetail');
 if(!dataEl||!detail)return;
 var matches=[];try{matches=JSON.parse(dataEl.textContent||'[]');}catch(e){}
 var nameEl=button.querySelector('.aliga-europa-club-name');var clubName=nameEl?nameEl.childNodes[0].textContent.trim():'Klub';
 var selected=matches.filter(function(m){return m.homeId===id||m.awayId===id;});
 var now=new Date();
 var played=selected.filter(function(m){return ['FINISHED','AWARDED','ABANDONED'].indexOf(m.status)!==-1||(m.homeScore!==null&&m.awayScore!==null&&m.date&&new Date(m.date)<now);});
 var upcoming=selected.filter(function(m){return played.indexOf(m)===-1;});
 function renderMatch(m){var d=m.date?new Date(m.date):null;var date=d&&!isNaN(d.getTime())?d.toLocaleDateString('da-DK',{day:'2-digit',month:'2-digit',year:'numeric'}):'Dato afventer';var score=(m.homeScore!==null&&m.awayScore!==null)?m.homeScore+' – '+m.awayScore:'–';return '<div class="aliga-europa-match"><div class="aliga-europa-match-date">'+date+'</div><div><div class="aliga-europa-match-teams">'+escapeEuropa(m.home)+' – '+escapeEuropa(m.away)+'</div><div class="aliga-europa-round">'+escapeEuropa(m.round||"UEFA Women's Champions League")+'</div></div><div class="aliga-europa-match-score">'+score+'</div></div>';}
 var html='<h3>'+escapeEuropa(clubName)+'</h3><div class="aliga-europa-detail-sub">Kampe i UEFA Women’s Champions League 2026/27</div><div class="aliga-europa-group-title">Kommende kampe</div>';
 html+=upcoming.length?upcoming.map(renderMatch).join(''):'<div class="aliga-europa-empty">Ingen kommende kampe offentliggjort endnu.</div>';
 html+='<div class="aliga-europa-group-title">Tidligere kampe</div>';
 html+=played.length?played.slice().reverse().map(renderMatch).join(''):'<div class="aliga-europa-empty">Ingen tidligere kampe fundet i UEFA’s kampdata.</div>';
 detail.innerHTML=html;
}


function filterPokalTeams(){
 var input=document.getElementById('aligaPokalTeamFilter');
 var list=document.querySelectorAll('[data-pokal-team]');
 var query=(input?input.value:'').toLocaleLowerCase('da-DK').trim();
 var visible=0;
 list.forEach(function(button){
  var haystack=(button.getAttribute('data-pokal-search')||button.textContent||'').toLocaleLowerCase('da-DK');
  var show=!query||haystack.indexOf(query)!==-1;
  button.style.display=show?'':'none';
  if(show)visible++;
 });
 var count=document.getElementById('aligaPokalTeamFilterCount');
 var empty=document.getElementById('aligaPokalTeamFilterEmpty');
 if(count)count.textContent=visible+' af '+list.length+' hold';
 if(empty)empty.hidden=visible!==0;
}


function filterAligaHoldTeams(){
 var input=document.getElementById('aligaHoldTeamFilter'),q=(input?input.value:'').toLocaleLowerCase('da-DK');
 var list=document.querySelectorAll('[data-aliga-hold-id]'),visible=0;
 list.forEach(function(button){var hay=(button.getAttribute('data-aliga-hold-search')||button.textContent||'').toLocaleLowerCase('da-DK');var show=hay.indexOf(q)!==-1;button.style.display=show?'':'none';if(show)visible++;});
 var count=document.getElementById('aligaHoldTeamFilterCount'),empty=document.getElementById('aligaHoldTeamFilterEmpty');if(count)count.textContent=visible+' af '+list.length+' hold';if(empty)empty.hidden=visible!==0;
}
function showAligaHoldTeam(button){
 var id=button.getAttribute('data-aliga-hold-id');
 document.querySelectorAll('[data-aliga-hold-id]').forEach(function(b){b.classList.toggle('selected',b===button);});
 var dataEl=document.getElementById('aligaHoldMatchesData'),detail=document.getElementById('aligaHoldDetail');if(!dataEl||!detail)return;
 var all=[];try{all=JSON.parse(dataEl.textContent||'[]');}catch(e){}
 var nameEl=button.querySelector('.aliga-europa-club-name'),name=nameEl?nameEl.childNodes[0].textContent.trim():id;
 function norm(v){return String(v||'').toLocaleLowerCase('da-DK').replace(/æ/g,'ae').replace(/ø/g,'oe').replace(/å/g,'aa').replace(/\b(women|women's|kvinder|kvindefodbold|wfc|fc|if|bk|boldklub|fodbold)\b/g,' ').replace(/[^a-z0-9]/g,'');}
 var key=norm(name),selected=all.filter(function(m){var h=norm(m.home),a=norm(m.away);return h===key||a===key||(key.length>=5&&(h.indexOf(key)!==-1||key.indexOf(h)!==-1||a.indexOf(key)!==-1||key.indexOf(a)!==-1));});
 var now=new Date(),today=new Date(now.getFullYear(),now.getMonth(),now.getDate()),limit=new Date(today);limit.setMonth(limit.getMonth()+3);
 function dateObj(s){var p=String(s||'').slice(0,10).split('-');return p.length===3?new Date(+p[0],+p[1]-1,+p[2]):null;}
 function isPlayed(m){var d=dateObj(m.date);return !!m.played&&!!d&&d<=today;}
 var played=selected.filter(isPlayed).sort(function(a,b){return (b.date+' '+(b.time||'')).localeCompare(a.date+' '+(a.time||''));}).slice(0,5);
 var upcoming=selected.filter(function(m){var d=dateObj(m.date);return !isPlayed(m)&&d&&d>=today&&d<=limit;}).sort(function(a,b){return (a.date+' '+(a.time||'')).localeCompare(b.date+' '+(b.time||''));});
 function render(m){var d=dateObj(m.date),date=d?d.toLocaleDateString('da-DK',{day:'2-digit',month:'2-digit',year:'numeric'}):m.date;var score=(isPlayed(m)&&m.homeScore!==null&&m.awayScore!==null)?m.homeScore+' – '+m.awayScore:'–';return '<div class="aliga-europa-match"><div class="aliga-europa-match-date">'+escapeEuropa(date)+(m.time?' · '+escapeEuropa(m.time):'')+'</div><div><div class="aliga-europa-match-teams">'+escapeEuropa(m.home)+' – '+escapeEuropa(m.away)+'</div><div class="aliga-europa-round">'+escapeEuropa(m.competition||'Turnering')+(m.round?' · '+escapeEuropa(m.round):'')+'</div></div><div class="aliga-europa-match-score">'+score+'</div></div>';}
 var html='<div class="aliga-europa-detail-sub">Kampe på tværs af turneringer · seneste 5 spillede kampe</div><div class="aliga-europa-group-title">Kommende kampe · næste 3 måneder</div>';
 html+=upcoming.length?upcoming.map(render).join(''):'<div class="aliga-europa-empty">Ingen kommende kampe fundet i perioden.</div>';
 html+='<div class="aliga-europa-group-title">Seneste spillede kampe</div>';
 html+=played.length?played.map(render).join(''):'<div class="aliga-europa-empty">Ingen spillede kampe fundet i de tilgængelige turneringsdata.</div>';
 var info={};try{info=JSON.parse((document.getElementById('aligaHoldInfoData')||{}).textContent||'{}')[id]||{};}catch(e){}
 var tabs=[['matches','Kampe'],['info','Klubinfo'],['squad','Spillere'],['national','Landshold']];
 detail.innerHTML='<h3>'+escapeEuropa(name)+'</h3><div class="aliga-hold-tabs" role="tablist">'+tabs.map(function(t){return '<button type="button" role="tab" data-hold-tab="'+t[0]+'">'+t[1]+'</button>';}).join('')+'</div><div id="aligaHoldTabBody"></div>';
 function select(tab){
  aligaHoldTab=tab;
  detail.querySelectorAll('[data-hold-tab]').forEach(function(b){var on=b.getAttribute('data-hold-tab')===tab;b.classList.toggle('active',on);b.setAttribute('aria-selected',on?'true':'false');});
  var body=document.getElementById('aligaHoldTabBody');
  if(tab==='info')body.innerHTML=renderAligaHoldInfo(info);
  else if(tab==='squad'||tab==='national')loadAligaHoldSquad(info.clubId,body,info.goals||{},tab);
  else body.innerHTML=html;
 }
 detail.querySelectorAll('[data-hold-tab]').forEach(function(b){b.addEventListener('click',function(){select(b.getAttribute('data-hold-tab'));});});
 select(aligaHoldTab);
}
var aligaHoldTab='matches',aligaSquadCache={};
function renderAligaHoldInfo(i){
 var e=function(v){return escapeEuropa(v===0?'0':v);},out='';
 function box(title,content){return '<section class="aliga-hold-info-box"><div class="aliga-europa-group-title">'+title+'</div>'+content+'</section>';}
 function none(t){return '<div class="aliga-europa-empty">'+t+'</div>';}
 if(!i||!i.clubId&&!i.rank)return none('Der er ingen klubinfo for dette hold.');
 var facts=[];
 if(i.rank)facts.push(['A-Ligaen '+e(i.season||'')+(i.phase?' · '+e(i.phase):''),e(i.rank)+'. plads · '+e(i.points)+' point'+(i.grundspilRank?' <small>(nr. '+e(i.grundspilRank)+' i grundspillet)</small>':'')]);
 facts.push(['UEFA-klubrangering',i.uefa?e(i.uefa.rank)+'. plads · '+Number(i.uefa.total).toLocaleString('da-DK',{minimumFractionDigits:1})+' point':'Ikke på ranglisten']);
 facts.push(['Topscorer i sæsonen',i.topscorer?e(i.topscorer.name)+' · '+e(i.topscorer.goals)+' mål':'Ingen mål registreret']);
 facts.push(['Kort i sæsonen',i.cards?'<span class="aliga-card yellow" title="Gule kort"></span> '+e(i.cards.yellow)+' gule &nbsp; <span class="aliga-card red" title="Røde kort"></span> '+e(i.cards.red)+' røde':'Ingen data']);
 out+='<div class="aliga-hold-facts">'+facts.map(function(f){return '<div><span>'+f[0]+'</span><strong>'+f[1]+'</strong></div>';}).join('')+'</div>';
 var t=i.titles||[];
 out+=box('Titler de seneste 10 år',t.length?'<div class="aliga-hold-titles">'+t.map(function(x){return '<span class="aliga-hold-title">'+(x.type==='Danmarksmester'?'🏆 DM ':'🥇 Pokal ')+e(x.season)+'</span>';}).join('')+'</div>':none('Ingen titler de seneste 10 år.'));
 var p=i.places||[];
 out+=box('Placering i ligaen de seneste 10 sæsoner',p.length?'<div class="aliga-hold-places">'+p.slice().reverse().map(function(x){var cls=x.pos===1?' gold':x.pos&&x.pos<=3?' top':'';var v=x.pos?x.pos+'.':(x.known?'–':'?');var tip=x.pos?x.pos+'. plads':(x.known?'Ikke i den bedste række':'Placering ukendt (kun top 3 kendes)');return '<div class="aliga-hold-place'+cls+'" title="'+e(tip)+'"><strong>'+e(v)+'</strong><span>'+e(x.season)+'</span></div>';}).join('')+'</div><div class="aliga-hold-note">– = ikke i den bedste række · ? = ukendt</div>':none('Ingen placeringer fundet.'));
 var c=i.cup||[];
 out+=box('Pokalen · kvartfinale eller bedre',c.length?c.map(function(x){return '<div class="aliga-hold-row"><span>'+e(x.season)+'</span><strong>'+e(x.result)+'</strong></div>';}).join('')+'<div class="aliga-hold-note">Tidligere sæsoner: kun finaler er registreret i historikken.</div>':none('Ingen kvartfinaler eller finaler registreret.'));
 if(i.url)out+='<div class="aliga-hold-note"><a href="'+e(i.url)+'" target="_blank" rel="noopener">Klubbens side på a-liga.dk ↗</a></div>';
 return out;
}
function loadAligaHoldSquad(clubId,body,goals,tab){
 var draw=function(d){return tab==='national'?renderAligaNational(d):renderAligaSquad(d,goals);};
 if(!clubId){body.innerHTML='<div class="aliga-europa-empty">Truppen kan ikke vises for dette hold.</div>';return;}
 if(aligaSquadCache[clubId]){body.innerHTML=draw(aligaSquadCache[clubId]);return;}
 body.innerHTML='<div class="aliga-europa-empty">Henter spillere …</div>';
 fetch(location.pathname+'?aligaSquad='+encodeURIComponent(clubId),{headers:{'Accept':'application/json'}}).then(function(r){return r.json();}).then(function(d){
  if(d&&d.players&&d.players.length)aligaSquadCache[clubId]=d;
  if(aligaHoldTab===tab&&document.getElementById('aligaHoldTabBody')===body)body.innerHTML=draw(d);
 }).catch(function(){body.innerHTML='<div class="aliga-europa-empty">Truppen kunne ikke hentes.</div>';});
}
function aligaNationalLine(p){
 var n=p.national,e=function(v){return escapeEuropa(v===0?'0':v);};if(!n)return '';
 function stats(x){var a=[];if(x.caps!==null)a.push(x.caps+(x.caps===1?' kamp':' kampe'));if(x.goals!==null)a.push(x.goals+' mål');return a.length?' · '+a.join(', '):'';}
 if(n.senior)return '<i class="aliga-squad-nt'+(n.senior.active?'':' former')+'">'+(n.senior.active?'A-landshold':'Tidl. A-landshold')+': '+e(n.senior.team)+e(stats(n.senior))+(n.senior.active?'':' ('+e(n.senior.years)+')')+'</i>';
 return '<i class="aliga-squad-nt youth">'+e(n.youth.team)+e(stats(n.youth))+'</i>';
}
function renderAligaNational(d){
 var e=function(v){return escapeEuropa(v===0?'0':v);};
 if(!d||!d.players||!d.players.length)return '<div class="aliga-europa-empty">'+e(d&&d.error||'Ingen spillere fundet.')+'</div>';
 var senior=d.players.filter(function(p){return p.national&&p.national.senior;}),youth=d.players.filter(function(p){return p.national&&!p.national.senior&&p.national.youth;});
 senior.sort(function(a,b){var x=a.national.senior,y=b.national.senior;return (y.active-x.active)||((y.caps||0)-(x.caps||0))||a.name.localeCompare(b.name,'da');});
 youth.sort(function(a,b){return ((b.national.youth.caps||0)-(a.national.youth.caps||0))||a.name.localeCompare(b.name,'da');});
 var countries={};senior.forEach(function(p){if(p.national.senior.active)countries[p.national.senior.team]=(countries[p.national.senior.team]||0)+1;});
 var active=senior.filter(function(p){return p.national.senior.active;}).length;
 function link(p){return '<a href="'+e((p.national&&p.national.lang==='club'?p.clubUrl:p.wikiUrl)||p.clubUrl||p.url)+'" target="_blank" rel="noopener">'+e(p.name)+'</a>';}
 function num(v){return v===null||v===undefined?'–':e(v);}
 function table(list,key,teamLabel){return '<table class="aliga-stats-table aliga-nt-table"><thead><tr><th>Spiller</th><th>'+teamLabel+'</th><th class="num">Kampe</th><th class="num">Mål</th><th>Periode</th></tr></thead><tbody>'+list.map(function(p){var x=p.national[key];return '<tr'+(x.active?'':' class="former"')+'><td class="name">'+link(p)+'</td><td>'+e(x.team)+'</td><td class="num strong">'+num(x.caps)+'</td><td class="num">'+num(x.goals)+'</td><td>'+e(x.years||'–')+(key==='senior'&&!x.active?' <small>(tidl.)</small>':'')+'</td></tr>';}).join('')+'</tbody></table>';}
 var out='<div class="aliga-hold-facts"><div><span>Aktive A-landsholdsspillere</span><strong>'+active+'</strong></div><div><span>Lande</span><strong>'+(Object.keys(countries).length?Object.keys(countries).sort(function(a,b){return countries[b]-countries[a]||a.localeCompare(b,'da');}).map(function(c){return e(c)+' ('+countries[c]+')';}).join(', '):'–')+'</strong></div><div><span>Ungdomslandsholdsspillere</span><strong>'+youth.length+'</strong></div></div>';
 out+='<div class="aliga-europa-group-title">A-landsholdsspillere</div>'+(senior.length?table(senior,'senior','Landshold'):'<div class="aliga-europa-empty">Ingen A-landsholdsspillere fundet.</div>');
 out+='<div class="aliga-europa-group-title">Ungdomslandshold (seneste hold)</div>'+(youth.length?table(youth,'youth','Hold'):'<div class="aliga-europa-empty">Ingen ungdomslandsholdsspillere fundet.</div>');
 var arts=d.wiki&&d.wiki.articles!==undefined?d.wiki.articles:0;
 var langNames={en:'engelsk',da:'dansk',is:'islandsk',no:'norsk',sv:'svensk',nl:'hollandsk'},langs=d.wiki&&d.wiki.langs?Object.keys(d.wiki.langs).map(function(l){return (langNames[l]||l)+' '+d.wiki.langs[l];}).join(', '):'';
 out+='<div class="aliga-hold-note">Kilde: spillernes artikler på Wikipedia ('+arts+' af '+d.players.length+' spillere har en artikel'+(langs?': '+e(langs):'')+')'+(d.club?' og '+e(d.club.name)+' (opdaterer antal A-landskampe)':'')+'. Engelsk bruges først, derefter dansk, islandsk, norsk, svensk og hollandsk. Spillere uden artikel kan mangle; de kan tilføjes i aliga-landshold.php. Kampe og mål er for landsholdet og kan være op til nogle måneder gamle.</div>';
 return out;
}
function renderAligaSquad(d,goals){
 var e=function(v){return escapeEuropa(v===0?'0':v);};goals=goals||{};
 if(!d||!d.players||!d.players.length)return '<div class="aliga-europa-empty">'+e(d&&d.error||'Ingen spillere fundet.')+'</div>';
 var groups=[],by={};
 d.players.forEach(function(p){if(!by[p.group]){by[p.group]=[];groups.push(p.group);}by[p.group].push(p);});
 return groups.map(function(g){return '<div class="aliga-europa-group-title">'+e(g)+' · '+by[g].length+'</div><div class="aliga-squad">'+by[g].map(function(p){
  var inf=p.info||{},ini=String(p.name||'').split(' ').map(function(w){return w.charAt(0).toUpperCase();}).slice(0,2).join('');
  var lines=[];
  if(inf['Nationalitet'])lines.push(e(inf['Nationalitet']));
  if(inf['Født'])lines.push('Født '+e(inf['Født']));
  if(inf['Position']&&/^Øvrige/.test(p.group))lines.push(e(inf['Position']));
  var stats=[];if(inf['Kampe i sæsonen'])stats.push(e(inf['Kampe i sæsonen'])+' kampe');
  // Mål: A-Ligaens profil, ellers optalt fra kampforløbene (A-Liga-kampe).
  if(inf['Mål i sæsonen'])stats.push(e(inf['Mål i sæsonen'])+' mål');else if(p.id&&goals[p.id])stats.push(e(goals[p.id])+' mål i ligaen');
  if(p.note)lines.push('<b>'+e(p.note)+'</b>');
  var c=p.club||{};if(c.cs)stats.push(e(c.cs)+' clean sheets');
  if(stats.length)lines.push(stats.join(' · '));
  var tot=[];if(c.appsTotal)tot.push(e(c.appsTotal)+' kampe');if(c.goalsTotal)tot.push(e(c.goalsTotal)+' mål');if(c.csTotal)tot.push(e(c.csTotal)+' clean sheets');
  if(tot.length)lines.push('I alt for klubben: '+tot.join(' · '));
  var nl=aligaNationalLine(p);if(nl)lines.push(nl);
  if(c.former)lines.push('<span class="aliga-squad-former" title="'+e(c.former)+'">Tidligere: '+e(c.former)+'</span>');
  return '<a class="aliga-squad-player" href="'+e(p.clubUrl||p.url)+'" target="_blank" rel="noopener"><div class="aliga-squad-photo">'+(p.photo?'<img src="'+e(p.photo)+'" alt="" loading="lazy" onerror="this.remove()">':'')+'<span>'+e(ini)+'</span></div><div class="aliga-squad-text"><strong>'+(p.number?'<em>'+e(p.number)+'</em> ':'')+e(p.name)+(p.wikiOnly?' <span class="aliga-squad-wikitag" title="Kun på Wikipedia">W</span>':'')+(p.clubOnly?' <span class="aliga-squad-wikitag" title="Kun på klubbens hjemmeside">K</span>':'')+'</strong>'+lines.map(function(l){return '<small>'+l+'</small>';}).join('')+'</div></a>';
 }).join('')+'</div>';}).join('')+'<div class="aliga-hold-note">Kilder: a-liga.dk'+(d.club?', <a href="'+e(d.club.url)+'" target="_blank" rel="noopener">'+e(d.club.name)+'</a>':'')+(d.wiki?' og <a href="'+e(d.wiki.url)+'" target="_blank" rel="noopener">Wikipedia</a>'+(d.wiki.updated?' (trup opdateret '+e(d.wiki.updated)+')':''):'')+' · <span class="aliga-squad-wikitag">W</span> = kun på Wikipedia'+(d.club?' · <span class="aliga-squad-wikitag">K</span> = kun på klubbens side':'')+' · klik på en spiller for profilen</div>';
}

function showPokalTeam(button){
 var id=button.getAttribute('data-pokal-team');
 document.querySelectorAll('[data-pokal-team]').forEach(function(b){b.classList.toggle('selected',b===button);});
 var dataEl=document.getElementById('aligaPokalMatchesData'),detail=document.getElementById('aligaPokalDetail');
 if(!dataEl||!detail)return;
 var matches=[];try{matches=JSON.parse(dataEl.textContent||'[]');}catch(e){}
 var nameEl=button.querySelector('.aliga-europa-club-name'),clubName=nameEl?nameEl.childNodes[0].textContent.trim():id;
 var selected=matches.filter(function(m){return m.home===id||m.away===id;});
 var now=new Date();
 var todayLocal=new Date(now.getFullYear(),now.getMonth(),now.getDate());
 var played=selected.filter(function(m){
  // En fremtidig dato har altid prioritet over eventuelle scorefelter i kildedata.
  var matchDate=m.date?new Date(m.date+'T12:00:00'):null;
  if(matchDate&&!isNaN(matchDate.getTime())&&matchDate>todayLocal)return false;
  return !!m.played||((m.homeScore!==null&&m.awayScore!==null)&&matchDate&&!isNaN(matchDate.getTime())&&matchDate<todayLocal);
 });
 var upcoming=selected.filter(function(m){return played.indexOf(m)===-1;});
 function renderMatch(m){var date=m.date?new Date(m.date+'T12:00:00').toLocaleDateString('da-DK',{day:'2-digit',month:'2-digit',year:'numeric'}):escapeEuropa(m.dateText||'Dato afventer');var score=m.result||((m.homeScore!==null&&m.awayScore!==null)?m.homeScore+' – '+m.awayScore:'–');return '<div class="aliga-europa-match"><div class="aliga-europa-match-date">'+date+(m.time?' · '+escapeEuropa(m.time):'')+'</div><div><div class="aliga-europa-match-teams">'+escapeEuropa(m.home)+' – '+escapeEuropa(m.away)+'</div><div class="aliga-europa-round">'+escapeEuropa(m.round||'KvindePokalen')+'</div></div><div class="aliga-europa-match-score">'+escapeEuropa(score)+'</div></div>';}
 var html='<h3>'+escapeEuropa(clubName)+'</h3><div class="aliga-europa-detail-sub">Kampe i KvindePokalen 2026/27</div><div class="aliga-europa-group-title">Kommende kampe</div>';
 html+=upcoming.length?upcoming.map(renderMatch).join(''):'<div class="aliga-europa-empty">Ingen kommende kampe offentliggjort endnu.</div>';
 html+='<div class="aliga-europa-group-title">Tidligere kampe</div>';
 html+=played.length?played.slice().reverse().map(renderMatch).join(''):'<div class="aliga-europa-empty">Ingen tidligere kampe fundet.</div>';
 detail.innerHTML=html;
}

function showEuropaTeamById(id){
 var button=document.querySelector('.aliga-europa-club[data-team-id="'+String(id).replace(/["\\]/g,'')+'"]');
 if(!button)return;
 showEuropaTeam(button);
}

function showEuropaTeam(button){
 var id=button.getAttribute('data-team-id');
 var allBtn=document.getElementById('aligaEuropaUpcomingAll');if(allBtn)allBtn.classList.remove('selected');
 document.querySelectorAll('.aliga-europa-club').forEach(function(b){b.classList.toggle('selected',b===button);});
 var dataEl=document.getElementById('aligaEuropaMatchesData'),upcomingEl=document.getElementById('aligaEuropaUpcomingData'),detail=document.getElementById('aligaEuropaDetail');
 if(!dataEl||!detail)return;
 var matches=[],roundMap={};try{matches=JSON.parse(dataEl.textContent||'[]');}catch(e){}
 try{roundMap=JSON.parse(upcomingEl?upcomingEl.textContent:'{}')||{};}catch(e){}
 var name=button.querySelector('.aliga-europa-club-name');var clubName=name?name.childNodes[0].textContent.trim():'Klub';
 var selected=matches.filter(function(m){return m.homeId===id||m.awayId===id;});
 var now=new Date();var played=selected.filter(function(m){return m.status==='FINISHED'||m.status==='AWARDED'||m.status==='ABANDONED'||(m.homeScore!==null&&m.awayScore!==null&&new Date(m.date)<now);});
 var upcoming=selected.filter(function(m){return played.indexOf(m)===-1;});
 var planned=roundMap[id]||null;
 function renderMatch(m){var d=m.date?new Date(m.date):null;var date=d&&!isNaN(d.getTime())?d.toLocaleDateString('da-DK',{day:'2-digit',month:'2-digit',year:'numeric'}):'Dato afventer';var score=(m.homeScore!==null&&m.awayScore!==null)?m.homeScore+' – '+m.awayScore:'–';return '<div class="aliga-europa-match"><div class="aliga-europa-match-date">'+date+'</div><div><div class="aliga-europa-match-teams">'+escapeEuropa(m.home)+' – '+escapeEuropa(m.away)+'</div><div class="aliga-europa-round">'+escapeEuropa(m.round||'')+'</div></div><div class="aliga-europa-match-score">'+score+'</div></div>';}
 function renderDateRange(from,to){var f=from?new Date(from+'T12:00:00'):null,t=to?new Date(to+'T12:00:00'):null;var opts={day:'2-digit',month:'2-digit',year:'numeric'};if(f&&!isNaN(f.getTime())&&t&&!isNaN(t.getTime()))return f.toLocaleDateString('da-DK',opts)+' – '+t.toLocaleDateString('da-DK',opts);if(f&&!isNaN(f.getTime()))return 'Fra '+f.toLocaleDateString('da-DK',opts);return 'Dato ikke fastlagt';}
 var html='<h3>'+escapeEuropa(clubName)+'</h3><div class="aliga-europa-detail-sub">'+(button.classList.contains('denmark')?'Dansk klub · ':'')+'Kampe i UEFA Women’s Europa Cup</div><div class="aliga-europa-group-title">Kommende kampe</div>';
 if(upcoming.length){html+=upcoming.map(renderMatch).join('');}
 else if(planned){var pairing=planned.opponent?escapeEuropa(clubName)+' – '+escapeEuropa(planned.opponent):planned.round;var note=planned.opponent?'Modstanderen er udledt af UEFA’s turneringsbracket · Kamptidspunkt afventer UEFA':'Modstander afventer afslutning af foregående runde';html+='<div class="aliga-europa-match"><div class="aliga-europa-match-date">'+escapeEuropa(renderDateRange(planned.from,planned.to))+'</div><div><div class="aliga-europa-match-teams">'+pairing+'</div><div class="aliga-europa-round">'+escapeEuropa(planned.round)+' · '+escapeEuropa(note)+'</div></div><div class="aliga-europa-match-score">–</div></div>';}
 else {html+='<div class="aliga-europa-empty">Ingen kommende kampe offentliggjort endnu.</div>';}
 html+='<div class="aliga-europa-group-title">Spillede kampe</div>';
 html+=played.length?played.slice().reverse().map(renderMatch).join(''):'<div class="aliga-europa-empty">Ingen spillede kampe fundet.</div>';
 detail.innerHTML=html;
}
// Viser alle kommende Europa Cup-kampe i detaljefeltet, grupperet pr. runde.
// Er der endnu ingen kampe i UEFA's feed, vises parringer udledt af turneringstræet.
function showEuropaUpcomingAll(){
 var detail=document.getElementById('aligaEuropaDetail'),dataEl=document.getElementById('aligaEuropaMatchesData'),upcomingEl=document.getElementById('aligaEuropaUpcomingData');
 if(!detail||!dataEl)return;
 document.querySelectorAll('.aliga-europa-club[data-team-id]').forEach(function(b){b.classList.remove('selected');});
 var allBtn=document.getElementById('aligaEuropaUpcomingAll');if(allBtn)allBtn.classList.add('selected');
 var matches=[],roundMap={};try{matches=JSON.parse(dataEl.textContent||'[]');}catch(e){}
 try{roundMap=JSON.parse(upcomingEl?upcomingEl.textContent:'{}')||{};}catch(e){}
 var danish={};document.querySelectorAll('.aliga-europa-club.denmark[data-team-id]').forEach(function(b){danish[b.getAttribute('data-team-id')]=true;});
 var now=new Date();
 var upcoming=matches.filter(function(m){var played=m.status==='FINISHED'||m.status==='AWARDED'||m.status==='ABANDONED'||(m.homeScore!==null&&m.awayScore!==null&&new Date(m.date)<now);return !played;});
 upcoming.sort(function(a,b){return String(a.date||'').localeCompare(String(b.date||''));});
 var opts={day:'2-digit',month:'2-digit',year:'numeric'};
 function fmt(v){var d=v?new Date(v):null;return d&&!isNaN(d.getTime())?d.toLocaleDateString('da-DK',opts)+' · '+d.toLocaleTimeString('da-DK',{hour:'2-digit',minute:'2-digit'}):'Dato afventer';}
 function fmtRange(f,t){var a=f?new Date(f+'T12:00:00'):null,b=t?new Date(t+'T12:00:00'):null;if(a&&!isNaN(a.getTime())&&b&&!isNaN(b.getTime()))return a.toLocaleDateString('da-DK',opts)+' – '+b.toLocaleDateString('da-DK',opts);return a&&!isNaN(a.getTime())?a.toLocaleDateString('da-DK',opts):'Dato afventer';}
 var html='<h3>Alle kommende kampe</h3><div class="aliga-europa-detail-sub">UEFA Women’s Europa Cup · danske klubber er fremhævet</div>';
 if(upcoming.length){
  var lastRound=null;
  upcoming.forEach(function(m){
   var round=m.round||'Kommende kampe';
   if(round!==lastRound){html+='<div class="aliga-europa-group-title">'+escapeEuropa(round)+'</div>';lastRound=round;}
   var isDk=danish[m.homeId]||danish[m.awayId];
   html+='<div class="aliga-europa-match wide'+(isDk?' danish':'')+'"><div class="aliga-europa-match-date">'+escapeEuropa(fmt(m.date))+'</div><div><div class="aliga-europa-match-teams">'+escapeEuropa(m.home)+' – '+escapeEuropa(m.away)+'</div></div><div class="aliga-europa-match-score">–</div></div>';
  });
 } else {
  var seen={},pairs=[];
  Object.keys(roundMap).forEach(function(id){var p=roundMap[id];if(!p||!p.opponentId)return;var key=[id,String(p.opponentId)].sort().join('|');if(seen[key])return;seen[key]=true;pairs.push({id:id,p:p});});
  if(pairs.length){
   html+='<div class="aliga-europa-group-title">'+escapeEuropa(pairs[0].p.round||'Næste runde')+'</div>';
   pairs.forEach(function(x){var btn=document.querySelector('.aliga-europa-club[data-team-id="'+String(x.id).replace(/["\\]/g,'')+'"] .aliga-europa-club-name');var name=btn?btn.childNodes[0].textContent.trim():'';var isDk=danish[x.id]||danish[String(x.p.opponentId)];
    html+='<div class="aliga-europa-match'+(isDk?' danish':'')+'"><div class="aliga-europa-match-date">'+escapeEuropa(fmtRange(x.p.from,x.p.to))+'</div><div><div class="aliga-europa-match-teams">'+escapeEuropa(name)+' – '+escapeEuropa(x.p.opponent)+'</div><div class="aliga-europa-round">Udledt af turneringstræet · kamptidspunkt afventer UEFA</div></div><div class="aliga-europa-match-score">–</div></div>';});
  } else html+='<div class="aliga-europa-empty">Ingen kommende kampe offentliggjort endnu.</div>';
 }
 detail.innerHTML=html;
}
function escapeEuropa(s){return String(s||'').replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}

function renderEuropaBracket(){
 var host=document.getElementById('aligaEuropaBracket'),dataEl=document.getElementById('aligaEuropaBracketData');
 if(!host||!dataEl)return;
 var data={};try{data=JSON.parse(dataEl.textContent||'{}');}catch(e){}
 function esc(s){return escapeEuropa(s||'');}
 function fmtDate(v){if(!v)return 'Dato afventer';var d=new Date(v);return isNaN(d.getTime())?'Dato afventer':d.toLocaleDateString('da-DK',{day:'2-digit',month:'short'});}
 function participant(p){var cls='aliga-bracket-team'+(p.countryCode==='DEN'?' danish':'');return '<div class="'+cls+'">'+(p.logo?'<img src="'+esc(p.logo)+'" alt="">':'<span class="aliga-bracket-placeholder">○</span>')+'<span>'+esc(p.name)+'</span></div>';}
 function matchCard(node,roundLabel){
  if(!node)return '<div class="aliga-bracket-card empty"><div class="aliga-bracket-round">'+esc(roundLabel)+'</div><div class="aliga-bracket-team">Afventer lodtrækning</div></div>';
  var parts=node.participants||[];while(parts.length<2)parts.push({name:'Afventer modstander'});
  var matches=node.matches||[];var matchHtml='';
  if(matches.length){matchHtml=matches.map(function(m){var date=fmtDate(m.date);var score=(m.homeScore!==null&&m.awayScore!==null)?m.homeScore+'–'+m.awayScore:'VS';return '<div class="aliga-bracket-leg"><span>'+date+'</span><b>'+score+'</b></div>';}).join('');}
  else matchHtml='<div class="aliga-bracket-leg pending">'+esc(node.round||roundLabel)+' · Kampdato afventer</div>';
  return '<div class="aliga-bracket-card"><div class="aliga-bracket-round">'+esc(roundLabel||node.round)+'</div>'+participant(parts[0])+participant(parts[1])+'<div class="aliga-bracket-legs">'+matchHtml+'</div></div>';
 }
 function column(title,nodes){return '<div class="aliga-bracket-column"><div class="aliga-bracket-column-title">'+esc(title)+'</div><div class="aliga-bracket-column-list">'+(nodes||[]).map(function(n){return matchCard(n,title);}).join('')+'</div></div>';}
 var left=data.left||{},right=data.right||{},names=data.roundNames||{};
 var r16=names['0']||'Ottendedelsfinaler',qf=names['1']||'Kvartfinaler',sf=names['2']||'Semifinaler',finalName=names['3']||'Finale';
 var finalCard=matchCard(data.final,finalName);
 // Smal skærm: vis runderne under hinanden i stedet for et træ med 7 kolonner.
 var stacked=host.clientWidth>0&&host.clientWidth<760;
 host.classList.toggle('stacked',stacked);
 if(stacked){
  function stage(title,nodes){nodes=(nodes||[]).filter(function(n){return n!==undefined;});return '<div class="aliga-bracket-stage"><div class="aliga-bracket-column-title">'+esc(title)+'</div><div class="aliga-bracket-stage-list">'+(nodes.length?nodes:[null]).map(function(n){return matchCard(n,title);}).join('')+'</div></div>';}
  host.innerHTML=stage(r16,(left.round16||[]).concat((right.round16||[]).slice().reverse()))+stage(qf,(left.quarter||[]).concat((right.quarter||[]).slice().reverse()))+stage(sf,[left.semi,right.semi].filter(Boolean))+'<div class="aliga-bracket-stage aliga-bracket-final"><div class="aliga-bracket-column-title">'+esc(finalName)+'</div>'+finalCard+'</div>';
  return;
 }
 host.innerHTML=column(r16,left.round16)+column(qf,left.quarter)+column(sf,left.semi?[left.semi]:[]).replace('class="aliga-bracket-column"','class="aliga-bracket-column centre-left"')+'<div class="aliga-bracket-final"><div class="aliga-bracket-column-title">'+esc(finalName)+'</div>'+finalCard+'</div>'+column(sf,right.semi?[right.semi]:[]).replace('class="aliga-bracket-column"','class="aliga-bracket-column centre-right"')+column(qf,right.quarter)+column(r16,right.round16);
}

// Tegn turneringstræet igen, når vinduets bredde ændres (skift mellem træ og liste).
var aligaBracketResizeTimer=null;
window.addEventListener('resize',function(){clearTimeout(aligaBracketResizeTimer);aligaBracketResizeTimer=setTimeout(function(){if(getAligaActiveView()==='bracket')renderEuropaBracket();},150);});

function filterAllLiveScores(){
 var search=(document.getElementById('aligaAllLiveSearch')?.value||'').trim().toLocaleLowerCase();
 var tournament=document.getElementById('aligaAllLiveTournament')?.value||'';
 var status=document.getElementById('aligaAllLiveStatus')?.value||'';
 var rows=document.querySelectorAll('#aligaAllLiveRows tr');var visible=0;
 rows.forEach(function(row){
  var matchesSearch=!search||row.textContent.toLocaleLowerCase().indexOf(search)!==-1;
  var matchesTournament=!tournament||row.getAttribute('data-tournament')===tournament;
  var matchesStatus=!status||row.getAttribute('data-status')===status;
  var show=matchesSearch&&matchesTournament&&matchesStatus;row.hidden=!show;if(show)visible++;
 });
 var count=document.getElementById('aligaAllLiveCount');if(count)count.textContent=visible+' af '+rows.length+' kampe';
}

function toggleAllLiveScores(open){
 var panel=document.getElementById('aligaAllLiveScores');
 if(!panel)return;
 panel.hidden=typeof open==='boolean'?!open:!panel.hidden;
 var button=document.querySelector('.aliga-live-all-toggle');
 if(button)button.setAttribute('aria-expanded',panel.hidden?'false':'true');
 // Husk valget, så panelet stadig er åbent efter Gem/Slet/Tilføj.
 try{sessionStorage.setItem('aligaAllLiveOpen',panel.hidden?'0':'1');}catch(e){}
}
try{if(sessionStorage.getItem('aligaAllLiveOpen')==='1')toggleAllLiveScores(true);}catch(e){}
function refreshAligaPage(){
 try{sessionStorage.setItem('aligaActiveView',getAligaActiveView());}catch(e){}
 // refresh=1 beder serveren hente friske data i stedet for at bruge cachen.
 var url=new URL(window.location.href);url.searchParams.set('refresh','1');url.hash='';window.location.href=url.toString();
}
// Fjern refresh=1 fra adressen igen, så den automatiske genindlæsning bruger cachen.
try{var aligaUrl=new URL(window.location.href);if(aligaUrl.searchParams.has('refresh')){aligaUrl.searchParams.delete('refresh');history.replaceState(null,'',aligaUrl.toString());}}catch(e){}
function getAligaActiveView(){
 for(var i=0;i<aligaViews.length;i++){var el=document.getElementById('aligaView'+aligaViews[i].charAt(0).toUpperCase()+aligaViews[i].slice(1));if(el&&el.classList.contains('active'))return aligaViews[i];}
 return 'matches';
}
updateAligaDataAge(getAligaActiveView());
try{var savedAligaView=sessionStorage.getItem('aligaActiveView');if(savedAligaView&&aligaViews.indexOf(savedAligaView)!==-1)showAligaView(savedAligaView);}catch(e){}
// Opdater kun livescorevisningen automatisk, så brugerens øvrige faner ikke afbrydes.
// Ikke mens administrationspanelet er åbent, så indtastninger ikke går tabt.
window.setInterval(function(){var adminPanel=document.getElementById('aligaAllLiveScores');if(getAligaActiveView()==='live'&&!(adminPanel&&!adminPanel.hidden)){try{sessionStorage.setItem('aligaActiveView','live');}catch(e){}window.location.reload();}},60000);
function showAligaRound(id){
 var select=document.getElementById('aligaRoundSelect');
 document.querySelectorAll('#aligaViewMatches .aliga-round').forEach(function(r){r.style.display='none';});
 var selected=document.getElementById('aliga-round-'+id);
 if(selected)selected.style.display='block';
 if(select)select.value=id;
 updateAligaRoundButtons();
}
function changeAligaRound(direction){
 var select=document.getElementById('aligaRoundSelect');
 if(!select || !select.options.length)return;
 var next=select.selectedIndex+direction;
 if(next<0 || next>=select.options.length)return;
 select.selectedIndex=next;
 showAligaRound(select.value);
}
function updateAligaRoundButtons(){
 var select=document.getElementById('aligaRoundSelect');
 var buttons=document.querySelectorAll('.aliga-round-arrow');
 if(!select || buttons.length!==2)return;
 buttons[0].disabled=select.selectedIndex<=0;
 buttons[1].disabled=select.selectedIndex>=select.options.length-1;
}
updateAligaRoundButtons();
// Projektmenu: hentes fra aliga-menu.php, som kræver det fælles adgangssystem.
// Uden tilmelding (redirect) eller uden adgang (403) forbliver menuen skjult, og siden virker som før.
(function(){
 var box=document.getElementById('aligaPmenu'),btn=document.getElementById('aligaPmenuBtn'),panel=document.getElementById('aligaPmenuPanel');
 if(!box||!window.fetch)return;
 function el(tag,cls,text){var n=document.createElement(tag);if(cls)n.className=cls;if(text!=null)n.textContent=String(text);return n;}
 function link(p){
  var li=el('li',p.type==='projekt'?(p.aktiv?'aktiv':''):String(p.type||'')),a=el('a'),t=el('span',null,p.titel||'');
  a.href=String(p.url||'');
  if(p.beskrivelse&&p.type!=='projekt'){a.title=String(p.beskrivelse);t.appendChild(el('small',null,p.beskrivelse));}
  if(p.aktiv)a.setAttribute('aria-current','page');
  a.appendChild(t);li.appendChild(a);return li;
 }
 fetch(location.pathname.replace(/[^\/]*$/,'')+'aliga-menu.php',{credentials:'same-origin',redirect:'manual',cache:'no-store',headers:{'Accept':'application/json'}}).then(function(r){
  if(r.type==='opaqueredirect'||!r.ok||(r.headers.get('Content-Type')||'').indexOf('application/json')<0)return null;
  return r.json();
 }).then(function(d){
  if(!d||!Array.isArray(d.links))return;
  var name=document.getElementById('aligaPmenuName'),proj=d.links.filter(function(p){return p.type==='projekt';}),list=document.getElementById('aligaPmenuList'),sys=document.getElementById('aligaPmenuSys');
  name.textContent=String(d.navn||'');
  if(d.admin)name.appendChild(el('span','aliga-pmenu-admin','Admin'));
  document.getElementById('aligaPmenuMeta').textContent=[d.email,d.enhed].filter(Boolean).join(' · ');
  d.links.forEach(function(p){(p.type==='projekt'?list:sys).appendChild(link(p));});
  if(proj.length<2)document.getElementById('aligaPmenuProjects').hidden=true;
  if(!sys.children.length||proj.length<2)sys.classList.remove('aliga-pmenu-sys');
  btn.setAttribute('aria-label','Menu – logget ind som '+String(d.navn||''));
  box.hidden=false;box.parentNode.classList.add('aliga-has-pmenu');
 }).catch(function(){});
 function setOpen(open,focusBtn){panel.hidden=!open;btn.setAttribute('aria-expanded',open?'true':'false');if(!open&&focusBtn)btn.focus();}
 btn.addEventListener('click',function(e){e.stopPropagation();setOpen(panel.hidden);});
 panel.addEventListener('click',function(e){if(e.target.closest('a'))setOpen(false);});
 document.addEventListener('click',function(e){if(!panel.hidden&&!box.contains(e.target))setOpen(false);});
 document.addEventListener('keydown',function(e){if(e.key==='Escape'&&!panel.hidden)setOpen(false,true);});
})();
</script>
