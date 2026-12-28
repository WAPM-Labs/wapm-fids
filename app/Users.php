<?php
declare(strict_types=1);
namespace Wapm;
use PDO;

final class Users {
    public static function page(PDO $db,Auth $auth,array $user,string $method,string $mode):never {
        if($user['role']!=='fids_admin')Fids::deny();
        $modes=['disabled'=>ui('Disabled','关闭注册','Disabilitata'),'approval'=>ui('Require approval','管理员审批','Con approvazione'),'open'=>ui('Open · viewer','开放注册 · 只读','Aperta · lettura')];
        if($method==='POST'){
            $auth->verifyCsrf();
            $task=$_POST['action']??'';
            $role=$_POST['role']??'fids_viewer';
            if(!in_array($role,Auth::ROLES,true))Fids::deny();
            $db->beginTransaction();
            $actor=Database::one($db,'SELECT * FROM ce_users WHERE id=? FOR UPDATE',[$user['id']]);
            if(!$actor||!$actor['active']||$actor['role']!=='fids_admin'||$actor['session_version']!=$_SESSION['version'])Fids::deny();
            $id=0;
            if($task==='policy'){
                $value=$_POST['mode']??'';
                if(!in_array($value,array_keys($modes),true))Fids::deny();
                Database::run($db,'UPDATE ce_policy SET registration=? WHERE id=1',[$value]);
            }elseif($task==='create'){
                $name=$_POST['username']??null;$pw=$_POST['password']??null;
                if(!is_string($name)||!preg_match('/^[A-Za-z0-9._-]{3,48}$/D',$name)||!is_string($pw)||strlen($pw)<12||strlen($pw)>72||str_contains($pw,chr(0)))View::error('Check username and password length.',422);
                Database::run($db,'INSERT INTO ce_users(username,password_hash,role,active) VALUES(?,?,?,1)',[$name,password_hash($pw,PASSWORD_DEFAULT),$role]);
                $id=(int)$db->lastInsertId();
            }else{
                $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
                if(!$id||$id==$user['id'])Fids::deny();
                $target=Database::one($db,'SELECT * FROM ce_users WHERE id=? FOR UPDATE',[$id]);
                if(!$target)Fids::deny();
                if($task==='save'&&!$target['pending']){
                    Database::run($db,'UPDATE ce_users SET role=?,session_version=session_version+1 WHERE id=?',[$role,$id]);
                    if($role!=='fids_gate')Database::run($db,'DELETE FROM fd_scopes WHERE account_id=?',[$id]);
                }elseif(in_array($task,['approve','reject','disable','enable'],true)&&((bool)$target['pending']===in_array($task,['approve','reject'],true))){
                    Database::run($db,'UPDATE ce_users SET pending=0,active=?,session_version=session_version+1 WHERE id=?',[(int)in_array($task,['approve','enable'],true),$id]);
                }else Fids::deny();
            }
            Database::run($db,"INSERT INTO fd_audit(actor,happened,action,subject,before_json,after_json,reason) VALUES(?,UTC_TIMESTAMP(),'account',?,'{}',?,?)",[$user['id'],$id,json_encode(['operation'=>$task,'role'=>$role,'policy'=>$value??null]),$task]);
            $db->commit();header('Location: /users',true,303);exit;
        }
        $start='<form method="post"><input type="hidden" name="_csrf" value="'.$auth->csrf().'">';
        $options=static function($list,$current){
            $out='';foreach($list as $k=>$label)$out.='<option value="'.$k.'"'.($k===$current?' selected':'').'>'.View::e($label).'</option>';return $out;
        };
        $roles=[];foreach(Auth::ROLES as $role)$roles[$role]=I18n::t('fids.role.'.$role);
        $save=ui('Save','保存','Salva');
        $title=ui('Accounts','账户管理','Account');
        $body='<h1>'.$title.'</h1><section class="panel accounts"><h2>'.ui('Registration','注册方式','Registrazione').'</h2>'.$start.'<select name="mode">'.$options($modes,$mode).'</select><button name="action" value="policy">'.$save.'</button></form><a href="/register">'.($mode==='disabled'?'':'/register').'</a></section>';
        $body.='<section class="panel accounts"><h2>'.ui('New account','新建账户','Nuovo account').'</h2>'.$start.'<input name="username" required placeholder="Username"><input type="password" name="password" minlength="12" required autocomplete="new-password" placeholder="Password · 12–72 bytes"><select name="role">'.$options($roles,'fids_viewer').'</select><button name="action" value="create">'.ui('Create','创建','Crea').'</button></form></section>';
        foreach(Database::all($db,'SELECT id,username,role,active,pending FROM ce_users ORDER BY pending DESC,id') as $row){
            $id=(int)$row['id'];
            $state=$row['pending']?ui('Pending','待审批','In attesa'):($row['active']?ui('Active','正常','Attivo'):ui('Disabled','停用','Disabilitato'));
            $body.='<section class="panel accounts"><strong>#'.$id.' · '.View::e($row['username']).'</strong> · '.$state.' · '.View::e($roles[$row['role']]);
            if($id!=$user['id']){
                $body.=$start.'<input type="hidden" name="id" value="'.$id.'">';
                if($row['pending'])$body.='<button name="action" value="approve">'.ui('Approve','批准','Approva').'</button><button name="action" value="reject">'.ui('Reject','拒绝','Rifiuta').'</button>';
                else $body.='<select name="role">'.$options($roles,$row['role']).'</select><button name="action" value="save">'.$save.'</button><button class="secondary" name="action" value="'.($row['active']?'disable':'enable').'">'.($row['active']?ui('Disable','停用','Disattiva'):ui('Enable','启用','Attiva')).'</button>';
                $body.='</form>';
            }
            $body.='</section>';
        }
        View::page($title,$body,$user);exit;
    }
}
