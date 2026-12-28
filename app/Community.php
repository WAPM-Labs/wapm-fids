<?php
declare(strict_types=1);
namespace Wapm;
use PDO;
function ui(string $en,string $zh,string $it):string {
    return match(I18n::language()){'zh'=>$zh,'it'=>$it,default=>$en};
}

final class Auth {
    public const ROLES=['fids_admin','fids_gate','fids_flight','fids_viewer'];
    public function __construct(private PDO $db,bool $local) {
        ini_set('session.use_strict_mode','1');
        ini_set('session.use_only_cookies','1');
        session_name($local?'ce_local':'__Host-fidsce');
        session_set_cookie_params(['path'=>'/','secure'=>!$local,'httponly'=>true,'samesite'=>'Lax']);
        if(!session_start())throw new \RuntimeException();
        if(time()-($_SESSION['last']??time())>1800) $_SESSION=[];
        $_SESSION['last']=time();
    }
    public function csrf():string {return $_SESSION['csrf']??=bin2hex(random_bytes(32));}
    public function verifyCsrf():void {
        if(!is_string($_POST['_csrf']??null)||!hash_equals($this->csrf(),$_POST['_csrf'])) Fids::deny();
    }
    public function user():?array {
        if(empty($_SESSION['uid']))return null;
        $u=Database::one($this->db,'SELECT id,username,role,session_version,locale,display_name FROM ce_users WHERE id=? AND active=1',[$_SESSION['uid']]);
        if(!$u||$u['session_version']!=($_SESSION['version']??0)||!in_array($u['role'],self::ROLES,true)){$_SESSION=[];return null;}
        return $u;
    }
    private function limit():void {
        $key=hash('sha256',$_SERVER['REMOTE_ADDR']??'');
        Database::run($this->db,'DELETE FROM ce_limits WHERE expires_at<=UTC_TIMESTAMP() LIMIT 30');
        Database::run($this->db,'INSERT INTO ce_limits VALUES(?,1,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)
            ON DUPLICATE KEY UPDATE attempts=attempts+1',[$key]);
        if(Database::one($this->db,'SELECT attempts FROM ce_limits WHERE bucket=?',[$key])['attempts']>15)View::error('Try again later.',429);
    }
    public function route(string $path,string $method,string $mode):void {
        if($method==='POST')$this->verifyCsrf();
        if($path==='/logout'){
            if($method!=='POST')Fids::deny();
            $_SESSION=[];session_destroy();header('Location: /login',true,303);exit;
        }
        if(!in_array($path,['/login','/register'],true))return;
        $reg=$path==='/register';
        $allowed=in_array($mode,['approval','open'],true);
        if($reg&&!$allowed)Fids::deny();
        $message='';
        if($method==='POST'){
            $this->limit();
            $name=$_POST['username']??null;$password=$_POST['password']??null;
            if(!is_string($name)||!preg_match('/^[a-zA-Z0-9._-]{3,48}$/D',$name)||!is_string($password)||strlen($password)<12||strlen($password)>72||str_contains($password,chr(0)))View::error('Username: 3–48 ASCII letters, digits, dot, dash or underscore. Password: 12–72 bytes.',422);
            if($reg){
                try{Database::run($this->db,'INSERT INTO ce_users(username,password_hash,active,pending) VALUES(?,?,?,?)',[$name,password_hash($password,PASSWORD_DEFAULT),(int)($mode==='open'),(int)($mode==='approval')]);}
                catch(\PDOException $e){if($e->getCode()!=='23000')throw $e;}
                $message=ui('Request processed. Sign in once your account is active.','申请已处理，账号启用后即可登录。','Richiesta elaborata. Accedi dopo l’attivazione.');
            }else{
                $u=Database::one($this->db,'SELECT * FROM ce_users WHERE username=?',[$name]);
                if($u&&password_verify($password,$u['password_hash'])&&$u['active']){
                    session_regenerate_id(true);$_SESSION=['lang'=>$u['locale']?:I18n::language(),'version'=>$u['session_version'],'uid'=>$u['id'],'last'=>time()];
                    header('Location: /',true,303);exit;
                }
                $message=ui('Sign-in failed.','登录失败，请检查账号、密码和审批状态。','Accesso non riuscito.');
            }
        }
        $title=$reg?ui('Register','注册','Registrati'):ui('Sign in','登录','Accedi');
        $link=$reg?'<a href="/login">'.ui('Sign in','登录','Accedi').'</a>':($allowed?'<a href="/register">'.ui('Register','注册','Registrati').'</a>':'');
        View::page($title,'<section class="login panel"><h1>'.$title.'</h1><p>'.$message.'</p><form method="post"><input type="hidden" name="_csrf" value="'.$this->csrf().'"><label>'.ui('Username','用户名','Nome utente').'<input name="username" required autocomplete="username"></label><label>'.ui('Password','密码','Password').'<input type="password" required name="password" autocomplete="'.($reg?'new':'current').'-password"></label><button>'.$title.'</button></form>'.$link.'</section>');
        exit;
    }
}
final class View {
    public static function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function error(string $message,int $status):never {
        http_response_code($status);self::page('FIDS','<p>'.self::e($message).'</p>');exit;
    }
    public static function page(string $title,string $body,?array $user=null,array $config=[],string $app='fids'):void{
        $logout=$user?'<form action="/logout" method="post"><input type="hidden" name="_csrf" value="'.self::e($_SESSION['csrf']).'"><button>'.ui('Sign out','退出登录','Esci').'</button></form>':'';
        $users=($user['role']??'')==='fids_admin'?'<a href="/users">'.ui('Accounts','账户管理','Account').'</a>':'';
        if($user)$users.='<a href="/profile" title="'.View::e($user['display_name']?:$user['username']).'">'.ui('Profile','个人资料','Profilo').'</a>';
        if(($user['role']??'')==='fids_admin')$users.='<a href="/system">'.ui('System','系统','Sistema').'</a>';
        $where=explode('?',$_SERVER['REQUEST_URI']??'/')[0];
        if(!in_array($where,['/setup','/users','/register','/login','/system','/profile'],true))$where='/';
        echo '<!doctype html><html lang="'.I18n::htmlLanguage().'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.self::e($title).' · WAPM FIDS</title><link rel="stylesheet" href="/assets/app.css?v=rc4-updates"><body><header class="ce"><a href="/">WAPM<b>.</b> FIDS <small>Community Edition</small></a>'. $users .'<nav><a href="'.$where.'?lang=en">EN</a> · <a href="'.$where.'?lang=zh">中文</a> · <a href="'.$where.'?lang=it">IT</a></nav>'.$logout.'</header><main>'.$body.'</main></body></html>';
    }
}
