<?php
declare(strict_types=1);
namespace Wapm;

/** Optional private status samples. Device credentials never enter these files. */
final class FidsSync {
    private static function path(string $name,bool $create=false): ?string {
        $dir=__DIR__.'/../storage/fids-sync';
        if (is_link($dir) || (!is_dir($dir) && (!$create || (!@mkdir($dir,0700,true) && !is_dir($dir))))) return null;
        $path=$dir.'/'.$name;
        return is_link($path)?null:$path;
    }

    public static function key(array $config): string {
        foreach ([$config['security']['challenge_key']??null,$config['setup_key']??null] as $key) {
            if (is_string($key) && strlen($key)>=64) return hash_hmac('sha256','wapm-fids-v5:cursor',$key);
        }
        $file=self::path('cursor.key',true);
        if ($file===null) return '';
        $key=@file_get_contents($file,false,null,0,65);
        if (is_string($key) && preg_match('/^[0-9a-f]{64}$/D',$key)) return $key;
        $handle=@fopen($file,'c+');
        if (!$handle) return '';
        try {
            if (!flock($handle,LOCK_EX)) return '';
            $key=stream_get_contents($handle,65);
            if (is_string($key) && preg_match('/^[0-9a-f]{64}$/D',$key)) return $key;
            $key=bin2hex(random_bytes(32));
            rewind($handle);
            if (fwrite($handle,$key)!==64 || !ftruncate($handle,64) || !fflush($handle)) return '';
            return $key;
        } finally {
            fclose($handle);
        }
    }

    private static function signature(array $screen,string $stamp,string $version,string $key): string {
        return hash_hmac('sha256','present:'.$screen['device'].':'.$screen['id'].':'.$stamp.':'.$version,$key);
    }

    private static function applied(array $screen,string $key,int $now): array {
        $raw=$_SERVER['HTTP_X_WAPM_BOARD_APPLIED']??'';
        if ($key==='' || !preg_match('/^([1-9][0-9]{12})\.([a-f0-9]{64})\.([a-f0-9]{64})\.([1-9][0-9]{12})$/D',$raw,$parts)) return [];
        [, $stamp,$version,$signature,$applied]=$parts;
        $issued=(int)$stamp;
        $painted=(int)$applied;
        if ($issued>$now || $issued<$now-1800000 || $painted<$issued-120000 || $painted>$now+120000
            || !hash_equals(self::signature($screen,$stamp,$version,$key),$signature)) return [];
        return ['applied_version'=>$version,'applied_at'=>$painted,'issued_ms'=>$issued,'acknowledged_ms'=>$now];
    }

    public static function result(array $screen,string $version,int $now,int $start,string $key,bool $sample,bool $full=false): void {
        $duration=round((hrtime(true)-$start)/1000000,2);
        header('X-WAPM-Board-Version: '.$version);
        header('Server-Timing: fids;dur='.$duration);
        if (!isset($screen['device'])) return;
        $milliseconds=(int)(microtime(true)*1000);
        if ($full && $key!=='') {
            $stamp=(string)$milliseconds;
            header('X-WAPM-Board-Receipt: '.$stamp.'.'.$version.'.'.self::signature($screen,$stamp,$version,$key));
        }
        if (!$sample && ($_SERVER['HTTP_X_WAPM_BOARD_SAMPLE']??'')!=='1') return;
        header('X-WAPM-Board-Sampled: 1');
        $file=self::path((int)$screen['device'].'.json',true);
        if ($file===null) return;
        $handle=@fopen($file,'c+');
        if (!$handle) return;
        try {
            if (!flock($handle,LOCK_EX|LOCK_NB)) return;
            $previous=json_decode(stream_get_contents($handle,2048)?:'',true);
            if (!is_array($previous)) $previous=[];
            $serial=(int)$screen['serial_no'];
            if ((int)($previous['serial']??0)>$serial) return;
            $applied=self::applied($screen,$key,$milliseconds);
            if ($applied && $applied['issued_ms']<=($previous['issued_ms']??0)) $applied=[];
            $failure=$_SERVER['HTTP_X_WAPM_BOARD_FAILURE']??'';
            $error=in_array($failure,['403','429','503','http','timeout','network'],true)
                && $now-($previous['error_at']??0)>=15 ? ['error'=>$failure,'error_at'=>$now] : [];
            if (!$applied && !$error && ($previous['serial']??0)===$serial
                && ($previous['version']??'')===$version && $now-($previous['at']??0)<15) return;
            $value=Fids::json($applied+$error+['at'=>$now,'serial'=>$serial,'version'=>$version,'milliseconds'=>$duration]+$previous);
            rewind($handle);
            if (fwrite($handle,$value)===strlen($value)) ftruncate($handle,strlen($value));
        } finally {
            fclose($handle);
        }
    }

    public static function read(int $device): array {
        $file=self::path($device.'.json');
        if ($file===null || !is_file($file)) return [];
        $sample=json_decode(@file_get_contents($file,false,null,0,2048)?:'',true);
        return is_array($sample)?$sample:[];
    }
}
