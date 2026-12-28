<?php
declare(strict_types=1);
namespace Wapm;

final class Updates {
    private const API='https://api.github.com/repos/WAPM-Labs/wapm-fids/releases?per_page=100';
    private const VERSION='/^\d{1,5}\.\d{1,5}\.\d{1,5}(?:-(?:alpha|beta|rc)\.\d{1,5})?$/D';

    // Compact cache in ce_policy.latest (64 chars). Ignore legacy results on upgrade.
    public static function read(?string $value):array {
        [$channel,$build,$state,$version,$date,$flags]=array_pad(explode('|',$value??''),6,'');
        $channel=$channel==='p'?'p':'s';
        if($build!==substr(hash('sha256',Console::VERSION),0,8) ||
            ($state==='ok' && !preg_match(self::VERSION,$version)))return [$channel,'idle','',0,''];
        return [$channel,$state,$version,(int)$date,$flags];
    }

    public static function select(array $rows,bool $preview):array {
        $best='';
        $result=['none'];
        foreach($rows as $row){
            if(!is_array($row) || !is_bool($row['draft']??null) || !is_bool($row['prerelease']??null))return ['invalid'];
            $tag=$row['tag_name']??'';
            if($row['draft'] || !is_string($tag) || !str_starts_with($tag,'v'))continue;
            $v=substr($tag,1);
            if(!preg_match(self::VERSION,$v) || (!$preview && ($row['prerelease'] || str_contains($v,'-'))))continue;
            if($best!=='' && !version_compare($v,$best,'>'))continue;
            $best=$v;
            $flags='';
            $assets=is_array($row['assets']??null)?array_column($row['assets'],'name'):[];
            foreach(self::names($v) as $key=>$name)if(in_array($name,$assets,true))$flags.=$key;
            $date=$row['published_at']??null;
            $result=['ok',$v,is_string($date)?(int)strtotime($date):0,$flags];
        }
        return $result;
    }

    private static function names(string $v):array {
        $prefix='WAPM-FIDS-CE-v'.$v;
        return ['u'=>$prefix.'-from-v'.Console::VERSION.'-Upgrade.zip','i'=>$prefix.'-Shared.zip','c'=>'SHA256SUMS.txt'];
    }

    private static function fetch(bool $preview):array {
        $context=stream_context_create(['http'=>['timeout'=>4,'follow_location'=>0,
            'header'=>"User-Agent: WAPM-FIDS-CE\r\nAccept: application/vnd.github+json\r\n"]]);
        $raw=@file_get_contents(self::API,false,$context,0,2097152);
        $headers=function_exists('http_get_last_response_headers')?http_get_last_response_headers():($http_response_header??[]);
        $code=(int)(explode(' ',$headers[0]??'')[1]??0);
        if($code===404 || $code===401)return ['private'];
        if($code===429 || $code===403)return ['limit'];
        if($code!==200 || $raw===false)return ['network'];
        $rows=json_decode($raw,true);
        if(!is_array($rows) || !array_is_list($rows) || !str_starts_with(ltrim($raw),'['))return ['invalid'];
        return self::select($rows,$preview);
    }

    public static function check(\PDO $db,string $channel):void {
        $data=self::fetch($channel==='p');
        $cache=implode('|',[$channel,substr(hash('sha256',Console::VERSION),0,8),...$data]);
        Database::run($db,'UPDATE ce_policy SET checked_at=UTC_TIMESTAMP(),latest=? WHERE id=1',[$cache]);
    }

    public static function panel(array $policy,string $start):string {
        [$ch,$state,$v,$time,$flags]=self::read($policy['latest']);
        $current=Console::VERSION;
        $newer=$state==='ok' && version_compare($v,$current,'>');
        $status=match($state){
            'private'=>ui('Repository private or unavailable','仓库为私有或无法访问','Repository privato o non disponibile'),
            'limit'=>ui('Access restricted. Try later.','访问受限，请稍后重试','Accesso limitato. Riprova più tardi.'),
            'network'=>ui('Cannot reach GitHub','无法连接 GitHub','GitHub non raggiungibile'),
            'none'=>ui('No matching release','没有符合渠道的版本','Nessuna versione per il canale'),
            'invalid'=>ui('Unrecognized response','无法解析版本信息','Risposta non valida'),
            'ok'=>$newer?ui('Update available','有可用更新','Aggiornamento disponibile'):
                ($v===$current?ui('Up to date','已是最新版','Versione aggiornata'):ui('Installed version is newer','当前版本高于渠道版本','Versione installata più recente')),
            default=>ui('Not checked yet','尚未检查','Non ancora verificato')
        };
        $type=str_contains($current,'-')?ui('Pre-release','预发布版','Anteprima'):ui('Stable','稳定版','Stabile');
        $url=Console::RELEASES;
        $h='<section class="panel ce-updates"><span class="eyebrow">WAPM FIDS · Community Edition</span><h2>v'.$current.' <small>'.$type.'</small></h2>';
        $h.='<div class="ce-result"><strong>'.$status.'</strong>';
        if($state==='ok'){
            $h.='<p>'.ui('Channel version','渠道版本','Versione del canale').' · v'.$v.($time?' · '.gmdate('Y-m-d',$time).' UTC':'').'</p>';
            $h.='<a href="'.$url.'/tag/v'.$v.'">'.ui('Release notes','更新日志','Note di rilascio').' ↗</a>';
            if($newer && str_contains($flags,'c')){
                $labels=['u'=>ui('Upgrade ZIP','增量升级包','Aggiornamento ZIP'),'i'=>ui('Fresh install only','仅全新安装','Solo nuova installazione'),'c'=>'SHA256'];
                foreach(self::names($v) as $key=>$name)if(str_contains($flags,$key))
                    $h.=' · <a href="'.$url.'/download/v'.$v.'/'.$name.'">'.$labels[$key].'</a>';
            }
            if($newer && !(str_contains($flags,'u') && str_contains($flags,'c')))
                $h.='<p>'.ui('No verified upgrade path. Do not overwrite this site.','暂无匹配的升级包或校验文件，请勿覆盖本站。','Pacchetto o checksum mancante. Non sovrascrivere il sito.').'</p>';
        }
        if($state!=='idle')$h.='<small>'.ui('Last check','上次检查','Ultimo controllo').' · '.View::e($policy['checked_at']).' UTC</small>';
        $h.='</div>'.$start.'<label>'.ui('Update channel','更新渠道','Canale aggiornamenti').'<select name="channel"><option value="s">'.ui('Stable only','仅稳定版','Solo stabili').'</option><option value="p" '.($ch==='p'?'selected':'').'>'.ui('Include pre-releases','包含预发布版','Includi anteprime').'</option></select></label>';
        $h.='<label><input type="checkbox" name="auto" '.($policy['auto_check']?'checked':'').'> '.ui('Check daily on dashboard visit','打开后台时每日检查一次','Controllo giornaliero dalla home').'</label>';
        return $h.'<div><button name="action" value="check">'.ui('Save and check','保存并检查','Salva e verifica').'</button> <a href="'.$url.'">GitHub Releases ↗</a></div></form></section>';
    }
}
