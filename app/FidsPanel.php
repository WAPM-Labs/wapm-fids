<?php
declare(strict_types=1);
namespace Wapm;

require_once __DIR__.'/FidsResourcePanel.php';
require_once __DIR__.'/FidsCheckinPanel.php';

final class FidsPanel {
    use FidsResourcePanel, FidsCheckinPanel;

    private array $fields=[], $preserved=[];
    private string $airport='';
    private string $failedTask='';
    private array $rangePreview=[];
    private string $path;
    public function __construct(private Fids $op,private Auth $auth,private array $user,private array $config) {}
    private function t(string $k): string {return I18n::e('fids.'.$k);}
    private function link(string $href,string $k,bool $primary=false): string {
        return '<a class="button '.($primary?'primary':'secondary').'" href="'.View::e($this->withAirport($href)).'">'.$this->t($k).'</a>';
    }
    private function url(string $path,array $params=[]): string {
        if ($this->airport!=='') $params+=['airport'=>$this->airport];
        return $path.($params?'?'.http_build_query($params):'');
    }
    private function withAirport(string $url): string {
        if (!str_starts_with($url,'/') || str_starts_with($url,'/display')) return $url;
        [$path,$query]=array_pad(explode('?',$url,2),2,'');
        parse_str($query,$params);
        return $this->url($path,$params);
    }
    private function selectContext(string $path): void {
        $allowed=$this->op->visibleAirports();
        $requested=$this->query('airport');
        if ($requested==='*' && !$this->op->permits('admin')) Fids::deny();
        if ($requested!=='' && $requested!=='*' && !isset($allowed[$requested])) Fids::deny();
        $rowAirport='';
        $id=$this->id();
        if ($id && in_array($path,['/flight','/detail','/screens','/notices','/resources'],true)) {
            $table=match($path){'/flight','/detail'=>'flights','/screens'=>'screens','/notices'=>'notices',default=>'resources'};
            $row=$this->op->row($table,$id);
            $rowAirport=$table==='resources'
                ? (in_array($row['kind'],['airport','airline'],true)?'':Fids::airportOf($row['code']))
                : ($row['airport']??'');
            if ($rowAirport!=='' && $requested!=='' && $requested!=='*' && $rowAirport!==$requested) Fids::deny();
        }
        $preferred=$this->op->settings['airport'];
        $this->airport=$requested!==''?$requested:($rowAirport?: (isset($allowed[$preferred])?$preferred:(array_key_first($allowed)??'')));
    }
    private function specificAirport(): string {
        return $this->airport==='*'?'':$this->airport;
    }
    private function name(array $resource): string {
        $language=I18n::language();
        $custom=($resource['name_'.$language]??'')?:($resource['name']??'');
        if ($custom!=='') return $custom;
        $short=basename($resource['code']);
        if ($resource['kind']==='terminal' && $short==='MAIN') return I18n::t('fids.main_terminal');
        if ($resource['kind']==='terminal' && preg_match('/^T([0-9]+)$/D',$short,$matches)) $short=$matches[1];
        return I18n::t('fids.default_'.$resource['kind'],null,['code'=>$short]);
    }
    private function contextBar(): string {
        $options=[];
        foreach ($this->op->visibleAirports() as $code=>$airport) $options[$code]=$code.' · '.$this->name($airport);
        if ($this->op->permits('admin') && $options) $options['*']=I18n::t('fids.all_airports');
        if (!$options) return $this->op->permits('admin')?$this->link('/resources?kind=airport','manage_airports'):'';
        $safePath=in_array($this->path,['/flight','/detail','/import'],true)?'/flights':$this->path;
        $this->fields=['airport'=>$this->airport];
        $activeLabel=View::e($options[$this->airport]??'');
        $in='<form action="'.$safePath.'" class="fd-airport-switch">'.$this->field('airport',$options,'',true,'current_airport',' title="'.$activeLabel.'"');
        if (in_array($safePath,['/flights','/history'],true) && $this->query('service_day')!=='') $in.=$this->hidden('service_day',$this->query('service_day'));
        if ($safePath==='/resources' && $this->query('kind')!=='') $in.=$this->hidden('kind',$this->query('kind'));
        if ($safePath==='/' && $this->query('simulation')!=='') $in.=$this->hidden('simulation',$this->query('simulation'));
        $in.='<button class="button secondary">'.$this->t('switch_airport').'</button></form>';
        if ($this->op->permits('admin')) $in.=$this->link('/resources?kind=airport','manage_airports');
        return '<div class="fd-context">'.$in.'</div>';
    }
    private function hidden(string $k,mixed $v): string {
        return '<input type="hidden" name="'.View::e($k).'" value="'.View::e($v).'">';
    }
    private function form(string $task,array $r=[],string $class='fd-grid'): string {
        $this->fields=$r;
        if ($this->failedTask===$task) {
            $checkboxes=array_fill_keys(['confirm','confirm_airport','override','simulation','enabled','priority','grant','any_target','replace_messages','apply_checkin_template','batch_copy_checkin'],0);
            $this->fields=$this->preserved+$checkboxes+$r;
        }
        $version=$this->fields['version']??0;
        $serial=$this->failedTask===$task?($this->preserved['serial']??$this->op->settings['serial_no']):$this->op->settings['serial_no'];
        return '<form method="post" enctype="multipart/form-data" class="'.$class.'">'.$this->hidden('_csrf',$this->auth->csrf()).
            $this->hidden('task',$task).$this->hidden('workspace',$this->airport).
            $this->hidden('serial',$serial).$this->hidden('id',$r['id']??0).$this->hidden('version',$version);
    }
    private function end(string $k='save',string $back=''): string {
        return '<div class="fd-submit">'.($back!==''?$this->link($back,'back_cancel'):'')
            .'<button type="submit" class="button primary">'.$this->t($k).'</button></div></form>';
    }
    private function field(string $k,mixed $type='text',mixed $default='',bool $required=false,?string $label=null,string $extra=''): string {
        $val=$this->fields[$k]??$default;
        if(!is_scalar($val))Fids::fail();
        $attrs=' name="'.View::e($k).'"'.($required?' required':'').$extra;
        $title=$this->t($label??$k);
        if($type==='checkbox')return '<label class="check"><input type="checkbox"'.$attrs.' value="1"'.($val?' checked':'').'>'.$title.'</label>';
        if(is_array($type)){
            $input='<select'.$attrs.'>';
            foreach($type as $v=>$label)$input.='<option value="'.View::e($v).'"'.((string)$val===(string)$v?' selected':'').'>'.View::e($label).'</option>';
            $input.='</select>';
        }elseif($type==='textarea')$input='<textarea'.$attrs.'>'.View::e($val).'</textarea>';
        else $input='<input'.$attrs.' type="'.$type.'" value="'.View::e($val).'">';
        return '<label>'.$title.$input.'</label>';
    }
    private function opts(array $items,bool $blank=false): array {
        $r=$blank?[''=>'—']:[];
        foreach($items as $k)$r[$k]=I18n::t('fids.'.$k);
        return $r;
    }
    private function resource(string $key,bool $required=false,bool $assign=false,?string $airport=null,string $extra='',?string $blank=null): string {
        $kind=match($key){'origin','destination'=>'airport','operator','brand'=>'airline',default=>$key};
        $options=[''=>$blank??'—'];
        foreach($this->op->catalog[$kind]??[] as $code=>$resource){
            $code=(string)$code;
            $owner=Fids::airportOf($code);
            if ($kind==='gate' && !$this->op->scope($code)) continue;
            if ($key==='airport' && $airport && $code!==$airport) continue;
            if ($key==='airport' && $this->op->role==='fids_gate' && !isset($this->op->visibleAirports()[$code])) continue;
            if (in_array($kind,['terminal','gate','counter','belt'],true) && $this->op->role==='fids_gate') {
                if (!isset($this->op->visibleAirports()[$owner])) continue;
                if ($kind==='terminal' && !in_array($code,array_map('dirname',$this->op->gates),true)) continue;
                if ($kind==='counter' || $kind==='belt') continue;
            }
            if ($airport && in_array($kind,['terminal','gate','counter','belt'],true) && $owner!==$airport) continue;
            $available=$this->op->available($kind,$code);
            if ($assign && !$available && (string)($this->fields[$key]??'')!==$code) continue;
            $short=basename($code);
            $label=in_array($kind,['airport','airline'],true)?$code.' · '.$this->name($resource):$short.' · '.$this->name($resource);
            if (in_array($kind,['gate','counter','belt'],true)) $label=basename(dirname($code)).' · '.$label;
            if (!$airport && in_array($kind,['terminal','gate','counter','belt'],true)) $label=$owner.' · '.$label;
            if (!$available) $label.=' · '.I18n::t('fids.unavailable');
            $options[$code]=$label;
        }
        return $this->field($key,$options,'',$required,null,$extra);
    }
    private function table(array $head,array $rows): string {
        if(!$rows)return '<p class="empty">'.$this->t('empty').'</p>';
        $h='<div class="fd-table" tabindex="0"><table><thead><tr>';
        foreach($head as $k)$h.='<th scope="col">'.$this->t($k).'</th>';
        $h.='</tr></thead><tbody>';
        foreach($rows as $row)$h.='<tr><td>'.implode('</td><td>',$row).'</td></tr>';
        return $h.'</tbody></table></div>';
    }
    private function section(string $key,string $body): string {
        return '<section class="panel"><h2>'.$this->t($key).'</h2>'.$body.'</section>';
    }
    private function id(): int {return Fids::num($_GET['id']??0,0);}
    private function query(string $k): string {return Fids::text($_GET,$k);}
    // Service days are local to the operating airport, never the browser or server timezone.
    private function validDay(string $day): string {
        if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$day,$m) || !checkdate((int)$m[2],(int)$m[3],(int)$m[1]) || (int)$m[1]<1970 || (int)$m[1]>9998) Fids::fail('invalid','service_day');
        return $day;
    }
    private function localDays(): array {
        $days=[];
        foreach ($this->op->visibleAirports() as $code=>$airport) {
            if ($this->specificAirport()!=='' && $code!==$this->airport) continue;
            $days[$code]=Fids::fmt(time(),$airport['zone'],'Y-m-d');
        }
        return $days;
    }
    private function selectedDay(): string {
        $day=$this->query('service_day');
        return $day!==''?$this->validDay($day):($this->localDays()[$this->specificAirport()]??Fids::fmt(time(),'UTC','Y-m-d'));
    }
    private function dayBar(): string {
        $explicit=$this->query('service_day')!=='';
        $day=$this->selectedDay();
        $params=array_intersect_key($_GET,array_flip(['airport','number','direction','state','airline','terminal','gate','origin','destination','simulation','sort']));
        $shift=static fn(int $diff)=>(new \DateTimeImmutable($day,new \DateTimeZone('UTC')))->modify(($diff>0?'+':'').$diff.' day')->format('Y-m-d');
        $url=fn(array $extra)=>View::e($this->url('/flights',$extra+$params));
        $days=$this->localDays();$zones=[];
        foreach ($days as $code=>$date) $zones[]=['zone'=>$this->op->catalog['airport'][$code]['zone'],'day'=>$date];
        $title=$this->specificAirport()===''&&!$explicit?$this->t('local_today_all'):View::e($day);
        $zone=$this->specificAirport()===''?$this->t('local_date_help'):View::e($this->op->catalog['airport'][$this->airport]['zone']??'UTC');
        $h='<section class="fd-daybar"'.(!$explicit?' data-day-rollover="'.View::e(Fids::json($zones)).'" data-day-server="'.time().'"':'').'><div class="fd-day-heading"><span>'.$this->t('service_day').'</span><strong>'.$title.'</strong><small>'.$zone.'</small></div><div class="fd-day-controls">';
        if ($day>'1970-01-01') $h.='<a class="button secondary" href="'.$url(['service_day'=>$shift(-1)]).'" aria-label="'.$this->t('previous_day').'">‹</a>';
        $h.='<a class="button '.(!$explicit?'primary':'secondary').'" href="'.$url([]).'"'.(!$explicit?' aria-current="true"':'').'>'.$this->t('today').'</a>';
        if ($day<'9998-12-31') $h.='<a class="button secondary" href="'.$url(['service_day'=>$shift(1)]).'" aria-label="'.$this->t('next_day').'">›</a>';
        $h.='<form class="fd-day-picker" action="/flights">';
        foreach ($params as $key=>$value) $h.=$this->hidden($key,$this->query($key));
        $h.='<label><span class="fd-sr-only">'.$this->t('choose_day').'</span><input type="date" name="service_day" required min="1970-01-01" max="9998-12-31" value="'.View::e($day).'"></label><button class="button secondary">'.$this->t('choose_day').'</button></form></div>';
        return $h.'<div class="fd-day-foot"><span>'.$this->t('day_list_help').'</span>'.$this->link('/history?'.http_build_query(['service_day'=>$day]),'history').'</div></section>';
    }
    private function flights(bool $history=false): array {
        $p=[];$q=['1=1'];
        if(!$history){
            $q[]='archived=0';
            if ($this->query('service_day')==='') {
                $clauses=[];
                foreach ($this->localDays() as $code=>$day) { $clauses[]='(airport=? AND service_day=?)'; $p[]=$code; $p[]=$day; }
                $q[]=$clauses?'('.implode(' OR ',$clauses).')':'1=0';
            }
        }
        if ($this->query('service_day')!=='') $this->validDay($this->query('service_day'));
        if ($this->specificAirport()!=='') { $q[]='airport=?'; $p[]=$this->airport; }
        if($this->op->role==='fids_gate'){
            $q[]='gate IN (SELECT gate FROM fd_scopes WHERE account_id=?)';$p[]=$this->op->uid;
        }
        foreach(['direction','state','service_day','simulation','gate','number','origin','destination','terminal','airline'] as $k){
            $val=$this->query($k);
            if($val==='')continue;
            $q[]=(in_array($k,['origin','destination','terminal','airline'])?"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.$k'))":$k).'=?';
            $p[]=$val;
        }
        $desc=$history||$this->query('sort')==='desc'?'DESC':'ASC';
        $offset=25*(Fids::num($_GET['page']??1,1,10000)-1);
        return array_map([Fids::class,'expand'],Database::all($this->op->db,'SELECT * FROM fd_flights WHERE '.implode(' AND ',$q)." ORDER BY scheduled $desc,id LIMIT 26 OFFSET $offset",$p));
    }
    private function pages(bool $more): string {
        $page=Fids::num($_GET['page']??1,1,10000);
        $s='';
        foreach([-1,1] as $i)if($i===1?$more:$page>1)$s.=$this->link('?'.http_build_query(['page'=>$page+$i]+$_GET),$i===1?'next':'previous');
        return $s;
    }
    private function dashboard(): string {
        $a=$this->specificAirport();
        if(!$a&&$this->op->permits('admin')&&empty($this->op->catalog['airport'])){
            return '<section class="panel"><h2>'.ui('Set up your first airport','配置第一座机场','Configura il primo aeroporto').'</h2><p>'.ui('Start with an empty airport or try the simulated boards in System.','可自行添加机场，也可以在系统页面导入模拟航班和显示屏。','Crea un aeroporto o prova i monitor simulati nella pagina Sistema.').'</p><div class="fd-actions"><a class="button" href="/system">'.ui('Try the demo','体验演示','Prova la demo').'</a><a class="button secondary" href="/resources">'.ui('Manage resources','机场资源','Risorse').'</a></div></section>';
        }
        if (!$a) return '<div class="fd-empty">'.$this->t($this->op->role==='fids_gate'?'no_visible_flights':'pick_airport').'</div>';
        $sim=$this->query('simulation')==='1'?1:0;
        $s='<div class="ops-mode"><span class="fd-meta">'.View::e($a).'</span>';
        foreach(['live','demo'] as $i=>$type){
            $s.='<a href="'.View::e($this->url('/',['simulation'=>$i])).'"'.($sim===$i?' aria-current="true"':'').'>'.$this->t($type).'</a>';
        }
        $s.='</div>';
        $zone=$this->op->catalog['airport'][$a]['zone'];
        $today=Fids::fmt(time(),$zone,'Y-m-d');
        $list=Database::all($this->op->db,'SELECT * FROM fd_flights WHERE airport=? AND simulation=? AND service_day=? AND archived=0 ORDER BY scheduled',[$a,$sim,$today]);
        $counts=array_fill_keys(['departure','arrival','check_open','boarding','delayed','cancelled','completed'],0);
        $up=[];
        foreach($list as $item){
            if(!$this->op->scope($item['gate']))continue;
            $r=Fids::expand($item);$counts[$r['direction']]++;
            if(isset($counts[$r['state']]))$counts[$r['state']]++;
            if($r['delayed']&&$r['state']!=='delayed')$counts['delayed']++;
            if(in_array($r['state'],['arrived','departed','baggage']))$counts['completed']++;
            if(!in_array($r['state'],Fids::FINISHED))$up[]=$r;
        }
        $s.='<div class="ops-clock">'.View::e($today.' · '.$zone).' <time data-zone="'.View::e($zone).'"></time></div>';
        $focus=array_slice($up,0,8);
        foreach($focus as $i=>$r){
            $id=(int)$r['id'];
            $when=(string)$r[$r['direction']==='departure'?'std':'sta'];
            $s.='<section class="ops-strip" id="ops-'.$id.'"'.($i?' hidden':'').'>'
                .'<div class="ops-route"><div class="ops-line"><strong>'.View::e($r['number']).'</strong><span>'.$this->t($r['direction']).'</span><b>'.$this->t($r['state']).'</b></div>'
                .'<div class="ops-cities"><strong>'.View::e($r['origin']).'</strong><span>'.View::e(substr($when,11,5)).'</span><strong>'.View::e($r['destination']).'</strong></div></div>'
                .'<div class="ops-gate"><span>'.$this->t('gate').'</span><strong>'.View::e($r['gate']?basename($r['gate']):'—').'</strong>'
                .'<a href="'.View::e($this->url('/detail',['id'=>$id])).'">'.$this->t('detail').'</a></div></section>';
        }
        $s.='<div class="fd-metrics">';
        foreach($counts as $k=>$n){
            $icon='';
            if($k==='departure'||$k==='arrival'){
                $transform=$k==='departure'?'translate(16 12) rotate(-23)':'translate(16 14) rotate(17)';
                $icon='<svg aria-hidden="true" viewBox="0 0 32 32" width="24" height="24" fill="currentColor"><path transform="'.$transform.'" d="M-13 -6h2.5l4 4.5h5.3L-6.7 -11h3.3L5-1.5h5.5Q14 -1.5 14.6 .8Q14.3 2.4 10 2.4H-7.5L-12 1Z"/><path stroke="currentColor" stroke-width="2" d="M2 28H30"/></svg>';
            }
            $s.='<div>'.$icon.'<span>'.$this->t($k).'</span><b>'.$n.'</b></div>';
        }
        $s.='</div><div class="fd-row">'.$this->link('/flights?'.http_build_query(['airport'=>$a,'simulation'=>$sim]),'today',true);
        if($this->op->permits('flight'))$s.=$this->link('/flight','create');
        if($this->op->permits('notice'))$s.=$this->link('/notices','notices');
        return $s.'</div>'.$this->section('upcoming',$this->rows($focus,false)).$this->screenList(false,'',array_filter($this->screens(),static fn($screen)=>(int)($screen['simulation']??0)===$sim));
    }
    private function rows(array $list,bool $batch): string {
        $rows=[];
        foreach($list as $r){
            $id=(int)$r['id'];
            $box=$batch?'<input type="checkbox" aria-label="'.View::e($r['number'].' · '.$r['service_day'].' · '.$r['airport']).'" name="selected['.$id.']" value="'.(int)$r['version'].'"
                data-flight="'.View::e(Fids::json(['day'=>$r['service_day'],'states'=>Fids::allowed($r,false),
                'archive'=>!$r['archived'] && in_array($r['state'],Fids::FINISHED,true),'checkin'=>$r['direction']==='departure' && (bool)FidsCheckin::stored($r)] )).'"> ':'';
            $focusAttr=$this->path==='/'?' data-focus="ops-'.$id.'"':'';
            $rows[]=[$box.'<a'.$focusAttr.' href="'.View::e($this->url('/detail',['id'=>$id])).'">'.View::e($r['number']).'</a>'.($r['simulation']?' <small>DEMO</small>':''),
                View::e($r['origin'].' → '.$r['destination']).'<small>'.View::e($r['airport']).' · '.$this->t($r['direction']).'</small>',View::e(str_replace('T',' ',$r[$r['direction']==='departure'?'std':'sta'])),
                View::e($r['gate']?basename($r['gate']):'—'),'<span class="fd-state '.View::e($r['state']).'">'.$this->t($r['state']).'</span>',$this->link('/detail?id='.$id,'detail')];
        }
        return $this->table(['number','route','scheduled','gate','state','actions'],$rows);
    }
    private function listing(bool $history): string {
        $this->fields=$_GET;
        $canCreate=$this->op->permits('flight') && !$history;
        $createUrl=$this->url('/flight',$this->query('service_day')!==''?['service_day'=>$this->selectedDay()]:[]);
        $html=(!$history?$this->dayBar():'').'<div class="fd-heading"><div class="fd-actions">'
            .($canCreate?$this->link($createUrl,'create',true).$this->link('/import','import'):'')
            .$this->link($this->url('/export',['history'=>(int)$history]+$_GET),'export').'</div>';
        $html.='<form class="fd-row fd-search">'.$this->hidden('airport',$this->airport);
        foreach (['service_day','direction','state','airline','terminal','gate','origin','destination','simulation','sort'] as $filter) {
            $value=$this->query($filter);
            if ($value!=='') $html.=$this->hidden($filter,$value);
        }
        $html.=$this->field('number','search','',false,'search_flight').$this->end('filter').'</div>';
        $filterCount=count(array_filter(array_intersect_key($_GET,array_flip(['number','service_day','direction','state','airline','terminal','gate','origin','destination','simulation'])),static fn($value)=>is_scalar($value) && (string)$value!==''));
        $html.='<details class="fd-filter panel"'.($filterCount>($this->query('service_day')!==''&&!$history?1:0)?' open':'').'><summary>'.$this->t('filter').'</summary><form class="fd-grid fd-flight-filter">'
            .$this->hidden('airport',$this->airport).$this->field('number','search').($history?$this->field('service_day','date'):$this->hidden('service_day',$this->query('service_day')))
            .$this->field('direction',$this->opts(array_keys(Fids::STATES),true)).$this->field('state',$this->opts(array_merge(...array_values(Fids::STATES)),true));
        foreach(['airline','origin','destination','terminal','gate'] as $key) $html.=$this->resource($key,false,false,$this->specificAirport());
        $html.=$this->field('simulation',[''=>'—',0=>I18n::t('fids.live'),1=>I18n::t('fids.demo')])
            .$this->field('sort',$this->opts(['asc','desc'])).$this->end('filter',$this->url($this->path,!$history&&$this->query('service_day')!==''?['service_day'=>$this->selectedDay()]:[])).'</details>';
        $list=$this->flights($history);
        if (!$list) {
            $count=Database::one($this->op->db,'SELECT COUNT(*) AS n FROM fd_flights WHERE '.($history?'1=1':'archived=0')
                .($this->specificAirport()!==''?' AND airport=?':''),$this->specificAirport()!==''?[$this->airport]:[]);
            $key=match(true) {
                $this->op->role==='fids_gate'=>'no_visible_flights',
                !$history && $filterCount===($this->query('service_day')!==''?1:0)=>'no_date_flights',
                $filterCount>0 || Fids::num($_GET['page']??1,1)>1=>'no_filter_results',
                (int)$count['n']===0=>'no_airport_flights',
                default=>'no_visible_flights',
            };
            return $html.'<div class="fd-empty"><p>'.$this->t($key).'</p>'
                .($canCreate && in_array($key,['no_airport_flights','no_date_flights'],true)?$this->link($createUrl,'create',true):'').'</div>'.$this->pages(false);
        }
        if (!$canCreate) return $html.$this->rows(array_slice($list,0,25),false).$this->pages(count($list)>25);
        $html.=$this->form('batch',[],'fd-batch');
        $html.='<div class="fd-selection" data-batch-labels="'.View::e(Fids::json([
            'count'=>I18n::t('fids.selection_count'),'archive_ok'=>I18n::t('fids.archive_ok'),
            'archive_no'=>I18n::t('fids.archive_no'),'mixed'=>I18n::t('fids.no_common_state'),
            'copy'=>I18n::t('fids.copy_summary'),'copy_confirm'=>I18n::t('fids.confirm_copy'),
            'archive_confirm'=>I18n::t('fids.confirm_archive'),'cancel_confirm'=>I18n::t('fids.confirm_cancel'),
        ])).'"><button type="button" class="button secondary" data-select-page>'.$this->t('select_page').'</button>'
            .'<span data-selected-count aria-live="polite"></span></div>';
        $html.='<section class="panel fd-batch-controls" hidden><h2>'.$this->t('op').'</h2><div class="fd-row">'
            .$this->field('op',$this->opts(['copy','update','archive'])).$this->field('days','number',1,false,null,' min="1" max="31"')
            .$this->field('state',$this->opts(array_merge(...array_values(Fids::STATES)),true))
            .$this->field('batch_copy_checkin','checkbox',0)
            .'</div>'.$this->passengerMessages(true).'<p data-batch-summary class="fd-meta" aria-live="polite"></p><div data-batch-confirm>'
            .$this->field('confirm','checkbox',0,false,'confirm_copy').'</div>'
            .'<div class="fd-submit"><button type="button" class="button secondary" data-clear-selection>'.$this->t('clear_selection').'</button>'
            .'<button type="submit" class="button primary">' .$this->t('apply').'</button></div></section>'.$this->rows(array_slice($list,0,25),true).'</form>';
        return $html.$this->pages(count($list)>25);
    }

    private function editGroup(string $key,string $fields): string {
        return '<fieldset class="fd-edit-group"><legend>'.$this->t($key).'</legend><div class="fd-grid">'.$fields.'</div></fieldset>';
    }

    /** Names and stable IDs only; do not embed every airline's images in flight forms. */
    private function serviceLogoCatalog(): string {
        $catalog=[];
        foreach ($this->op->catalog['airline']??[] as $code=>$airline) {
            foreach ($airline['service_logos']??[] as $id=>$item)
                if (FidsMedia::serviceLogoId($id,$airline['service_logos'])) $catalog[$code][$id]=$item['name'];
        }
        return View::e(Fids::json($catalog));
    }
    private function serviceLogoSelect(string $name,string $value=''): string {
        return '<label>'.$this->t('service_logo').' <select name="'.View::e($name).'" data-service-mark data-selected="'.View::e($value).'" data-none="'.$this->t('service_logo_none').'"><option value="">'.$this->t('service_logo_none').'</option></select></label>';
    }
    private function boardingEditor(array $record,bool $airline=false): string {
        $rows=Fids::boardingRows($record,$airline);
        if (isset($this->fields['boarding_groups_json'])) {
            $posted=json_decode((string)$this->fields['boarding_groups_json'],true,16);
            if (is_array($posted)&&array_is_list($posted)) $rows=$posted;
        }
        $labels=[];
        foreach (['boarding_group','boarding_add_group','boarding_remove_group','boarding_add_type','boarding_remove_type','boarding_type','boarding_move_up','boarding_move_down','boarding_type_en','boarding_type_zh','boarding_type_it','boarding_empty','service_logo','service_logo_none'] as $key) $labels[$key]=I18n::t('fids.'.$key);
        $help=$airline?'boarding_airline_help':'boarding_group_help';
        return '<fieldset class="wide fd-boarding-editor" data-boarding-editor data-mark-catalog="'.$this->serviceLogoCatalog().'" data-airline="'.($airline?'1':'0').'" data-labels="'.View::e(Fids::json($labels)).'">'
            .'<legend>'.$this->t('boarding_configuration').'</legend><p class="fd-meta">' .($airline?match(I18n::language()){
                'zh'=>'保存非空分组后，使用“航司自定义登机组”的未关闭出发航班会同步更新，包括正在登机的航班。独立自定义分组不受影响。',
                'it'=>'Salvando gruppi non vuoti si aggiornano anche i voli in partenza che usano il modello del vettore, inclusi quelli in imbarco. I gruppi personalizzati restano invariati.',
                default=>'Saving non-empty groups updates open departures using this airline template, including flights now boarding. Custom flight groups stay independent.'
            }:$this->t($help)).'</p>'
            .$this->hidden('boarding_groups_json',Fids::json($rows))
            .'<div data-boarding-list></div><div class="fd-boarding-footer"><button type="button" class="button" data-boarding-add>'.$this->t('boarding_add_group').'</button></div></fieldset>';
    }

    private function passengerMessages(bool $batch=false): string {
        $fields='';
        foreach (['message_zh','message_en','message_it'] as $key)
            $fields.=$this->field($key,'textarea','',false,null,' maxlength="500" rows="3"');
        // Keep previously entered unlocalized text editable and available as fallback.
        if (!$batch && ($this->fields['message']??'')!=='')
            $fields.=$this->field('message','textarea','',false,'message_legacy',' maxlength="500" rows="3"');
        elseif (!$batch) $fields.=$this->hidden('message','');
        return '<fieldset class="wide fd-edit-group fd-messages"><legend>'.$this->t('message').'</legend>'
            .($batch?$this->field('replace_messages','checkbox',0,false):'')
            .'<p class="fd-meta">'.$this->t($batch?'replace_messages_help':'message_help').'</p>'
            .'<div class="fd-grid">'.$fields.'</div></fieldset>';
    }
    private function suggestions(string $method): never {
        if ($method!=='GET'||!$this->op->permits('flight')) Fids::deny();
        $airport=$this->specificAirport();
        if ($airport===''||!isset($this->op->visibleAirports()[$airport])) Fids::deny();
        $number=strtoupper(Fids::text($_GET,'number',12));
        $direction=Fids::opt($this->query('direction'),array_keys(Fids::STATES));
        $simulation=Fids::num($_GET['simulation']??0,0,1);
        $day=$this->selectedDay();$items=[];
        if (preg_match('/^[A-Z0-9]{2,12}$/D',$number)) {
            $rows=Database::all($this->op->db,'SELECT * FROM fd_flights WHERE airport=? AND direction=? AND simulation=? AND number LIKE ? ORDER BY (number=?) DESC, (service_day=?) DESC, (service_day<=?) DESC, service_day DESC, id DESC LIMIT 8',[$airport,$direction,$simulation,$number.'%',$number,$day,$day]);
            foreach ($rows as $raw) {
                $r=Fids::expand($raw);
                $items[]=['id'=>(int)$r['id'],'number'=>$r['number'],'day'=>$r['service_day'],'route'=>$r['origin'].' → '.$r['destination'],'time'=>substr($r[$direction==='departure'?'std':'sta'],11,5),'existing'=>$r['service_day']===$day,'has_checkin'=>$direction==='departure' && (bool)FidsCheckin::stored($r)];
            }
        }
        header('Content-Type: application/json; charset=utf-8');
        echo Fids::json($items);exit;
    }
    private function flightDraft(array $source,string $day,string $checkinMode): array {
        $direction=$source['direction'];$day=$this->validDay($day);
        $shift=(int)(new \DateTimeImmutable($source['service_day'],new \DateTimeZone('UTC')))->diff(new \DateTimeImmutable($day,new \DateTimeZone('UTC')))->format('%r%a');
        $r=array_intersect_key($source,array_flip(['number','direction','simulation','origin','destination','airline','operator','terminal','template','groups','groups_zh','groups_it','boarding_layout','boarding_groups_v2','order','marketing','codeshare']));
        if (($r['template']??'')==='airline_template') $r['template']='custom';
        foreach (['origin'=>'airport','destination'=>'airport','airline'=>'airline','operator'=>'airline','terminal'=>'terminal'] as $key=>$kind)
            if (!empty($r[$key])&&!$this->op->available($kind,$r[$key])) $r[$key]='';
        $r['marketing']=array_values(array_filter($r['marketing']??[],fn($item)=>$this->op->available('airline',$item['airline']??'')));
        // Shift local-calendar dates rather than UTC seconds, including check-in before midnight.
        // Leave DST validation and allocation conflicts to the normal flight save.
        $shiftDate=static function(string $value) use ($shift): string {
            if ($value==='') return '';
            return (new \DateTimeImmutable($value,new \DateTimeZone('UTC')))
                ->modify(($shift>=0?'+':'').$shift.' days')->format('Y-m-d\TH:i');
        };
        foreach (['std','sta','board_time'] as $key) {
            if (empty($source[$key])||($direction==='arrival'&&str_starts_with($key,'board_'))) continue;
            $r[$key]=$shiftDate($source[$key]);
        }
        if ($direction==='departure' && $checkinMode!=='none') {
            $r['checkin']=[];$r['reuse_missing_counters']=[];
            foreach (FidsCheckin::stored($source) as $group) {
                $counters=[];
                if ($checkinMode==='all') foreach ($group['counters']??[] as $code) {
                    if (dirname($code)===($r['terminal']??'') && $this->op->available('counter',$code)) $counters[]=$code;
                    else $r['reuse_missing_counters'][]=$code;
                }
                $r['checkin'][]=[
                    'counters'=>$counters,'service'=>$group['service']??'all','names'=>$group['names']??[],
                    'state'=>'open','start'=>$shiftDate($group['start']??''),'end'=>$shiftDate($group['end']??''),'service_logo'=>$group['service_logo']??''
                ];
            }
        }
        return $r+['airport'=>$source['airport'],'state'=>'scheduled'];
    }
    private function edit(): string {
        $r=$this->id()?$this->op->row('flights',$this->id()):[];
        if (!$this->op->visibleAirports()) return '<div class="fd-empty">'.$this->t('pick_airport').'</div>';
        $source=null;$checkinMode='none';
        if (!$this->id() && $this->query('template_from')!=='') {
            $source=$this->op->row('flights',Fids::num($this->query('template_from')));
            if ($this->specificAirport()===''||$source['airport']!==$this->airport||!$this->op->permits('flight')) Fids::deny();
            if ($source['service_day']===$this->selectedDay()) Fids::fail('duplicate_flight_mode',$source['number']);
            $checkinMode=Fids::opt($this->query('copy_checkin')?:'none',['none','times','all']);
            $r=$this->flightDraft($source,$this->selectedDay(),$checkinMode);
        }
        $owner=$r['airport']??$this->specificAirport();
        $checkin=FidsCheckin::stored($r);
        $r['counter']='';
        $r['operating_airport']=$owner;
        $r['direction']=$r['direction']??'departure';
        if ($owner!=='') $r[$r['direction']==='arrival'?'destination':'origin']=$owner;
        $day=$this->selectedDay();
        if (!$this->id()&&!$source) $r[$r['direction']==='arrival'?'sta':'std']=$day.'T12:00';
        $html='<div data-directions="'.View::e(Fids::json(Fids::STATES)).'">'
            .$this->form('flight',$r,'fd-editor-form fd-flight-edit');
        if (!$this->id()) {
            $labels=[];
            foreach (['reuse_title','reuse_help','reuse_apply','reuse_exists','reuse_error','reuse_confirm','reuse_empty','choose_day','reuse_checkin_question','reuse_checkin_all','reuse_checkin_times','reuse_checkin_none','reuse_checkin_back'] as $key) $labels[$key]=I18n::t('fids.'.$key);
            $html.='<div class="fd-flight-draft" data-flight-draft data-draft-labels="'.View::e(Fids::json($labels)).'" data-draft-day="'.View::e($day).'" data-draft-zones="'.View::e(Fids::json(array_map(static fn($a)=>$a['zone'],$this->op->visibleAirports()))).'"><label>'.$this->t('service_day').'<input type="date" data-draft-date min="1970-01-01" max="9998-12-31" required value="'.View::e($day).'"></label><p>'.$this->t('draft_date_help').'</p></div>';
            if ($source) {
                $html.='<div class="notice wide fd-reuse-summary" role="status"><strong>'.View::e($source['number'].' · '.$source['service_day']).'</strong><p>'.$this->t('reuse_loaded').'</p>';
                if ($source['direction']==='departure' && FidsCheckin::stored($source)) {
                    $html.='<p>'.$this->t(match($checkinMode){'all'=>'reuse_checkin_loaded','times'=>'reuse_times_loaded',default=>'reuse_checkin_skipped'}).'</p>';
                    if (!empty($r['reuse_missing_counters'])) $html.='<p class="fd-reuse-warning">'.$this->t('reuse_counters_unavailable').' '.View::e(FidsCheckin::label($r['reuse_missing_counters'])).'</p>';
                }
                $html.='</div>';
            }
        }
        $number=$this->field('number','text','',true,null,' maxlength="12" autocomplete="off"');
        if (!$this->id()) $number='<div class="fd-flight-number">'.$number.'<div class="fd-flight-suggestions" data-flight-suggestions hidden aria-live="polite"></div></div>';
        $html.=$this->editGroup('flight_basic',$number
            .($this->id()?$this->hidden('direction',$r['direction']).'<p>'.View::e(I18n::t('fids.'.$r['direction'])).'</p>':$this->field('direction',$this->opts(array_keys(Fids::STATES))))
            .$this->resource('airline',true,true,null,' aria-describedby="fd-flight-carriers"').$this->resource('operator',false,true,null,' aria-describedby="fd-flight-carriers"').$this->field('simulation','checkbox',0).'<p class="wide fd-meta">'.$this->t('flight_mode_help').'</p><p id="fd-flight-carriers" class="wide fd-meta">'.$this->t('carrier_help').'</p>');
        $html.=$this->codeshareForm($r);
        $airports=[''=>'—'];
        foreach ($this->op->visibleAirports() as $code=>$airport) {
            if ($owner!=='' && $owner!==$code) continue;
            $airports[$code]=$code.' · '.$this->name($airport);
        }
        $html.=$this->editGroup('route',$this->field('operating_airport',$airports,'',true,'current_airport')
            .$this->resource('origin',false,true).$this->resource('destination',false,true));
        $fields='';
        foreach (['terminal','gate','counter','belt'] as $key) $fields.=$this->resource($key,false,true,$owner);
        $html.=$this->editGroup('flight_assets',$fields).$this->checkinEditor($checkin,$owner);
        $times='<p class="wide fd-meta">'.$this->t('timezone_hint').'</p>';
        foreach(Fids::TIMES as $key) $times.=$this->field($key,'datetime-local');
        $html.=$this->editGroup('flight_times',$times);
        $html.=$this->editGroup('flight_operations',$this->field('state',$this->opts(array_merge(...array_values(Fids::STATES))))
            .$this->field('template',$this->opts(array_keys(Fids::TEMPLATES)))
            .$this->field('boarding_layout',$this->opts(['inherit','classic','split']),'inherit')
            .$this->boardingEditor($r)
            .$this->field('remarks').$this->field('confirm','checkbox',0,false,'confirm_cancel'));
        $html.=$this->passengerMessages();
        if($this->op->permits('admin')) $html.='<details class="fd-advanced"'.($this->failedTask?' open':'').'><summary>'
            .$this->t('advanced').'</summary><div class="fd-grid">'.$this->field('override','checkbox').$this->field('reason').'</div></details>';
        $back=$this->id()?$this->url('/detail',['id'=>$this->id()]):$this->url('/flights',$this->query('service_day')!==''?['service_day'=>$day]:[]);
        return $html.$this->end('save',$back).'</div>';
    }
    private function codeshareForm(array $flight): string {
        $items=$this->failedTask==='flight'?($this->preserved['marketing']??[]):($flight['marketing']??[]);
        $items=$items?:[[]];
        $row=function (array $entry,string $index): string {
            $code=$entry['airline']??'';
            $base='marketing['.$index.']';
            $options='<option value="">—</option>';
            foreach ($this->op->catalog['airline']??[] as $key=>$airline) {
                if ($key!==$code && $airline['availability']!=='enabled') continue;
                $options.='<option value="'.View::e($key).'" data-icao="'.View::e($airline['icao']??'').'"'.($key===$code?' selected':'').'>'
                    .View::e($key.' · '.$this->name($airline)).'</option>';
            }
            if ($code!=='' && !isset($this->op->catalog['airline'][$code])) {
                $options.='<option selected value="'.View::e($code).'">'.View::e($code).'</option>';
            }
            return '<div class="fd-codeshare-row" data-marketing-row><label>'.$this->t('marketing_carrier')
                .'<select name="'.$base.'[airline]" data-marketing-field="airline">'.$options.'</select></label><label>'
                .$this->t('marketing_number').'<input name="'.$base.'[number]" data-marketing-field="number" maxlength="12" value="'
                .View::e($entry['number']??'').'"></label><button type="button" class="button" data-marketing-remove>'
                .$this->t('marketing_remove').'</button></div>';
        };
        $list='';
        foreach (array_values($items) as $index=>$entry) $list.=$row($entry,(string)$index);
        $legacy='<details class="fd-advanced"'.(!empty($this->fields['codeshare'])?' open':'').'><summary>'.$this->t('legacy_codeshare').'</summary>'
            .$this->field('codeshare','textarea','',false,'legacy_codeshare',' maxlength="100" data-legacy-text')
            .'<p class="fd-meta">'.$this->t('legacy_edit_help').'</p><div class="fd-actions">'
            .'<button type="button" class="button" data-legacy-convert>'.$this->t('legacy_convert').'</button>'
            .'<button type="button" class="button" data-legacy-clear>'.$this->t('legacy_clear').'</button></div>'
            .'<p class="fd-meta" role="status" data-legacy-status data-added="'.$this->t('legacy_added')
            .'" data-none="'.$this->t('legacy_none').'"></p></details>';
        return '<fieldset class="fd-edit-group fd-codeshares" data-marketing-limit="'.FidsCodeshare::LIMIT.'"><legend>'.$this->t('codeshare')
            .'</legend>'.$this->hidden('marketing_edit',1).'<p class="fd-meta">'.$this->t('marketing_help').'</p>'
            .$legacy.'<div data-marketing-list>'.$list.'</div><template data-marketing-template>'.$row([],'template')
            .'</template><button type="button" class="button" data-marketing-add>'.$this->t('marketing_add').'</button></fieldset>';
    }
    private function detail(): string {
        $r=$this->op->row('flights',$this->id());
        $legacy=FidsCodeshare::legacyForDisplay($r['codeshare']??'',$r,$r['marketing']??[],$this->op->catalog['airline']??[]);
        $display=['codeshare'=>$legacy]+$r;
        $s='<section class="panel"><h2>'.'#'.(int)$r['id'].' · '.View::e($r['number'].'　'.$r['origin'].' → '.$r['destination']).($r['simulation']?' · DEMO':'').'</h2><div class="fd-grid">';
        foreach(['airline','operator','codeshare','terminal','gate','old_gate','counter','belt',...Fids::TIMES,'state',...Fids::MESSAGES,'remarks','updated_at','actor'] as $k)
            if(!empty($display[$k]))$s.='<div>'.$this->t($k).'<strong>'.($k==='state'?$this->t($display[$k]):View::e($display[$k])).'</strong></div>';
        if (!empty($r['marketing'])) {
            $items=[];
            foreach ($r['marketing'] as $entry) {
                $code=$entry['airline'];
                $label=($r['snapshot']['marketing'][$code]??$this->op->catalog['airline'][$code]??[])+['code'=>$code,'kind'=>'airline'];
                $items[]=$entry['number'].' · '.($label?$this->name($label):$code);
            }
            $s.='<div class="wide">'.$this->t('marketing_carrier').'<strong>'.View::e(implode(' / ',$items)).'</strong></div>';
        }
        foreach (FidsCheckin::stored($r) as $group) {
            $service=$group['service']==='custom' ? View::e($group['names'][I18n::language()]??$group['names']['en'])
                :$this->t('service_'.$group['service']);
            $s.='<div><strong>'.View::e(FidsCheckin::label($group['counters'])).'</strong> · '.$service
                .' · '.$this->t($group['state']).' '.View::e($group['start']??'').' '.View::e($group['end']??'').'</div>';
        }
        $s.='</div></section><div class="fd-row">'.$this->link($this->url($r['archived']?'/history':'/flights',['airport'=>$r['airport'],'service_day'=>$r['service_day']]),'back_to_day').'</div>';
        if($this->op->permits('flight')&&!$r['archived'])$s.=$this->link('/flight?id='.$r['id'],'edit');
        $states=Fids::allowed($r,$this->op->role==='fids_gate');
        if($states && $this->op->permits('operate')){
            $f=$this->form('operate',$r).$this->field('state',$this->opts(array_unique([$r['state'],...$states]))).$this->passengerMessages();
            if ($this->op->permits('flight')) {
                $f.=$this->hidden('operating_airport',$r['airport']);
                $keys=$r['direction']==='departure'?['terminal','gate']:['terminal','gate','belt'];
                foreach ($keys as $key) $f.=$this->resource($key,false,true,$r['airport']);
                $f.=$this->field($r['direction']==='departure'?'etd':'eta','datetime-local').$this->field('confirm','checkbox',0,false,'confirm_cancel');
            }
            if($r['direction']==='departure' && $this->op->permits('flight')) $f.='<p class="wide fd-meta">'.$this->t('boarding_operate_help').'</p>';
            if (isset($r['boarding_groups_v2'])) $f.='<div class="wide fd-boarding-operation">';
            foreach($r['order'] as $i=>$group){
                if (isset($r['boarding_groups_v2'])) {
                    $f.='<section class="fd-boarding-operation-row"><div><strong>'.$this->t('boarding_group').' '.($i+1).'</strong><ul>';
                    foreach(Fids::groupTypes($group,$i,$r) as $type) $f.='<li>'.View::e($type[I18n::language()]).'</li>';
                    $f.='</ul></div><label>'.$this->t('state').'<select name="progress['.$i.']">';
                } else $f.='<label>'.View::e(($i+1).' · '.Fids::groupTranslations($group,$i,$r)[I18n::language()]).'<select name="progress['.$i.']">';
                foreach($this->opts(Fids::GROUPS) as $k=>$v)$f.='<option value="'.$k.'"'.($k===$r['progress'][$i]?' selected':'').'>'.$v.'</option>';
                $f.='</select></label>'.(isset($r['boarding_groups_v2'])?'</section>':'');
            }
            if (isset($r['boarding_groups_v2'])) $f.='</div>';
            $s.=$this->section('operate',$f.$this->end());
        }
        if($r['gate']){
            $next=Database::one($this->op->db,"SELECT id,number FROM fd_flights WHERE gate=? AND simulation=? AND scheduled>? AND archived=0 AND state<>'cancelled' ORDER BY scheduled LIMIT 1",[$r['gate'],$r['simulation'],$r['scheduled']]);
            if($next)$s.='<p>'.$this->t('next').' <a href="/detail?id='.$next['id'].'">'.View::e($next['number']).'</a></p>';
            $s.=$this->screenList(false,$r['gate']);
        }
        $rows=[];
        foreach(Database::all($this->op->db,"SELECT * FROM fd_audit WHERE action='flights' AND subject=? ORDER BY id DESC",[$r['id']]) as $a){
            $v=json_decode($a['after_json'],true);
            if (!is_array($v)) continue;
            // Template sync in 6.1.16 only changed boarding fields.
            if (str_starts_with((string)($a['reason']??''),'boarding template ')) {
                $before=json_decode((string)($a['before_json']??''),true);
                if (is_array($before)) $v+=array_intersect_key($before,array_flip(['number','gate','state']));
            }
            if (!is_string($v['gate']??null)||!$this->op->scope($v['gate'])) continue;
            $state=is_string($v['state']??null)&&$v['state']!==''?$this->t($v['state']):'—';
            $number=is_string($v['number']??null)?$v['number']:'—';
            $estimate=($v['etd']??'')?:($v['eta']??'');
            $progress=is_array($v['progress']??null)?array_filter($v['progress'],'is_string'):[];
            $rows[]=[View::e($a['happened']),View::e($number.' · '.$v['gate']),$state,View::e(is_string($estimate)?$estimate:''),View::e(implode(' · ',array_map(fn($k)=>I18n::t('fids.'.$k),$progress)))];
        }
        return $s.$this->section('history',$this->table(['updated_at','number','state','estimate','groups'],$rows));
    }
    private function screens(): array {
        $airport=$this->specificAirport();
        $params=$airport!==''?[$airport]:[];
        $where=$airport!==''?" WHERE JSON_UNQUOTE(JSON_EXTRACT(payload,'$.airport'))=?":'';
        return array_filter(array_map([Fids::class,'expand'],Database::all($this->op->db,'SELECT * FROM fd_screens'.$where.' ORDER BY name',$params)),
            fn($s)=>$this->op->scope($s['gate']));
    }
    private function allScreenProfiles(): array {
        return array_map([Fids::class,'expand'],Database::all($this->op->db,'SELECT * FROM fd_screens ORDER BY name,id'));
    }
    private function screenFilters(array $items): array {
        $mode=$this->query('screen_mode');
        $status=$this->query('screen_status');
        $search=mb_strtolower($this->query('screen_q'));
        $items=array_filter($items,static function($profile) use ($mode,$status,$search) {
            $state=!empty($profile['archived'])?'archived':($profile['enabled']?'enabled':'disabled');
            return ($mode===''||$profile['mode']===$mode) && ($status===''||$status===$state)
                && ($search===''||str_contains(mb_strtolower($profile['name'].' '.$profile['airport'].' '.$profile['terminal']),$search));
        });
        if ($this->query('screen_sort')==='airport')
            uasort($items,static fn($a,$b)=>[$a['airport'],$a['terminal'],$a['name']]<=>[$b['airport'],$b['terminal'],$b['name']]);
        return $items;
    }
    /** Management screens have their own GET view; never put mutation forms in a data row. */
    private function consoleUrl(array $params=[],string $anchor=''): string {
        foreach (['screen_q','screen_mode','screen_status','screen_sort'] as $key) {
            $value=$this->query($key);
            if ($value!=='') $params+=[$key=>$value];
        }
        return $this->url('/screens',$params).$anchor;
    }
    private function consoleLink(array $params,string $key,bool $primary=false,string $anchor=''): string {
        return '<a class="button '.($primary?'primary':'secondary').'" href="'.View::e($this->consoleUrl($params,$anchor)).'">'.$this->t($key).'</a>';
    }
    private function consoleTable(array $head,array $rows): string {
        if (!$rows) return '<div class="fd-empty">'.$this->t('empty').'</div>';
        $html='<div class="fd-console-table"><table role="table"><thead role="rowgroup"><tr role="row">';
        foreach ($head as $key) $html.='<th role="columnheader" scope="col">'.$this->t($key).'</th>';
        $html.='</tr></thead><tbody role="rowgroup">';
        foreach ($rows as $row) {
            $html.='<tr role="row">';
            foreach ($row as $i=>$value) $html.='<td role="cell" data-label="'.$this->t($head[$i]).'">'.$value.'</td>';
            $html.='</tr>';
        }
        return $html.'</tbody></table></div>';
    }
    private function consoleStatus(string $state,string $label=''): string {
        $tone=match($state) {
            'enabled','online'=>'good',
            'pending','recent','paused','waiting_assignment'=>'warn',
            'offline','revoked'=>'bad',
            default=>'neutral',
        };
        return '<span class="fd-console-status fd-tone-'.$tone.'"><span aria-hidden="true"></span>'.($label!==''?$label:$this->t($state)).'</span>';
    }
    private function consoleFacts(array $facts): string {
        $html='<dl class="fd-console-facts">';
        foreach ($facts as [$key,$value]) $html.='<div><dt>'.$this->t($key).'</dt><dd>'.$value.'</dd></div>';
        return $html.'</dl>';
    }
    private function profileCounts(bool $withNotices=true): array {
        $deviceCounts=$noticeCounts=[];
        foreach (Database::all($this->op->db,'SELECT screen_id,COUNT(*) AS total FROM fd_devices GROUP BY screen_id') as $count)
            $deviceCounts[$count['screen_id']]=(int)$count['total'];
        if ($withNotices) foreach (Database::all($this->op->db,'SELECT payload FROM fd_notices') as $raw) {
            $notice=Fids::expand($raw);
            $ids=array_unique(array_filter([($notice['screen']??0),...($notice['screens']??[])]));
            foreach ($ids as $id) $noticeCounts[$id]=($noticeCounts[$id]??0)+1;
        }
        return [$deviceCounts,$noticeCounts];
    }
    private function enabledAssignments(): array {
        $assignments=[];
        foreach ($this->allScreenProfiles() as $profile) {
            if ($profile['enabled'] && empty($profile['archived']))
                $assignments[$profile['id']]=$profile['airport'].' · '.$profile['name'].' · '.I18n::t('fids.'.$profile['mode']);
        }
        return $assignments;
    }
    private function profileState(array $profile): string {
        return !empty($profile['archived'])?'archived':($profile['enabled']?'enabled':'disabled');
    }
    private function profileTerminal(array $profile): string {
        if ($profile['terminal']!=='') return View::e(basename($profile['terminal']));
        return !empty($profile['terminals'])?View::e(implode(' / ',array_map('basename',$profile['terminals']))):$this->t('all_terminals');
    }
    private function profileBinding(array $profile): string {
        return FidsCheckin::label($profile['counters']??[$profile['counter']])?:basename($profile['gate']?:$profile['belt'])?:'—';
    }
    private function managementForm(string $task,array $record): string {
        $html=$this->form($task,$record,'fd-management-form');
        // After a rejected request retain the chosen target, but require a new explicit confirmation.
        foreach (['confirm','confirm_airport','confirm_delete'] as $key) $this->fields[$key]=0;
        return $html;
    }
    private function managementEnd(string $label,bool $danger=false): string {
        return '<div class="fd-submit"><button type="submit" class="button '.($danger?'danger':'primary').'">'.$this->t($label).'</button></div></form>';
    }
    private function managementAction(string $task,string $label,array $record,string $form,bool $danger=false): string {
        $open=$this->failedTask===$task && (int)($this->preserved['id']??0)===(int)$record['id'];
        return '<details class="fd-management-action'.($danger?' fd-action-sensitive':'').'" name="fd-management-action"'.($open?' open':'').'>'
            .'<summary><span><strong>'.$this->t($label).'</strong><small>'.$this->t('manage_help_'.$task).'</small></span></summary>'
            .'<div class="fd-management-body">'.$form.'</div></details>';
    }
    private function managementGroup(string $label,string $body): string {
        return $body===''?'':'<section class="fd-management-group"><h3>'.$this->t($label).'</h3>'.$body.'</section>';
    }
    private function profileManagement(array $profile): string {
        [$deviceCounts,$noticeCounts]=$this->profileCounts();
        $id=(int)$profile['id'];
        $devices=$deviceCounts[$id]??0;
        $notices=$noticeCounts[$id]??0;
        $state=$this->profileState($profile);
        $archived=$state==='archived';
        $regular=$sensitive='';
        $task=$archived?'screen_restore':'screen_toggle';
        $label=$archived?'screen_restore':($profile['enabled']?'screen_suspend':'screen_enable');
        $form=$this->managementForm($task,$profile)
            .($archived?$this->field('restore_enable','checkbox',0,false,'restore_enable'):'')
            .$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($label);
        $regular.=$this->managementAction($task,$label,$profile,$form);
        if (!$archived) {
            $task='screen_archive';
            $form=$this->managementForm($task,$profile).$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($task);
            $sensitive.=$this->managementAction($task,$task,$profile,$form,true);
        } else {
            $task='screen_delete';
            $assignments=$this->enabledAssignments();
            unset($assignments[$id]);
            $form=$this->managementForm($task,$profile)
                .'<p class="fd-meta" data-confirm-delete="'.$this->t('confirm_permanent').'">'.$this->t('delete_screen_help').'</p>'
                .$this->field('device_disposition',$this->opts(['detach','move','revoke']),'detach')
                .$this->field('replacement_screen',[''=>'—']+$assignments)
                .$this->field('confirm_airport','checkbox').$this->field('confirm','checkbox',0,true,'confirm_lifecycle')
                .$this->field('confirm_delete','checkbox',0,true,'confirm_permanent').$this->managementEnd($task,true);
            $sensitive.=$this->managementAction($task,$task,$profile,$form,true);
        }
        $actions=($profile['enabled']?$this->link('/display?preview='.$id,'preview'):'')
            .(!$archived?$this->link('/screens?id='.$id,'edit'):'');
        return '<section class="panel fd-management" data-management-airport="'.View::e($profile['airport']).'">'
            .'<div class="fd-management-heading"><div><p class="fd-meta">'.$this->t('profile_manage').' · #'.$id.'</p><h2>'.View::e($profile['name']).'</h2>'
            .$this->consoleStatus($state).'</div><div class="fd-console-actions">'.$actions.$this->consoleLink([],'back_to_screens',false,'#fd-screens').'</div></div>'
            .$this->consoleFacts([
                ['airport',View::e($profile['airport'])],['terminal',$this->profileTerminal($profile)],
                ['mode',$this->t($profile['mode'])],['bound_resources',View::e($this->profileBinding($profile))],
                ['data_environment',$this->t($profile['simulation']?'demo':'live')],['devices',(string)$devices],
                ['targeted_notices',(string)$notices],
            ])
            .'<div class="fd-management-groups">'.$this->managementGroup('management_availability',$regular)
            .$this->managementGroup('management_lifecycle',$sensitive).'</div></section>';
    }
    private function screenList(bool $edit,string $gate='',?array $items=null,string $filters=''): string {
        $rows=[];
        [$deviceCounts]=$edit?$this->profileCounts(false):[[]];
        foreach($items??$this->screens() as $r){
            if($gate&&$r['gate']!==$gate)continue;
            $state=$this->profileState($r);
            $bound=$this->profileBinding($r);
            $devices=$deviceCounts[$r['id']]??0;
            $actions=$r['enabled']?$this->link('/display?preview='.$r['id'],'preview'):'';
            if ($edit) {
                if ($state!=='archived') $actions.=$this->link('/screens?id='.$r['id'],'edit');
                $actions.=$this->consoleLink(['manage_screen'=>(int)$r['id']],'manage_action');
            }
            $name='<strong class="fd-console-name">'.View::e($r['name']).'</strong>'.($r['simulation']?'<small class="fd-demo-label">'.$this->t('demo').'</small>':'');
            $status=$this->consoleStatus($state).($r['enabled']&&!$this->screenUsable($r)?'<small>'.$this->t('resource_standby').'</small>':'');
            $rows[]=[$name,View::e($r['airport']),$this->profileTerminal($r),
                $this->t($r['mode']),View::e($bound),$status,
                $edit?(string)$devices:'—','<div class="fd-console-actions">'.$actions.'</div>'];
        }
        $head=['screen_name','airport','terminal','mode','bound_resources','availability','devices','actions'];
        if (!$edit) return $this->section('screens',$this->table($head,$rows));
        return '<section class="panel fd-console-section" id="fd-screens"><div class="fd-console-heading"><div><h2>'.$this->t('screens').'</h2>'
            .'<p class="fd-meta">'.I18n::e('fids.screen_count',['count'=>count($rows)]).'</p></div>'
            .$this->link('/screens?add=1','new_screen',true).'</div>'.$filters.$this->consoleTable($head,$rows).'</section>';
    }
    private function screenUsable(array $r): bool {
        foreach (['airport','terminal','gate','counter','belt'] as $kind)
            if ($r[$kind]!=='' && !$this->op->available($kind,$r[$kind])) return false;
        return true;
    }
    private function displays(): string {
        $edit=$this->op->permits('admin');
        $items=$this->screens();
        $manageScreen=Fids::num($_GET['manage_screen']??0,0);
        $manageDevice=Fids::num($_GET['manage_device']??0,0);
        if (!$edit) {
            if ($manageScreen || $manageDevice) Fids::deny();
            return $this->screenList(false,'',$items);
        }
        if ($manageScreen && $manageDevice) Fids::deny();
        if ($manageScreen) {
            foreach ($items as $profile) if ((int)$profile['id']===$manageScreen) return $this->profileManagement($profile);
            Fids::deny();
        }
        $s='';
        if ($manageDevice) {
            // Device identity and scope are checked against the visible list below.
        } elseif ($this->id() || $this->query('add')==='1' || $this->failedTask==='screen') {
            $r=$this->id()?$this->op->row('screens',$this->id()):['airport'=>$this->specificAirport()];
            $r['display_service']=$r['service']??'';
            $r['display_service_logo']=$r['service_logo']??'';
            if (is_array($r['notice_languages']??null)) $r['notice_languages']=implode(',',$r['notice_languages']);
            $f=$this->form('screen',$r,'fd-grid fd-screen-edit').$this->field('name','text','',true).$this->field('mode',$this->opts(Fids::MODES));
            foreach(['airport','terminal','gate','counter','belt'] as $k)$f.=$this->resource($k,$k==='airport',true,null,'',$k==='terminal'?I18n::t('fids.all_terminals'):null);
            $selectedTerminals=$this->fields['screen_terminals']??$r['terminals']??[];
            $f.='<div class="wide fd-screen-terminal-set" data-screen-terminal-set><label>'.$this->t('choose_terminals').'<select multiple size="4" name="screen_terminals[]">';
            foreach ($this->op->catalog['terminal']??[] as $code=>$terminal) {
                if (!$this->op->available('terminal',$code)&&!in_array($code,$selectedTerminals,true)) continue;
                $f.='<option value="'.View::e($code).'"'.(in_array($code,$selectedTerminals,true)?' selected':'').'>'.View::e($code.' · '.$this->name($terminal)).'</option>';
            }
            $f.='</select></label><p class="fd-meta">'.$this->t('choose_terminals_help').'</p></div>';
            $selected=$this->fields['screen_counters']??$r['counters']??array_filter([$r['counter']??'']);
            $f.='<div class="wide" data-screen-counter>'.$this->hidden('screen_counters_present',1).$this->counterPicker('screen_counters[]',$selected).'</div>'
                .$this->resource('brand',false,true).$this->field('display_service',[''=>'—']+$this->serviceOptions(false))
                .'<div class="fd-service-screen" data-mark-catalog="'.$this->serviceLogoCatalog().'">'.$this->serviceLogoSelect('display_service_logo',$this->fields['display_service_logo']??'').'</div>'
                .$this->field('confirm_airport','checkbox',0,false,'confirm_airport');
            if ($this->id()) $f.='<p class="wide fd-meta">'.$this->t('profile_remote_help').'</p>';
            $f.=$this->field('notice_layout',$this->opts(['continuous','single','multiline']),'continuous')
                .$this->field('notice_languages','text','zh,en,it',true)
                .$this->field('notice_speed','number',95,true,null,' min="35" max="180"')
                .'<p class="wide fd-meta">'.$this->t('notice_display_help').'</p>';
            $r['sync_policy']=FidsDisplay::syncPolicy($r);
            $this->fields=$this->fields+['sync_policy'=>$r['sync_policy']];
            $f.=$this->field('sync_policy',$this->opts(['auto','custom'])).$this->field('codeshare_seconds','number',5,true,null,' min="3" max="60" step="1"');
            $f.=$this->field('languages','text','zh,en,it').$this->field('interval','number',10).$this->field('refresh','number',3,true,null,' min="3" max="120" step="1"').'<p class="wide fd-meta">'.$this->t('refresh_help').'</p>'.$this->field('theme',$this->opts(['blue','black'])).$this->field('orientation',$this->opts(['auto','portrait','landscape'])).$this->field('enabled','checkbox',1).$this->field('simulation','checkbox',0);
            $f.=$this->field('flight_seconds','number',20,true,null,' min="10" max="120" step="1"')
                .$this->field('slide_seconds','number',10,true,null,' min="5" max="60" step="1"')
                .'<p class="wide fd-meta fd-rotation-help">'.$this->t('rotation_help').'</p>';
            $f.='<p class="wide fd-meta">'.$this->t('mode_help').'</p>';
            // Keep the pairing controls below an edit as in the previous release.
            $s=$this->section($this->id()?'edit':'add',$f.$this->end('save','/screens'));
        } else {
            $this->fields=['screen_q'=>$this->query('screen_q'),'screen_mode'=>$this->query('screen_mode'),
                'screen_status'=>$this->query('screen_status'),'screen_sort'=>$this->query('screen_sort')];
            $filters='<form class="fd-console-filter">'.$this->hidden('airport',$this->airport)
                .$this->field('screen_q','search').$this->field('screen_mode',$this->opts(Fids::MODES,true))
                .$this->field('screen_status',$this->opts(['enabled','disabled','archived'],true))
                .$this->field('screen_sort',[''=>I18n::t('fids.name'),'airport'=>I18n::t('fids.airport')])
                .$this->end('filter','/screens');
            $s=$this->screenList(true,'',$this->screenFilters($items),$filters).$this->batchSyncForm($items);
        }
        $screens=$enabledScreens=$cadence=[];
        foreach ($items as $item) {
            $cadence[$item['id']]=FidsDisplay::syncPolicy($item)==='auto'?3:(int)$item['refresh'];
            $screens[$item['id']]=$item['airport'].' · '.$item['name'].' · '.I18n::t($item['simulation']?'fids.demo':'fids.live');
            if ($item['enabled']) $enabledScreens[$item['id']]=$screens[$item['id']];
        }
        $rows=[];
        foreach(Database::all($this->op->db,'SELECT d.id,d.name,d.screen_id,d.last_seen,d.revoked,d.paused,d.archived,d.expires_at,d.renewed_at,
            d.pending_hash IS NOT NULL AS renewal_pending,d.token_hash IS NOT NULL AS paired,s.enabled
            FROM fd_devices d LEFT JOIN fd_screens s ON s.id=d.screen_id ORDER BY d.id DESC') as $dev){
            if ($dev['screen_id']!==null && !isset($screens[$dev['screen_id']])) continue;
            $sample=FidsSync::read((int)$dev['id']);
            $seen=$dev['last_seen']?strtotime($dev['last_seen'].' UTC'):0;
            $sampled=(int)($sample['at']??0);
            $age=time()-max($seen,$sampled);
            $onlineWindow=$sampled?max(25,2*($cadence[$dev['screen_id']]??3)+15):220;
            $expired = !$dev['expires_at'] || strtotime($dev['expires_at'].' UTC')<=time();
            $status = match (true) {
                (bool) $dev['archived'] => 'archived',
                (bool) $dev['revoked'] => 'revoked',
                (bool) $dev['paused'] => 'paused',
                $dev['screen_id']===null => 'waiting_assignment',
                !$dev['enabled'] => 'disabled',
                $expired => 'offline',
                !$dev['paired'] => 'pending',
                $age<$onlineWindow => 'online',
                $age<600 => 'recent',
                default => 'offline',
            };
            $label = $status==='offline' && $expired ? View::e(match(I18n::language()) {
                'zh' => '已过期 · 重新配对',
                'it' => 'Scaduto · Ripeti abbinamento',
                default => 'Expired · Pair again',
            }) : $this->t($status);
            $version=$sample['applied_version']??'';
            $received=$sample['version']??'';
            $freshness=match(true) {
                $status!=='online' || $version==='' => 'sync_no_ack',
                ($sample['serial']??0)!==(int)$this->op->settings['serial_no'] => 'sync_check_pending',
                $version!==$received => 'sync_render_pending',
                default=>'sync_current',
            };
            $error=$sample['error']??'';
            $errorText=$error!=='' && time()-(int)($sample['error_at']??0)<=600
                ?'<small>'.$this->t('sync_recent_error').' '.View::e($error).'</small>':'';
            $applied=(int)($sample['applied_at']??0);
            $credential=match(true){
                (bool)$dev['revoked']=>'revoked', (bool)$dev['archived']=>'archived', !$dev['paired']=>'pending',
                $expired=>'credential_expired', (bool)$dev['paused']=>'renewal_paused',
                (bool)$dev['renewal_pending']=>'renewal_pending', !$dev['enabled']=>'renewal_standby', default=>'renewal_automatic'};
            $binding=View::e($screens[$dev['screen_id']]??I18n::t('fids.waiting_assignment'));
            $seenText=$seen?View::e(gmdate('Y-m-d H:i:s',$seen).' UTC'):'—';
            $sampleText=$sampled?View::e(gmdate('Y-m-d H:i:s',$sampled).' UTC'):'—';
            $appliedText=$applied?View::e(gmdate('Y-m-d H:i:s',intdiv($applied,1000)).' UTC'):'—';
            $versionText=$version?'<code class="fd-device-version" title="'.View::e($version).'">'.View::e(substr($version,0,12)).'</code>':'—';
            $duration=isset($sample['milliseconds'])?View::e($sample['milliseconds'].' ms'):'—';
            $statusHtml=$this->consoleStatus($status,$label);
            $freshnessHtml=$this->t($freshness).$errorText;
            if ($manageDevice===(int)$dev['id']) {
                $source='';
                foreach ($items as $item) if ((int)$item['id']===(int)$dev['screen_id']) $source=$item['airport'];
                return $this->deviceManagement($dev,$source,$statusHtml,[
                    ['screen',$binding],['sync_status',$freshnessHtml],['last_connected',$seenText],
                    ['last_synced',$sampleText],['last_applied',$appliedText],['sync_version',$versionText],
                    ['server_duration',$duration],['credential',$this->t($credential)],
                    ['expires_at',View::e($dev['expires_at']?$dev['expires_at'].' UTC':'—')],
                    ['renewed_at',View::e($dev['renewed_at']?$dev['renewed_at'].' UTC':'—')],
                ],$this->enabledAssignments());
            }
            $rows[]=['<strong class="fd-console-name">'.View::e($dev['name']).'</strong><small>#'.(int)$dev['id'].'</small>',$binding,
                $statusHtml.'<small>'.$this->t($freshness).'</small>'.$errorText,$seenText,$appliedText,$duration,
                '<div class="fd-console-actions">'.$this->consoleLink(['manage_device'=>(int)$dev['id']],'device_details_manage').'</div>'];
        }
        if ($manageDevice) Fids::deny();
        $new=$enabledScreens?$this->form('issue',[],'fd-connect-form').$this->field('screen',[''=>'—']+$enabledScreens,'',true).$this->field('name','text','',true,'device_name').$this->end('issue'):'<p class="fd-meta">'.$this->t('no_enabled_screens').'</p>';
        return $s.'<section class="panel fd-console-section" id="fd-devices"><div class="fd-console-heading"><div><h2>'.$this->t('devices').'</h2>'
            .'<p class="fd-meta">'.I18n::e('fids.device_count',['count'=>count($rows)]).'</p></div>'
            .'</div><details id="fd-connect" class="fd-device-drawer"'.($this->failedTask==='issue'?' open':'').'>'
            .'<summary class="button primary">'.$this->t('connect').'</summary>'
            .'<div class="fd-device-body"><p class="fd-meta">'.$this->t('pair_start').'</p>'.$new.'</div></details>'
            .$this->consoleTable(['device_short_name','screen','state','last_connected','last_applied','server_duration','actions'],$rows)
            .'<p class="fd-meta fd-console-note">'.$this->t('diagnostics_help').'</p></section>';
    }
    private function deviceManagement(array $device,string $source,string $status,array $facts,array $assignments): string {
        $assignment=$connection=$lifecycle='';
        if (!$device['archived'] && !$device['revoked']) {
            if ($assignments) {
                $task='device_reassign';
                $form=$this->managementForm($task,$device+['screen'=>$device['screen_id']])
                    .$this->field('screen',[''=>'—']+$assignments,'',true)
                    .$this->field('confirm_airport','checkbox')
                    .$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($task);
                $assignment.=$this->managementAction($task,$task,$device,$form);
            }
            if ($device['screen_id']!==null) {
                $task='device_detach';
                $form=$this->managementForm($task,$device).$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($task);
                $assignment.=$this->managementAction($task,$task,$device,$form,true);
            }
            $task=$device['paused']?'device_resume':'device_pause';
            $form=$this->managementForm($task,$device).$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($task);
            $connection.=$this->managementAction($task,$task,$device,$form);
            if ($device['paired']) {
                $task='unpair';
                $form=$this->managementForm($task,$device).$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($task);
                $connection.=$this->managementAction($task,$task,$device,$form,true);
            }
            if ($device['enabled']&&!$device['paused']&&(!$device['paired']||strtotime($device['expires_at'].' UTC')<=time())) {
                $task='regenerate';
                $form=$this->managementForm($task,$device).$this->managementEnd($task);
                $connection.=$this->managementAction($task,$task,$device,$form);
            }
            $task='revoke';
            $form=$this->managementForm($task,$device).$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($task,true);
            $lifecycle.=$this->managementAction($task,'revoke_credential',$device,$form,true);
        }
        if ($device['archived']) {
            $task='device_delete';
            $form=$this->managementForm($task,$device)
                .'<p class="fd-meta" data-confirm-delete="'.$this->t('confirm_permanent').'">'.$this->t('device_delete_help').'</p>'
                .$this->field('confirm','checkbox',0,true,'confirm_lifecycle')
                .$this->field('confirm_delete','checkbox',0,true,'confirm_permanent').$this->managementEnd($task,true);
            $lifecycle.=$this->managementAction($task,$task,$device,$form,true);
        } else {
            $task='device_archive';
            $form=$this->managementForm($task,$device).$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->managementEnd($task);
            $lifecycle.=$this->managementAction($task,$task,$device,$form,true);
        }
        return '<section class="panel fd-management" data-management-airport="'.View::e($source).'">'
            .'<div class="fd-management-heading"><div><p class="fd-meta">'.$this->t('device_manage').' · #'.(int)$device['id'].'</p><h2>'.View::e($device['name']).'</h2>'
            .$status.'</div>'.$this->consoleLink([],'back_to_devices',false,'#fd-devices').'</div>'
            .$this->consoleFacts($facts).'<p class="fd-meta fd-console-note">'.$this->t('diagnostics_help').'</p>'
            .'<div class="fd-management-groups">'.$this->managementGroup('management_assignment',$assignment)
            .$this->managementGroup('management_connection',$connection)
            .$this->managementGroup('management_lifecycle',$lifecycle).'</div></section>';
    }
    private function pairStatus(string $method): never {
        if ($method!=='GET'||!$this->op->permits('admin')) Fids::deny();
        $row=Database::one($this->op->db,'SELECT screen_id,token_hash IS NOT NULL AS paired,revoked,expires_at,last_seen FROM fd_devices WHERE id=?',[$this->id()]);
        if (!$row) Fids::deny();
        if ($row['screen_id']!==null) $this->op->row('screens',(int)$row['screen_id']);
        header('Content-Type: application/json; charset=utf-8');
        echo Fids::json(['paired'=>(bool)$row['paired'],'online'=>!empty($row['last_seen']) && strtotime($row['last_seen'].' UTC')>time()-180,
            'revoked'=>(bool)$row['revoked'],'expires'=>$row['expires_at']?strtotime($row['expires_at'].' UTC'):0]);
        exit;
    }
    private function pairingWizard(string $key): string {
        $id=$this->op->issuedDevice;
        $status='/pair-status?id='.$id;
        $ready='<p class="fd-meta" data-pair-state data-waiting="'.$this->t('pair_waiting').'" data-paired="'.$this->t('pair_success')
            .'" data-online="'.$this->t('pair_online').'" data-expired="'.$this->t('pair_expired').'" data-failed="'.$this->t('pair_status_unavailable').'" role="status">'.$this->t('pair_waiting').'</p>';
        return $this->section('connect','<div class="fd-pair-wizard" data-pair-status="'.View::e($status).'" data-pair-expires="'.(time()+600).'">'
            .'<script src="/assets/qrcode.js" defer></script><div><ol><li>'.$this->t('pair_open').' <div class="fd-key"><a href="/pair" target="_blank" rel="noreferrer">/pair</a>'
            .'<button type="button" class="button" data-copy-key data-ok="'.$this->t('key_ok').'">'.$this->t('copy_url').'</button></div></li>'
            .'<li>'.$this->t('pair_help').'<div class="fd-key" data-pair-secret><code>'.View::e($key).'</code><button type="button" class="button" data-copy-key data-ok="'
            .$this->t('key_ok').'">'.$this->t('copy_key').'</button></div></li><li>'.$this->t('pair_done').'</li></ol>'
            .$ready.'<time data-pair-countdown></time>'
            .$this->form('regenerate',['id'=>$id],'fd-row').$this->end('regenerate').'</div></div>');
    }
    private function batchSyncForm(array $items): string {
        $rows=[];
        foreach ($items as $screen) {
            if (($screen['sync_policy']??'')==='auto' || !empty($screen['archived'])) continue;
            $id=(int)$screen['id'];
            $rows[]=['<label class="check"><input type="checkbox" name="sync_selected['.$id.']" value="'.(int)$screen['version'].'"> '.View::e($screen['name']).'</label>',
                View::e($screen['airport']),$this->t(FidsDisplay::syncPolicy($screen)),View::e(($screen['refresh']??3).' s')];
        }
        if (!$rows) return '';
        return $this->section('sync_apply',$this->form('screen_sync',[],'fd-batch-sync')
            .'<p class="fd-meta">'.$this->t('sync_bulk_help').'</p>'
            .$this->table(['screen','airport','sync_policy','refresh'],$rows)
            .$this->field('confirm_custom','checkbox',0,false,'sync_confirm_custom')
            .$this->field('confirm','checkbox',0,true,'sync_confirm_bulk').$this->end('sync_apply'));
    }
    private function notices(): string {
        $admin=$this->op->permits('admin');
        $airport=$this->specificAirport();
        if (!$this->id() && $this->query('add')!=='1' && $this->failedTask!=='notice' && !$this->op->noticePreview) {
            $rows=[];
            foreach(Database::all($this->op->db,'SELECT * FROM fd_notices ORDER BY id DESC') as $a){
                $item=Fids::expand($a);
                if (($this->op->role==='fids_gate' && !empty($item['any_target'])) || !$this->op->scope($item['gate']) || (!$admin && ($item['priority'] || FidsNoticeScope::isGlobal($item) || $item['airport']===''))) continue;
                if ($airport!=='' && $item['airport']!=='' && $item['airport']!==$airport) continue;
                $now=time();
                $state=match(true){!$item['enabled']=>'disabled',strtotime($item['ends'].' UTC')<=$now=>'notice_expired',strtotime($item['starts'].' UTC')>$now=>'notice_scheduled',default=>'notice_active'};
                $zone=$item['notice_zone']??'UTC';
                $scope=FidsNoticeScope::isGlobal($item)?$this->t('audience_global'):View::e($item['airport'].($item['terminal']?' · '.basename($item['terminal']):'')).' · '.$this->t('audience_'.FidsNoticeScope::kind($item));
                $times=View::e(Fids::fmt(strtotime($item['starts'].' UTC'),$zone,'Y-m-d H:i')).' –<br>'.View::e(Fids::fmt(strtotime($item['ends'].' UTC'),$zone,'Y-m-d H:i')).'<small>'.View::e($zone).'</small>';
                $rows[]=[View::e($item['title']).($item['simulation']?' · DEMO':''),$this->t($item['style']),$scope,
                    View::e($item['gate']?basename($item['gate']):'—'),$times,'<span class="fd-notice-state '.$state.'">'.$this->t($state).'</span>',
                    $this->link('/notices?id='.$item['id'],'edit')
                    .($admin?$this->link('/notices?id='.$item['id'].'&scope=1','notice_scope_preview'):'')
                    .($item['enabled']?'<details><summary>'.$this->t('stop_notice').'</summary>'
                        .$this->form('notice_stop',$item,'fd-row').$this->field('confirm','checkbox',0,true,'confirm')
                        .$this->end('stop_notice').'</details>':'')];
            }
            return '<div class="fd-notice-launch"><div><h2>'.$this->t('notice_publish').'</h2><p>'.$this->t('notice_publish_help').'</p></div><div class="fd-actions">'.($this->op->role!=='fids_gate'?$this->link('/notices?add=1&audience=broadcast','new_global_notice',true):'').$this->link('/notices?add=1&audience=local','new_notice',$this->op->role==='fids_gate').'</div></div>'
                .$this->table(['title','style','audience','gate','notice_window','state','actions'],$rows);
        }
        $r=$this->id()?$this->op->row('notices',$this->id()):['airport'=>$airport];
        if ($this->id()) $r=FidsNoticeScope::effective($r);
        $r['audience']=$this->id()?FidsNoticeScope::kind($r):($this->op->role==='fids_gate'||$this->query('audience')==='local'?'local':($admin&&$this->query('audience')==='global'?'global':'broadcast'));
        if ($this->op->noticePreview) {
            $r=$this->op->noticePreview+$r;
            $r['audience']=FidsNoticeScope::kind($r);
            $r['notice_screens']=$r['screens']??[];
            $r['notice_devices']=$r['devices']??[];
        } else {
            $r['notice_screens']=$r['screens']??[];
            $r['notice_devices']=$r['devices']??[];
        }
        $zones=['UTC'=>'UTC'];
        foreach ($this->op->visibleAirports() as $code=>$resource) if (!empty($resource['zone'])) {
            $zone=$resource['zone'];
            $zones[$zone]=$zone;
        }
        $zone=$r['notice_zone']??($this->id()?'UTC':($this->op->catalog['airport'][$airport]['zone']??'UTC'));
        $zones[$zone]=$zone;
        $r['notice_zone']=$zone;
        foreach(['starts','ends'] as $key)if(isset($r[$key]))$r[$key]=Fids::fmt(strtotime($r[$key].' UTC'),$zone);
        $r['starts']??=Fids::fmt(time(),$zone);
        $r['ends']??=Fids::fmt(time()+3600,$zone);
        $scope=$this->op->role==='fids_gate'?[]:['broadcast'=>I18n::t('fids.audience_broadcast')];
        $scope['local']=I18n::t('fids.audience_local');
        if ($admin) $scope['global']=I18n::t('fids.audience_global');
        $f=$this->form('notice',$r,'fd-grid fd-notice-edit').$this->hidden('notice_scope_explicit',1)
            .'<div class="wide fd-notice-audience">'.$this->field('audience',$scope,$this->op->role==='fids_gate'?'local':'broadcast',true)
            .'<p class="fd-meta" data-notice-scope data-global="'.$this->t('notice_scope_global').'" data-local="'.$this->t('notice_scope_local').'" data-broadcast="'.$this->t('notice_scope_broadcast').'">'.$this->t('notice_scope_'.($this->fields['audience']??'broadcast')).'</p></div>'
            .$this->field('title','text','',true)
            .$this->field('notice_zone',$zones,$zone,true)
            .$this->field('starts','datetime-local','',true,'notice_start').$this->field('ends','datetime-local','',true,'notice_end')
            .'<p class="wide fd-meta">'.$this->t('notice_timezone_help').'</p>';
        foreach (['airport','terminal','gate','counter','belt'] as $k) $f.=$this->resource($k,false,true,$admin?null:$airport,'',$k==='terminal'?I18n::t('fids.notice_all_terminals'):null);
        $targets=[0=>'—'];
        $profileMeta=[];$deviceMeta=[];
        foreach (($admin?$this->allScreenProfiles():$this->screens()) as $screen) {
            if (!empty($screen['archived'])) continue;
            $targets[$screen['id']]=$screen['airport'].' · '.(basename($screen['terminal'])?:I18n::t('fids.all_terminals')).' · '.$screen['name'].' · '.I18n::t($screen['simulation']?'fids.demo':'fids.live');
            $profileMeta[$screen['id']]=array_intersect_key($screen,array_flip(['airport','terminal','terminals','mode','simulation']));
        }
        if ($admin) {
            $f.=$this->field('target_mode',$this->opts(Fids::MODES,true));
            $f.='<div class="wide fd-notice-targets" data-notice-local>'.$this->counterPicker('notice_counters[]',$this->fields['notice_counters']??[],$admin?'':$airport)
                .$this->noticeTargetSelect('notice_screens',$targets,$this->fields['notice_screens']??[]);
            $devices=[];
            foreach (Database::all($this->op->db,'SELECT id,name,screen_id FROM fd_devices WHERE revoked=0 ORDER BY name,id') as $device) {
                if (isset($targets[$device['screen_id']])) {
                    $devices[$device['id']]=$device['name'].' · '.$targets[$device['screen_id']];
                    $deviceMeta[$device['id']]=$profileMeta[$device['screen_id']];
                }
            }
            $f.=$this->noticeTargetSelect('notice_devices',$devices,$this->fields['notice_devices']??[]).'</div>';
        }
        $f.='<div hidden data-notice-profile-meta="'.View::e(Fids::json($profileMeta)).'" data-notice-device-meta="'.View::e(Fids::json($deviceMeta)).'"></div>';
        $f.=$this->field('screen',$targets).$this->field('flight','number',0)
            .$this->field('style',$this->opts(['ticker','fixed','slide','poster']))
            .$this->field('simulation',['0'=>I18n::t('fids.live'),'1'=>I18n::t('fids.demo')],0,true,'data_environment').$this->field('enabled','checkbox',1);
        if ($this->op->role!=='fids_gate') $f.='<div class="wide fd-target">'.$this->field('any_target','checkbox').'<p>'.$this->t('target_help').'</p></div>';
        if($admin) $f.=$this->field('priority','checkbox').$this->field('confirm','checkbox',0,false,'confirm_priority');
        $f.='<label class="wide">'.$this->t('poster_upload').'<input type="file" name="poster" accept="image/png,image/jpeg"'.(!empty($r['poster'])?' data-existing="1"':'').'><small>'.$this->t(!empty($r['poster'])?'poster_keep':'poster_help').'</small></label>'
            .'<p class="wide fd-meta">'.$this->t('notice_rotation_help').'</p>';
        foreach (['zh','en','it'] as $key) {
            $f.='<div class="fd-notice-message" data-notice-limit="'.Fids::NOTICE_LENGTH.'" data-max-error="'.$this->t('notice_length_error').'">'
                .$this->field($key,'textarea','',false,null,' maxlength="'.(2*Fids::NOTICE_LENGTH).'" aria-describedby="notice-count-'.$key.'"')
                .'<small id="notice-count-'.$key.'" data-character-count>'.mb_strlen((string)($this->fields[$key]??'')).' / '.Fids::NOTICE_LENGTH.'</small></div>';
        }
        if ($admin) {
            if ($this->id()) $f.=$this->field('confirm_scope','checkbox',0,false,'confirm_notice_scope');
            $f.='<div class="fd-actions wide"><button class="button secondary" type="submit" name="scope_preview" value="1">'
                .$this->t('notice_scope_preview').'</button></div>';
        }
        $scopePreview='';
        if ($admin && ($this->op->noticePreview || ($this->id() && $this->query('scope')==='1'))) {
            $rows=[];
            $devicesByProfile=[];
            foreach (Database::all($this->op->db,'SELECT id,name,screen_id FROM fd_devices WHERE revoked=0 ORDER BY name,id') as $device)
                $devicesByProfile[$device['screen_id']][]=$device;
            foreach ($this->allScreenProfiles() as $profile) {
                if (!$profile['enabled'] || (int)$profile['simulation']!==(int)$r['simulation'] || !FidsDisplay::boardResources($this->op->db,$profile)[0]) continue;
                $deviceNames=[];
                foreach ($devicesByProfile[$profile['id']]??[] as $device) {
                    if (FidsDisplay::matchesNotice($r,$profile+['device'=>(int)$device['id']])) $deviceNames[]=$device['name'];
                }
                if (!FidsDisplay::matchesNotice($r,$profile) && !$deviceNames) continue;
                if (!empty($r['flight']) && !in_array((int)$r['flight'],FidsDisplay::noticeFlightIds($this->op->db,$profile,time(),static fn(int $at)=>null),true)) continue;
                $rows[]=[View::e($profile['airport']),View::e($profile['name']),$this->t($profile['mode']),View::e(implode(', ',$deviceNames)),$this->link('/display?preview='.$profile['id'],'preview')];
            }
            $scopePreview=$this->section('notice_scope_preview','<p class="fd-meta">'.$this->t('notice_scope_preview_help').' · '.I18n::e('fids.screen_count',['count'=>count($rows)]).'</p>'
                .$this->table(['airport','screen','mode','devices','actions'],$rows));
        }
        return $scopePreview.$this->section($this->id()?'edit':'new_notice',$f.$this->end('save','/notices'));
    }
    private function legacyCounterView(): string {
        $plan=$this->op->legacyCounterPlan($this->id());
        $old=$plan['old'];
        $scope=$this->specificAirport();
        if ($scope!=='' && $scope!==Fids::airportOf($old['code'])) Fids::deny();
        $list='<p><strong>'.View::e($old['code']).'</strong></p><p class="fd-meta">'.$this->t('legacy_counter_instructions').'</p><dl>';
        $sections=['existing','create','unavailable','flights','screens','devices','notices','templates','conflicts'];
        foreach ($sections as $section) {
            $entries=[];
            foreach ($plan[$section] as $id=>$item) {
                $url=match($section){'flights'=>in_array($id,$plan['blocking_flights'],true)?'/flight':'/detail',
                    'conflicts'=>'/detail','screens'=>'/screens','notices'=>'/notices','templates'=>'/checkin-templates',default=>''};
                $params=$section==='templates'?['airline'=>$id,'terminal'=>dirname($old['code'])]:['id'=>$id];
                $entries[]=$url!==''?'<a href="'.View::e($this->url($url,$params)).'">'.View::e($item).'</a>':View::e($item);
            }
            $list.='<dt>'.$this->t('legacy_'.$section).'</dt><dd>'.($entries?implode(' · ',$entries):'—').'</dd>';
        }
        $list.='</dl>';
        if ($plan['create']) $list.=$this->form('prepare_legacy_counters',$old,'fd-row')
            .$this->field('confirm','checkbox',0,true,'confirm_lifecycle').$this->end('legacy_prepare');
        if ($old['availability']==='disabled' && $plan['ready_to_archive']) $list.='<p>'.$this->t('legacy_archive_done').'</p>';
        elseif ($plan['ready_to_archive']) $list.=$this->form('archive_legacy_counters',$old,'fd-row')
            .$this->field('confirm','checkbox',0,true,'confirm_lifecycle')
            .$this->field('confirm_delete','checkbox',0,true,'legacy_archive_confirm').$this->end('legacy_archive');
        else $list.='<p class="fd-meta">'.$this->t('legacy_archive_blocked').'</p>';
        return $this->section('legacy_counter_plan',$list.$this->link('/resources?kind=counter','back_cancel'));
    }

    private function noticeTargetSelect(string $name,array $options,array $selected): string {
        $selected=array_map('intval',$selected);
        $html='<label>'.$this->t($name).'<select data-notice-target size="5" multiple name="'.$name.'[]">';
        foreach ($options as $id=>$option) {
            if (!$id) continue;
            $parts=explode(' · ',$option);
            $airport=$parts[$name==='notice_devices'?1:0]??'';
            $html.='<option data-airport="'.View::e($airport).'" value="'.(int)$id.'"'.(in_array((int)$id,$selected,true)?' selected':'').'>'.View::e($option).'</option>';
        }
        return $html.'</select></label>';
    }
    private function settings(): string {
        $s=$this->section('settings',$this->form('settings',$this->op->settings).$this->resource('airport',true).$this->field('change_minutes','number').$this->end());
        $rows=[];
        foreach(Database::all($this->op->db,'SELECT * FROM fd_scopes ORDER BY account_id') as $r) {
            if ($this->specificAirport()!=='' && Fids::airportOf($r['gate'])!==$this->airport) continue;
            $rows[]=[(int)$r['account_id'],View::e($r['gate'])];
        }
        $storage='';
        if ($this->query('poster_inventory')==='1') {
            $storage='<dl>';
            foreach (FidsMedia::posterInventory($this->op->db) as $key=>$count) $storage.='<dt>'.$this->t($key).'</dt><dd>'.(int)$count.'</dd>';
            $storage.='</dl>';
        }
        $s.=$this->section('poster_inventory',$this->link('/settings?poster_inventory=1','poster_inventory')
            .'<p class="fd-meta">'.$this->t('poster_inventory_help').'</p>'
            .$storage);
        return $s.$this->section('scope',$this->table(['account','gate'],$rows).$this->form('scope').$this->field('account','number').$this->resource('gate',true,false,$this->specificAirport()).$this->field('grant','checkbox',1).$this->end());
    }
    private function audit(): string {
        $offset=50*(Fids::num($_GET['page']??1,1,10000)-1);
        $rows=[];
        $params=[];
        $where='';
        if ($this->specificAirport()!=='') {
            $where=" WHERE COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.airport')),''),
                SUBSTRING_INDEX(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.gate')),''),'/',1),
                SUBSTRING_INDEX(JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.code')),'/',1))=?";
            $params[]=$this->airport;
        }
        $logs=Database::all($this->op->db,"SELECT * FROM fd_audit$where ORDER BY id DESC LIMIT 51 OFFSET $offset",$params);
        foreach(array_slice($logs,0,50) as $r){
            $rows[]=[View::e($r['happened']),'#'.$r['actor'],$this->t($r['action']).' #'.$r['subject'],View::e($r['reason']),
              '<details><summary>'.$this->t('detail').'</summary><pre>'.View::e($r['before_json']."\n→\n".$r['after_json']).'</pre></details>'];
        }
        return $this->table(['updated_at','actor','actions','reason','detail'],$rows).$this->pages(count($logs)>50);
    }
    private function export(bool $template): never {
        $list=$template?[]:$this->flights($this->query('history')==='1');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="flights.csv"');
        $fp=fopen('php://output','wb');fputcsv($fp,Fids::CSV,',','"','');
        foreach(array_slice($list,0,25) as $r){
            $line=[];
            foreach(Fids::CSV as $k){$value=$k==='marketing'?Fids::json($r[$k]??[]):($k==='checkin'?Fids::json(FidsCheckin::stored($r)):(string)($r[$k]??''));$line[]=preg_match('/^[\s\x00-\x20]*[=+@-]/u',$value)?"'".$value:$value;}
            fputcsv($fp,$line,',','"','');
        }
        exit;
    }
    private function csv(array $preview=[]): string {
        $s=$this->link('/template','template');
        if($preview)$s.=$this->table(['number','origin','destination','state'],array_map(fn($r)=>[View::e($r['number']),View::e($r['origin']),View::e($r['destination']),$this->t($r['state'])],$preview));
        $s.=$this->form('import',array_intersect_key($_POST,array_flip(['csv','simulation'])),'panel').$this->field('csv','textarea',implode(',',Fids::CSV)."\n").$this->field('simulation','checkbox',0);
        if($preview)$s.=$this->field('confirm','checkbox',0,false,'confirm_import');
        return $s.$this->end($preview?'save':'preview','/flights');
    }
    public function dispatch(string $path,string $method): void {
        $this->path=$path;
        if ($path==='/pair-status') $this->pairStatus($method);
        if ($path==='/flight-suggestions') { $this->selectContext($path); $this->suggestions($method); }
        $links=['/'=>'dashboard','/flights'=>'flights','/resources'=>'resources','/screens'=>'screens','/notices'=>'notices','/history'=>'history','/settings'=>'settings','/audit'=>'audit','/checkin-templates'=>'checkin_templates'];
        $keys=$links+['/flight'=>'flight','/detail'=>'detail','/import'=>'import','/export'=>'export','/template'=>'template','/counter-conversion'=>'legacy_counter_plan'];
        $access=['/resources'=>'admin','/counter-conversion'=>'admin','/settings'=>'admin','/audit'=>'admin','/checkin-templates'=>'admin','/flight'=>'flight','/notices'=>'notice','/import'=>'import','/template'=>'import'];
        if(!isset($keys[$path])||!$this->op->permits($access[$path]??'view'))Fids::deny();
        $this->selectContext($path);
        header('X-WAPM-FIDS-Build: '.Fids::BUILD);
        $asset=View::e(Fids::ASSETS);
        $s='<link rel="stylesheet" href="/panel.css?v='.$asset.'"><script defer src="/panel.js?v='.$asset.'"></script>'
            .'<div class="fd" data-fids-build="'.View::e(Fids::BUILD).'"><div class="fd-top"><div><span class="eyebrow">WAPM FIDS</span><h1>'
            .$this->t($keys[$path]).'</h1></div><span class="badge">'.$this->t('role.'.$this->op->role).'</span></div>';
        $s.=$this->contextBar().'<button type="button" class="ops-toggle" aria-controls="ops-nav" aria-expanded="true" hidden>☰ '.$this->t('navigation').'</button><nav id="ops-nav" class="ledger-tabs" aria-label="'.$this->t('navigation').'">';
        $current=in_array($path,['/flight','/detail','/import'],true)?'/flights':$path;
        foreach($links as $url=>$key) {
            if($this->op->permits($access[$url]??'view'))
                $s.='<a href="'.View::e($this->url($url)).'"'.($current===$url?' aria-current="page"':'').'>'.$this->t($key).'</a>';
        }
        $s.='</nav>';
        $preview=[];
        if($method==='POST'){
            $this->auth->verifyCsrf();
            $task=Fids::text($_POST,'task');
            $input=$_POST;
            if ($this->query('airport')!=='') $input['workspace']=$this->airport;
            $result=null;
            try {
                $result=$this->op->change($task,$input);
            } catch (\InvalidArgumentException|\PDOException $error) {
                if ($error instanceof \PDOException && $error->getCode()!=='23000') throw $error;
                http_response_code($error instanceof \PDOException?409:422);
                $this->failedTask=$task;
                $this->preserved=array_filter($input,static fn($value)=>is_scalar($value) && mb_check_encoding((string)$value,'UTF-8'));
                if ($task==='resource' && isset($input['service_logos_present'])) {
                    $this->preserved['service_logos']=[];
                    foreach (array_slice(is_array($input['service_logos']??null)?$input['service_logos']:[],0,FidsMedia::SERVICE_LOGO_LIMIT,true) as $sid=>$mark) {
                        if (is_string($sid)&&preg_match('/^s-[a-f0-9]{20}$/D',$sid)&&is_array($mark)&&is_string($mark['name']??null)&&mb_check_encoding($mark['name'],'UTF-8'))
                            $this->preserved['service_logos'][$sid]=['name'=>mb_substr($mark['name'],0,60)];
                    }
                }
                $limits=FidsCheckin::limits($this->op);
                foreach (['screen_counters','notice_counters','notice_screens','notice_devices'] as $name) {
                    if (is_array($input[$name]??null)) $this->preserved[$name]=array_values(array_filter(array_slice($input[$name],0,$limits['counters']),is_string(...)));
                }
                $checkin=$input['checkin']??null;
                if (is_string($checkin) && strlen($checkin)<=FidsCheckin::JSON_LIMIT) $checkin=json_decode($checkin,true,12);
                if (is_array($checkin)) {
                    $this->preserved['checkin']=[];
                    foreach (array_slice($checkin,0,$limits['groups']) as $item) {
                        if (!is_array($item)) continue;
                        $row=array_filter(array_intersect_key($item,array_flip(['service','state','name_en','name_it','name_zh','start','end','service_logo'])),is_string(...));
                        $row['counters']=array_values(array_filter(array_slice(is_array($item['counters']??null)?$item['counters']:[],0,$limits['counters']),is_string(...)));
                        $this->preserved['checkin'][]=$row;
                    }
                }
                if ($task==='flight' && is_array($input['marketing']??null)) {
                    $this->preserved['marketing']=[];
                    foreach (array_slice($input['marketing'],0,FidsCodeshare::LIMIT) as $item) {
                        if (!is_array($item)) continue;
                        $row=[];
                        foreach (['airline'=>12,'number'=>24] as $key=>$length) {
                            if (is_string($item[$key]??null) && mb_check_encoding($item[$key],'UTF-8'))
                                $row[$key]=mb_substr($item[$key],0,$length);
                        }
                        $this->preserved['marketing'][]=$row;
                    }
                }
                $msg=$error instanceof \PDOException?I18n::t('fids.conflict'):$error->getMessage();
                $s.='<p class="notice fd-error" role="alert">'.View::e($msg).'</p>';
            }
            if (!$this->failedTask) {
                if (in_array($task,['issue','regenerate'],true)) {
                    // The wizard's regenerate form must carry the serial of the committed issue.
                    $this->op->settings['serial_no']++;
                    $s.=$this->pairingWizard($result);
                } elseif ($task==='notice'&&!empty($input['scope_preview'])) {
                    $s.='<p class="notice" role="status">'.$this->t('notice_scope_draft').'</p>';
                } elseif ($task==='import'&&empty($_POST['confirm'])) {
                    $preview=$result;
                } elseif ($task==='resource_range'&&empty($_POST['confirm'])) {
                    $this->rangePreview=$result;
                } else {
                    $url=match($task){
                        'flight','operate'=>$this->url('/detail',['id'=>$result]),
                        'resource','resource_range'=>$this->url('/resources',$this->resourceFilters(Fids::text($_POST,'kind')?:'counter')),
                        'batch','import'=>$this->url('/flights',array_diff_key($_GET,['id'=>true])),
                        'notice','notice_stop'=>$this->url('/notices'),
                        'prepare_legacy_counters','archive_legacy_counters'=>$this->url('/counter-conversion',['id'=>(int)$input['id']]),
                        'checkin_template'=>$this->url('/checkin-templates',['airline'=>(int)$input['id'],'terminal'=>$input['template_terminal']]),
                        'screen','screen_sync','screen_archive','screen_delete','screen_restore','screen_toggle'=>$this->consoleUrl([],'#fd-screens'),
                        'revoke','unpair','device_reassign','device_detach','device_pause','device_resume','device_archive','device_delete'=>$this->consoleUrl([],'#fd-devices'),
                        default=>$this->url('/settings')
                    };
                    header('Location: '.$url,true,303);return;
                }
            }
        } elseif ($method!=='GET') Fids::deny();
        $s.=match($path){
            '/'=>$this->dashboard(),'/flights','/history'=>$this->listing($path==='/history'),'/flight'=>$this->edit(),
            '/detail'=>$this->detail(),'/resources'=>$this->resources(),'/screens'=>$this->displays(),
            '/counter-conversion'=>$this->legacyCounterView(),'/notices'=>$this->notices(),'/settings'=>$this->settings(),'/audit'=>$this->audit(),'/checkin-templates'=>$this->checkinTemplates(),
            '/import'=>$this->csv($preview),'/export','/template'=>$this->export($path==='/template')
        };
        View::page(I18n::t('fids.'.$keys[$path]),$s.'</div>',$this->user,$this->config,'fids');
    }
}
