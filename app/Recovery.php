<?php
declare(strict_types=1);
namespace Wapm;
use PDO;

final class Recovery {
    private const TABLES=['resources','flights','screens','notices'];
    private const LIMIT=6291456;
    private const MAGIC="WAPM-CE-2.1\n";
    private const SLOTS=['manual','previous','imported'];

    private static function key():string {
        $cfg=require __DIR__.'/../config/config.php';
        return hash_hmac('sha256','CE snapshot v1',$cfg['security']['challenge_key'],true);
    }
    private static function check(bool $ok):void {
        if(!$ok)throw new \InvalidArgumentException(ui('Check the file, size, screen assignments and current version. Refresh and retry.',
            '请检查备份文件、大小、设备绑定和版本，刷新系统页后重试。','Verifica file, dimensione, schermi e versione. Aggiorna la pagina.'));
    }
    private static function ready(PDO $db):bool {
        return (bool)Database::one($db,"SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='ce_snapshots' AND engine='InnoDB'");
    }
    private static function capture(PDO $db,array $settings):string {
        $data=['time'=>gmdate('Y-m-d H:i:s'),'airport'=>$settings['airport'],'minutes'=>$settings['change_minutes'],'images'=>[]];
        $size=0;
        foreach(self::TABLES as $table){
            $data[$table]=[];
            $stats=Database::one($db,"SELECT COUNT(*) n,COALESCE(SUM(OCTET_LENGTH(payload)),0) bytes FROM fd_$table");
            self::check($size+(int)$stats['bytes']+256*(int)$stats['n']<=self::LIMIT);
            $query=$db->query("SELECT * FROM fd_$table ORDER BY id");
            while($row=$query->fetch()){
                $size+=strlen($row['payload'])+256;
                self::check($size<=self::LIMIT);
                $data[$table][]=$row;
                if($table==='notices'){
                    $hash=json_decode($row['payload'],true,64,JSON_THROW_ON_ERROR)['poster']??'';
                    if($hash && !isset($data['images'][$hash])){
                        $img=FidsMedia::loadPoster($hash);
                        self::check(is_string($img));
                        $data['images'][$hash]=base64_encode($img);
                        $size+=strlen($data['images'][$hash]);
                        self::check($size<=self::LIMIT);
                    }
                }
            }
        }
        $json=Fids::json($data);
        self::check(strlen($json)+64<=self::LIMIT);
        $nonce=random_bytes(12);
        $cipher=openssl_encrypt($json,'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,$nonce,$tag,self::MAGIC);
        self::check(is_string($cipher));
        return self::MAGIC.$nonce.$tag.$cipher;
    }
    private static function decode(string $bytes):array {
        $i=strlen(self::MAGIC);
        self::check(strlen($bytes)>$i+28 && strlen($bytes)<=self::LIMIT && str_starts_with($bytes,self::MAGIC));
        $plain=openssl_decrypt(substr($bytes,$i+28),'aes-256-gcm',self::key(),OPENSSL_RAW_DATA,substr($bytes,$i,12),substr($bytes,$i+12,16),self::MAGIC);
        self::check(is_string($plain));
        return json_decode($plain,true,64,JSON_THROW_ON_ERROR);
    }
    private static function save(PDO $db,string $slot,string $bytes):void {
        $data=self::decode($bytes);
        $counts=array_map(fn($t)=>count($data[$t]),self::TABLES);
        Database::run($db,'REPLACE INTO ce_snapshots(slot,stamp,summary,digest,content) VALUES(?,?,?,?,?)',
           [$slot,$data['time'],Fids::json([$data['airport'],...$counts]),hash('sha256',$bytes),$bytes]);
    }
    private static function restore(PDO $db,array $data,array $settings,int $actor):void {
        $screens=array_column($data['screens'],null,'id');
        foreach(Database::all($db,'SELECT screen_id FROM fd_devices WHERE archived=0 AND revoked=0 AND screen_id IS NOT NULL FOR UPDATE') as $device){
            $target=$screens[$device['screen_id']]??null;
            self::check($target!==null && empty(json_decode($target['payload'],true)['archived']));
        }
        $gates=[];
        foreach($data['resources'] as $r)if($r['kind']==='gate')$gates[]=$r['code'];
        foreach(Database::all($db,'SELECT gate FROM fd_scopes FOR UPDATE') as $scope)self::check(in_array($scope['gate'],$gates,true));
        self::save($db,'previous',self::capture($db,$settings));
        foreach($data['images'] as $hash=>$image){
            $raw=base64_decode($image,true);
            self::check(is_string($raw)&&hash('sha256',$raw)===$hash);
            FidsMedia::savePoster($raw);
        }
        foreach(self::TABLES as $t){
            $cols=array_column(Database::all($db,"SHOW COLUMNS FROM fd_$t"),'Field');
            $fields="`".implode("`,`",$cols)."`";
            $marks=implode(',',array_fill(0,count($cols),'?'));
            $insert=$db->prepare("INSERT INTO fd_$t ($fields) VALUES ($marks)");
            $db->exec("DELETE FROM fd_$t");
            foreach($data[$t] as $row){
                self::check(array_keys($row)===$cols);
                $insert->execute(array_values($row));
            }
        }
        Database::run($db,'UPDATE fd_settings SET airport=?,change_minutes=?,serial_no=serial_no+1 WHERE id=1',[$data['airport'],$data['minutes']]);
        Database::run($db,"INSERT INTO fd_audit(actor,happened,action,subject,after_json) VALUES(?,UTC_TIMESTAMP(),'snapshot_restore',1,?)",[$actor,Fids::json(['utc'=>$data['time']])]);
    }
    public static function action(PDO $db,array $u):never {
        $op=Fids::text($_POST,'op',20,true);
        if($op==='enable'){
            self::check((int)Database::one($db,'SELECT revision FROM fd_settings WHERE id=1')['revision']===2);
            $db->exec("CREATE TABLE IF NOT EXISTS ce_snapshots (
                slot VARCHAR(16) PRIMARY KEY,stamp DATETIME NOT NULL,summary TEXT NOT NULL,
                digest CHAR(64) NOT NULL,content MEDIUMBLOB NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }else{
            self::check(self::ready($db));
            if($op==='restore'){
                $key=hash('sha256','restore:'.$u['id']);
                Database::run($db,'DELETE FROM ce_limits WHERE bucket=? AND expires_at<=UTC_TIMESTAMP()',[$key]);
                Database::run($db,'INSERT INTO ce_limits VALUES(?,1,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)
                    ON DUPLICATE KEY UPDATE attempts=LEAST(attempts+1,10)',[$key]);
                if(Database::one($db,'SELECT attempts FROM ce_limits WHERE bucket=?',[$key])['attempts']>8)
                    View::error(ui('Retry in five minutes.','请在五分钟后重试。','Riprova tra cinque minuti.'),429);
                self::check((int)Database::one($db,"SELECT COUNT(*) n FROM information_schema.tables
                    WHERE table_schema=DATABASE() AND engine='InnoDB' AND table_name IN
                    ('fd_settings','fd_resources','fd_flights','fd_screens','fd_notices','fd_audit','ce_snapshots')")['n']===7);
            }
            $db->beginTransaction();
            $settings=Database::one($db,'SELECT * FROM fd_settings WHERE id=1 FOR UPDATE');
            self::check((int)$settings['revision']===2);
            if($op==='create'){
                self::save($db,'manual',self::capture($db,$settings));
            }elseif($op==='upload'){
                $f=$_FILES['snapshot']??[];
                self::check(($f['error']??1)===UPLOAD_ERR_OK && $f['size']<=self::LIMIT && is_uploaded_file($f['tmp_name']));
                self::save($db,'imported',(string)file_get_contents($f['tmp_name']));
            }else{
                $slot=Fids::text($_POST,'slot',16,true);
                self::check(in_array($slot,self::SLOTS,true));
                $r=Database::one($db,'SELECT digest,content FROM ce_snapshots WHERE slot=? FOR UPDATE',[$slot]);
                self::check($r && hash_equals($r['digest'],Fids::text($_POST,'digest',64,true)));
                if($op==='download'){
                    $db->commit();
                    header('Content-Type: application/octet-stream');
                    header('Content-Disposition: attachment; filename="FIDS-'.$slot.'-'.substr($r['digest'],0,12).'.wfb"');
                    echo $r['content'];exit;
                }
                self::check($op==='restore' && ($_POST['confirm']??'')==='yes' && (string)$settings['serial_no']===($_POST['serial']??''));
                $account=Database::one($db,"SELECT password_hash FROM ce_users WHERE id=? AND active=1 AND role='fids_admin' FOR UPDATE",[$u['id']]);
                self::check($account && is_string($_POST['password']??null) && password_verify($_POST['password'],$account['password_hash']));
                self::restore($db,self::decode($r['content']),$settings,(int)$u['id']);
            }
            $db->commit();
        }
        $_SESSION['snapshot_done']=$op;
        header('Location: /system#recovery',true,303);exit;
    }

    private static function icon(string $name):string {
        $path=match($name){
            'download'=>'M12 3v12m-5-5 5 5 5-5M4 15v5h16v-5',
            'plus'=>'M12 5v14M5 12h14',
            'manual'=>'M5 3h11l4 4v14H4V3h1M8 3v7h8V3M8 21v-7h8v7',
            'previous'=>'M3 4v6h6M3 10a9 9 0 1 1 1 7M12 7v6l4 2',
            'imported'=>'M12 16V4m-5 5 5-5 5 5M4 15v5h16v-5'
        };
        return '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="'.$path.'"/></svg>';
    }

    public static function panel(PDO $db,string $form):string {
        $html='<section class="panel" id="recovery"><div class="bk-top"><h2>'.ui('Operational backups','业务数据备份','Backup operativi').'</h2>';
        if(!function_exists('openssl_encrypt')||!function_exists('openssl_decrypt')||!in_array('aes-256-gcm',openssl_get_cipher_methods(),true))
            return $html.'</div>OpenSSL AES-256-GCM · '.ui('Unavailable','不可用','Non disponibile').'</section>';
        $form.='<input type="hidden" name="action" value="snapshot">';
        if(!self::ready($db))return $html.'</div><p>'.ui('Enable backups by adding one table. Existing tables stay unchanged.',
            '启用后新增一张备份表，保留原有表结构。','Abilita i backup aggiungendo una tabella. Le altre restano invariate.').'</p>'.$form.'<button name="op" value="enable">'.ui('Enable backups','启用备份','Abilita backup').'</button></form></section>';
        $labels=['manual'=>ui('Manual backup','手动备份','Backup manuale'),'previous'=>ui('Before last restore','恢复前副本','Prima del ripristino'),'imported'=>ui('Uploaded file','已上传的备份','File caricato')];
        $html.=$form.'<button name="op" value="create">'.self::icon('plus').ui('Create backup','创建手动备份','Crea backup').'</button></form></div>';
        $html.='<p class="bk-note">'.ui('Includes resources, flights, screens, notices and images. Accounts, device bindings and logs stay unchanged.',
            '备份包含资源、航班、显示屏、通知及关联图片。恢复时保留当前账号、设备绑定和日志。',
            'Include risorse, voli, schermi, avvisi e immagini. Account, associazioni e registri restano invariati.').'</p>';
        $messages=['enable'=>ui('Backups enabled','已启用备份','Backup abilitati'),'create'=>ui('Manual backup created','手动备份已创建','Backup creato'),'upload'=>ui('File verified. No data restored.','已校验并暂存文件，当前数据未变动。','File verificato. Nessun dato ripristinato.'),'restore'=>ui('Restore complete','业务数据已恢复','Ripristino completato')];
        $done=$_SESSION['snapshot_done']??'';
        unset($_SESSION['snapshot_done']);
        if(is_string($done)&&isset($messages[$done]))$html.='<p role="status">✓ '.$messages[$done].'</p>';
        $html.=str_replace('<form ','<form class="bk-upload" enctype="multipart/form-data" ',$form).'<label for="bk-file">'.ui('Import backup','导入备份','Importa backup').'<small>.wfb · ≤ 6 MiB</small></label><input id="bk-file" type="file" name="snapshot" required accept=".wfb"><button class="bk-secondary" name="op" value="upload">'.ui('Verify and stage','校验并暂存','Verifica e prepara').'</button></form>';
        $serial=(int)Database::one($db,'SELECT serial_no FROM fd_settings WHERE id=1')['serial_no'];
        $rows=Database::all($db,'SELECT slot,stamp,summary,digest FROM ce_snapshots');
        $html.='<div class="bk-grid">';
        foreach($labels as $slot=>$title){
            $r=array_column($rows,null,'slot')[$slot]??null;
            if(!$r)continue;
            $values=json_decode($r['summary'],true);
            $html.='<article class="bk-card bk-'.$slot.'"><div class="bk-head"><span>'.self::icon($slot).'</span><h3>'.$title.'</h3><b>'.View::e($values[0]?:'—').'</b></div><time>'.View::e($r['stamp']).' UTC</time><dl>';
            foreach([ui('Resources','资源','Risorse'),ui('Flights','航班','Voli'),ui('Screens','显示屏','Schermi'),ui('Notices','通知','Avvisi')] as $i=>$label)
                $html.='<div><dt>'.$label.'</dt><dd>'.(int)$values[$i+1].'</dd></div>';
            $html.='</dl>';
            $start=$form.'<input type="hidden" name="slot" value="'.$slot.'"><input type="hidden" name="digest" value="'.View::e($r['digest']).'">';
            $html.=$start.'<button class="bk-secondary" name="op" value="download">'.self::icon('download').ui('Download','下载备份','Scarica').'</button></form>';
            $html.='<details><summary>'.ui('Restore options','恢复选项','Opzioni di ripristino').'</summary>'.$start.'<input type="hidden" name="serial" value="'.$serial.'"><label class="bk-check"><input type="checkbox" name="confirm" required value="yes">'.ui('Replace current data and overwrite the previous rollback copy.','确认替换当前业务数据，并覆盖上一次恢复前的副本。','Sostituisci i dati operativi e sovrascrivi la copia di ripristino precedente.').'</label><label>'.ui('Current password','当前管理员密码','Password attuale').'<input type="password" name="password" autocomplete="current-password" required></label><button name="op" value="restore">'.ui('Confirm restore','确认恢复','Conferma ripristino').'</button></form></details></article>';
        }
        return $html.'</div><p class="bk-foot">'.ui('One copy per type. Each new copy replaces the previous one. Keep the original config.php separately.',
            '每类只保留最新一份。创建或导入前，请先下载需要保留的旧备份。请另行妥善保管原 config.php。',
            'Una copia per tipo. Scarica le copie da conservare prima di sostituirle. Conserva separatamente il config.php originale.').'</p></section>';
    }
}
