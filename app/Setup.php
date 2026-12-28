<?php
declare(strict_types=1);
namespace Wapm;
final class Setup {
    public static function run(\PDO $db,Auth $auth,string $method):never {
        $key=getenv('SETUP_TOKEN')?:'';
        if(is_file(__DIR__.'/../config/setup.php'))$key=require __DIR__.'/../config/setup.php';
        if(!is_string($key)||strlen($key)<32||Database::one($db,'SELECT id FROM ce_users LIMIT 1'))Fids::deny();
        if($method==='GET'){
            View::page('Setup','<section class="panel login"><h1>Create administrator</h1><form method="post"><input type="hidden" name="_csrf" value="'.$auth->csrf().'"><label>Setup token<input required type="password" name="token"></label><label>Username<input name="username" required pattern="[A-Za-z0-9._]{3,48}"></label><label>Password · 12–72 bytes<input type="password" autocomplete="new-password" name="password" required minlength="12"></label><button>Create administrator</button></form></section>');exit;
        }
        $auth->verifyCsrf();
        if(!is_string($_POST['token']??null)||!hash_equals($key,$_POST['token']))Fids::deny();
        $name=$_POST['username']??null;$p=$_POST['password']??null;
        if(!is_string($name)||!preg_match('/^[A-Za-z0-9._]{3,48}$/D',$name)||!is_string($p)||strlen($p)<12||strlen($p)>72||str_contains($p,chr(0)))View::error('Invalid username or password.',422);
        Database::run($db,"INSERT INTO ce_users(id,username,password_hash,role,active) VALUES(1,?,?,'fids_admin',1)",[$name,password_hash($p,PASSWORD_DEFAULT)]);
        header('Location: /login',true,303);exit;
    }
}
