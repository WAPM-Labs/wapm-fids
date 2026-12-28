<?php
declare(strict_types=1);
namespace Wapm;

final class Install {
    public static function run(string $root,string $method):never {
        $local=getenv('LOCAL_HTTP')==='1';
        if(!$local && !in_array($_SERVER['HTTPS']??'',['on','1'],true))View::error('HTTPS required for setup.',403);
        session_name($local?'localsetup':'__Host-cesetup');
        session_set_cookie_params(['path'=>'/','secure'=>!$local,'httponly'=>true,'samesite'=>'Strict']);
        ini_set('session.use_strict_mode','1');
        if(!session_start())throw new \RuntimeException();
        $csrf=$_SESSION['token']??=bin2hex(random_bytes(32));
        $dir=$root.'/config/';
        $key=$dir.'install-key.php';
        require_once __DIR__.'/Diagnostics.php';
        $checks=['schema.sql'=>is_readable($root.'/database/schema.sql'),'CSS / JS'=>Diagnostics::assets(),'PHP 8.2+'=>PHP_VERSION_ID>=80200,'PDO MySQL'=>extension_loaded('pdo_mysql'),'mbstring'=>extension_loaded('mbstring'),'DOM'=>extension_loaded('dom'),'config/'=>is_writable($dir),'storage/'=>is_writable($root.'/storage')];
        $ready=!in_array(false,$checks,true);
        $html='<div class="panel wizard"><span class="eyebrow">01 &nbsp; / &nbsp; WAPM FIDS · 0.9.0</span><h1>'.ui('Install FIDS','安装 FIDS','Installa FIDS').'</h1><p>'.ui('New installation only. Use an empty database and simulated data.','仅限全新安装。请使用空数据库和模拟数据。','Solo nuova installazione. Usa un database vuoto e dati simulati.').'</p><div class="checks">';
        foreach($checks as $label=>$ok)$html.='<span>'.($ok?'✓ ':'✗ ').$label.'</span>';
        $html.='</div>'.(extension_loaded('gd')?'':'<p>GD · '.ui('Image processing unavailable','无法处理图片','Elaborazione immagini non disponibile').'</p>');
        if(!$ready){
            http_response_code(503);
            View::page('FIDS',$html.'</div>');exit;
        }
        $html.=Diagnostics::uploads();
        $lock=fopen($dir.'setup.lock','c');
        if(!$lock||!flock($lock,LOCK_EX))throw new \RuntimeException();
        if(is_file($dir.'config.php'))Fids::deny();
        if(!is_file($key)){
            $value=bin2hex(random_bytes(24));
            if(!file_put_contents($key,"<?php exit; // ".$value."\n"))throw new \RuntimeException();
        }
        $secret=trim(explode('//',file_get_contents($key),2)[1]??'');
        if(strlen($secret)!==48)throw new \RuntimeException();
        if($method==='POST'){
            $get=static fn($k)=>is_string($_POST[$k]??null)?$_POST[$k]:'';
            if(!hash_equals($csrf,$get('_csrf'))||!hash_equals($secret,$get('token')))View::error('Invalid setup key or expired form.',403);
            $db=['host'=>$get('host'),'port'=>(int)$get('port'),'name'=>$get('dbname'),'user'=>$get('dbuser'),'password'=>$get('dbpass')];
            $user=$get('username');$pw=$get('password');
            if(!preg_match('/^[a-zA-Z0-9._-]{1,253}$/D',$db['host'])||!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$db['name'])||!$db['user']||$db['port']<1||$db['port']>65535||!preg_match('/^[a-zA-Z0-9._-]{3,48}$/D',$user)||strlen($pw)<12||strlen($pw)>72||str_contains($pw,chr(0))||$pw!==$get('confirm')) View::error('Check database details, username or password confirmation.',422);
            $cfg=['db'=>$db,'development'=>$local,'security'=>['challenge_key'=>bin2hex(random_bytes(32))]];
            try{$pdo=Database::connect($cfg);}catch(\PDOException){View::error('Database connection failed. Check host, port and credentials.',422);}
            if($pdo->query('SHOW TABLES')->fetchColumn()!==false) View::error('Use an empty database. Existing tables were not changed.',409);
            $tmp=$dir.'pending-'.bin2hex(random_bytes(12)).'.php';
            $text="<?php\nreturn ".var_export($cfg,true).";\n";
            if(file_put_contents($tmp,$text)!==strlen($text))throw new \RuntimeException();
            try{
                foreach(explode(';',file_get_contents($root.'/database/schema.sql')) as $sql)if(trim($sql)!=='')$pdo->exec($sql);
                Database::run($pdo,"INSERT INTO ce_users(username,password_hash,role,active) VALUES(?,?,'fids_admin',1)",[$user,password_hash($pw,PASSWORD_DEFAULT)]);
                if(!rename($tmp,$dir.'config.php'))throw new \RuntimeException();
            }finally{if(is_file($tmp))unlink($tmp);}
            unlink($key);session_destroy();header('Location: /login',true,303);exit;
        }
        $html.='<form method="post" autocomplete="off"><input type="hidden" name="_csrf" value="'.$csrf.'"><p>'.ui('Read the code after // in config/install-key.php using your file manager.','在主机文件管理器中查看 config/install-key.php，复制 // 后的安装码。','Leggi il codice dopo // in config/install-key.php dal gestore file.').'</p>';
        foreach(['token'=>'Installation key','host'=>'Database host','port'=>'Port','dbname'=>'Database','dbuser'=>'Database user','dbpass'=>'Database password','username'=>'Admin username','password'=>'Admin password · 12–72 bytes','confirm'=>'Confirm password'] as $name=>$label){
            $zh=['安装码','数据库主机','端口','数据库名称','数据库用户名','数据库密码','管理员用户名','管理员密码 · 12–72 字节','再次输入密码'];
            $it=['Codice di installazione','Host database','Porta','Nome database','Utente database','Password database','Nome amministratore','Password · 12–72 byte','Conferma password'];
            $i=array_search($name,['token','host','port','dbname','dbuser','dbpass','username','password','confirm'],true);
            $label=ui($label,$zh[$i],$it[$i]);
            if($name==='host')$html.='<h2>02 · '.ui('Empty database','全新空数据库','Database vuoto').'</h2>';
            if($name==='username')$html.='<h2>03 · '.ui('Administrator','管理员','Amministratore').'</h2>';
            $html.='<label>'.$label.'<input required name="'.$name.'" '.(in_array($name,['token','password','confirm','dbpass'])?'type="password"':'').($name==='port'?' value="3306"':'').'></label>';
        }
        View::page('Setup',$html.'<button>'.ui('Install and sign in','安装并前往登录','Installa e accedi').'</button></form></div>');exit;
    }
}
