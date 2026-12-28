<?php
declare(strict_types=1);
namespace Wapm;

trait FidsLegacyCounters {
    public function legacyCounterPlan(int $id): array {
        if (!$this->permits('admin')) self::deny();
        $row=$this->row('resources',$id);
        $short=basename($row['code']);
        if ($row['kind']!=='counter' || !preg_match('/^([A-Z]*)([0-9]{1,6})-([A-Z]*)([0-9]{1,6})$/D',$short,$m)
            || ($m[3]!==''&&$m[3]!==$m[1]) || (int)$m[4]<(int)$m[2]
            || (int)$m[4]-(int)$m[2]>=FidsCheckin::limits($this)['counters']) self::fail('range_invalid');
        $plan=['old'=>$row,'existing'=>[],'create'=>[],'unavailable'=>[],'flights'=>[],'screens'=>[],'notices'=>[],'devices'=>[],'conflicts'=>[],'templates'=>[],'blocking_flights'=>[],'blocking_notices'=>[]];
        $terminal=dirname($row['code']);
        $width=($m[2][0]==='0'||$m[4][0]==='0')?max(strlen($m[2]),strlen($m[4])):0;
        for($n=(int)$m[2];$n<=(int)$m[4];$n++){
            $code=$m[1].str_pad((string)$n,$width,'0',STR_PAD_LEFT);
            $key=isset($this->catalog['counter'][$terminal.'/'.$code])?'existing':'create';
            $plan[$key][]=$code;
            if ($key==='existing'&&!$this->available('counter',$terminal.'/'.$code)) $plan['unavailable'][]=$code;
        }

        foreach (['flights'=>'number','screens'=>'name','notices'=>'id'] as $table=>$label) {
            $records=Database::all($this->db,"SELECT * FROM fd_$table
                WHERE JSON_SEARCH(payload,'one',?) IS NOT NULL",[$row['code']]);
            foreach ($records as $record) {
                $subject=self::expand($record);
                $counters=match($table) {
                    'flights'=>FidsCheckin::counters(FidsCheckin::stored($subject)),
                    'screens'=>$subject['counters']??[$subject['counter']],
                    default=>[...($subject['notice_counters']??[]),$subject['counter']],
                };
                if (!in_array($row['code'],$counters,true)) continue;
                $id=(int)$record['id'];
                $plan[$table][$id]=(string)($subject['title']??$record[$label]);
                if ($table==='flights' && !$subject['archived'] && !in_array($subject['state'],self::FINISHED,true))
                    $plan['blocking_flights'][]=$id;
                if ($table==='notices' && $subject['enabled'] && strtotime($subject['ends'].' UTC')>time())
                    $plan['blocking_notices'][]=$id;
            }
        }
        foreach ($this->catalog['airline']??[] as $airline) {
            $template=$airline['checkin_templates'][$terminal]??[];
            if (in_array($row['code'],FidsCheckin::counters($template),true)) $plan['templates'][(int)$airline['id']]=$airline['name']?:$airline['code'];
        }
        $plan['ready_to_archive']=!$plan['create'] && !$plan['unavailable'] && !$plan['blocking_flights']
            && !$plan['screens'] && !$plan['blocking_notices'] && !$plan['templates'];
        $existing=array_map(static fn($code)=>$terminal.'/'.$code,$plan['existing']);
        if ($existing) {
            $flights=Database::all($this->db,"SELECT id,number,payload FROM fd_flights WHERE airport=? AND direction='departure'
                AND archived=0 AND state NOT IN ('cancelled','departed','arrived','diverted','baggage')",[self::airportOf($terminal)]);
            foreach ($flights as $record) {
                $subject=self::expand($record);
                if (array_intersect($existing,FidsCheckin::counters(FidsCheckin::stored($subject))))
                    $plan['conflicts'][(int)$record['id']]=$record['number'];
            }
        }
        foreach ($plan['screens'] as $screen=>$name) {
            foreach (Database::all($this->db,'SELECT id,name FROM fd_devices WHERE screen_id=? ORDER BY name',[$screen]) as $device)
                $plan['devices'][(int)$device['id']]=$device['name'];
        }
        return $plan;
    }

    private function prepareLegacyCounters(array $input,string $task): void {
        if (empty($input['confirm'])) self::fail('confirm');
        $id=self::num($input['id']??0);
        $plan=$this->legacyCounterPlan($id);
        $old=$plan['old'];
        if ((int)$old['version']!==self::num($input['version']??0)) self::fail('conflict');
        $airport=self::airportOf($old['code']);
        $this->checkWorkspace($input,$airport);
        if ($task==='archive_legacy_counters') {
            if (!$plan['ready_to_archive'] || empty($input['confirm_delete'])) self::fail('legacy_archive_blocked');
            $payload=array_diff_key($old,array_flip(['id','version','kind','code']));
            $payload['availability']='disabled';
            $this->store('resources',$old,['kind'=>$old['kind'],'code'=>$old['code']],$payload,'archive converted counter range');
            return;
        }
        $terminal=dirname($old['code']);
        foreach ($plan['create'] as $code)
            $this->resource(['kind'=>'counter','code'=>$code,'terminal'=>$terminal,'airport'=>$airport,'availability'=>'enabled']);
        $this->audit('prepare_legacy_counters',$id,['counter'=>$old['code']],['airport'=>$airport,'created'=>$plan['create']]);
    }
}
