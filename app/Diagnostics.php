<?php
declare(strict_types=1);
namespace Wapm;

final class Diagnostics {
    public static function assets():bool {
        foreach(['board.js','board.css','panel.css','panel.js'] as $name){
            $file=__DIR__.'/fids/'.$name;
            if(!is_file($file)||!is_readable($file)||!filesize($file))return false;
        }
        return true;
    }

    public static function uploads():string {
        $post=ini_parse_quantity((string)ini_get('post_max_size'));
        $file=ini_parse_quantity((string)ini_get('upload_max_filesize'));
        $out='<p>upload_max_filesize · '.View::e(ini_get('upload_max_filesize')).' / post_max_size · '.View::e(ini_get('post_max_size')).'</p>';
        foreach(['Logo'=>524288,ui('Poster','海报','Poster')=>4194304] as $label=>$bytes){
            $ok=ini_get('file_uploads') && $file>=$bytes && (!$post||$post>=$bytes+16384);
            $out.='<p>'.($ok?'✓ ':'⚠ ').$label.' · '.($bytes/1024).' KiB · '.($ok?
                ui('Single file limit supported','单文件上限可用','Limite per file supportato'):
                ui('Check PHP upload limits','请检查 PHP 上传限制','Verifica i limiti PHP')).'</p>';
        }
        return $out;
    }

    // Distribution consistency check. Never include runtime config or user files.
    private static function release():string {
        $base=dirname(__DIR__);
        $shared=basename($base)==='_private';
        $web=$shared?dirname($base):$base.'/public';
        $list=json_decode((string)@file_get_contents($base.'/release.json'),true);
        $title=ui('Release files','发布文件校验','File di rilascio');
        if(($list['version']??'')!==Console::VERSION || empty($list['files']) || !is_array($list['files']))
            return '<p>⚠ '.$title.' · release.json</p>';
        $bad=[];
        foreach($list['files'] as $name=>$hash){
            if(!is_string($name)||!preg_match('~^(?:app/|lang/|database/|public/)[a-zA-Z0-9_./-]+$~D',$name)||str_contains($name,'..'))
                return '<p>⚠ '.$title.' · release.json</p>';
            $path=str_starts_with($name,'public/')?$web.substr($name,6):$base.'/'.$name;
            if(!is_file($path)||!is_readable($path)||@hash_file('sha256',$path)!==$hash)$bad[]=View::e($name);
        }
        $total=count($list['files']);
        return '<p>'.($bad?'⚠ ':'✓ ').$title.' · '.($total-count($bad)).'/'.$total.'</p>'.
            ($bad?'<details><summary>'.ui('Missing or changed','缺失或有改动的文件','File mancanti o modificati').'</summary><p>'.implode('<br>',$bad).'</p></details>':'');
    }

    public static function panel(\PDO $db):string {
        $row=Database::one($db,'SELECT revision FROM fd_settings WHERE id=1');
        $checks=[
            ui('Database revision','数据库结构版本','Versione schema').' 2'=>(int)($row['revision']??0)===2,
            ui('Display and panel files','航显和后台资源文件','File schermi e pannello')=>self::assets(),
            ui('Version consistency','程序版本一致','Versioni coerenti')=>Fids::ASSETS===Fids::BUILD && Fids::BUILD==='ce-'.Console::VERSION,
            ui('Installer key removed','安装密钥已清理','Chiave di installazione rimossa')=>!file_exists(__DIR__.'/../config/install-key.php'),
            'storage/'=>is_writable(__DIR__.'/../storage'),
        ];
        $html='<section class="panel"><h2>'.ui('System diagnostics','系统诊断','Diagnostica di sistema').'</h2>';
        foreach($checks as $name=>$ok)$html.='<p>'.($ok?'✓ ':'⚠ ').$name.'</p>';
        return $html.self::release().self::uploads().'</section>';
    }
}
