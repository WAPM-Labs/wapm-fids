<?php
declare(strict_types=1);
use Wapm\{Auth,Database,Fids,FidsDisplay,FidsPanel,View,I18n};

ini_set('display_errors','0');
$isDevice=false;
$started=hrtime(true);
$stage='FIDS-BOOT';
$phase='bootstrap';
header_remove('X-Powered-By');
header('Cache-Control: private, no-store, max-age=0');
header('Vary: Cookie');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; img-src 'self' data: blob:");
$base=dirname(__DIR__);
try {
    foreach(['Database','I18n','Community','Fids','FidsDisplay','FidsPanel'] as $name) require_once $base.'/app/'.$name.'.php';
    $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
    $method=$_SERVER['REQUEST_METHOD'];
    if(!is_string($path)||!in_array($method,['GET','POST'],true))Fids::deny();
    $isDevice=in_array($path,['/pair','/display','/feed','/board.css','/board.js'],true)&&!isset($_GET['preview']);
    date_default_timezone_set('UTC');
    I18n::initialize(null);
    if($method==='POST' && empty($_POST) && empty($_FILES) && PHP_VERSION_ID>=80200){
        $limit=ini_parse_quantity((string)ini_get('post_max_size'));
        if($limit>0 && (int)($_SERVER['CONTENT_LENGTH']??0)>$limit){
            View::error(Wapm\ui('Upload too large. Reduce the file size.','上传内容过大，请缩小文件后重试。','Caricamento troppo grande. Riduci il file.'),413);
        }
    }
    if(!is_file($base.'/config/config.php')){
        if($path==='/'){header('Location: /setup',true,303);exit;}
        if($path!=='/setup')Fids::deny();
        if(I18n::normalize($_GET['lang']??null))I18n::set($_GET['lang']);
        require_once $base.'/app/Install.php';
        Wapm\Install::run($base,$method);
    }
    $config=require $base.'/config/config.php';
    if(strlen($config['security']['challenge_key']??'')<64)throw new RuntimeException();
    $phase='database';
    $biz=Database::connect($config);
    I18n::initialize(null);
    if(!$isDevice){
        $auth=new Auth($biz,$config['development']??false);
        if($path==='/setup'){require_once $base.'/app/Setup.php'; Wapm\Setup::run($biz,$auth,$method);}
        if($method==='GET' && isset($_GET['lang']) && I18n::normalize($_GET['lang'])) $_SESSION['lang']=I18n::normalize($_GET['lang']);
        if(isset($_SESSION['lang']))I18n::set($_SESSION['lang']);
        if($path==="/register" && !Database::one($biz,"SELECT id FROM ce_users WHERE role='fids_admin' AND active=1 LIMIT 1")) Fids::deny();
        $mode=Database::one($biz,'SELECT registration FROM ce_policy WHERE id=1')['registration']??'disabled';
        $auth->route($path,$method,$mode);
        $user=$auth->user();
        if(!$user){
            if($method!=='GET'||isset($_GET['preview']))Fids::deny();
            header('Location: /login',true,303);exit;
        }
        $auth->csrf();
        $role=$user['role'];
        if(in_array($path,['/profile','/system'],true)||($role==='fids_admin'&&$path==='/'&&$method==='GET')){
            require_once $base.'/app/Console.php';
            Wapm\Console::route($biz,$auth,$user,$method,$path);
        }
        if($path==='/users'){
            require_once $base.'/app/Users.php';
            Wapm\Users::page($biz,$auth,$user,$method,$mode);
        }
    }
    if($path==='/pair' && $isDevice)FidsDisplay::pair($biz,$config,$method);
    if(!$isDevice)$ops=new Fids($biz,(int)$user['id'],$role,is_array($config['fids_checkin']??null)?$config['fids_checkin']:[]);
    $phase='route-dispatch';
    if(in_array($path,['/display','/board.js','/board.css','/feed'],true)){
        $phase='screen-preview-or-display';
        if($method!=='GET')Fids::deny();
        if($isDevice)$screen=FidsDisplay::device($biz,$config,$path==='/feed' && !isset($_GET['poster']));
        else{
            $screen=$ops->row('screens',Fids::num($_GET['preview']??0));
            if(!$screen['enabled'])Fids::deny();
            $screen['serial_no']=$ops->settings['serial_no'];
        }
        if ($path==='/feed') {
            FidsDisplay::feed($biz,$screen,$config,$started);
        }
        if($path==='/display')FidsDisplay::page('/feed'.($isDevice?'':'?preview='.$screen['id']));
        header('Content-Type: '.($path==='/board.css'?'text/css':'application/javascript').'; charset=utf-8');
        readfile($base.'/app/fids'.$path);exit;
    }
    if($isDevice)Fids::deny();
    if(in_array($path,['/panel.css','/panel.js'],true)){
        header('Content-Type: '.($path==='/panel.js'?'application/javascript':'text/css'));readfile($base.'/app/fids'.$path);exit;
    }
    $phase='admin-panel';
    (new FidsPanel($ops,$auth,$user,$config))->dispatch($path,$method);
}catch(Throwable $e){
    if(isset($biz)&&$biz->inTransaction()){try{$biz->rollBack();}catch(Throwable $ignored){}}
    $ref=strtoupper(substr(hash('sha256',uniqid('',true)),0,10));
    if($isDevice && !in_array($path,['/pair','/display'],true)){error_log('FIDS '.$stage.' '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());http_response_code(503);exit;}
    if($e instanceof InvalidArgumentException)View::error($e->getMessage(),422);
    if($e instanceof PDOException && $e->getCode()==='23000')View::error(I18n::t('fids.conflict'),409);
    error_log('FIDS '.$ref.' '.$phase.' '.get_class($e).' '.basename($e->getFile()).' '.$e->getLine());
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    header('Retry-After: 30');
    $message=function_exists('Wapm\ui') && class_exists(I18n::class)
        ? Wapm\ui('Service unavailable. Try again in 30 seconds.','服务暂时不可用，请在 30 秒后重试。','Servizio non disponibile. Riprova tra 30 secondi.')
        : 'Service unavailable. Try again in 30 seconds.';
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>WAPM FIDS · 503</title><link rel="stylesheet" href="/assets/app.css"><main class="panel wizard"><h1>WAPM FIDS · 503</h1><p>'.$message.'</p><code>FIDS-'.$ref.'</code></main>';
}
