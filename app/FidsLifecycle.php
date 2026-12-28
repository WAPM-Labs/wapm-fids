<?php
declare(strict_types=1);
namespace Wapm;

trait FidsLifecycle {
    private function saveNoticeLifecycle(array $old,array $next,string $action): void {
        $columns=array_intersect_key($next,array_flip(['simulation','starts','ends','priority','enabled']));
        $this->store('notices',$old,$columns,array_diff_key($next,$columns+['id'=>true,'version'=>true]),$action);
    }

    private function retireNoticeTarget(string $type,int $id): void {
        $paths=$type==='screen'
            ? "(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.screen'))=? OR JSON_CONTAINS(JSON_EXTRACT(payload,'$.screens'),?))"
            : "JSON_CONTAINS(JSON_EXTRACT(payload,'$.devices'),?)";
        $params=$type==='screen'?[(string)$id,self::json($id)]:[self::json($id)];
        foreach (Database::all($this->db,'SELECT * FROM fd_notices WHERE '.$paths,$params) as $record) {
            $old=self::expand($record);
            if (FidsNoticeScope::isGlobal($old)) continue;
            $next=$old;
            $key=$type==='screen'?'screens':'devices';
            $next[$key]=array_values(array_diff($next[$key]??[],[$id]));
            if ($type==='screen' && (int)($next['screen']??0)===$id) $next['screen']=0;
            // Keep the historical notice but never broaden its audience by removing a restriction.
            if (!$next[$key] && ($type!=='screen'||empty($next['screen']))) $next['enabled']=0;
            $this->saveNoticeLifecycle($old,$next,'retire '.$type.' target');
        }
    }

    private function deviceState(array $input,string $task): string {
        if (empty($input['confirm'])) self::fail('confirm');
        $id=self::num($input['id']??0);
        $device=Database::one($this->db,'SELECT id,name,screen_id,paused,archived,revoked,expires_at,
            token_hash IS NOT NULL AS paired FROM fd_devices WHERE id=? FOR UPDATE',[$id]);
        if (!$device) self::deny();
        $screen=$device['screen_id']===null?[]:$this->row('screens',(int)$device['screen_id']);
        if ($screen) $this->checkWorkspace($input,$screen['airport']);
        if ($task==='device_delete') {
            if (!$device['archived'] || empty($input['confirm_delete'])) self::fail('confirm');
            $this->retireNoticeTarget('device',$id);
            Database::run($this->db,'DELETE FROM fd_devices WHERE id=? AND archived=1',[$id]);
            $this->audit($task,$id,$device,[]);
            return '';
        }
        if ($device['archived']) self::fail('conflict');
        [$sql,$params]=match($task) {
            'device_pause'=>['UPDATE fd_devices SET paused=1 WHERE id=? AND revoked=0',[$id]],
            'device_resume'=>['UPDATE fd_devices SET paused=0 WHERE id=? AND revoked=0',[$id]],
            'device_detach'=>['UPDATE fd_devices SET screen_id=NULL,pair_hash=NULL WHERE id=?',[$id]],
            'device_archive'=>['UPDATE fd_devices SET archived=1,screen_id=NULL,revoked=1,pair_hash=NULL,
                token_hash=NULL,pending_hash=NULL,expires_at=NULL WHERE id=?',[$id]],
        };
        if (!Database::run($this->db,$sql,$params)) self::fail('conflict');
        if (in_array($task,['device_detach','device_archive'],true)) $this->retireNoticeTarget('device',$id);
        $this->audit($task,$id,$device,['airport'=>$screen['airport']??'']);
        return '';
    }

    private function deleteProfile(array $old,array $input): void {
        if (empty($old['archived'])) self::fail('profile_archive_first');
        if (empty($input['confirm_delete'])) self::fail('confirm');
        $id=(int)$old['id'];
        $disposition=self::opt(self::text($input,'device_disposition')?:'detach',['move','detach','revoke']);
        $target=[];
        if ($disposition==='move') {
            $target=$this->row('screens',self::num($input['replacement_screen']??0));
            if (!$target['enabled'] || $target['id']===$id || !empty($target['archived'])) self::fail('disabled');
            if ($old['airport']!==$target['airport'] && empty($input['confirm_airport'])) self::fail('confirm_airport');
        }
        $devices=Database::all($this->db,'SELECT id,name,screen_id,archived,revoked,paused FROM fd_devices WHERE screen_id=? FOR UPDATE',[$id]);
        foreach ($devices as $device) {
            $move=$target && !$device['revoked'] && !$device['archived'];
            $next=$move?(int)$target['id']:null;
            $revoke=$disposition==='revoke'||$device['revoked']||$device['archived'];
            if ($revoke) {
                Database::run($this->db,'UPDATE fd_devices SET screen_id=NULL,revoked=1,pair_hash=NULL,token_hash=NULL,
                    pending_hash=NULL,expires_at=NULL WHERE id=?',[$device['id']]);
            } else {
                Database::run($this->db,'UPDATE fd_devices SET screen_id=?,pair_hash=NULL WHERE id=?',[$next,$device['id']]);
            }
            if (!$move) $this->retireNoticeTarget('device',(int)$device['id']);
            $this->audit('screen_delete_device',(int)$device['id'],$device,['screen_id'=>$next,'revoked'=>$revoke,'airport'=>$old['airport']]);
        }
        $this->retireNoticeTarget('screen',$id);
        if (!Database::run($this->db,'DELETE FROM fd_screens WHERE id=? AND version=?',[$id,$old['version']])) self::fail('conflict');
        $this->audit('screen_delete',$id,$old,['airport'=>$old['airport'],'device_disposition'=>$disposition]);
    }
}
