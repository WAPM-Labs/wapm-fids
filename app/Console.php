<?php
declare(strict_types=1);
namespace Wapm;
use PDO;

final class Console {
    const VERSION='0.9.0';
    const RELEASES='https://github.com/WAPM-Labs/wapm-fids/releases';
    public static function route(PDO $db,Auth $auth,array $u,string $method,string $path):void {
        $start='<form method="post"><input type="hidden" name="_csrf" value="'.$auth->csrf().'">';
        $save=ui('Save','保存','Salva');
        if($path==='/profile'){
            $title=ui('My profile','个人资料','Il mio profilo');
            if($method==='POST'){
                $auth->verifyCsrf();
                $name=Fids::text($_POST,'display_name',80);
                $locale=I18n::normalize($_POST['locale']??null);
                if(!$locale)Fids::deny();
                $p=$_POST['password']??'';
                if($p!==''){
                    $old=Database::one($db,'SELECT password_hash FROM ce_users WHERE id=?',[$u['id']]);
                    if(!is_string($p)||strlen($p)<12||strlen($p)>72||str_contains($p,chr(0))||$p!==($_POST['confirm']??null)||!is_string($_POST['current']??null)||!password_verify($_POST['current'],$old['password_hash']))View::error(ui('Check current password and confirmation','请核对原密码和两次新密码','Verifica password e conferma'),422);
                    if(!Database::run($db,'UPDATE ce_users SET password_hash=?,display_name=?,locale=?,session_version=session_version+1 WHERE id=? AND session_version=?',[password_hash($p,PASSWORD_DEFAULT),$name,$locale,$u['id'],$u['session_version']]))Fids::deny();
                    $_SESSION=[];session_destroy();header('Location: /login',true,303);exit;
                }
                Database::run($db,'UPDATE ce_users SET display_name=?,locale=? WHERE id=?',[$name,$locale,$u['id']]);
                $_SESSION['lang']=$locale;
                header('Location: /profile',true,303);exit;
            }
            $h='<section class="panel wizard"><h1>'.$title.'</h1><p>'.View::e($u['username']).' · '.I18n::e('fids.role.'.$u['role']).'</p>'.$start.'<label>'.ui('Display name','显示名称','Nome visualizzato').'<input name="display_name" maxlength="80" value="'.View::e($u['display_name']).'"></label><label>'.ui('Language','语言','Lingua').' <select name="locale">';
            foreach(I18n::LANGUAGES as $k=>$label)$h.='<option value="'.$k.'"'.($k===I18n::language()?' selected':'').'>'.$label.'</option>';
            $h.='</select></label><h2>'.ui('Change password (optional)','修改密码（可选）','Cambia password (facoltativo)').'</h2>';
            foreach(['current'=>ui('Current password','当前密码','Password attuale'),'password'=>ui('New password','新密码','Nuova password').' · 12–72 bytes','confirm'=>ui('Confirm','确认密码','Conferma')] as $key=>$label)$h.='<label>'.$label.'<input type="password" name="'.$key.'" autocomplete="'.($key==='current'?'current':'new').'-password"></label>';
            View::page($title,$h.'<button>'.$save.'</button></form></section>',$u);exit;
        }
        if($u['role']!=='fids_admin')Fids::deny();
        require_once __DIR__.'/Overview.php';
        require_once __DIR__.'/Recovery.php';
        $policy=Database::one($db,'SELECT * FROM ce_policy WHERE id=1');
        require_once __DIR__.'/Updates.php';
        [$channel,$state]=Updates::read($policy['latest']);
        $elapsed=$state==='idle'?86400:time()-strtotime($policy['checked_at']??'1970-01-01');
        if($path==='/'){
            if($policy['auto_check']&&$elapsed>=86400)Updates::check($db,$channel);
            return;
        }
        if($method==='POST'){
            $auth->verifyCsrf();
            switch($_POST['action']??''){
                case 'snapshot':Recovery::action($db,$u);
                case 'archive_demo':
                    if(($_POST['confirm']??'')!=='yes')Fids::fail('confirm');
                    $ops=new Fids($db,(int)$u['id'],$u['role']);
                    $ops->change('batch',[
                        'op'=>'archive','workspace'=>'*','finished_demo_only'=>true,'confirm'=>1,
                        'serial'=>$_POST['serial']??0,'selected'=>$_POST['selected']??[]
                    ]);
                    header('Location: /system#demo-archive',true,303);exit;
                case 'flight_report':Overview::report($db,is_string($_POST['scope']??null)?$_POST['scope']:'');
                case 'demo':
                    (new Fids($db,(int)$u['id'],$u['role']))->demo();
                    header('Location: /screens',true,303);exit;
                case 'check':
                    $requested=($_POST['channel']??'')==='p'?'p':'s';
                    Database::run($db,'UPDATE ce_policy SET auto_check=? WHERE id=1',[(int)isset($_POST['auto'])]);
                    if($elapsed>=30 || $requested!==$channel)Updates::check($db,$requested);
                    else $_SESSION['ce_recent']=true;
                    break;
                default:Fids::deny();
            }
            header('Location: /system',true,303);exit;
        }
        $title=ui('System','系统','Sistema');
        $h='<h1>'.$title.'</h1>';
        if(!empty($_SESSION['ce_recent'])){
            unset($_SESSION['ce_recent']);
            $h.='<p>'.ui('Saved. Showing the check from the last 30 seconds.','已保存，显示最近 30 秒内的检查结果。','Salvato. Risultato degli ultimi 30 secondi.').'</p>';
        }
        $h.='<div class="ce-grid">'.Updates::panel($policy,$start);
        $h.='<section class="panel"><h2>'.ui('Environment','运行环境','Ambiente').'</h2><p>PHP '.PHP_VERSION.' · SQL '.View::e($db->getAttribute(PDO::ATTR_SERVER_VERSION)).'</p><div class="checks">';
        foreach(['pdo_mysql','dom','mbstring','gd','openssl'] as $x)$h.='<span>'.(extension_loaded($x)?'✓ ':'— ').$x.'</span>';
        require_once __DIR__.'/Diagnostics.php';
        $h.='</div></section>'.Diagnostics::panel($db).'</div>';
        $h.=Overview::render($db,$start).Overview::archive($db,$start);
        $h.=Recovery::panel($db,$start);
        if(!Database::one($db,'SELECT id FROM fd_resources UNION ALL SELECT id FROM fd_flights UNION ALL SELECT id FROM fd_screens UNION ALL SELECT id FROM fd_devices UNION ALL SELECT id FROM fd_notices LIMIT 1')){
            $h.='<section class="panel accounts"><h2>'.ui('Try a sample airport','体验模拟机场','Prova un aeroporto demo').'</h2><p>'.ui('Creates sample resources, two simulated flights and three screens. Use a disposable database.','写入模拟机场、两条模拟航班和三块屏幕。请使用一次性测试库。','Crea risorse, due voli simulati e tre schermi. Usa un database di prova.').'</p>'.$start.'<button name="action" value="demo">'.ui('Load sample data','导入演示数据','Carica demo').'</button></form></section>';
        }
        View::page($title,$h,$u);exit;
    }
}
