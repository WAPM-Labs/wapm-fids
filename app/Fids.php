<?php
declare(strict_types=1);
namespace Wapm;

use PDO;
use DateTimeImmutable as Time;
use DateTimeZone as Zone;
use InvalidArgumentException as Invalid;

require_once __DIR__.'/FidsMedia.php';
require_once __DIR__.'/FidsCodeshare.php';
require_once __DIR__.'/FidsSync.php';
require_once __DIR__.'/FidsCheckin.php';
require_once __DIR__.'/FidsLifecycle.php';
require_once __DIR__.'/FidsLegacyCounters.php';
require_once __DIR__.'/FidsNoticeScope.php';

final class Fids {
    use FidsLifecycle, FidsLegacyCounters;
    public const BUILD = 'ce-0.9.0';
    public const ASSETS = 'ce-0.9.0';
    public const STATES=[
        'departure'=>['scheduled','check_open','check_closed','gate_open','soon','boarding','final_call','closed','delayed','departed','cancelled'],
        'arrival'=>['scheduled','estimated','en_route','delayed','landed','arrived','baggage','diverted','cancelled']
    ];
    public const FINISHED=['departed','cancelled','arrived','diverted','baggage'];
    public const MODES=['gate','departures','arrivals','checkin','checkin_directory','claim','announcement','standby'];
    public const KINDS=['airport','airline','terminal','gate','counter','belt'];
    public const GROUPS=['waiting','active','done','paused'];
    public const TIMES=['std','etd','atd','sta','eta','ata','board_time','board_start','board_end'];
    public const TEMPLATES=[
        'priority'=>'Priority,Special Assistance,Families with Children,Group 1,Group 2,Group 3,Group 4',
        'cabin'=>'First Class,Business Class,Economy',
        'zones'=>'Group 1,Group 2,Group 3,Group 4','all'=>'All','airline_template'=>'','custom'=>''
    ];
    /** Group names are stable identifiers within a flight; translations never change progress. */
    public static function groupNames(string $raw): array {
        $names=array_values(array_filter(array_map('trim',explode(',',$raw)),static fn($v)=>$v!==''));
        if (count($names)>12 || count($names)!==count(array_unique($names))) self::fail('boarding_groups_invalid');
        foreach ($names as $name) if (mb_strlen($name)>30) self::fail('boarding_groups_invalid');
        return $names;
    }
    public static function groupTranslations(string $name,int $index,array $r): array {
        if (isset($r['boarding_groups_v2'][$index]['types'])) {
            $types=self::groupTypes($name,$index,$r);
            return [
                'en'=>implode(' / ',array_column($types,'en')),'zh'=>implode(' / ',array_column($types,'zh')),'it'=>implode(' / ',array_column($types,'it'))];
        }
        $base=match(strtolower($name)){
            'priority'=>['zh'=>'优先登机','it'=>'Priorità'],
            'special assistance'=>['zh'=>'特殊协助旅客','it'=>'Assistenza speciale'],
            'families with children'=>['zh'=>'携儿童家庭','it'=>'Famiglie con bambini'],
            'first class'=>['zh'=>'头等舱','it'=>'Prima classe'],
            'business class'=>['zh'=>'商务舱','it'=>'Business Class'],
            'economy','economy class'=>['zh'=>'经济舱','it'=>'Economy Class'],
            'premium economy','premium economy class'=>['zh'=>'高端经济舱','it'=>'Premium Economy'],
            'all'=>['zh'=>'所有旅客','it'=>'Tutti i passeggeri'],
            default=>preg_match('/^Group ([0-9]+)$/i',$name,$m)?['zh'=>'第 '.$m[1].' 组','it'=>'Gruppo '.$m[1]]:[],
        };
        $base['en']=strtolower($name)==='economy'?'Economy Class':$name;
        foreach (['zh','it'] as $lang) {
            $labels=explode(',',(string)($r['groups_'.$lang]??''));
            $base[$lang]=trim($labels[$index]??'')?:($base[$lang]??$base['en']);
        }
        return $base;
    }
    /** Convert a legacy flat group list without guessing the meaning of its commas. */
    public static function boardingRows(array $r,bool $airline=false): array {
        if (is_array($r['boarding_groups_v2']??null)) return $r['boarding_groups_v2'];
        $names=$airline?explode(',',(string)($r['boarding_groups']??'')):($r['order']??explode(',',(string)($r['groups']??'')));
        $labels=$airline?['groups_zh'=>$r['boarding_groups_zh']??'','groups_it'=>$r['boarding_groups_it']??'']:$r;
        $rows=[];
        foreach ($names as $i=>$name) {
            if (trim((string)$name)==='') continue;
            $rows[]=['id'=>'legacy-'.substr(hash('sha256',$i.'|'.$name),0,16),'types'=>[self::groupTranslations($name,$i,$labels)]];
        }
        return $rows;
    }
    private static function validateBoardingRows(mixed $raw,array $serviceLogos=[]): array {
        if (is_string($raw)&&strlen($raw)>100000) self::fail('boarding_rows_invalid');
        $rows=is_string($raw)?json_decode($raw,true,16):$raw;
        if (!is_array($rows)||!array_is_list($rows)||count($rows)>12) self::fail('boarding_rows_invalid');
        $out=[];$ids=[];
        foreach ($rows as $row) {
            if (!is_array($row)||!is_string($row['id']??null)||!preg_match('/^[a-z0-9_-]{1,32}$/D',$row['id'])
                ||isset($ids[$row['id']])||!is_array($row['types']??null)||!array_is_list($row['types'])
                ||count($row['types'])<1||count($row['types'])>8) self::fail('boarding_rows_invalid');
            $ids[$row['id']]=true;$types=[];
            foreach ($row['types'] as $type) {
                if (!is_array($type)) self::fail('boarding_rows_invalid');
                $label=[];
                foreach (['en','zh','it'] as $lang) $label[$lang]=self::text($type,$lang,120,$lang==='en');
                $id=FidsMedia::serviceLogoId($type['service_logo']??'',$serviceLogos);
                if ($id!=='') $label['service_logo']=$id;
                $types[]=$label;
            }
            $out[]=['id'=>$row['id'],'types'=>$types];
        }
        if (strlen(self::json($out))>24000) self::fail('boarding_rows_invalid');
        return $out;
    }
    public static function groupTypes(string $name,int $index,array $r): array {
        if (!isset($r['boarding_groups_v2'][$index]['types'])) return [self::groupTranslations($name,$index,$r)];
        $types=[];
        foreach ($r['boarding_groups_v2'][$index]['types'] as $type) {
            $base=self::groupTranslations($type['en'],0,[]);
            foreach (['zh','it'] as $lang) if ($type[$lang]!=='') $base[$lang]=$type[$lang];
            if (!empty($type['service_logo'])) $base['service_logo']=$type['service_logo'];
            $types[]=$base;
        }
        return $types;
    }
    private static function structuredOrder(array $rows): array {
        return array_map(static fn($i)=>'Group '.($i+1),array_keys($rows));
    }
    private static function groupLanguage(array $input,string $field,array $names): string {
        $raw=self::text($input,$field,400);
        if ($raw==='') return '';
        $labels=array_map('trim',explode(',',$raw));
        if (count($labels)!==count($names)) self::fail('boarding_groups_invalid');
        foreach ($labels as $label) if (mb_strlen($label)>30) self::fail('boarding_groups_invalid');
        return implode(',',$labels);
    }
    public array $catalog=[], $settings=[], $gates=[];
    public int $issuedDevice=0;
    public array $noticePreview=[];
    public const NOTICE_LENGTH=2000;
    public function __construct(public PDO $db,public int $uid,public string $role,public array $checkinConfig=[]) {
        $this->load(false);
    }
    private function load(bool $lock): void {
        $this->settings=Database::one($this->db,'SELECT * FROM fd_settings WHERE id=1 AND revision=2'.($lock?' FOR UPDATE':''))??throw new \RuntimeException();
        $this->catalog=[];
        foreach(Database::all($this->db,'SELECT * FROM fd_resources ORDER BY code') as $row)
            $this->catalog[$row['kind']][$row['code']]=self::expand($row);
        if($this->role==='fids_gate') $this->gates=array_column(Database::all($this->db,'SELECT gate FROM fd_scopes WHERE account_id=?',[$this->uid]),'gate');
    }
    public static function expand(array $row): array {
        $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        unset($row['payload']);
        return $row+$data;
    }
    public static function json($a): string {return json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);}
    public static function fail(string $key='invalid',string $field=''): never {
        throw new Invalid(($field!==''&&$key!=='counter_conflict'?$field.' · ':'').I18n::t('fids.'.$key,null,['field'=>$field?:'—']));
    }
    public static function deny(): never {http_response_code(404);exit;}
    public static function text(array $a,string $k,int $max=100,bool $required=false): string {
        $v=$a[$k]??'';
        if(!is_scalar($v)||!mb_check_encoding((string)$v,'UTF-8')||mb_strlen((string)$v)>$max||($required && trim((string)$v)==='')) self::fail('invalid',$k);
        return trim((string)$v);
    }
    public static function opt(string $val,array $choices): string {
        if(!in_array($val,$choices,true)) self::fail();
        return $val;
    }
    public static function ids(mixed $values): array {
        if (!is_array($values) || count($values)>50) self::fail('invalid');
        return array_values(array_unique(array_map(static fn($id)=>self::num($id),$values)));
    }
    public static function num($value,int $lo=1,int $hi=2147483647): int {
        $n=filter_var($value,FILTER_VALIDATE_INT);
        if($n===false||$n<$lo||$n>$hi) self::fail();
        return $n;
    }
    public function permits(string $task): bool {
        return $this->role==='fids_admin' || match($task) {
            'flight','batch','import'=> $this->role==='fids_flight',
            'notice','notice_stop','operate'=>in_array($this->role,['fids_gate','fids_flight'],true),
            'view'=>in_array($this->role,['fids_gate','fids_flight','fids_viewer'],true),
            default=>false
        };
    }
    public function scope(string $gate): bool {return $this->role!=='fids_gate'||in_array($gate,$this->gates,true);}
    public function requireScope(string $gate): void {if(!$this->scope($gate))self::deny();}
    public static function airportOf(string $code): string {
        return explode('/', $code, 2)[0];
    }

    /** The canonical path keeps resources at different airports and terminals distinct. */
    public static function ancestry(string $kind, string $code): array {
        return match ($kind) {
            'terminal' => ['airport'=>self::airportOf($code), 'terminal'=>$code],
            'gate', 'counter', 'belt' => ['airport'=>self::airportOf($code), 'terminal'=>dirname($code), $kind=>$code],
            default => [$kind=>$code],
        };
    }

    public function available(string $kind, string $code): bool {
        foreach (self::ancestry($kind,$code) as $type=>$path) {
            if (($this->catalog[$type][$path]['availability']??null) !== 'enabled') return false;
        }
        return true;
    }

    public function ref(string $kind, string $code, bool $allowEmpty=false, bool $keepUnavailable=false): array {
        if ($allowEmpty && $code==='') return [];
        $resource=$this->catalog[$kind][$code]??null;
        if (!$resource || (!$keepUnavailable && !$this->available($kind,$code))) self::fail('unavailable',$code ?: $kind);
        return $resource;
    }

    public function visibleAirports(): array {
        $airports=$this->catalog['airport']??[];
        if ($this->role!=='fids_gate') return $airports;
        return array_intersect_key($airports,array_flip(array_map([self::class,'airportOf'],$this->gates)));
    }

    private function checkWorkspace(array $input,string $airport): void {
        $workspace=self::text($input,'workspace',3);
        if ($workspace==='*') {
            if (!$this->permits('admin')) self::deny();
            return;
        }
        if ($workspace!=='' && ($workspace!==$airport || !isset($this->visibleAirports()[$workspace]))) {
            self::fail('wrong_airport');
        }
    }

    /** Check the intended assignments even when a client submits its own form values. */
    private function checkAssets(array $record,array $old,bool $retain): void {
        $airport=$record['airport'];
        if ($airport!=='') $this->ref('airport',$airport,false,$retain && $airport===($old['airport']??null));
        if ($record['terminal']!=='') {
            if ($airport!==self::airportOf($record['terminal'])) self::fail('wrong_airport');
            $this->ref('terminal',$record['terminal'],false,$retain && $record['terminal']===($old['terminal']??null));
        }
        foreach (['gate','counter','belt'] as $kind) {
            $code=$record[$kind];
            if ($code==='') continue;
            if ($record['terminal']==='' || dirname($code)!==$record['terminal']) self::fail('wrong_terminal');
            $this->ref($kind,$code,false,$retain && $code===($old[$kind]??null));
        }
    }

    public static function local(string $value,string $tz,int $days=0): int {
        $str=str_replace(' ','T',$value);
        $zone=new Zone($tz);
        $d=Time::createFromFormat('!Y-m-d\TH:i',$str,$zone);
        if(!$d || $d->format('Y-m-d\TH:i')!==$str)self::fail('badtime',$value);
        if($days) {
            $next=$d->modify("+$days days");
            if($next->format('H:i')!==$d->format('H:i'))self::fail('badtime',$value);
            $d=$next;
        }
        foreach($zone->getTransitions($d->getTimestamp()-86400,$d->getTimestamp()+86400)?:[] as $tr) {
            $delta=$d->getOffset()-$tr['offset'];
            if($delta && $d->modify("$delta seconds")->getTimestamp()!==$d->getTimestamp() &&
               (new Time('@'.($d->getTimestamp()+$delta)))->setTimezone($zone)->format('YmdHi')===$d->format('YmdHi'))self::fail('badtime',$value);
        }
        return $d->getTimestamp();
    }
    public static function fmt(int $t,string $zone,string $format='Y-m-d\TH:i'): string {
        return (new Time('@'.$t))->setTimezone(new Zone($zone))->format($format);
    }
    public function row(string $table,int $id): array {
        self::opt($table,['flights','resources','screens','notices']);
        $r=Database::one($this->db,"SELECT * FROM fd_$table WHERE id=?",[$id]);
        if(!$r)self::deny();
        $r=self::expand($r);
        if($table==='flights')$this->requireScope($r['gate']);
        if($table==='screens')$this->requireScope($r['gate']??'');
        if($table==='notices' && ((!$this->permits('admin') && ($r['priority'] || FidsNoticeScope::isGlobal($r) || $r['airport']===''))||($this->role==='fids_gate' && !empty($r['any_target']))||!$this->scope($r['gate'])))self::deny();
        return $r;
    }
    private function audit(string $action,int $id,array $before,array $after,string $reason=''): void {
        unset($before['logo'],$after['logo']);
        foreach (['before','after'] as $side) {
            if (!isset(${$side}['service_logos'])) continue;
            foreach (${$side}['service_logos'] as &$item) {
                if (isset($item['logo'])) {$item['sha256']=hash('sha256',$item['logo']);unset($item['logo']);}
            }
            unset($item);
        }
        Database::run($this->db,'INSERT INTO fd_audit(actor,happened,action,subject,before_json,after_json,reason) VALUES(?,UTC_TIMESTAMP(),?,?,?,?,?)',
            [$this->uid,$action,$id,self::json($before),self::json($after),$reason]);
    }
    private function store(string $table,array $old,array $cols,array $data,string $reason=''): int {
        $cols['payload']=self::json($data);
        $set=implode('=?,',array_keys($cols)).'=?';
        if($old) {
            $id=(int)$old['id'];
            if(!Database::run($this->db,"UPDATE fd_$table SET $set,version=version+1 WHERE id=? AND version=?",[...array_values($cols),$id,$old['version']]))self::fail('conflict');
        } else {
            Database::run($this->db,"INSERT INTO fd_$table SET $set",array_values($cols));
            $id=(int)$this->db->lastInsertId();
        }
        $this->verifyPayload($table,$id,$cols['payload']);
        unset($cols['payload']);
        $this->audit($table,$id,$old,$cols+$data,$reason);
        return $id;
    }
    /** Verify the actual stored bytes, not just rowCount: non-strict SQL can truncate silently. */
    private function verifyPayload(string $table,int $id,string $expected): void {
        self::opt($table,['flights','resources','screens','notices']);
        $saved=Database::one($this->db,"SELECT payload FROM fd_$table WHERE id=?",[$id]);
        if (!is_string($saved['payload']??null) || !hash_equals($expected,$saved['payload']))
            self::fail('payload_storage_error');
    }
    /** Flight snapshots are historical labels, not copies of mutable airline templates or media. */
    private static function snapshotLabels(array $item): array {
        return array_intersect_key($item,array_flip(['id','kind','code','version','availability','name','name_zh','name_it',
            'city','city_zh','city_it','country','icao','zone','airport','terminal','zone_area','counter_group','remarks']));
    }
    private function existing(string $table,array $in): array {
        if(empty($in['id']))return [];
        $old=$this->row($table,self::num($in['id']));
        if((int)$old['version']!==self::num($in['version']??0)) self::fail('conflict');
        return $old;
    }
    private function resource(array $in): int {
        $old=$this->existing('resources',$in);
        $kind=self::opt(self::text($in,'kind'),self::KINDS);
        $short=strtoupper(self::text($in,'code',12,true));
        $pattern=match($kind){'airport'=>'/^[A-Z]{3}$/D','airline'=>'/^[A-Z0-9]{2,3}$/D',default=>'/^[A-Z0-9-]+$/D'};
        if(!preg_match($pattern,$short)) self::fail('invalid',I18n::t('fids.identifier_'.$kind));
        $global=in_array($kind,['airport','airline'],true);
        $d=['availability'=>self::opt(self::text($in,'availability'),['enabled','maintenance','disabled'])];
        foreach (['name','name_zh','name_it','city','city_zh','city_it','country','icao','zone_area','counter_group','remarks'] as $field) {
            $limit=$field==='remarks'?250:(str_starts_with($field,'name')?120:80);
            $d[$field]=self::text($in,$field,$limit,
                ($field==='name' && $global) || ($field==='city' && $kind==='airport'));
        }
        if ($global && $d['icao']!==($old['icao']??'') && $d['icao']!=='') {
            $d['icao']=strtoupper($d['icao']);
            if(!preg_match($kind==='airport'?'/^[A-Z]{4}$/D':'/^[A-Z]{3}$/D',$d['icao'])) self::fail('invalid','ICAO');
        }
        if($kind==='airport'){
            $d['airport_logo']=$old['airport_logo']??'';
            $logo=FidsMedia::upload('airport_logo');
            if($logo!==null)$d['airport_logo']=$logo;
            elseif(!empty($in['remove_airport_logo']))$d['airport_logo']='';
        }
        if($kind==='airport') $d['zone']=self::opt(self::text($in,'zone'),Zone::listIdentifiers());
        $code=$short;
        if (!$global) {
            $airport=self::text($in,'airport',3);
            $terminal=self::text($in,'terminal',64);
            // Older clients supplied only the terminal. It still encodes the airport.
            if ($airport==='' && $terminal!=='') $airport=self::airportOf($terminal);
            $this->checkWorkspace($in,$airport);
            if ($airport==='') self::fail('pick_airport');
            if ($kind==='terminal') {
                $d['airport']=$airport;
                $code=$airport.'/'.$short;
            } else {
                if ($terminal==='') $terminal=$this->mainTerminal($airport);
                if (self::airportOf($terminal)!==$airport) self::fail('wrong_airport');
                $d['terminal']=$terminal;
                $d['airport']=$airport;
                $code=$terminal.'/'.$short;
            }
        }
        if ($old && $old['kind']!==$kind) self::fail('immutable_resource');
        if ($old && $old['code']!==$code) {
            if ($kind!=='counter' || dirname($old['code'])!==dirname($code)) self::fail('immutable_resource');
            if (isset($this->catalog[$kind][$code])) self::fail('duplicate_resource',$code);
            $this->renameCounter($old['code'],$code);
        }
        if (!$old && isset($this->catalog[$kind][$code])) self::fail('duplicate_resource',$code);
        if (!$global && !$old) $this->ref($kind==='terminal'?'airport':'terminal',$kind==='terminal'?$airport:$d['terminal']);
        if($kind==='airline'){
            $d['checkin_templates']=$old['checkin_templates']??[];
            $d['service_logos']=FidsMedia::serviceLogos($in,$old);
            $d['boarding_layout']=self::opt(self::text($in+$old,'boarding_layout')?:'classic',['classic','split']);
            if (array_key_exists('boarding_groups_json',$in)||(!array_key_exists('boarding_groups',$in)&&isset($old['boarding_groups_v2']))) {
                $d['boarding_groups_v2']=self::validateBoardingRows($in['boarding_groups_json']??$old['boarding_groups_v2'],$d['service_logos']);
                $d['boarding_groups']=implode(',',self::structuredOrder($d['boarding_groups_v2']));
                $d['boarding_groups_zh']=$d['boarding_groups_it']='';
            } else {
                $names=self::groupNames(self::text($in+$old,'boarding_groups',371));
                $d['boarding_groups']=implode(',',$names);
                foreach (['zh','it'] as $lang) $d['boarding_groups_'.$lang]=self::groupLanguage($in+$old,'boarding_groups_'.$lang,$names);
            }
            $d['logo']=$old['logo']??'';
            $logo=FidsMedia::upload('logo');
            $remove=self::num($in['remove_logo']??0,0,1);
            if ($remove && $logo!==null) self::fail('logo_choose_action');
            if ($remove) $d['logo']='';
            elseif ($logo!==null) $d['logo']=$logo;
        }
        $id=$this->store('resources',$old,compact('kind','code'),$d);
        if ($kind==='airline' && !empty($d['boarding_groups_v2'])) {
            $this->syncBoardingTemplate($code,$d['boarding_groups_v2']);
        }
        return $id;
    }
    // Same transaction and serial as the airline edit. Never copy logo bytes.
    private function syncBoardingTemplate(string $code,array $groups): void {
        $cursor=0;
        do {
            $batch=Database::all($this->db,"SELECT * FROM fd_flights WHERE id>? AND archived=0 AND direction='departure'
                AND state NOT IN ('closed','departed','cancelled') ORDER BY id LIMIT 32",[$cursor]);
            foreach ($batch as $row) {
                $cursor=(int)$row['id'];
                $data=json_decode($row['payload'],true,32);
                if (($data['template']??'')!=='airline_template' ||
                    (($data['operator']??'')?:($data['airline']??''))!==$code ||
                    ($data['boarding_groups_v2']??null)===$groups) continue;
                $old=self::expand($row);
                $prior=[];
                foreach (self::boardingRows($data) as $i=>$group) {
                    $prior[$group['id']]=$data['progress'][$i]??'waiting';
                }
                $data['progress']=array_map(static fn($group)=>$prior[$group['id']]??'waiting',$groups);
                $data['boarding_groups_v2']=$groups;
                $data['order']=self::structuredOrder($groups);
                $data['groups']=implode(',',$data['order']);
                $data['groups_zh']=$data['groups_it']='';
                foreach ($data['snapshot']??[] as $key=>$value) {
                    if (in_array($key,['airline','operator'],true) && is_array($value))
                        $data['snapshot'][$key]=self::snapshotLabels($value);
                }
                $cols=array_intersect_key($row,array_flip(['number','direction','service_day','airport','scheduled','gate','state','simulation','archived']));
                $this->store('flights',$old,$cols+['actor'=>$this->uid,'updated_at'=>gmdate('Y-m-d H:i:s')],$data,'boarding template '.$code);
            }
        } while(count($batch)===32);
    }
    // Within change()'s locked transaction. Keep archived snapshots and existing audit entries intact.
    private function renameCounter(string $from,string $to): void {
        foreach (['flights','screens','notices','resources'] as $table) {
            $filter=match($table){'flights'=>'archived=0 AND ', 'resources'=>"kind='airline' AND ", default=>''};
            $rows=Database::all($this->db,"SELECT id,version,payload FROM fd_$table WHERE {$filter}JSON_SEARCH(payload,'one',?) IS NOT NULL",[$from]);
            $replace=static fn(array $codes)=>array_map(static fn($code)=>$code===$from?$to:$code,$codes);
            foreach ($rows as $row) {
                $data=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                $old=$data;
                if (($data['counter']??'')===$from) $data['counter']=$to;
                foreach (['counters','notice_counters'] as $key) if (isset($data[$key])) $data[$key]=$replace($data[$key]);
                foreach ($data['checkin']??[] as $index=>$group)
                    $data['checkin'][$index]['counters']=$replace($group['counters']);
                foreach ($data['checkin_templates']??[] as $terminal=>$groups) {
                    foreach ($groups as $index=>$group)
                        $data['checkin_templates'][$terminal][$index]['counters']=$replace($group['counters']);
                }
                if ($old===$data) continue;
                $payload=self::json($data);
                if (!Database::run($this->db,"UPDATE fd_$table SET payload=?,version=version+1 WHERE id=? AND version=?",
                    [$payload,$row['id'],$row['version']])) self::fail('conflict');
                $this->verifyPayload($table,(int)$row['id'],$payload);
                $this->audit($table,(int)$row['id'],['counter'=>$from],['counter'=>$to,'airport'=>self::airportOf($to)],'counter rename');
            }
        }
    }


    private function mainTerminal(string $airport): string {
        $this->ref('airport',$airport);
        foreach ($this->catalog['terminal']??[] as $code=>$terminal) {
            if (self::airportOf($code)===$airport) self::fail('wrong_terminal');
        }
        $code=$airport.'/MAIN';
        $id=$this->store('resources',[],['kind'=>'terminal','code'=>$code],
            ['airport'=>$airport,'availability'=>'enabled','name'=>'','name_zh'=>'','name_it'=>'']);
        $this->catalog['terminal'][$code]=['id'=>$id,'kind'=>'terminal','code'=>$code,'airport'=>$airport,'availability'=>'enabled','name'=>''];
        return $code;
    }

    private function resourceRange(array $input): array {
        $kind=self::opt(self::text($input,'kind')?:'counter',['counter','gate','belt']);
        $parse=static function(string $value): array {
            if (!preg_match('/^([A-Z-]{0,6})([0-9]{1,6})$/D',strtoupper($value),$matches)) self::fail('range_invalid');
            return [$matches[1],$matches[2]];
        };
        [$prefix,$from]=$parse(self::text($input,'range_from',12,true));
        [$endPrefix,$to]=$parse(self::text($input,'range_to',12,true));
        if ($prefix!==$endPrefix || (int)$to<(int)$from || (int)$to-(int)$from>=100) self::fail('range_invalid');
        $width=($from[0]==='0' || $to[0]==='0') ? max(strlen($from),strlen($to)) : strlen($from);
        $terminal=self::text($input,'terminal',64);
        $airport=self::text($input,'airport',3,true);
        $this->checkWorkspace($input,$airport);
        if ($terminal==='') $terminal=$this->mainTerminal($airport);
        $codes=[];
        for ($number=(int)$from;$number<=(int)$to;$number++) {
            $code=$prefix.str_pad((string)$number,$width,'0',STR_PAD_LEFT);
            $this->resource(['kind'=>$kind,'code'=>$code,'terminal'=>$terminal,'airport'=>$airport,'availability'=>'enabled']);
            $codes[]=$code;
        }
        return $codes;
    }

    public static function allowed(array $r,bool $gate): array {
        if($r['archived'] || in_array($r['state'],['cancelled','departed','arrived','diverted'],true))return [];
        if($gate)return $r['direction']==='departure'?['gate_open','soon','boarding','final_call','closed']:[];
        return self::STATES[$r['direction']];
    }
    public function flight(array $in,int $shift=0): int {
        $old=$this->existing('flights',$in);
        if(!empty($old['archived']))self::fail();
        $number=strtoupper(self::text($in,'number',12,true));
        if(!preg_match('/^[A-Z0-9]{2,3}[0-9]{1,5}[A-Z]?$/D',$number))self::fail('invalid',$number);
        $direction=self::opt(self::text($in,'direction'),array_keys(self::STATES));
        $state=self::opt(self::text($in,'state'),self::STATES[$direction]);
        $simulation=self::num($in['simulation']??0,0,1);
        if($old && $direction!==$old['direction'])self::fail('immutable_direction');
        // Mode changes are ordinary authorized flight edits. The destination mode
        // has its own uniqueness and gate occupancy constraints.
        if($state==='cancelled' && ($old['state']??'')!==$state && empty($in['confirm']))self::fail('confirm');
        $d=[];
        foreach(['origin','destination','airline','operator','terminal','gate','counter','belt'] as $key){
            $d[$key]=self::text($in,$key);
        }
        $dep=$direction==='departure';
        $singleCounter=$d['counter'];
        if ($dep && !empty($in['checkin_present'])) $d['counter']='';
        $localKey=$dep?'origin':'destination';
        $operating=self::text($in,'operating_airport',3);
        if ($operating!=='') {
            if ($d[$localKey]!=='' && $d[$localKey]!==$operating) self::fail('wrong_airport');
            $d[$localKey]=$operating;
        }
        if($d['origin']===$d['destination'])self::fail();
        $airport=$d[$localKey];
        $this->checkWorkspace($in,$airport);
        if ($old && $old['airport']!==$airport) self::fail('immutable_airport');
        // Keep historical fields and assignments, but refuse new values for the wrong direction.
        $irrelevant=$dep?'belt':'counter';
        if ($d[$irrelevant]!=='' && $d[$irrelevant]!==($old[$irrelevant]??'')) self::fail('invalid',$irrelevant);
        $d[$irrelevant]=$old[$irrelevant]??'';
        foreach (['origin','destination','airline','operator'] as $key) {
            $kind=match($key){'origin','destination'=>'airport','operator'=>'airline',default=>$key};
            $this->ref($kind,$d[$key],$key==='operator',isset($old[$key]) && $old[$key]===$d[$key]);
        }
        $gate=$d['gate'];
        $assets=['airport'=>$airport]+$d;
        // A legacy non-operational field stays in the snapshot without constraining a replacement terminal.
        $assets[$irrelevant]='';
        $this->checkAssets($assets,$old,(bool)$old);
        if ($old && in_array($old['state'],self::FINISHED,true) && !in_array($state,self::FINISHED,true))
            $this->checkAssets($assets,[],false);
        $d['zones']=[];
        foreach(['origin','destination'] as $k)$d['zones'][$k]=$this->catalog['airport'][$d[$k]]['zone'];
        foreach(self::TIMES as $key) {
            $v=self::text($in,$key,20,$key===($dep?'std':'sta'));
            if (!$dep && str_starts_with($key,'board_')) {
                if ($v!=='' && $v!==($old[$key]??'')) self::fail('invalid',$key);
                $v=$old[$key]??'';
            }
            $zone=$d['zones'][in_array($key,['sta','eta','ata'])?'destination':'origin'];
            $t=$v!==''?self::local($v,$zone,$shift):null;
            $d[$key]=$t?self::fmt($t,$zone):'';
            $d['utc'][$key]=$t;
        }
        $utc=$d['utc'];
        if($utc['sta']&&$utc['std']&&$utc['sta']<=$utc['std'])self::fail('badtime');
        $t=$utc[$dep?'std':'sta'];
        $scheduled=gmdate('Y-m-d H:i:s',$t);
        $service_day=substr($d[$dep?'std':'sta'],0,10);
        if (Database::one($this->db,'SELECT id FROM fd_flights WHERE simulation=? AND airport=? AND service_day=? AND direction=? AND number=? AND id<>?',
            [$simulation,$airport,$service_day,$direction,$number,$old['id']??0])) self::fail('duplicate_flight_mode',$number);
        $d['changed_until']=$old['changed_until']??0;
        $d['old_gate']=$old['old_gate']??'';
        if($old && $old['gate']!==$gate){
            $d['old_gate']=$old['gate'];
            $d['changed_until']=time()+60*$this->settings['change_minutes'];
        }
        $d['codeshare']=array_key_exists('codeshare',$in)
            ? self::text($in,'codeshare',100) : ($old['codeshare']??'');
        $d['marketing']=FidsCodeshare::validate($this,$in,$old,$number,$d['airline'],$shift>0);
        if (!$old || $d['marketing']!==($old['marketing']??[]) || $number!==$old['number']
            || $d['airline']!==$old['airline'] || $service_day!==$old['service_day'] || $simulation!==(int)$old['simulation'])
            FidsCodeshare::checkDay($this,[$simulation,$airport,$service_day,$direction,$number],$d['airline'],$d['marketing'],(int)($old['id']??0));
        $d['remarks']=self::text($in,'remarks',500);
        foreach (self::MESSAGES as $k) $d[$k]=self::text($in+$old,$k,500);
        $carrier=$this->catalog['airline'][$d['operator']?:$d['airline']]??[];
        $serviceLogos=$carrier['service_logos']??[];
        $d['boarding_layout']=self::opt(self::text($in+$old,'boarding_layout')?:'inherit',['inherit','classic','split']);
        $d['template']=self::opt(self::text($in,'template')?:'priority',array_keys(self::TEMPLATES));
        $preset=$d['template']==='airline_template';
        $custom=$d['template']==='custom';
        $keepPreset=$old && ($old['template']??'')==='airline_template' && ($old['operator']?:$old['airline'])===($d['operator']?:$d['airline']);
        $structured=null;
        if ($dep && $custom) {
            if (array_key_exists('boarding_groups_json',$in)) $structured=self::validateBoardingRows($in['boarding_groups_json'],$serviceLogos);
            elseif (isset($in['boarding_groups_v2'])) $structured=self::validateBoardingRows($in['boarding_groups_v2'],$serviceLogos);
            elseif (!array_key_exists('groups',$in)&&isset($old['boarding_groups_v2'])) $structured=self::validateBoardingRows($old['boarding_groups_v2'],$serviceLogos);
        } elseif ($dep && $preset) {
            $source=$keepPreset?$old:$carrier;
            if (isset($source['boarding_groups_v2'])) $structured=self::validateBoardingRows($source['boarding_groups_v2'],$serviceLogos);
        }
        if ($structured!==null) {
            if (!$structured) self::fail('boarding_rows_invalid');
            $d['boarding_groups_v2']=$structured;
            $d['order']=self::structuredOrder($structured);
            $d['groups']=implode(',',$d['order']);
            $d['groups_zh']=$d['groups_it']='';
            $prior=[];
            foreach (self::boardingRows($old) as $i=>$row) $prior[$row['id']]=[$i,$row['types']];
            foreach ($structured as $i=>$row) {
                [$oldIndex,$oldTypes]=$prior[$row['id']]??[-1,[]];
                $textOnly=static fn(array $types)=>array_map(static fn(array $type)=>array_intersect_key($type,array_flip(['en','zh','it'])),$types);
                $sameTypes=$textOnly($oldTypes)==$textOnly($row['types']);
                $groupState=$sameTypes?($old['progress'][$oldIndex]??'waiting'):'waiting';
                if ($oldIndex===$i && $sameTypes && isset($in['progress'][$i])) $groupState=$in['progress'][$i];
                $d['progress'][$i]=self::opt($groupState,self::GROUPS);
            }
        } else {
            $raw=$custom?self::text($in,'groups',371):($preset?($keepPreset?$old['groups']:($carrier['boarding_groups']??'')):self::TEMPLATES[$d['template']]);
            if ($old && $raw===($old['groups']??null) && is_array($old['order']??null)) $raw=implode(',',$old['order']);
            $d['order']=$dep?self::groupNames($raw):[];
            $d['groups']=implode(',',$d['order']);
            if ($dep && !$d['order']) self::fail('boarding_groups_invalid');
            foreach (['zh','it'] as $lang) {
                $field='groups_'.$lang;
                $values=$custom?$in+(($old['groups']??'')===$d['groups']?$old:[]):($preset?[$field=>$keepPreset?($old[$field]??''):($carrier['boarding_'.$field]??'')]:[]);
                $d[$field]=$dep?self::groupLanguage($values,$field,$d['order']):'';
            }
            foreach($d['order'] as $i=>$group) {
                if(mb_strlen($group)>30)self::fail();
                $d['progress'][$i]=self::opt($in['progress'][$i]??(!isset($old['boarding_groups_v2'])&&($old['order'][$i]??'')===$group?($old['progress'][$i]??'waiting'):'waiting'),self::GROUPS);
            }
        }
        $d['delayed']=$state==='delayed'||($utc[$dep?'etd':'eta']??0)>$t;
        if ($dep) {
            $retained=FidsCheckin::counters(FidsCheckin::stored($old));
            $raw=FidsCheckin::inputRows($old['checkin']??[]);
            if (array_key_exists('checkin',$in)) $raw=is_array($in['checkin'])?FidsCheckin::inputRows($in['checkin']):$in['checkin'];
            elseif (!empty($in['checkin_present'])) $raw=[];
            if (!empty($in['apply_checkin_template'])) {
                $carrier=$d['operator']?:$d['airline'];
                $template=$this->catalog['airline'][$carrier]['checkin_templates'][$d['terminal']]??[];
                if (!$template) self::fail('checkin_template_missing');
                $raw=FidsCheckin::inputRows($template);
            }
            if (!array_key_exists('checkin',$in) && empty($in['checkin_present']) && empty($in['apply_checkin_template'])
                && $d['counter']!==($old['counter']??'')) $raw=[];
            $d['checkin']=FidsCheckin::validate($this,$raw,$d['terminal'],$d['zones']['origin'],$retained,$shift,false,$serviceLogos);
            if (!$d['checkin'] && $singleCounter!=='') {
                FidsCheckin::select($this,['single'=>[$singleCounter]],'single',$d['terminal'],$retained);
                $d['checkin']=FidsCheckin::stored(['counter'=>$singleCounter]);
            }
            $d['counter']=FidsCheckin::counters($d['checkin'])[0]??'';
            if (!in_array($state,self::FINISHED,true)) FidsCheckin::check($this,$d,$old,$airport,$simulation);
        }
        $archived=(int)!empty($in['archived']);
        if($archived && !in_array($state,self::FINISHED,true))self::fail();
        $reason=self::text($in,'reason',250);
        $d['slot_end']=($utc[$dep?'etd':'eta']?:$t)+900;
        $d['slot_start']=$dep?($utc['board_time']?:$d['slot_end']-3600):$d['slot_end']-1800;
        if($d['slot_start']>=$d['slot_end'])self::fail('badtime');
        if($gate && !$archived && !in_array($state,self::FINISHED,true)){
            foreach(Database::all($this->db,"SELECT id,number,payload FROM fd_flights WHERE gate=? AND simulation=? AND archived=0 AND state NOT IN ('cancelled','departed','arrived','baggage','diverted') AND id<>?",[$gate,$simulation,$old['id']??0]) as $other){
                $o=self::expand($other);
                if($o['slot_start']<$d['slot_end'] && $o['slot_end']>$d['slot_start'] && (!$old||(int)$old['simulation']!==$simulation||$old['gate']!==$gate||$old['slot_start']!==$d['slot_start']||$old['slot_end']!==$d['slot_end'])){
                    if($this->role!=='fids_admin'||empty($in['override'])||!$reason)self::fail('occupied',$o['number']);
                }
            }
        }
        $d['snapshot']=[];
        foreach(['origin','destination','airline','operator','gate','terminal','belt','counter'] as $key) {
            $kind=match($key){'origin','destination'=>'airport','operator'=>'airline',default=>$key};
            $item=($old && $old[$key]===$d[$key])?($old['snapshot'][$key]??[]):($this->catalog[$kind][$d[$key]]??[]);
            $d['snapshot'][$key]=self::snapshotLabels($item);
        }
        foreach ($d['marketing'] as $entry) {
            $code=$entry['airline'];
            $d['snapshot']['marketing'][$code]=FidsCodeshare::describe($old['snapshot']['marketing'][$code]??$this->catalog['airline'][$code]??[]);
        }
        $updated_at=gmdate('Y-m-d H:i:s');$actor=$this->uid;
        return $this->store('flights',$old,compact('number','direction','service_day','airport','scheduled','gate','state','simulation','archived','updated_at','actor'),$d,$reason);
    }
    private function operate(array $in): int {
        $old=$this->existing('flights',$in);
        if(!$old)self::deny();
        $this->checkWorkspace($in,$old['airport']);
        $gate=$this->role==='fids_gate';
        $states=self::allowed($old,$gate);
        if(!$states)self::deny();
        $next=self::text($in,'state')?:$old['state'];
        if($next!==$old['state']&&!in_array($next,$states,true))self::deny();
        $fields=$gate?['progress',...self::MESSAGES]:['progress',...self::MESSAGES,'gate','terminal','counter','belt','etd','eta','confirm','override','reason'];
        if($gate && array_intersect(['gate','terminal','counter','belt','etd','eta'],array_keys($in)))self::deny();
        $data=['state'=>$next]+array_intersect_key($in,array_flip($fields))+$old;
        if (!$gate && isset($in['counter']) && $in['counter']!==$old['counter']) unset($data['checkin']);
        if($old['direction']==='departure' && isset($in['groups']) && $in['groups']!==$old['groups']){
            $data['template']='custom';
            $data['groups']=self::text($in,'groups',320,true);
            $data['groups_zh']=$data['groups_it']='';
            unset($data['boarding_groups_v2']);
            $names=array_values(array_unique(array_filter(array_map('trim',explode(',',$data['groups'])))));
            if(!$names)self::fail('invalid','groups');
            $data['progress']=[];
            foreach($names as $name){
                $prev=array_search($name,$old['order'],true);
                $data['progress'][]=$prev===false?'waiting':($in['progress'][$prev]??$old['progress'][$prev]);
            }
        }
        $actual=['boarding'=>'board_start','closed'=>'board_end','departed'=>'atd','arrived'=>'ata'][$next]??'';
        if($actual && !$data[$actual])$data[$actual]=self::fmt(time(),$old['zones'][$actual==='ata'?'destination':'origin']);
        return $this->flight($data);
    }
    private function board(array $in,bool $screen): int {
        $table=$screen?'screens':'notices';
        $old=$this->existing($table,$in);
        $simulation=self::num($in['simulation']??0,0,1);
        $enabled=self::num($in['enabled']??0,0,1);
        $d=[];
        foreach(['airport','terminal','gate','counter','belt'] as $key) $d[$key]=self::text($in,$key);
        if ($screen) {
            $name=self::text($in,'name',90,true);
            $mode=self::opt(self::text($in,'mode'),self::MODES);
            $required=['gate'=>'gate','checkin'=>'counter','claim'=>'belt'][$mode]??null;
            if (!empty($old['archived'])) self::fail('profile_archived');
            $moved=$old && $old['airport']!==$d['airport'];
            $this->checkWorkspace($in,$old['airport']??$d['airport']);
            if ($moved && empty($in['confirm_airport'])) self::fail('confirm_airport');
            if ($mode==='checkin' && (array_key_exists('screen_counters',$in)||!empty($in['screen_counters_present']))) {
                $d['counters']=FidsCheckin::select($this,$in,'screen_counters',$d['terminal'],$old['counters']??[$old['counter']??'']);
                $d['counter']=$d['counters'][0]??'';
            } elseif ($mode==='checkin') {
                $d['counters']=$d['counter']!==''?[$d['counter']]:[];
            }
            if ($d['airport']==='' || ($required && $d[$required]==='')) self::fail('invalid',$required??'airport');
            $this->checkAssets($d,$old,!$enabled || !empty($old['enabled']));
            // No schema change: empty terminal = merged airport board. An optional set narrows it.
            $d['terminals']=[];
            if (in_array($mode,['departures','arrivals'],true) && $d['terminal']==='') {
                $values=$in['screen_terminals']??[];
                if (!is_array($values) || count($values)>50) self::fail('invalid','terminal');
                foreach ($values as $code) {
                    if (!is_string($code) || self::airportOf($code)!==$d['airport']) self::fail('wrong_airport');
                    $this->ref('terminal',$code,false,in_array($code,$old['terminals']??[],true));
                    $d['terminals'][]=$code;
                }
                $d['terminals']=array_values(array_unique($d['terminals']));
                sort($d['terminals'],SORT_NATURAL);
            }
            foreach (['gate','counter','belt'] as $kind) if ($kind!==$required) $d[$kind]='';
            $d['languages']=self::text($in,'languages',12,true);
            if($d['languages']!=='zh+en'){
                $langs=explode(',',$d['languages']);
                if(count($langs)>3||array_diff($langs,['zh','en','it']))self::fail();
            }
            $d['interval']=self::num($in['interval']??10,5,120);
            $d['sync_policy']=self::opt(self::text($in,'sync_policy')?: (isset($in['refresh'])?'custom':'auto'),['auto','custom']);
            $d['refresh']=$d['sync_policy']==='auto'?($old['refresh']??3):self::num($in['refresh']??3,3,120);
            $d['codeshare_seconds']=self::num($in['codeshare_seconds']??($old['codeshare_seconds']??5),3,60);
            $d['theme']=self::opt(self::text($in,'theme'),['blue','black']);
            if ($mode==='gate') {
                $d['flight_seconds']=self::num($in['flight_seconds']??20,10,120);
                $d['slide_seconds']=self::num($in['slide_seconds']??10,5,60);
            }
            $d['orientation']=self::opt(self::text($in,'orientation'),['auto','portrait','landscape']);
            $d['brand']=in_array($mode,['checkin','standby'],true)?self::text($in,'brand',3):'';
            $this->ref('airline',$d['brand'],true,$d['brand']===($old['brand']??''));
            $d['service']=Fids::opt(self::text($in,'display_service')?:'all',array_slice(FidsCheckin::SERVICES,0,-1));
            $d['service_logo']=$mode==='checkin'?FidsMedia::serviceLogoId(
                $in['display_service_logo']??($d['brand']===($old['brand']??'')?($old['service_logo']??''):''),
                $this->catalog['airline'][$d['brand']]['service_logos']??[]):'';
            $d['notice_layout']=Fids::opt(self::text($in,'notice_layout')?:'continuous',['continuous','single','multiline']);
            $noticeLanguages=explode(',',self::text($in,'notice_languages',8)?:'zh,en,it');
            if (array_diff($noticeLanguages,['zh','en','it']) || count(array_unique($noticeLanguages))!==count($noticeLanguages)) self::fail('invalid','notice_languages');
            $d['notice_languages']=$noticeLanguages;
            $d['notice_speed']=self::num($in['notice_speed']??70,25,180);

            return $this->store($table,$old,compact('name','mode','simulation','enabled'),$d);
        }
        $audience=self::opt(self::text($in,'audience')?:'local',['global','broadcast','local']);
        $global=$audience==='global';
        $broadcast=$audience==='broadcast';
        $wide=$global||$broadcast;
        if ($wide) {
            foreach (['gate','counter','belt'] as $field) $d[$field]='';
            $in['screen']=$in['flight']=0;
        }
        $rescope=!$global && $old && $this->permits('admin')
            && ($old['airport']!==$d['airport'] || $old['terminal']!==$d['terminal'] || (int)$old['simulation']!==$simulation);
        if ($rescope) {
            if ($d['terminal']===$old['terminal'] && self::airportOf($d['terminal'])!==$d['airport']) $d['terminal']='';
            foreach (['gate','counter','belt'] as $field) {
                if ($d[$field]!=='' && $d[$field]===$old[$field] && dirname($d[$field])!==$d['terminal']) $d[$field]='';
            }
            if (is_array($in['notice_counters']??null)) {
                $in['notice_counters']=array_values(array_filter($in['notice_counters'],static fn($code)=>
                    !is_string($code) || !in_array($code,$old['notice_counters']??[],true) || dirname($code)===$d['terminal']));
            }
        }
        $d['screens']=$wide?[]:self::ids($in['notice_screens']??[]);
        $d['devices']=$wide?[]:self::ids($in['notice_devices']??[]);
        $d['target_mode']=$wide?'':self::opt(self::text($in,'target_mode'),['',...self::MODES]);
        $d['notice_counters']=$wide?[]:FidsCheckin::select($this,$in,'notice_counters',$d['terminal'],$old['notice_counters']??[]);
        if (($d['screens'] || $d['devices'] || $d['target_mode']!=='' || $d['notice_counters']) && !$this->permits('admin')) self::deny();
        if ($global) {
            if (!$this->permits('admin')) self::deny();
            $d=FidsNoticeScope::GLOBAL_TARGETS+$d;
            $in['screen']=$in['flight']=0;
        } else {
            if ($d['airport']==='') self::fail('pick_airport');
            if (!$old || !$this->permits('admin')) $this->checkWorkspace($in,$d['airport']);
        }
        $d['audience']=$audience;
        if ($old && !$this->permits('admin') && $old['airport']!==$d['airport']) self::deny();
        if ($old && $old['airport']!=='') $this->checkWorkspace($in,$old['airport']);
        $this->requireScope($d['gate']);
        $this->checkAssets($d,$old,!$enabled || !empty($old['enabled']));
        $d['any_target']=!$wide && !empty($in['any_target']);
        if ($this->role==='fids_gate' && ($d['any_target'] || $d['counter']!=='' || $d['belt']!=='')) self::deny();
        if (!$d['any_target'] && count(array_filter([$d['gate'],$d['counter']?:$d['notice_counters'],$d['belt']]))>1) self::fail('select_any');
        $priority=self::num($in['priority']??0,0,1);
        if($priority && (!$this->permits('admin')||empty($in['confirm'])))self::deny();
        $d['title']=self::text($in,'title',90,true);
        $d['style']=self::opt(self::text($in,'style'),['ticker','fixed','slide','poster']);
        foreach(['en','zh','it'] as $k)$d[$k]=self::text($in,$k,self::NOTICE_LENGTH);
        if ($priority && in_array($d['style'],['slide','poster'],true)) self::fail('priority_style');
        if ($d['style']!=='poster' && !$d['en']&&!$d['zh']&&!$d['it'])self::fail('notice_text');
        $poster=null;
        if ($d['style']==='poster') {
            $poster=FidsMedia::upload('poster',true);
            $d['poster']=$old['poster']??'';
            if ($poster===null && ($d['poster']===''||FidsMedia::loadPoster($d['poster'])===null)) self::fail('poster_required');
        }
        $compatibleTarget=static fn(array $target)=>$target['airport']===$d['airport']
            && (FidsNoticeScope::terminalMatches($d['terminal'],$target)) && (int)$target['simulation']===$simulation;
        foreach(['screen','flight'] as $k){
            $d[$k]=self::num($in[$k]??0,0);
            if($d[$k]){
                $target=$this->row($k.'s',$d[$k]);
                if ($rescope && $d[$k]===(int)($old[$k]??0) && !$compatibleTarget($target)) {
                    $d[$k]=0;
                    continue;
                }
                if ((int)$target['simulation']!==$simulation) self::fail('wrong_mode',I18n::t('fids.'.$k));
                if ($target['airport']!==$d['airport']) self::fail('wrong_airport');
                $levels=$d['any_target'] && $k==='screen'?['terminal']:['terminal','gate','counter','belt'];
                foreach ($levels as $level)
                    if ($d[$level]!=='' && ($level==='terminal' && $k==='screen' ? !FidsNoticeScope::terminalMatches($d[$level],$target) : $d[$level]!==($target[$level]??''))) self::fail('target_mismatch',I18n::t('fids.'.$k).' / '.I18n::t('fids.'.$level));
            }
        }
        foreach ($d['devices'] as $index=>$id) {
            $device=Database::one($this->db,'SELECT screen_id FROM fd_devices WHERE id=? AND revoked=0',[$id]);
            if (!$device || $device['screen_id']===null) self::fail('invalid','device');
            $target=$this->row('screens',(int)$device['screen_id']);
            if ($rescope && !$compatibleTarget($target) && in_array($id,$old['devices']??[],true)) {
                unset($d['devices'][$index]);
                continue;
            }
            if ($target['airport']!==$d['airport'] || !FidsNoticeScope::terminalMatches($d['terminal'],$target)) self::fail('wrong_airport');
            if ($simulation!==(int)$target['simulation']) self::fail('wrong_mode');
        }
        foreach ($d['screens'] as $index=>$id) {
            $target=$this->row('screens',$id);
            if ($rescope && !$compatibleTarget($target) && in_array($id,$old['screens']??[],true)) {
                unset($d['screens'][$index]);
                continue;
            }
            if ($target['airport']!==$d['airport'] || !FidsNoticeScope::terminalMatches($d['terminal'],$target)) self::fail('wrong_airport');
            if ($simulation!==(int)$target['simulation']) self::fail('wrong_mode');
        }
        $d['screens']=array_values($d['screens']);
        $d['devices']=array_values($d['devices']);
        if ($d['any_target'] && !$d['screen'] && !$d['gate'] && !$d['counter'] && !$d['belt'] &&
            !$d['notice_counters'] && !$d['screens'] && !$d['devices']) self::fail('need_target');
        if (!empty($in['notice_scope_explicit']) && $audience==='local' && FidsNoticeScope::kind($d)==='broadcast') self::fail('notice_target_required');
        $d=FidsNoticeScope::effective($d);
        $d['notice_zone']=self::text($in,'notice_zone',64)?:'UTC';
        if (!in_array($d['notice_zone'],array_merge(['UTC'],array_column($this->visibleAirports(),'zone'),[$old['notice_zone']??'UTC']),true)) self::fail('invalid','notice_zone');
        $starts=gmdate('Y-m-d H:i:s',self::local(self::text($in,'starts'),$d['notice_zone']));
        $ends=gmdate('Y-m-d H:i:s',self::local(self::text($in,'ends'),$d['notice_zone']));
        if($starts>=$ends)self::fail('badtime');
        $columns=compact('simulation','enabled','starts','ends','priority');
        if (!empty($in['scope_preview'])) {
            if (!$this->permits('admin')) self::deny();
            $this->noticePreview=$columns+$d;
            return (int)($old['id']??0);
        }
        if ($old && $this->permits('admin')) {
            $fields=['audience','airport','terminal','gate','counter','belt','screens','devices','notice_counters','screen','flight','target_mode','any_target'];
            $previous=FidsNoticeScope::effective($old);
            $current=FidsNoticeScope::effective($d);
            foreach ($fields as $field) {
                $empty=match($field){'screens','devices','notice_counters'=>[],'any_target'=>false,'screen','flight'=>0,default=>''};
                if (($current[$field]??$empty)!==($previous[$field]??$empty) && empty($in['confirm_scope'])) self::fail('confirm_notice_scope');
            }
            if ((int)$old['simulation']!==$simulation && empty($in['confirm_scope'])) self::fail('confirm_notice_scope');
        }
        if ($poster!==null) $d['poster']=FidsMedia::savePoster($poster);
        return $this->store($table,$old,$columns,$d);
    }
    private function checkinTemplate(array $input): void {
        $old=$this->existing('resources',$input);
        if (($old['kind']??'')!=='airline') self::deny();
        $terminal=self::text($input,'template_terminal',64,true);
        $airport=self::airportOf($terminal);
        $this->checkWorkspace($input,$airport);
        $this->ref('terminal',$terminal);
        $data=array_diff_key($old,array_flip(['id','version','kind','code']));
        $previous=$old['checkin_templates'][$terminal]??[];
        $data['checkin_templates'][$terminal]=FidsCheckin::validate($this,$input['checkin']??[],$terminal,
            $this->catalog['airport'][$airport]['zone'],FidsCheckin::counters($previous),0,true,$old['service_logos']??[]);
        if (!$data['checkin_templates'][$terminal]) unset($data['checkin_templates'][$terminal]);
        elseif (count($data['checkin_templates'])>16) self::fail('counter_limit');
        $this->store('resources',$old,['kind'=>'airline','code'=>$old['code']],$data,'check-in template');
    }

    private function automaticScreens(array $input): void {
        if (empty($input['confirm'])) self::fail('confirm');
        $selected=$input['sync_selected']??[];
        if (!is_array($selected) || !$selected || count($selected)>100) self::fail('invalid');
        foreach ($selected as $id=>$version) {
            $old=$this->existing('screens',['id'=>$id,'version'=>$version]);
            if (!$old) self::fail('invalid');
            $this->checkWorkspace($input,$old['airport']);
            if (FidsDisplay::syncPolicy($old)==='custom' && empty($input['confirm_custom']))
                self::fail('sync_confirm_custom');
            if (($old['sync_policy']??'')==='auto' || !empty($old['archived'])) continue;
            $payload=array_diff_key($old,array_flip(['id','name','mode','simulation','enabled','version']));
            $payload['sync_policy']='auto';
            $this->store('screens',$old,array_intersect_key($old,array_flip(['name','mode','simulation','enabled'])),$payload,I18n::t('fids.sync_apply'));
        }
    }

    private function stopNotice(array $input): void {
        $old=$this->existing('notices',$input);
        if (!$old || empty($input['confirm'])) self::fail('confirm');
        if ($old['airport']!=='') $this->checkWorkspace($input,$old['airport']);
        $columns=array_intersect_key($old,array_flip(['simulation','starts','ends','priority','enabled']));
        $columns['enabled']=0;
        $data=array_diff_key($old,$columns+['id'=>true,'version'=>true]);
        $this->store('notices',$old,$columns,$data,'stop publish');
    }

    private function profileAction(array $input,string $task): void {
        if (empty($input['confirm'])) self::fail('confirm');
        $old=$this->existing('screens',$input);
        if (!$old) self::deny();
        $id=(int)$old['id'];
        $this->checkWorkspace($input,$old['airport']);
        if ($task==='screen_delete') {
            $this->deleteProfile($old,$input);
            return;
        }
        $archived=$task==='screen_archive'||($task!=='screen_restore'&&!empty($old['archived']));
        $enabled=(int)(($task==='screen_toggle'&&!$archived&&!$old['enabled'])
            || ($task==='screen_restore'&&!empty($input['restore_enable'])));
        $data=array_diff_key($old,array_flip(['id','name','mode','simulation','enabled','version']));
        $data['archived']=$archived;
        $this->store('screens',$old,['name'=>$old['name'],'mode'=>$old['mode'],'simulation'=>$old['simulation'],'enabled'=>$enabled],$data,$task);
        $this->audit($task,$id,['enabled'=>$old['enabled'],'archived'=>$old['archived']??false],
            ['airport'=>$old['airport'],'enabled'=>$enabled,'archived'=>$archived]);
    }

    private function device(array $in,string $task): string {
        if($task==='issue'){
            $screen=$this->row('screens',self::num($in['screen']??0));
            $this->checkWorkspace($in,$screen['airport']);
            if (!$screen['enabled']) self::fail('disabled');
            $name=self::text($in,'name',90,true);
            $pair=bin2hex(random_bytes(32));
            Database::run($this->db,'INSERT INTO fd_devices(name,screen_id,pair_hash,expires_at) VALUES(?,?,?,UTC_TIMESTAMP()+INTERVAL 10 MINUTE)',[$name,$screen['id'],hash('sha256',$pair)]);
            $this->issuedDevice=(int)$this->db->lastInsertId();
            $this->audit('issue',$this->issuedDevice,[],['screen'=>$screen['id'],'airport'=>$screen['airport'],'name'=>$name]);
            return $pair;
        }
        $id=self::num($in['id']??0);
        $device=Database::one($this->db,'SELECT id,screen_id,revoked,archived,paused,expires_at,token_hash IS NOT NULL AS paired FROM fd_devices WHERE id=? FOR UPDATE',[$id]);
        if (!$device || $device['archived']) self::deny();
        $screen=$device['screen_id']===null?[]:$this->row('screens',(int)$device['screen_id']);
        if ($screen) $this->checkWorkspace($in,$screen['airport']);
        if ($task==='device_reassign') {
            if (empty($in['confirm']) || $device['revoked']) self::fail('confirm');
            $target=$this->row('screens',self::num($in['screen']??0));
            if (!$target['enabled'] || !empty($target['archived'])) self::fail('disabled');
            if ($screen && $screen['airport']!==$target['airport'] && empty($in['confirm_airport'])) self::fail('confirm_airport');
            if ((int)($screen['id']??0)!==(int)$target['id']) {
                Database::run($this->db,'UPDATE fd_devices SET screen_id=?,pair_hash=NULL WHERE id=?',[$target['id'],$id]);
                $this->audit($task,$id,['screen'=>$screen['id']??null,'airport'=>$screen['airport']??''],
                    ['screen'=>$target['id'],'airport'=>$target['airport']]);
            }
            return '';
        }
        if ($task==='regenerate') {
            if ($device['revoked'] || $device['paused'] || empty($screen['enabled'])
                || ($device['paired'] && strtotime($device['expires_at'].' UTC')>time())) self::fail('conflict');
            $pair=bin2hex(random_bytes(32));
            if (!Database::run($this->db,'UPDATE fd_devices SET pair_hash=?,token_hash=NULL,pending_hash=NULL,expires_at=UTC_TIMESTAMP()+INTERVAL 10 MINUTE
                WHERE id=? AND revoked=0 AND (token_hash IS NULL OR expires_at<=UTC_TIMESTAMP())',[hash('sha256',$pair),$id])) self::fail('conflict');
            $this->issuedDevice=$id;
            $this->audit($task,$id,[],['airport'=>$screen['airport'],'screen'=>$screen['id']]);
            return $pair;
        }
        if ($task==='unpair') {
            if (empty($in['confirm']) || !$device['paired'] || $device['revoked']) self::fail('confirm');
            Database::run($this->db,'UPDATE fd_devices SET pair_hash=NULL,token_hash=NULL,pending_hash=NULL,expires_at=NULL,last_seen=NULL WHERE id=?',[$id]);
            $this->audit($task,$id,[],['airport'=>$screen['airport']??'','screen'=>$screen['id']??null]);
            return '';
        }
        if (empty($in['confirm'])) self::fail('confirm');
        if(!Database::run($this->db,'UPDATE fd_devices SET revoked=1,pair_hash=NULL,token_hash=NULL,pending_hash=NULL,expires_at=NULL WHERE id=? AND revoked=0',[$id]))self::fail('conflict');
        $this->audit('revoke',$id,['revoked'=>false],['revoked'=>true,'airport'=>$screen['airport']??'']);
        return '';
    }
    private function setup(array $in,string $task): void {
        if($task==='scope'){
            $account=self::num($in['account']??0);
            $gate=self::text($in,'gate',64,true);
            if(!isset($this->catalog['gate'][$gate]))self::fail();
            $this->checkWorkspace($in,self::airportOf($gate));
            $grant=!empty($in['grant']);
            Database::run($this->db,$grant?'INSERT INTO fd_scopes(account_id,gate) VALUES(?,?)':'DELETE FROM fd_scopes WHERE account_id=? AND gate=?',[$account,$gate]);
            $this->audit('scope',0,[],compact('account','gate','grant'));
        }else{
            $airport=self::text($in,'airport');
            $this->ref('airport',$airport);
            $minutes=self::num($in['change_minutes']??20,1,180);
            Database::run($this->db,'UPDATE fd_settings SET airport=?,change_minutes=? WHERE id=1',[$airport,$minutes]);
            $this->audit('settings',1,$this->settings,compact('airport','minutes'));
        }
    }
    public const MESSAGES=['message','message_zh','message_en','message_it'];
    public const CSV_LEGACY=['number','direction','origin','destination','airline','std','sta','state','terminal','gate','counter','belt','codeshare','operator','board_time','message','remarks'];
    public const CSV_V4=[...self::CSV_LEGACY,'message_zh','message_en','message_it'];
    public const CSV_V5=[...self::CSV_V4,'marketing'];
    public const CSV=[...self::CSV_V5,'checkin'];
    private function import(array $in): array {
        $csv=self::text($in,'csv',64000,true);
        $file=fopen('php://temp','w+');fwrite($file,$csv);rewind($file);
        $header=fgetcsv($file,0,',','"','');
        if(!in_array($header,[self::CSV,self::CSV_V5,self::CSV_V4,self::CSV_LEGACY],true))self::fail('invalid','CSV');
        $rows=[];
        while(($line=fgetcsv($file,0,',','"',''))!==false){
            $idx=count($rows)+2;
            if($idx>101||count($line)!==count($header))self::fail('invalid',"CSV #$idx");
            $row=array_combine($header,$line);
            $row['simulation']=$in['simulation']??0;
            $row['confirm']=1;
            $row['workspace']=$in['workspace']??'';
            try{$this->flight($row);}
            catch(Invalid|\PDOException $e){self::fail('invalid',"CSV #$idx ".$row['number'].' · '.($e instanceof Invalid?$e->getMessage():I18n::t('fids.conflict')));}
            $rows[]=$row;
        }
        if(!$rows)self::fail();
        return $rows;
    }
    private function batch(array $in): void {
        $op=self::opt(self::text($in,'op'),['copy','archive','update']);
        if (in_array($op,['copy','archive'],true) && empty($in['confirm'])) self::fail('confirm');
        if ($op==='update') self::text($in,'state',20,true);
        $list=$in['selected']??[];
        if(!is_array($list)||!$list||count($list)>100)self::fail();
        foreach($list as $id=>$v){
            $old=$this->existing('flights',['id'=>$id,'version'=>$v]);
            if(!$old)self::fail();
            if(!empty($in['finished_demo_only']) && (
                empty($old['simulation']) || !empty($old['archived']) ||
                !in_array($old['state'],self::FINISHED,true)
            ))self::fail('conflict');
            $this->checkWorkspace($in,$old['airport']);
            try{
                if($op==='archive')$this->flight(['archived'=>1,'confirm'=>1]+$old);
                if ($op==='update') {
                    if (!in_array($in['state'],self::allowed($old,false),true)) self::fail('no_common_state');
                    $fields=['state','confirm'];
                    $updates=array_intersect_key($in,array_flip($fields));
                    if (!empty($in['replace_messages'])) {
                        foreach (self::MESSAGES as $key) $updates[$key]=self::text($in,$key,500);
                    }
                    $this->operate(['id'=>$id,'version'=>$v]+$updates);
                }
                if($op==='copy'){
                    $n=self::num($in['days']??1,1,31);
                    if($n*count($list)>100)self::fail();
                    $plan=array_intersect_key($old,array_flip([...self::CSV,'simulation','template','groups','groups_zh','groups_it','boarding_layout','boarding_groups_v2']));
                    if (($plan['template']??'')==='airline_template') $plan['template']='custom';
                    $plan['state']='scheduled';
                    unset($plan[$old['direction']==='departure'?'belt':'counter']);
                    if ($old['direction']==='departure') {
                        // Only inherit assignments when explicitly requested, and never carry a stale closed/paused state.
                        $plan['counter']='';
                        $plan['checkin_present']=1;
                        $plan['checkin']=!empty($in['batch_copy_checkin'])
                            ?array_map(static fn($group)=>array_replace($group,['state'=>'open']),FidsCheckin::stored($old)):[];
                    } else unset($plan['checkin']);
                    foreach ([...self::MESSAGES,'remarks'] as $key) unset($plan[$key]);
                    for($i=1;$i<=$n;$i++)$this->flight($plan,$i);
                }
            }catch(Invalid|\PDOException $e){self::fail('invalid',$old['number'].' · '.($e instanceof Invalid?$e->getMessage():I18n::t('fids.conflict')));}
        }
    }
    public function change(string $task,array $in): mixed {
        if(!$this->permits($task))self::deny();
        $this->db->beginTransaction();
        try{
            $this->load(true);
            if((int)$this->settings['serial_no']!==self::num($in['serial']??0))self::fail('conflict');
            $out=match($task){
                'resource'=>$this->resource($in),
                'resource_range'=>$this->resourceRange($in),
                'prepare_legacy_counters','archive_legacy_counters'=>$this->prepareLegacyCounters($in,$task),
                'checkin_template'=>$this->checkinTemplate($in),
                'flight'=>$this->flight($in),
                'operate'=>$this->operate($in),
                'notice','screen'=>$this->board($in,$task==='screen'),
                'notice_stop'=>$this->stopNotice($in),
                'issue','revoke','unpair','regenerate','device_reassign'=>$this->device($in,$task),
                'screen_toggle','screen_archive','screen_restore','screen_delete'=>$this->profileAction($in,$task),
                'device_pause','device_resume','device_detach','device_archive','device_delete'=>$this->deviceState($in,$task),
                'screen_sync'=>$this->automaticScreens($in),
                'scope','settings'=>$this->setup($in,$task),
                'batch'=>$this->batch($in),
                'import'=>$this->import($in),
                default=>self::deny()
            };
            if (($task==='notice'&&!empty($in['scope_preview'])) || (in_array($task,['import','resource_range'],true)&&empty($in['confirm']))) {
                $this->db->rollBack();
                if ($task==='resource_range') $this->load(false);
                return $out;
            }
            Database::run($this->db,'UPDATE fd_settings SET serial_no=serial_no+1 WHERE id=1');
            $this->db->commit();
            return $out;
        }catch(\Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();
            if ($task==='resource' || $task==='resource_range') $this->load(false);
            throw $e;
        }
    }
    public function demo():void {
        if(!$this->permits('admin'))self::deny();
        $this->db->beginTransaction();
        try{
            $this->load(true);
            foreach(['resources','flights','screens','devices','notices'] as $table)
                if(Database::one($this->db,"SELECT id FROM fd_$table LIMIT 1"))self::fail('conflict');
            $base=['availability'=>'enabled','zone'=>'UTC','airport'=>'WPM'];
            foreach([
                ['airport','WPM','Westport','西港','Porto Ovest'],
                ['airport','NTH','North Bay','北湾','Baia Nord'],
                ['airline','WP','Westport Air','西港航空','Westport Air'],
                ['terminal','T1','Terminal 1','一号航站楼','Terminal 1'],
                ['gate','A12','A12','A12','A12']
            ] as [$kind,$code,$name,$name_zh,$name_it]){
                $item=compact('kind','code','name','name_zh','name_it')+$base+['city'=>$name,'terminal'=>'WPM/T1'];
                $this->resource($item);
                $this->load(false);
            }
            $this->setup(['airport'=>'WPM','change_minutes'=>20],'settings');
            foreach(['departure','arrival'] as $direction){
                $out=$direction==='departure';
                $this->flight(['number'=>$out?'WP218':'WP219','airline'=>'WP','direction'=>$direction,'origin'=>$out?'WPM':'NTH','destination'=>$out?'NTH':'WPM','state'=>$out?'boarding':'scheduled','simulation'=>1,'terminal'=>'WPM/T1','gate'=>$out?'WPM/T1/A12':'',$out?'std':'sta'=>gmdate('Y-m-d\TH:i',time()+($out?2400:3600))]);
            }
            foreach(['departures','arrivals','gate'] as $mode){
                $this->board(['airport'=>'WPM','terminal'=>'WPM/T1','gate'=>$mode==='gate'?'WPM/T1/A12':'','name'=>'Demo · '.$mode,'mode'=>$mode,'enabled'=>1,'simulation'=>1,'theme'=>'blue','orientation'=>'auto','languages'=>'en,zh,it'],true);
            }
            Database::run($this->db,'UPDATE fd_settings SET serial_no=serial_no+1 WHERE id=1');
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }
}
