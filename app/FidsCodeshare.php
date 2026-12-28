<?php
declare(strict_types=1);
namespace Wapm;

final class FidsCodeshare {
    public const LIMIT=8;

    public static function input(mixed $value): array {
        if (is_string($value)) {
            if ($value==='') return [];
            if (strlen($value)>2048) Fids::fail('codeshare_limit');
            $value=json_decode($value,true,8);
        }
        if (!is_array($value) || count($value)>self::LIMIT) Fids::fail('codeshare_limit');
        return array_values($value);
    }

    public static function validate(Fids $ops,array $input,array $old,string $primary,string $airline,bool $copy): array {
        $raw=$input['marketing']??(($input['marketing_edit']??false) ? [] : ($old['marketing']??[]));
        $numbers=[$primary=>true,self::numberKey($ops,$airline,$primary)=>true];
        $rows=[];
        foreach (self::input($raw) as $index=>$entry) {
            if (!is_array($entry)) Fids::fail('codeshare_number',(string)($index+1));
            $code=strtoupper(Fids::text($entry,'airline',3));
            $number=strtoupper(Fids::text($entry,'number',12));
            if ($code==='' && $number==='') continue;
            $row=['airline'=>$code,'number'=>$number];
            $retain=$copy||in_array($row,$old['marketing']??[],true);
            $resource=$ops->catalog['airline'][$code]??[];
            $key=self::numberKey($ops,$code,$number);
            if (!$retain && !$resource) Fids::fail('codeshare_airline',(string)($index+1));
            if ((!$retain && $key===$number) || !preg_match('/^[A-Z0-9]{2,3}[0-9]{1,5}[A-Z]?$/D',$number))
                Fids::fail('codeshare_number',(string)($index+1));
            if (isset($numbers[$number])||isset($numbers[$key])) Fids::fail('codeshare_duplicate',$number);
            if ($resource) $ops->ref('airline',$code,false,$retain);
            $numbers[$number]=$numbers[$key]=true;
            $rows[]=$row;
        }
        return $rows;
    }

    private static function numberKey(Fids $ops,string $code,string $number): string {
        if ($code==='') return $number;
        $designators=array_unique(array_filter([$code,$ops->catalog['airline'][$code]['icao']??'']));
        $pattern='/^(?:'.implode('|',array_map(static fn($v)=>preg_quote($v,'/'),$designators)).')([0-9]{1,5}[A-Z]?)$/D';
        return preg_match($pattern,$number,$parts)?$code.':'.$parts[1]:$number;
    }

    public static function checkDay(Fids $ops,array $identity,string $airline,array $marketing,int $id): void {
        $numbers=[$identity[4]=>true,self::numberKey($ops,$airline,$identity[4])=>true];
        foreach ($marketing as $row) {
            $numbers[$row['number']]=true;
            $numbers[self::numberKey($ops,$row['airline'],$row['number'])]=true;
        }
        foreach (Database::all($ops->db,"SELECT number, JSON_UNQUOTE(JSON_EXTRACT(payload,'$.airline')) AS airline,
            JSON_EXTRACT(payload,'$.marketing') AS aliases FROM fd_flights
            WHERE simulation=? AND airport=? AND service_day=? AND direction=? AND id<>?",
            [...array_slice($identity,0,4),$id]) as $other) {
            if ($marketing && (isset($numbers[$other['number']])
                || isset($numbers[self::numberKey($ops,$other['airline']??'',$other['number'])])))
                Fids::fail('codeshare_duplicate',$other['number']);
            foreach (json_decode($other['aliases']??'[]',true)??[] as $alias) {
                if (isset($numbers[$alias['number']]) || isset($numbers[self::numberKey($ops,$alias['airline'],$alias['number'])]))
                    Fids::fail('codeshare_duplicate',$alias['number']);
            }
        }
    }

    public static function legacyForDisplay(string $text,array $primary,array $marketing,array $carriers): string {
        if ($text==='') return '';
        $known=[];
        foreach ([$primary,...$marketing] as $entry) {
            $number=strtoupper($entry['number']);
            $known[$number]=true;
            $code=$entry['airline'];
            $icao=$carriers[$code]['icao']??'';
            if ($icao==='') continue;
            $pattern='/^(?:'.preg_quote($code,'/').'|'.preg_quote($icao,'/').')([0-9]{1,5}[A-Z]?)$/D';
            if (preg_match($pattern,$number,$parts)) {
                $known[$code.$parts[1]]=true;
                $known[$icao.$parts[1]]=true;
            }
        }
        $filtered=preg_replace_callback('/(?<![A-Z0-9])[A-Z0-9]{2,3}[0-9]{1,5}[A-Z]?(?![A-Z0-9])/i',
            static fn($match)=>isset($known[strtoupper($match[0])])?'':$match[0],$text);
        return trim(preg_replace('/([,;\/])(?:\s*[,;\/])+/', '$1',$filtered??$text)," \t\n\r,;/");
    }

    public static function describe(array $airline): array {
        return array_intersect_key($airline,array_flip(['name','name_zh','name_it','icao']));
    }
}
