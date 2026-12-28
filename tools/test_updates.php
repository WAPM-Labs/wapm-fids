<?php
use Wapm\{Updates,Console};
require __DIR__.'/../app/Console.php';
require __DIR__.'/../app/Updates.php';
require __DIR__.'/../app/I18n.php';
require __DIR__.'/../app/Community.php';
function ensure(bool $condition):void {
    if(!$condition)throw new RuntimeException('Unexpected release selection');
}
$stable=['tag_name'=>'v0.9.0','draft'=>false,'prerelease'=>false];
$rc=['tag_name'=>'v0.9.1-rc.2','draft'=>false,'prerelease'=>true];
$rc['assets']=[['name'=>'SHA256SUMS.txt'],['name'=>'WAPM-FIDS-CE-v0.9.1-rc.2-from-v'.Console::VERSION.'-Upgrade.zip']];
$rows=[$rc,$stable,['tag_name'=>'v2.0.0','draft'=>true]+$stable];
ensure(Updates::select($rows,false)[1]==='0.9.0');
$result=Updates::select($rows,true);
ensure($result[1]==='0.9.1-rc.2' && $result[3]==='uc');
ensure(Updates::select([$rc],false)===['none']);
ensure(Updates::select([['tag_name'=>'v1.0.0/invalid']+$stable],true)===['none']);
ensure(Updates::read('0.8.0')[1]==='idle');
$policy=['auto_check'=>0,'checked_at'=>'2026-12-28','latest'=>''];
foreach(['en','zh','it'] as $lang){
    Wapm\I18n::set($lang);
    foreach(['uc','ic'] as $flags){
        $policy['latest']='p|'.substr(hash('sha256',Console::VERSION),0,8).'|ok|0.9.1-rc.2|0|'.$flags;
        $html=Updates::panel($policy,'<form>');
        ensure(str_contains($html,'-Upgrade.zip')===($flags==='uc'));
        ensure(str_contains($html,'-Shared.zip')===($flags==='ic'));
    }
}
echo "Release selection and links passed\n";
