<?php
declare(strict_types=1);
namespace Wapm;

use DateTimeZone;

trait FidsResourcePanel {
    private function serviceLogoEditor(array $resource): string {
        $row=function(string $id,array $item): string {
            $logo=$item['logo']??'';
            return '<div class="fd-service-logo-row" data-service-logo-row data-id="'.View::e($id).'"><div class="fd-service-logo-preview">'
                .(FidsMedia::isLogo($logo)?'<img alt="" src="'.View::e($logo).'">':'<span>'.$this->t('service_logo_none').'</span>')
                .'</div><div class="fd-service-logo-fields"><label>'.$this->t('service_logo_name').'<input type="text" required maxlength="60" data-mark-name name="service_logos['.View::e($id).'][name]" value="'.View::e($item['name']??'').'"></label>'
                .'<label>'.$this->t('choose_logo').'<input type="file" data-mark-file name="service_logo_'.View::e($id).'" accept="image/png,image/jpeg,image/svg+xml,.png,.jpg,.jpeg,.svg"'.($logo===''?' required':'').'></label></div>'
                .'<button type="button" class="button fd-boarding-remove" data-mark-remove>'.$this->t('service_logo_remove').'</button></div>';
        };
        $html='<fieldset class="fd-edit-group fd-service-logo-library" data-service-logo-library data-limit="'.FidsMedia::SERVICE_LOGO_LIMIT.'"><legend>'.$this->t('service_logo_library').'</legend>'
            .'<p class="fd-meta">'.$this->t('service_logo_help').'</p>'.$this->hidden('service_logos_present',1).'<div data-mark-rows>';
        $logos=$resource['service_logos']??[];
        if ($this->failedTask==='resource'&&isset($this->preserved['service_logos'])) {
            $pending=[];
            foreach ($this->preserved['service_logos'] as $sid=>$mark) $pending[$sid]=$mark+($logos[$sid]??[]);
            $logos=$pending;
        }
        foreach ($logos as $id=>$item) $html.=$row($id,$item);
        return $html.'</div><template>'.$row('new',[]).'</template><div class="fd-actions"><button type="button" class="button" data-mark-add>'.$this->t('service_logo_add').'</button></div></fieldset>';
    }


    private function resourceFilters(string $kind): array {
        return array_filter([
            'kind'=>$kind, 'terminal'=>$this->query('terminal'),
            'availability'=>$this->query('availability'), 'q'=>$this->query('q'),
        ],static fn($value)=>$value!=='');
    }

    private function resources(): string {
        $resource=$this->id()?$this->op->row('resources',$this->id()):[];
        $kind=Fids::opt($resource['kind']??($this->query('kind')?:'airport'),Fids::KINDS);
        $global=in_array($kind,['airport','airline'],true);
        $parented=!$global && $kind!=='terminal';
        $airport=$this->specificAirport();
        $base=$this->resourceFilters($kind);
        $back=$this->url('/resources',$base);

        if ($resource || $this->query('add')==='1' || $this->failedTask==='resource') {
            return $this->resourceEditor($kind,$resource,$back);
        }
        if ($parented && ($this->query('range')==='1' || $this->failedTask==='resource_range')) {
            return $this->rangeEditor($back,$kind);
        }

        $html='<div class="fd-library">';
        foreach (['library'=>['airport','airline'],'local_resources'=>['terminal','gate','counter','belt']] as $group=>$types) {
            $html.='<nav aria-label="'.$this->t($group).'" class="fd-subnav"><span>'.$this->t($group).'</span>';
            foreach ($types as $type) {
                $html.='<a href="'.View::e($this->url('/resources',['kind'=>$type])).'"'
                    .($kind===$type?' aria-current="page"':'').'>'.$this->t($type).'</a>';
            }
            $html.='</nav>';
        }
        $html.='</div>';
        $items=$this->op->catalog[$kind]??[];
        $filters=$_GET;
        $matches=[];
        foreach ($items as $item) {
            $code=$item['code'];
            if (!$global && $airport!=='' && Fids::airportOf($code)!==$airport) continue;
            $matches[]=$item;
        }
        $rows=[];
        foreach ($matches as $item) {
            $code=$item['code'];
            $owner=$global?'':Fids::airportOf($code);
            if ($parented && $this->query('terminal')!=='' && dirname($code)!==$this->query('terminal')) continue;
            if ($this->query('availability')!=='' && $item['availability']!==$this->query('availability')) continue;
            $q=$this->query('q');
            if ($q!=='' && mb_stripos(basename($code).' '.$this->name($item).' '.($item['zone_area']??''),$q)===false) continue;
            $cells=[View::e(basename($code)),View::e($this->name($item))];
            if (!$global) $cells[]=View::e($owner);
            if ($parented) {
                $terminal=$this->op->catalog['terminal'][dirname($code)]??null;
                $cells[]=View::e($terminal?$this->name($terminal):basename(dirname($code)));
                $cells[]=View::e(($item['zone_area']??'')?:'—');
            }
            if ($kind==='airport') $cells[]=View::e($item['zone']);
            if ($kind==='airline') $cells[]=View::e(($item['icao']??'')?:'—');
            $cells[]='<span class="fd-state '.View::e($item['availability']).'">'.$this->t($item['availability']).'</span>'
                .($item['availability']==='enabled' && !$this->op->available($kind,$code)?'<small>'.$this->t('parent_unavailable').'</small>':'');
            $actions=$this->link($this->url('/resources',$base+['id'=>$item['id']]),'edit');
            if ($kind==='counter' && preg_match('/^[A-Z]*[0-9]+-[A-Z]*[0-9]+$/D',basename($item['code'])))
                $actions.=$this->link('/counter-conversion?id='.$item['id'],'legacy_counter_plan');
            $cells[]=$actions;
            $rows[]=$cells;
        }
        $html.='<div class="fd-heading"><div><h2>'.$this->t($kind).'</h2><p class="fd-meta">'
            .View::e(I18n::t('fids.row_count',null,['count'=>count($rows)])).(!$global && $airport!==''?' · '.View::e($airport):'')
            .'</p></div><div class="fd-actions">'.$this->link($this->url('/resources',$base+['add'=>1]),'new_'.$kind,true)
            .($parented?$this->link($this->url('/resources',$base+['range'=>1]),'range_'.$kind.'s'):'').'</div></div>';
        $this->fields=$filters;
        $html.='<form class="fd-row fd-inline-filter">'.$this->hidden('kind',$kind).$this->hidden('airport',$this->airport);
        $html.=$this->field('q','search','',false,'search_number');
        if ($parented) $html.=$this->resource('terminal',false,false,$airport);
        $html.=$this->field('availability',$this->opts(['enabled','maintenance','disabled'],true)).$this->end('filter',$this->url('/resources',['kind'=>$kind]));
        $columns=['identifier_'.$kind,'resource_name'];
        if (!$global) $columns[]='airport';
        if ($parented) array_push($columns,'terminal','zone_area');
        if ($kind==='airport') $columns[]='zone';
        if ($kind==='airline') $columns[]='icao';
        array_push($columns,'availability','actions');
        $html.=$rows?$this->table($columns,$rows):'<div class="fd-empty">'.$this->t($matches?'no_filter_results':'no_resources').'</div>';
        if ($kind==='gate' && $rows) $html.=$this->gatePlans($airport,$this->query('terminal'));
        return $html;
    }

    private function gatePlans(string $airport,string $terminal): string {
        $plans=[];
        $params=[];
        $condition='';
        if ($airport!=='') { $condition=' AND airport=?'; $params[]=$airport; }
        foreach(Database::all($this->op->db,"SELECT gate,id,number,scheduled,simulation FROM fd_flights
            WHERE gate<>'' AND archived=0 AND state NOT IN ('cancelled','departed','arrived','diverted')
            AND scheduled BETWEEN UTC_TIMESTAMP()-INTERVAL 1 HOUR AND UTC_TIMESTAMP()+INTERVAL 24 HOUR".$condition.' ORDER BY scheduled',$params) as $flight) {
            $plans[$flight['gate']][]='<a href="'.View::e($this->url('/detail',['id'=>$flight['id']])).'">'.View::e($flight['number'].($flight['simulation']?' · DEMO':'')).'</a>';
        }
        $screens=[];
        foreach ($this->screens() as $item) if ($item['gate']) $screens[$item['gate']][]=View::e($item['name']);
        $scopes=[];
        foreach (Database::all($this->op->db,'SELECT account_id,gate FROM fd_scopes') as $scope)
            $scopes[$scope['gate']][]='#'.(int)$scope['account_id'];
        $rows=[];
        foreach (array_unique([...array_keys($plans),...array_keys($screens),...array_keys($scopes)]) as $gate) {
            if ($airport!=='' && Fids::airportOf($gate)!==$airport) continue;
            if ($terminal!=='' && dirname($gate)!==$terminal) continue;
            $rows[]=[View::e(basename($gate)),View::e(dirname($gate)),implode(' · ',$plans[$gate]??['—']),
                implode(' · ',$screens[$gate]??['—']),implode(', ',$scopes[$gate]??['—'])];
        }
        return $rows?'<details class="fd-plan"><summary>'.$this->t('gate_usage').'</summary>'
            .$this->table(['gate','terminal','upcoming','screens','scope'],$rows).'</details>':'';
    }

    private function resourceEditor(string $kind,array $resource,string $back): string {
        $local=!in_array($kind,['airport','airline'],true);
        if ($resource) {
            if ($local) $resource['airport']=Fids::airportOf($resource['code']);
            $resource['code']=basename($resource['code']);
        } elseif ($local) {
            $resource=['airport'=>$this->specificAirport(),'terminal'=>$this->query('terminal')];
        }
        $html=$this->form('resource',$resource,'fd-editor-form fd-resource-editor').$this->hidden('kind',$kind);
        $basic='';
        if ($local) {
            if ($this->id()) {
                $basic.=$this->hidden('airport',$resource['airport']).$this->hidden('terminal',$resource['terminal']??'')
                    .'<p class="wide fd-meta">'.View::e($resource['terminal']??$resource['airport']).' · '.$this->t($kind==='counter'?'rename_help':'immutable_resource').'</p>';
            } else {
                $basic.=$this->resource('airport',true,true,$this->specificAirport());
                if ($kind!=='terminal') {
                    $basic.=$this->resource('terminal',false,true,$this->specificAirport())
                        .'<p class="wide fd-meta">'.$this->t('main_hint').'</p>';
                }
            }
        }
        $basic.=$this->field('code','text','',true,'identifier_'.$kind,$this->id() && $kind!=='counter'?' readonly':'')
            .$this->field('name','text','',!$local,$local?'display_name':null)
            .$this->field('availability',$this->opts(['enabled','maintenance','disabled']));
        if ($kind==='airport') {
            $basic.=$this->field('city','text','',true).$this->field('zone','text','Europe/Rome',true,null,' list="fd-timezones" autocomplete="off"')
                .'<datalist id="fd-timezones">'.implode('',array_map(fn($zone)=>'<option value="'.View::e($zone).'">',DateTimeZone::listIdentifiers())).'</datalist>';
        }
        if (in_array($kind,['gate','counter','belt'],true)) $basic.=$this->field('zone_area');
        if ($kind==='counter') $basic.=$this->field('counter_group');
        if ($kind==='airline') $basic.=$this->field('icao');
        $html.=$this->editGroup('resource_identity',$basic);
        if ($this->id() && ($local || $kind==='airport')) {
            $code=$local
                ? ($kind==='terminal'?$resource['airport']:$resource['terminal']).'/'.$resource['code']
                : $resource['code'];
            $flightField=in_array($kind,['airport','gate'],true)?$kind:"JSON_UNQUOTE(JSON_EXTRACT(payload,'$.$kind'))";
            $flights=Database::one($this->op->db,"SELECT COUNT(*) AS n FROM fd_flights
                WHERE $flightField=? AND archived=0 AND state NOT IN ('cancelled','departed','arrived','baggage','diverted')
                AND scheduled>=UTC_TIMESTAMP()-INTERVAL 1 DAY",[$code]);
            $screens=Database::one($this->op->db,"SELECT COUNT(*) AS n FROM fd_screens
                WHERE enabled=1 AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.$kind'))=?",[$code]);
            $html.='<p class="wide notice">'.$this->t('status_impact').' '
                .View::e(I18n::t('fids.status_usage',null,['flights'=>$flights['n'],'screens'=>$screens['n']])).'</p>';
        }
        $names=$this->field('name_zh').$this->field('name_it');
        if ($kind==='airport') $names.=$this->field('city_zh').$this->field('city_it');
        $html.=$this->editGroup('localized_names',$names);
        if ($kind==='airport') {
            $basicLogo='<label>'.ui('Airport logo','机场标志','Logo aeroporto').'<input type="file" name="airport_logo" accept="image/png,image/jpeg,image/svg+xml"><small>PNG / JPEG / SVG · 512 KiB</small></label>';
            if(!empty($resource['airport_logo']))$basicLogo.='<img class="ce-logo" alt="" src="'.View::e($resource['airport_logo']).'"><label><input type="checkbox" name="remove_airport_logo" value="1">'.ui('Remove logo','删除标志','Rimuovi logo').'</label>';
            $html.=$this->editGroup('localized_names',$basicLogo);
        }
        if ($kind==='airport') $html.=$this->editGroup('resource_details',$this->field('icao').$this->field('country'));
        if ($kind==='airline') {
            $html.=$this->serviceLogoEditor($resource);
            $html.=$this->editGroup('boarding_configuration',
                $this->field('boarding_layout',$this->opts(['classic','split']),'classic')
                .$this->boardingEditor($resource,true));
            $logo=$resource['logo']??'';
            $info=FidsMedia::logoInfo($logo);
            $code=View::e($resource['code']??'');
            $current=$info?'<img alt="" src="'.View::e($logo).'">':'<span class="fd-logo-code">'.$code.'</span>';
            $meta=$info?View::e(implode(' · ',array_filter([$info[0],number_format($info[1]/1024,1).' KiB',$info[2]]))):$this->t('logo_default');
            $html.='<fieldset class="fd-edit-group fd-logo" data-logo-form><legend>'.$this->t('logo').'</legend>'
                .'<div class="fd-logo-grid"><div><strong>'.$this->t('current_logo').'</strong><div class="fd-logo-frame">'.$current.'</div><small>'.$meta.'</small></div>'
                .'<div data-logo-new hidden><strong>'.$this->t('replacement_logo').'</strong><div class="fd-logo-frame"><img alt="" data-logo-preview></div></div></div>'
                .'<label class="fd-logo-upload" data-logo-drop><strong>'.$this->t('choose_logo').'</strong>'
                .'<input type="file" accept="image/png,image/jpeg,image/svg+xml,.png,.jpg,.jpeg,.svg" name="logo" aria-describedby="fd-logo-help">'
                .'<small id="fd-logo-help">'.$this->t('logo_help').'</small></label>'
                .'<div class="fd-actions"><button type="button" class="button" data-logo-theme aria-pressed="false">'.$this->t('logo_dark_preview').'</button>'
                .'<button type="button" class="button" data-logo-clear hidden>'.$this->t('clear_selection').'</button></div>'
                .($info?$this->field('remove_logo','checkbox',0,false,'logo_remove'):'')
                .'<p class="fd-meta" role="status" data-logo-status data-error="'.$this->t('logo_invalid_data').'" data-size="'.$this->t('logo_too_large').'" data-format="'.$this->t('logo_format').'"></p></fieldset>';
        }
        $html.=$this->editGroup('remarks',$this->field('remarks','textarea','',false,'remarks',' maxlength="250"'));
        return $this->section($this->id()?'edit':'new_'.$kind,$html.$this->end('save',$back));
    }

    private function rangeEditor(string $back,string $kind): string {
        $values=['airport'=>$this->specificAirport(),'terminal'=>$this->query('terminal')];
        if ($this->rangePreview) $values=array_intersect_key($_POST,array_flip(['airport','terminal','range_from','range_to']))+$values;
        $html=$this->form('resource_range',$values,'fd-grid fd-range').$this->hidden('kind',$kind);
        $html.=$this->resource('airport',true,true,$this->specificAirport()).$this->resource('terminal',false,true,$this->specificAirport())
            .$this->field('range_from','text','',true).$this->field('range_to','text','',true)
            .'<p class="wide fd-meta">'.$this->t('main_hint').'</p>';
        if ($this->rangePreview) {
            $html.='<p class="wide notice">'.View::e(implode(' · ',$this->rangePreview)).'</p>'
                .$this->field('confirm','checkbox',0,true,'confirm_range');
        }
        return $this->section('range_'.$kind.'s',$html.$this->end($this->rangePreview?'save':'preview',$back));
    }
}
