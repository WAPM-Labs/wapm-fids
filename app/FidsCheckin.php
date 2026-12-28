<?php
declare(strict_types=1);
namespace Wapm;

/** Assignments reference individual, airport-scoped counter identifiers in Revision 1 JSON. */
final class FidsCheckin {
    public const SERVICES=['first','business','premium','economy','priority','bag_drop','self_service',
        'assistance','ticketing','transfer','all','custom'];
    public const STATES=['preparing','open','paused','closed'];
    private const COUNTERS=300;
    private const GROUPS=30;
    public const JSON_LIMIT=50000;

    public static function limits(Fids $ops): array {
        return [
            'counters'=>self::limit($ops->checkinConfig['counters']??null,self::COUNTERS,400),
            'groups'=>self::limit($ops->checkinConfig['groups']??null,self::GROUPS,40),
        ];
    }

    private static function limit(mixed $value,int $default,int $max): int {
        return is_int($value)?max(1,min($value,$max)):$default;
    }

    public static function select(Fids $ops,array $input,string $field,string $terminal,array $retained=[]): array {
        $raw=$input[$field]??[];
        if (!is_array($raw) || count($raw)>self::limits($ops)['counters']) Fids::fail('counter_limit');
        $codes=[];
        foreach ($raw as $code) {
            if (!is_string($code) || $terminal==='' || dirname($code)!==$terminal) Fids::fail('wrong_terminal');
            $ops->ref('counter',$code,false,in_array($code,$retained,true));
            $codes[$code]=true;
        }
        $keys=array_keys($codes);
        natsort($keys);
        return array_values($keys);
    }

    private static function raw(mixed $value,int $limit): array {
        if (is_string($value)) {
            if (strlen($value)>self::JSON_LIMIT) Fids::fail('counter_limit');
            $value=$value===''?[]:json_decode($value,true,12);
        }
        if (!is_array($value) || count($value)>$limit) Fids::fail('counter_limit');
        return $value;
    }

    public static function validate(Fids $ops,mixed $raw,string $terminal,string $zone,array $retained=[],int $shift=0,bool $template=false,array $serviceLogos=[]): array {
        $rows=[];
        $total=0;
        $limits=self::limits($ops);
        foreach (self::raw($raw,$limits['groups']) as $row) {
            if (!is_array($row)) Fids::fail();
            $counters=self::select($ops,$row,'counters',$terminal,$retained);
            if (!$counters && empty($row['start']) && empty($row['end']) && ($row['service']??'all')==='all'
                && ($row['state']??'open')==='open' && empty($row['service_logo'])) continue;
            $total+=count($counters);
            if (!$counters || $total>$limits['counters']) Fids::fail('counter_limit');
            $service=Fids::opt(Fids::text($row,'service')?:'all',self::SERVICES);
            $state=Fids::opt(Fids::text($row,'state')?:'open',self::STATES);
            $names=[];
            if ($service==='custom') {
                foreach (['en','zh','it'] as $lang) $names[$lang]=Fids::text($row+['name_'.$lang=>$row['names'][$lang]??''],'name_'.$lang,60,true);
            }
            $start=$end='';
            if (!$template) {
                $start=Fids::text($row,'start',20);
                $end=Fids::text($row,'end',20);
                if (($start==='')!==($end==='')) Fids::fail('checkin_time');
                if ($start!=='') {
                    $a=Fids::local($start,$zone,$shift);
                    $b=Fids::local($end,$zone,$shift);
                    if ($b<=$a || $b-$a>86400) Fids::fail('checkin_time');
                    $start=Fids::fmt($a,$zone);
                    $end=Fids::fmt($b,$zone);
                }
            }
            $record=compact('counters','service','state','names','start','end');
            $mark=FidsMedia::serviceLogoId($row['service_logo']??'',$serviceLogos);
            if ($mark!=='') $record['service_logo']=$mark;
            $rows[]=$record;
        }
        if (strlen(Fids::json($rows))>self::JSON_LIMIT) Fids::fail('counter_limit');
        return $rows;
    }

    public static function inputRows(array $stored): array {
        return array_map(static function ($row) {
            if (!is_array($row)) return $row;
            foreach (is_array($row['names']??null)?$row['names']:[] as $lang=>$name) $row['name_'.$lang]=$name;
            return $row;
        },$stored);
    }

    public static function stored(array $flight): array {
        if (isset($flight['checkin'])) return $flight['checkin'];
        if (($flight['counter']??'')==='') return [];
        return [['counters'=>[$flight['counter']],'service'=>'all','state'=>'open','names'=>[],'start'=>'','end'=>'']];
    }

    public static function counters(array $rows): array {
        return array_values(array_unique(array_merge([], ...array_column($rows,'counters'))));
    }

    public static function windows(array $flight,array $groups): array {
        $zone=$flight['zones']['origin'];
        $planned=$flight['utc']['etd']?:$flight['utc']['std'];
        foreach ($groups as &$group) {
            $group['from']=$group['start']!==''?(new \DateTimeImmutable($group['start'],new \DateTimeZone($zone)))->getTimestamp():$planned-10800;
            $group['until']=$group['end']!==''?(new \DateTimeImmutable($group['end'],new \DateTimeZone($zone)))->getTimestamp():$planned;
        }
        unset($group);
        return $groups;
    }

    private static function overlaps(array $a,array $b): bool {
        return $a['state']!=='closed' && $b['state']!=='closed' && $a['from']<$b['until'] &&
            $b['from']<$a['until'] && array_intersect($a['counters'],$b['counters']);
    }

    public static function check(Fids $ops,array $plan,array $old,string $airport,int $simulation): void {
        if (!$plan['checkin']) return;
        $rows=self::windows($plan,$plan['checkin']);
        foreach ($rows as $i=>$a) {
            foreach (array_slice($rows,$i+1) as $b) if (self::overlaps($a,$b)) Fids::fail('counter_conflict',self::label(array_intersect($a['counters'],$b['counters'])));
        }
        $carrier=$plan['operator']?:$plan['airline'];
        if ($old && !in_array($old['state'],Fids::FINISHED,true) && (int)$old['simulation']===$simulation
            && $carrier===($old['operator']?:$old['airline']) && $rows===self::windows($old,self::stored($old))) return;
        $min=min(array_column($rows,'from'));
        $max=max(array_column($rows,'until'));
        // Explicit windows may lie outside the scheduled time range. Examine scoped nonterminal plans.
        foreach (Database::all($ops->db,"SELECT id,number,payload FROM fd_flights WHERE airport=? AND simulation=?
            AND direction='departure' AND archived=0 AND state NOT IN ('cancelled','departed','arrived','diverted','baggage') AND id<>?",
            [$airport,$simulation,$old['id']??0]) as $record) {
            $other=Fids::expand($record);
            foreach (self::windows($other,self::stored($other)) as $b) {
                if ($b['until']<=$min || $b['from']>=$max) continue;
                foreach ($rows as $a) {
                    if (self::overlaps($a,$b) && ($carrier!==($other['operator']?:$other['airline'])
                        || $a['service']!==$b['service'] || $a['names']!==$b['names'] || $a['state']!==$b['state']))
                        Fids::fail('counter_conflict',$other['number']);
                }
            }
        }
    }

    public static function label(array $codes): string {
        $numbers=array_values(array_unique(array_map('basename',$codes)));
        natsort($numbers);
        $result=[];
        $first=$last='';
        $flush=static function()use(&$result,&$first,&$last): void {
            if ($first!=='') $result[]=$first=== $last?$first:$first.'–'.$last;
        };
        foreach ($numbers as $number) {
            $consecutive=preg_match('/^([A-Z]*)([0-9]+)$/D',$last,$a)
                && preg_match('/^([A-Z]*)([0-9]+)$/D',$number,$b)
                && $a[1]===$b[1] && (int)$b[2]===(int)$a[2]+1
                && (($a[2][0]!=='0' && $b[2][0]!=='0') || strlen($a[2])===strlen($b[2]));
            if (!$consecutive) {$flush();$first=$number;}
            $last=$number;
        }
        $flush();
        return implode(', ',$result);
    }
}
