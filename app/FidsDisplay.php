<?php
declare(strict_types=1);
namespace Wapm;

use PDO;

final class FidsDisplay {
    private const TOKEN_SECONDS = 90 * 86400;
    private const COOKIE_MARGIN = 60;
    private const RENEW_SECONDS = 14 * 86400;
    private const ACK_GRACE = 86400;
    private const HEARTBEAT_SECONDS = 90;
    private const CHECK_HORIZON = 21600;
    private const MIN_REFRESH = 3;
    private const MAX_REFRESH = 120;

    public static function matchesNotice(array $n,array $s): bool {
        if (isset($n['simulation'],$s['simulation']) && (int)$n['simulation']!==(int)$s['simulation']) return false;
        if (FidsNoticeScope::isGlobal($n)) return true;
        $n=FidsNoticeScope::effective($n);
        if ($n['airport']==='') return false;
        if ($n['airport']!==$s['airport'] || !FidsNoticeScope::terminalMatches($n['terminal'],$s)) return false;
        if (!empty($n['target_mode']) && $n['target_mode']!==$s['mode']) return false;
        $matches=[];
        $screens=$n['screens']??[];
        if ($n['screen']) $screens[]=(int)$n['screen'];
        if ($screens) $matches[]=in_array((int)$s['id'],$screens,true);
        if (!empty($n['devices'])) $matches[]=isset($s['device'])&&in_array((int)$s['device'],$n['devices'],true);
        foreach (['gate','belt'] as $key) if ($n[$key]!=='') $matches[]=$n[$key]===$s[$key];
        $counters=$n['notice_counters']??[];
        if ($n['counter']!=='') $counters[]=$n['counter'];
        if ($counters) $matches[]=(bool)array_intersect($counters,$s['counters']??[$s['counter']]);
        return !empty($n['any_target']) ? in_array(true,$matches,true) : !in_array(false,$matches,true);
    }
    private static function cookie(array $cfg): string {
        return empty($cfg['development'])?'__Host-wapm_board':'wapm_test_board';
    }
    public static function pair(PDO $db,array $cfg,string $method): never {
        $csrf=empty($cfg['development'])?'__Host-board_pair':'test_pair';
        $options=['path'=>'/','secure'=>empty($cfg['development']),'httponly'=>true,'samesite'=>'Strict'];
        if($method==='GET'){
            $nonce=bin2hex(random_bytes(32));
            setcookie($csrf,$nonce,$options+['expires'=>time()+600]);
            $label=I18n::e('fids.connect');
            echo '<!doctype html><html lang="'.I18n::htmlLanguage().'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
                .'<title>WAPM FIDS · '.$label.'</title><link rel="stylesheet" href="/assets/fids-pair.css?v='.Fids::ASSETS.'">'
                .'<main><div class="fd-pair-brand">WAPM<span>.</span></div><section aria-labelledby="pair-title"><p>WAPM FIDS</p>'
                .'<h1 id="pair-title">'.$label.'</h1><p>'.I18n::e('fids.pair_device').'</p><form method="post"><input type="hidden" name="nonce" value="'.$nonce.'">'
                .'<label>'.I18n::e('fids.pair_key').'<input type="password" maxlength="64" required name="key" autocomplete="off" spellcheck="false" autocapitalize="off"></label>'
                .'<button>'.$label.'</button></form></section></main></html>';
            exit;
        }
        if($method!=='POST'||!is_string($_POST['nonce']??null)||empty($_COOKIE[$csrf])||!hash_equals($_COOKIE[$csrf],$_POST['nonce']))Fids::deny();
        setcookie($csrf,'',$options+['expires'=>1]);
        // The address is supplied by the server, not a forwarded header.
        $bucket=hash('sha256',$_SERVER['REMOTE_ADDR']??'');
        Database::run($db,'DELETE FROM fd_pair_limits WHERE expires_at<UTC_TIMESTAMP() LIMIT 25');
        Database::run($db,'INSERT INTO fd_pair_limits VALUES(?,1,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)
            ON DUPLICATE KEY UPDATE attempts=IF(expires_at<UTC_TIMESTAMP(),1,LEAST(attempts+1,11)),expires_at=IF(expires_at<UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 10 MINUTE,expires_at)',[$bucket]);
        if(Database::one($db,'SELECT attempts FROM fd_pair_limits WHERE bucket=?',[$bucket])['attempts']>10){
            http_response_code(429);exit;
        }
        $raw=$_POST['key']??'';
        $key=is_string($raw)&&strlen($raw)<=80?strtolower(trim($raw)):'';
        $format=preg_match('/^[0-9a-f]{64}$/D',$key);
        if (!$format) {
            http_response_code(422);
            echo '<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="/assets/fids-pair.css"><main><section><p>'
                .I18n::e('fids.pair_format').'</p><a href="/pair">'.I18n::e('fids.connect').'</a></section></main>';
            exit;
        }
        $token=bin2hex(random_bytes(32));
        $tokenExpiry = time() + self::TOKEN_SECONDS;
        $changed = Database::run($db,
            'UPDATE fd_devices d JOIN fd_screens s ON s.id=d.screen_id
             SET d.pair_hash=NULL,d.token_hash=?,d.expires_at=?
             WHERE d.pair_hash=? AND d.token_hash IS NULL AND d.expires_at>UTC_TIMESTAMP()
               AND d.revoked=0 AND d.paused=0 AND d.archived=0 AND s.enabled=1',
            [hash('sha256', $token), gmdate('Y-m-d H:i:s', $tokenExpiry), hash('sha256', $key)]);

        if(!$changed){
            http_response_code(422);
            echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/app.css"><main class="panel narrow"><p>'.I18n::e('fids.pair_retry').'</p><a href="/pair">'.I18n::e('fids.connect').'</a></main>';
            exit;
        }
        Database::run($db,'DELETE FROM fd_pair_limits WHERE bucket=?',[$bucket]);
        self::deviceCookie($cfg,$token,$tokenExpiry);
        header('Location: /display',true,303);exit;
    }
    public static function device(PDO $db,array $cfg,bool $rotate=false): array {
        $token=$_COOKIE[self::cookie($cfg)]??'';
        if(!is_string($token)||!preg_match('/^[0-9a-f]{64}$/D',$token))Fids::deny();
        $hash=hash('sha256',$token);
        $row=Database::one($db,"SELECT d.id AS device,d.last_seen,d.expires_at AS token_expires_at,
            d.paused AS device_paused,d.pending_hash IS NOT NULL AS has_pending,d.token_hash=? AS current_token,
            s.*,t.serial_no FROM fd_devices d LEFT JOIN fd_screens s ON s.id=d.screen_id
            JOIN fd_settings t ON t.id=1 AND t.revision=2
            WHERE (d.token_hash=? OR d.pending_hash=?) AND d.revoked=0 AND d.archived=0",[$hash,$hash,$hash]);
        if (!$row) Fids::deny();
        $now=time();
        $expiry=$row['token_expires_at']?strtotime($row['token_expires_at'].' UTC'):0;
        $pending=!(bool)$row['current_token'];
        if (!$expiry || $now>=$expiry+($pending?self::ACK_GRACE:0)) self::expired();
        $enabled=!(bool)$row['device_paused'] && $row['id']!==null && (bool)$row['enabled'];
        $canRenew=!(bool)$row['device_paused'];
        if ($rotate && $canRenew) {
            if ($pending) {
                // Receipt of the successor proves the browser received the rotation response.
                $newExpiry=$now+self::TOKEN_SECONDS;
                $updated=Database::run($db,'UPDATE fd_devices SET token_hash=pending_hash,pending_hash=NULL,expires_at=?,renewed_at=UTC_TIMESTAMP()
                    WHERE id=? AND pending_hash=? AND expires_at=? AND revoked=0 AND archived=0 AND paused=0',
                    [gmdate('Y-m-d H:i:s',$newExpiry),$row['device'],$hash,$row['token_expires_at']]);
                if (!$updated) return self::device($db,$cfg,false);
                $row['token_expires_at']=gmdate('Y-m-d H:i:s',$newExpiry);
                self::deviceCookie($cfg,$token,$newExpiry);
            } elseif ($expiry-$now <= self::RENEW_SECONDS) {
                $key=FidsSync::key($cfg);
                if ($key!=='') {
                    // A retry with the old cookie redistributes the same successor until acknowledgement.
                    $next=hash_hmac('sha256','device-renew-v1:'.$row['device'].':'.$token,$key);
                    $nextHash=hash('sha256',$next);
                    if (!$row['has_pending']) Database::run($db,'UPDATE fd_devices SET pending_hash=? WHERE id=? AND token_hash=? AND pending_hash IS NULL
                        AND revoked=0 AND archived=0 AND paused=0 AND expires_at>UTC_TIMESTAMP()',
                        [$nextHash,$row['device'],$hash]);
                    $expected=Database::one($db,'SELECT pending_hash FROM fd_devices
                        WHERE id=? AND token_hash=? AND revoked=0 AND archived=0 AND paused=0 AND expires_at>UTC_TIMESTAMP()',
                        [$row['device'],$hash]);
                    if (isset($expected['pending_hash']) && hash_equals($expected['pending_hash'],$nextHash)) {
                        // This cookie can recover even if the acknowledgement response is interrupted.
                        self::deviceCookie($cfg,$next,$expiry+self::TOKEN_SECONDS);
                    }
                }
            }
        }
        if ($pending && (!$rotate || !$canRenew)) {
            // Access to this neutral waiting surface is allowed before activation, but no flight data is exposed.
            $row['token_expires_at']=gmdate('Y-m-d H:i:s',$expiry+self::ACK_GRACE);
            $enabled=false;
        }
        if ($row['id']===null) {
            $row=['id'=>0,'mode'=>'standby','simulation'=>0,'airport'=>'','terminal'=>'','gate'=>'','counter'=>'','belt'=>'',
                'refresh'=>3,'interval'=>10,'theme'=>'blue','languages'=>'zh,en,it','orientation'=>'auto',
                'waiting_assignment'=>true]+$row;
        } else {
            $row=Fids::expand($row);
        }
        if (!$enabled) $row['enabled']=0;
        return $row;
    }

    private static function deviceCookie(array $cfg,string $token,int $expires): void {
        setcookie(self::cookie($cfg),$token,['path'=>'/','secure'=>empty($cfg['development']),'httponly'=>true,
            'samesite'=>'Strict','expires'=>$expires-self::COOKIE_MARGIN]);
    }

    private static function expired(): never {
        header('X-WAPM-Board-Access: expired');
        http_response_code(410);
        if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/display') {
            echo '<!doctype html><html lang="'.I18n::htmlLanguage().'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>WAPM</title><link rel="stylesheet" href="/assets/app.css"><main class="panel narrow"><p>'
                . self::pairPrompt() . '</p><a href="/pair">'.I18n::e('fids.connect').'</a></main></html>';
        }
        exit;
    }

    private static function pairPrompt(): string {
        return View::e(match (I18n::language()) {
            'zh' => '设备凭证已过期。请联系管理员重新配对。',
            'it' => 'Credenziale del dispositivo scaduta. Chiedere un nuovo abbinamento.',
            default => 'Device credential expired. Ask an administrator to pair this screen again.',
        });
    }

    private static function signCursor(string $key, array $screen, string $version, int $checked, int $boundary): string {
        return hash_hmac('sha256',
            implode(':', [Fids::ASSETS, $screen['device'] ?? 'preview', $screen['id'], $screen['serial_no'], $version, $checked, $boundary]),
            $key);
    }

    private static function projectionBudget(PDO $db, int $device, string $kind='feed'): void {
        // Separate namespace from pairing. Only expensive projections use this allowance.
        $bucket = hash('sha256', 'fids-'.$kind.':' . $device);
        Database::run($db, 'INSERT INTO fd_pair_limits(bucket,attempts,expires_at)
            VALUES(?,1,UTC_TIMESTAMP()+INTERVAL 30 SECOND)
            ON DUPLICATE KEY UPDATE attempts=IF(expires_at<=UTC_TIMESTAMP(),1,LEAST(attempts+1,13)),
            expires_at=IF(expires_at<=UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 30 SECOND,expires_at)', [$bucket]);
        $budget = Database::one($db, 'SELECT attempts,expires_at FROM fd_pair_limits WHERE bucket=?', [$bucket]);
        if ((int) $budget['attempts'] > 12) {
            header('Retry-After: ' . max(self::MIN_REFRESH, strtotime($budget['expires_at'].' UTC') - time()));
            http_response_code(429);
            exit;
        }
    }

    public static function page(string $feed): never {
        $words=[];
        $keys=['gate','departures','arrivals','checkin','checkin_counter','claim','announcement','standby','counter','belt','terminal','number','destination','origin','scheduled','airline','state','changed','offline','expired','revoked','next','simulation','updated','std','etd','estimate','board_time','flight','groups','active','done','paused','waiting','time_tbd','operated_by','checkin_directory','checkin_preparing','checkin_open','checkin_paused','checkin_closed','waiting_assignment','priority','all_terminals','merged_terminals','no_current_notices','boarding_now','boarding_next','boarding_not_called','boarding_group','boarding_no_next','passenger_hint',
            ...array_map(static fn($service)=>'service_'.$service,FidsCheckin::SERVICES),...Fids::STATES['departure'],...Fids::STATES['arrival']];
        foreach(['en','zh','it'] as $lang)foreach($keys as $k)$words[$lang][$k]=I18n::catalog($lang)['fids.'.$k];
        $words['en']['token_expired']='Device credential expired. Pair this screen again.';
        $words['zh']['token_expired']='设备凭证已过期，请重新配对。';
        $words['it']['token_expired']='Credenziale scaduta. Abbinare nuovamente lo schermo.';
        $words['en']['pair_prompt']='Pair device';
        $words['zh']['pair_prompt']='配对设备';
        $words['it']['pair_prompt']='Abbina dispositivo';
        $asset=View::e(Fids::ASSETS);
        $suffix=$asset.($feed==='/feed'?'':'&amp;'.View::e(substr($feed,6)));
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>WAPM</title><link rel="stylesheet" href="/board.css?v='.$suffix.'"><body data-feed="'.View::e($feed).'" data-labels="'.View::e(Fids::json($words)).'"><main id="board"><div data-board-surface></div><footer hidden><div data-passenger-lanes></div><div data-notice-lanes></div><small data-board-stamp></small></footer></main><aside id="connection" role="status"></aside><script src="/board.js?v='.$suffix.'" defer></script></body></html>';
        exit;
    }
    public static function syncPolicy(array $screen): string {
        if (isset($screen['sync_policy'])) return $screen['sync_policy'];
        $legacy=(int)($screen['refresh']??0);
        $default=match($screen['mode']??''){'gate'=>5,'standby'=>10,default=>8};
        return in_array($legacy,[0,$default,30],true)?'auto':'custom';
    }

    public static function boardResources(PDO $db,array $s): array {
        if (empty($s['enabled']) || !empty($s['archived'])) return [false,'UTC',[]];
        $pairs=[];
        $resourceParams=[];
        foreach (['airport','terminal','gate','counter','belt'] as $kind) {
            if ($s[$kind]==='') continue;
            $pairs[]='(kind=? AND code=?)';
            array_push($resourceParams,$kind,$s[$kind]);
        }
        foreach (array_diff($s['counters']??[],[$s['counter']]) as $counter) {
            $pairs[]='(kind=? AND code=?)';
            array_push($resourceParams,'counter',$counter);
        }
        $resources=[];
        if (!$pairs) return [false,'UTC'];
        foreach(Database::all($db,'SELECT kind,code,payload FROM fd_resources WHERE '.implode(' OR ',$pairs),$resourceParams) as $record)
            $resources[$record['kind']==='airport'?'airport':$record['code']]=Fids::expand($record);
        $zone=$resources['airport']['zone']??'UTC';
        $available=count($resources)===count($pairs)
            && !array_filter($resources,static fn($r)=>$r['availability']!=='enabled');
        return [$available,$zone,array_intersect_key($resources['airport']??[],array_flip(['name','name_it','name_zh','airport_logo']))];
    }

    private static function flightRows(PDO $db,array $s,int $now,callable $boundaryAt): array {
        $mode=$s['mode'];
        $direction=in_array($mode,['claim','arrivals'])?'arrival':'departure';
        $estimate=$direction==='departure'?'etd':'eta';
        $scope='SELECT * FROM fd_flights WHERE airport=? AND simulation=? AND direction=? AND archived=0';
        $params=[$s['airport'],$s['simulation'],$direction];
        $older=gmdate('Y-m-d H:i:s',$now-86400);
        $sql="$scope AND scheduled BETWEEN ? AND ?
            UNION ALL $scope AND scheduled < ? AND state NOT IN ('cancelled','departed','arrived','diverted')
                AND CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.utc.$estimate')),'null') AS UNSIGNED)>=?
            ORDER BY scheduled,id";
        $params=[...$params,$older,gmdate('Y-m-d H:i:s',$now+129600),...$params,$older,$now-3600];
        $rows=[];
        $checkin=in_array($mode,['checkin','checkin_directory'],true);
        $availableCounters=[];
        if ($checkin) {
            foreach (Database::all($db,"SELECT code,payload FROM fd_resources WHERE kind IN ('terminal','counter') AND code LIKE ?",[$s['airport'].'/%']) as $record)
                if (Fids::expand($record)['availability']==='enabled') $availableCounters[$record['code']]=true;
        }
        if(!in_array($mode,['standby','announcement'],true)){
            foreach(Database::all($db,$sql,$params) as $entry){
                $r=Fids::expand($entry);
                $changed=$r['changed_until']>$now && $r['old_gate']!=='';
                $moved=$mode==='gate' && $r['state']!=='cancelled' && $changed && $r['old_gate']===$s['gate'];
                if(!$moved && $s['terminal'] && $s['terminal']!==$r['terminal'])continue;
                if (!$moved && in_array($mode,['departures','arrivals'],true) && !empty($s['terminals']) && !in_array($r['terminal'],$s['terminals'],true)) continue;
                if(!$moved && $mode==='gate' && $s['gate']!==$r['gate'])continue;
                $checkinFields=[];
                if ($checkin) {
                    if (in_array($r['state'],Fids::FINISHED,true)) continue;
                    $groups=[];
                    foreach (FidsCheckin::windows($r,FidsCheckin::stored($r)) as $group) {
                        $codes=array_values(array_filter($group['counters'],static fn($code)=>isset($availableCounters[$code],$availableCounters[dirname($code)])));
                        if ($mode==='checkin') $codes=array_values(array_intersect($codes,$s['counters']??[$s['counter']]));
                        if (!$codes) continue;
                        if ($now >= $group['until']) continue;
                        $boundaryAt($group['from']);
                        $boundaryAt($group['until']);
                        $group['status']=($group['state']==='closed'||$now>=$group['until'])?'closed'
                            : ($now<$group['from']?'preparing':$group['state']);
                        $group['counters']=$codes;
                        $group['label']=FidsCheckin::label($codes);
                        $groups[]=$group;
                    }
                    if (!$groups) continue;
                    $statuses=array_column($groups,'status');
                    $checkinFields=['checkin'=>$groups,'counter_label'=>FidsCheckin::label(FidsCheckin::counters($groups)),
                        'checkin_status'=>in_array('open',$statuses,true)?'open':(in_array('paused',$statuses,true)?'paused':
                            (in_array('preparing',$statuses,true)?'preparing':'closed'))];
                }
                if($mode==='claim' && $s['belt']!==$r['belt'])continue;
                $planned=strtotime($r['scheduled'].' UTC');
                $est=$r['utc'][$direction==='departure'?'etd':'eta'];
                $end=max($planned,$est??0);
                // Track transitions before filtering so a future flight can enter an empty board.
                $boundaryAt($end - 86400);
                $boundaryAt($end + 3601);
                if ($changed) $boundaryAt((int) $r['changed_until']);
                $departedUntil = strtotime($r['updated_at'].' UTC') + 601;
                if ($r['state'] === 'departed') $boundaryAt($departedUntil);
                if(!$moved && ($end<$now-3600 || $end>$now+86400 || ($r['state']==='departed' && $now >= $departedUntil)))continue;
                $item=array_intersect_key($r,array_flip(['id','number','state','origin','destination','airline','operator','codeshare','marketing','terminal','gate','counter','belt',...Fids::MESSAGES,'order','progress','delayed']));
                if($mode!=='gate' || $moved || !in_array($r['state'],['soon','gate_open','boarding','final_call'],true)){
                    $item['order']=[];unset($item['progress']);
                }
                if($moved || in_array($r['state'],['cancelled','closed','departed'],true)) {
                    foreach (Fids::MESSAGES as $key) $item[$key]='';
                    $r['utc']['board_time']=null;
                }
                if($r['state']==='cancelled'){$item['delayed']=false;$changed=false;$est=null;}
                if($mode!=='gate')unset($item['order']);
                else {
                    $item['boarding_layout']=$r['boarding_layout']??'inherit';
                    $item['boarding_labels']=[];$item['boarding_types']=[];
                    $item['boarding_structured']=isset($r['boarding_groups_v2']);
                    foreach ($item['order'] as $i=>$name) {
                        $item['boarding_labels'][]=Fids::groupTranslations($name,$i,$r);
                        $item['boarding_types'][]=Fids::groupTypes($name,$i,$r);
                    }
                }
                foreach(['origin','destination','airline','operator'] as $k)$item['labels'][$k]=array_intersect_key($r['snapshot'][$k],array_flip(['city','city_it','city_zh','name','name_it','name_zh']));

                $rows[]=$item+$checkinFields+['old'=>$changed?$r['old_gate']:'','moved'=>$moved,'planned'=>$planned,'estimated'=>$est,'board'=>$r['utc']['board_time']];
            }
        }
        if($mode==='gate'){
            $rank=static fn($r)=>[!$r['moved'],!in_array($r['state'],['gate_open','soon','boarding','final_call'],true),$r['state']==='departed',$r['planned']];
            usort($rows,static fn($a,$b)=>$rank($a)<=>$rank($b));
            if($rows){
                $primary=array_shift($rows);
                $rows=array_filter($rows,static fn($r)=>!$r['moved'] && $r['state']!=='departed');
                usort($rows,static fn($a,$b)=>($a['estimated']?:$a['planned'])<=>($b['estimated']?:$b['planned']));
                $rows=array_merge([$primary],array_slice($rows,0,2));
            }
        }
        return $rows;
    }

    /** Announcement profiles have no flight rows of their own; evaluate flight-targeted
     * notices against the airport/terminal flight windows without exposing flight data. */
    public static function noticeFlightIds(PDO $db,array $s,int $now,callable $boundaryAt): array {
        if ($s['mode']==='announcement') {
            $dep=self::flightRows($db,array_replace($s,['mode'=>'departures']),$now,$boundaryAt);
            $arr=self::flightRows($db,array_replace($s,['mode'=>'arrivals']),$now,$boundaryAt);
            return array_map('intval',array_column(array_merge($dep,$arr),'id'));
        }
        return array_map('intval',array_column(self::flightRows($db,$s,$now,$boundaryAt),'id'));
    }

    private static function poster(PDO $db,array $s,int $now,mixed $hash): never {
        if (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D',$hash)
            || !in_array($s['mode'],['gate','announcement'],true)) Fids::deny();
        if (isset($s['device'])) self::projectionBudget($db,(int)$s['device'],'poster');
        [$available]=self::boardResources($db,$s);
        if (!$available) Fids::deny();
        $instant=gmdate('Y-m-d H:i:s',$now);
        $flightIds=null;
        foreach (Database::all($db,"SELECT * FROM fd_notices WHERE enabled=1 AND simulation=? AND starts<=? AND ends>?
            AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.poster'))=?",[$s['simulation'],$instant,$instant,$hash]) as $record) {
            $notice=FidsNoticeScope::effective(Fids::expand($record));
            if ($notice['style']!=='poster' || !self::matchesNotice($notice,$s)) continue;
            if ($notice['flight']) {
                $flightIds??=self::noticeFlightIds($db,$s,$now,static fn(int $at)=>null);
                if (!in_array((int)$notice['flight'],$flightIds,true)) continue;
            }
            $image=FidsMedia::loadPoster($hash);
            if ($image===null) Fids::deny();
            header('Content-Type: image/jpeg');
            header('Content-Length: '.strlen($image));
            echo $image;
            exit;
        }
        Fids::deny();
    }

    private static function airlines(PDO $db,array &$rows,string $brand,array &$brandLabel,string $brandMark=''): array {
        $codes=$brand!==''?[$brand=>true]:[];
        foreach ($rows as $item) {
            $codes[$item['airline']]=true;
            if (!empty($item['operator'])) $codes[$item['operator']]=true;
            foreach ($item['marketing']??[] as $alias) $codes[$alias['airline']]=true;
        }
        $media=$airlines=$layouts=$serviceLogos=[];
        if ($codes) {
            $marks=implode(',',array_fill(0,count($codes),'?'));
            foreach(Database::all($db,"SELECT code,payload FROM fd_resources WHERE kind='airline' AND code IN ($marks)",array_keys($codes)) as $row) {
                $airline=Fids::expand($row);
                $airlines[$row['code']]=FidsCodeshare::describe($airline);
                $layouts[$row['code']]=$airline['boarding_layout']??'classic';
                $serviceLogos[$row['code']]=$airline['service_logos']??[];
                $media[$row['code']]=FidsMedia::isLogo($airline['logo']??'')?$airline['logo']:'';
            }
        }
        $addMark=static function(string $carrier,mixed $id) use (&$media,$serviceLogos): void {
            $logos=$serviceLogos[$carrier]??[];
            if ($id=FidsMedia::serviceLogoId($id,$logos)) $media['service:'.$carrier.':'.$id]=$logos[$id]['logo'];
        };
        $addMark($brand,$brandMark);
        foreach ($rows as &$item) {
            $carrier=$item['operator']?:$item['airline'];
            foreach ($item['boarding_types']??[] as $types) foreach ($types as $type) $addMark($carrier,$type['service_logo']??'');
            foreach ($item['checkin']??[] as $group) $addMark($carrier,$group['service_logo']??'');
            if (($item['boarding_layout']??'')==='inherit') $item['boarding_layout']=$layouts[$item['operator']?:$item['airline']]??'classic';
            foreach (['airline','operator'] as $field)
                if (isset($airlines[$item[$field]])) $item['labels'][$field]=$airlines[$item[$field]];
            $item['marketing']=array_map(static fn(array $alias)=>$alias+['labels'=>$airlines[$alias['airline']]??[]],$item['marketing']??[]);
            $item['codeshare']=FidsCodeshare::legacyForDisplay($item['codeshare']??'',$item,$item['marketing'],$airlines);
        }
        unset($item);
        $brandLabel=$airlines[$brand]??[];
        ksort($media);
        return $media;
    }

    public static function feed(PDO $db, array $s, array $config, int $started): never {
        $now = time();
        $tokenExpiry = isset($s['device']) ? strtotime($s['token_expires_at'].' UTC') : 0;
        if (isset($s['device']) && $tokenExpiry <= $now) self::expired();
        if (isset($_GET['poster'])) self::poster($db,$s,$now,$_GET['poster']);
        $key=FidsSync::key($config);
        $heartbeat=isset($s['device']) && (!$s['last_seen'] || strtotime($s['last_seen'].' UTC') <= $now-self::HEARTBEAT_SECONDS);
        if ($heartbeat) {
            Database::run($db, 'UPDATE fd_devices SET last_seen=UTC_TIMESTAMP()
                WHERE id=? AND revoked=0 AND token_hash IS NOT NULL AND expires_at>UTC_TIMESTAMP()
                  AND (last_seen IS NULL OR last_seen<=UTC_TIMESTAMP()-INTERVAL 90 SECOND)', [$s['device']]);
        }
        header('X-WAPM-Board-Time: '.$now);
        header('X-WAPM-Board-Token-Until: '.$tokenExpiry);

        $prior = is_string($_GET['v'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $_GET['v']) ? $_GET['v'] : '';
        $cursor = $_SERVER['HTTP_X_WAPM_BOARD_CURSOR'] ?? '';
        if ($key !== '' && $prior !== '' && preg_match('/^([1-9][0-9]{0,10})\.([1-9][0-9]{0,10})\.([a-f0-9]{64})$/D', $cursor, $parts)) {
            $checked = (int) $parts[1];
            $boundary = (int) $parts[2];
            if ($checked <= $now && $now < $boundary && hash_equals(self::signCursor($key, $s, $prior, $checked, $boundary), $parts[3])) {
                header('X-WAPM-Board-Cursor: '.$cursor);
                header('X-WAPM-Board-Recheck: '.$boundary);
                FidsSync::result($s,$prior,$now,$started,$key,$heartbeat);
                http_response_code(204);
                exit;
            }
        }
        if (isset($s['device'])) self::projectionBudget($db, (int) $s['device']);
        $nextCheck = $now + self::CHECK_HORIZON;
        $boundaryAt = static function (int $when) use ($now, &$nextCheck): void {
            if ($when > $now) $nextCheck = min($nextCheck, $when);
        };
        [$available,$zone,$identity]=self::boardResources($db,$s);
        $mode=$s['mode'];
        $rows=$available?self::flightRows($db,$s,$now,$boundaryAt):[];
        $brandLabel=[];
        $media=self::airlines($db,$rows,$available?($s['brand']??''):'',$brandLabel,$available&&$mode==='checkin'?($s['service_logo']??''):'');
        $notices=[];
        $flightIds = array_map('intval', array_column($rows, 'id'));
        foreach(!$available?[]:Database::all($db,'SELECT * FROM fd_notices WHERE enabled=1 AND simulation=? AND starts<=? AND ends>? ORDER BY priority DESC,id DESC',
            [$s['simulation'],gmdate('Y-m-d H:i:s',$now+self::CHECK_HORIZON),gmdate('Y-m-d H:i:s',$now)]) as $n){
            $n=FidsNoticeScope::effective(Fids::expand($n));
            if (!self::matchesNotice($n,$s)) continue;
            if ($n['flight']) {
                // A dedicated notice screen can show flight-targeted messages from its area.
                if ($mode==='announcement' && !isset($announcementFlightIds)) $announcementFlightIds=self::noticeFlightIds($db,$s,$now,$boundaryAt);
                if (!in_array((int)$n['flight'],$announcementFlightIds??$flightIds,true)) continue;
            }
            $starts = strtotime($n['starts'].' UTC');
            $ends = strtotime($n['ends'].' UTC');
            $boundaryAt($starts);
            $boundaryAt($ends);
            if ($starts > $now) continue;
            $poster=$n['style']==='poster'?($n['poster']??''):'';
            if ($n['style']==='poster' && (!is_string($poster)||!preg_match('/^[0-9a-f]{64}$/D',$poster))) continue;
            $notice=array_intersect_key($n,array_flip(['id','zh','en','it','style','priority','title']))+['until'=>$ends,'poster'=>$poster,'global'=>FidsNoticeScope::kind($n)!=='local'];
            if (in_array($notice['style'],['slide','poster'],true) && !in_array($mode,['gate','announcement'],true)) {
                $notice['style']='ticker';
                $notice['poster']='';
            }
            $notices[]=$notice;
        }
        foreach ($rows as &$item) {
            $item['key']=substr(hash('sha256',$s['id'].':'.$item['id']),0,16);
            unset($item['id']);
        }
        unset($item);
        $screen=array_intersect_key($s,array_flip(['mode','airport','terminal','terminals','gate','counter','belt','refresh','interval','theme','languages','orientation','simulation','flight_seconds','slide_seconds','codeshare_seconds','brand','service','service_logo','notice_layout','notice_languages','notice_speed','waiting_assignment']));
        $screen['configuration']=(int)$s['id'];
        $screen['brand_labels']=$brandLabel;
        if($available)$screen['identity']=$identity;
        $screen['counter_label']=FidsCheckin::label($s['counters']??[$s['counter']]);
        if (!$available) {
            $screen['terminals']=[];
            $screen['mode']='standby';
            $screen['brand']='';
            if (!$s['enabled'] || !empty($s['archived'])) {
                foreach (['airport','terminal','gate','counter','belt','counter_label'] as $key) $screen[$key]='';
            }
        }
        $screen['refresh']=self::syncPolicy($s)==='auto'?self::MIN_REFRESH:max(self::MIN_REFRESH,min(self::MAX_REFRESH,(int)$s['refresh']));
        $screen['codeshare_seconds']=(int)($s['codeshare_seconds']??5);
        $content = compact('screen','zone','rows','media','notices');
        $ver = hash('sha256', Fids::json($content));
        if ($key !== '') header('X-WAPM-Board-Cursor: '.$now.'.'.$nextCheck.'.'.self::signCursor($key, $s, $ver, $now, $nextCheck));
        header('X-WAPM-Board-Recheck: '.$nextCheck);
        FidsSync::result($s,$ver,$now,$started,$key,$heartbeat||$prior!==$ver,$prior!==$ver);
        if ($prior === $ver) {
            http_response_code(204);
            exit;
        }
        header('Content-Type: application/json; charset=utf-8');
        echo Fids::json(['ver'=>$ver,'now'=>$now]+$content);
        exit;
    }
}
