<?php
declare(strict_types=1);
namespace Wapm;
use PDO;

final class Overview {
    public static function archive(PDO $db,string $form):string {
        $states=implode(',',array_fill(0,count(Fids::FINISHED),'?'));
        $rows=Database::all($db,"SELECT f.id,f.version,f.airport,f.number,f.scheduled,f.state,s.serial_no
            FROM fd_flights f JOIN fd_settings s ON s.id=1
            WHERE f.simulation=1 AND f.archived=0 AND f.state IN ($states)
            ORDER BY f.scheduled,f.id LIMIT 101",Fids::FINISHED);
        $html='<section class="panel accounts" id="demo-archive"><h2>'.ui('Archive simulated flights','模拟航班归档','Archivia voli simulati').'</h2>';
        $history='<a href="/history">'.ui('Flight history','航班历史','Storico voli').'</a></section>';
        if(!$rows)return $html.'<p>'.ui('No eligible simulated flights.','暂无符合归档条件的模拟航班。','Nessun volo simulato da archiviare.').'</p>'.$history;
        $html.='<p>'.ui('Only eligible simulated flights are shown. Archived flights leave the displays and remain in history. This panel has no undo.',
          '仅列出符合归档条件的模拟航班。归档后将从航显移除，历史记录保留。此处无法撤销。',
          'Solo voli simulati idonei. I voli archiviati spariscono dagli schermi e restano nello storico. Operazione non annullabile qui.').'</p>';
        if(count($rows)>100)$html.='<p>'.ui('Showing the first 100 flights.','仅显示前 100 条。','Primi 100 voli.').'</p>';
        $html.=$form.'<input type="hidden" name="action" value="archive_demo"><input type="hidden" name="serial" value="'.(int)$rows[0]['serial_no'].'">';
        foreach(array_slice($rows,0,100) as $r){
            $caption=$r['airport'].' · '.$r['number'].' · '.$r['scheduled'].' UTC · '.I18n::t('fids.'.$r['state']);
            $html.='<p><label><input type="checkbox" name="selected['.(int)$r['id'].']" value="'.(int)$r['version'].'"> '.View::e($caption).'</label></p>';
        }
        return $html.'<p><label><input type="checkbox" name="confirm" required value="yes"> '.ui('I confirm archiving the selected flights','确认归档所选模拟航班','Confermo di archiviare i voli selezionati').'</label></p><button>'.ui('Archive selected','归档所选航班','Archivia selezione').'</button></form>'.$history;
    }

    public static function render(PDO $db,string $form):string {
        $row=Database::one($db,"SELECT
          (SELECT airport FROM fd_settings WHERE id=1) airport,
          (SELECT COUNT(*) FROM fd_resources) resources,
          (SELECT COUNT(*) FROM fd_flights WHERE archived=0 AND simulation=0) live,
          (SELECT COUNT(*) FROM fd_flights WHERE archived=0 AND simulation=1) simulated,
          (SELECT COUNT(*) FROM fd_screens WHERE enabled=1) screens,
          (SELECT COUNT(*) FROM fd_devices d JOIN fd_screens s ON d.screen_id=s.id
             WHERE s.enabled=1 AND d.archived=0 AND d.paused=0 AND d.revoked=0
             AND d.token_hash IS NOT NULL AND d.expires_at>UTC_TIMESTAMP()) paired");
        $items=[
          ['/resources',ui('Airport and resources','机场与资源','Aeroporto e risorse'),($row['airport']?:'—').' · '.$row['resources']],
          ['/flights',ui('Unarchived flights','未归档航班','Voli non archiviati'),ui('Live','正式','Reali').' '.$row['live'].' / '.ui('Demo','模拟','Demo').' '.$row['simulated']],
          ['/screens',ui('Enabled screens','已启用显示屏','Schermi attivi'),$row['screens']],
          ['/screens',ui('Valid device bindings','有效设备绑定','Dispositivi associati validi'),$row['paired']]
        ];
        $out='<section class="panel accounts"><h2>'.ui('Setup and operations','配置与运行概览','Configurazione e attività').'</h2><ol class="ce-steps">';
        foreach($items as [$url,$label,$value]){
            $out.='<li><a href="'.$url.'">'.$label.'</a><strong>'.View::e((string)$value).'</strong></li>';
        }
        return $out.'</ol><p>'.ui('Set up resources, add flights, then create screens and pair devices. A binding does not imply a live connection.',
          '先配置机场与资源，再添加航班、创建显示屏并绑定设备。有效绑定数量不代表实时在线数量。',
          'Configura le risorse, aggiungi voli, crea schermi e associa i dispositivi. Le associazioni non indicano lo stato online.').'</p></section>'
          .'<section class="panel accounts"><h2>'.ui('Flight data','航班数据','Dati voli').'</h2><p>'
          .ui('CSV reports include unarchived flights in UTC. For import, use the separate template on the import page.',
          'CSV 报表仅包含未归档航班，时间使用 UTC。导入航班请使用导入页的专用格式，不能直接回传报表。',
          'I report CSV includono voli non archiviati in UTC. Per importare usa il formato della pagina di importazione.').'</p>'
          .$form.'<input type="hidden" name="action" value="flight_report"><button name="scope" value="live">'.ui('Live CSV','正式航班 CSV','CSV voli reali').'</button> '
          .'<button name="scope" value="demo">'.ui('Demo CSV','模拟航班 CSV','CSV demo').'</button> <a href="/import">'.ui('Import flights','导入航班','Importa voli').'</a></form></section>';
    }

    public static function report(PDO $db,string $scope):never {
        if(!in_array($scope,['live','demo'],true))Fids::deny();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
        $stmt=$db->prepare('SELECT number,direction,airport,service_day,scheduled,gate,state FROM fd_flights WHERE simulation=? AND archived=0 ORDER BY scheduled,id');
        $stmt->execute([(int)($scope==='demo')]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="FIDS-'.$scope.'-'.gmdate('Ymd-His').'.csv"');
        $out=fopen('php://output','wb');
        fwrite($out,"\xEF\xBB\xBF");
        fputcsv($out,['number','direction','airport','service_day','scheduled_utc','gate','state'],',','"','');
        while($fields=$stmt->fetch(PDO::FETCH_NUM)){
            foreach($fields as $i=>$field){
                if(preg_match('/^[\s\p{Z}\p{Cf}]*[=+@-]/u',(string)$field))$fields[$i]="'".$field;
            }
            fputcsv($out,$fields,',','"','');
        }
        fclose($out);
        exit;
    }
}
