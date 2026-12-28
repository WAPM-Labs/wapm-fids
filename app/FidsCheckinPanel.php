<?php
declare(strict_types=1);
namespace Wapm;

trait FidsCheckinPanel {
    private function counterPicker(string $name,array $selected,string $airport=''): string {
        $options='';
        $regions=[];
        foreach ($this->op->catalog['counter']??[] as $code=>$row) {
            if ($airport!=='' && Fids::airportOf($code)!==$airport) continue;
            $chosen=in_array($code,$selected,true);
            if (!$chosen && !$this->op->available('counter',$code)) continue;
            $region=$row['zone_area']??'';
            if ($region!=='') $regions[$region]=$region;
            $options.='<option value="'.View::e($code).'" data-counter-area="'.View::e($region).'"'
                .($chosen?' selected':'').'>'.View::e(basename($code).($region!==''?' · '.$region:'')).'</option>';
        }
        $area='<option value="">'.$this->t('counter_all').'</option>';
        foreach ($regions as $region) $area.='<option value="'.View::e($region).'">'.View::e($region).'</option>';
        return '<div class="fd-counter-picker wide" data-counter-picker data-missing="'.$this->t('counter_missing')
             .'" data-limit="'.$this->t('counter_limit').'" data-max-counters="'.FidsCheckin::limits($this->op)['counters'].'"><div class="fd-picker-tools"><label>'.$this->t('counter_search')
            .'<input type="search" data-counter-search></label><label>'.$this->t('zone_area')
            .'<select data-counter-area>'.$area.'</select></label><label>'.$this->t('counter_range')
            .'<input type="text" data-counter-range placeholder="1–5, 8, A01–A15"></label>'
            .'<button type="button" class="button" data-range-add>'.$this->t('counter_range_add').'</button></div>'
            .'<label>'.$this->t('counter_resources').'<select name="'.View::e($name).'" data-counter-list multiple size="7">'.$options.'</select></label>'
            .'<div class="fd-actions"><button type="button" class="button" data-counter-all>'.$this->t('counter_all_filtered').'</button>'
            .'<button type="button" class="button" data-counter-clear>'.$this->t('clear_selection').'</button></div>'
            .'<p class="fd-counter-preview fd-meta" aria-live="polite" data-counter-preview>'.View::e(count($selected).' · '.FidsCheckin::label($selected)).'</p></div>';
    }

    private function serviceOptions(bool $custom=true): array {
        $options=[];
        foreach (FidsCheckin::SERVICES as $service) {
            if ($custom || $service!=='custom') $options[$service]=I18n::t('fids.service_'.$service);
        }
        return $options;
    }

    private function checkinEditor(array $groups,string $airport='',bool $template=false,string $carrier=''): string {
        if (in_array($this->failedTask,['flight','checkin_template'],true) && isset($this->preserved['checkin']))
            $groups=$this->preserved['checkin'];
        elseif ($this->failedTask==='flight' && !empty($this->preserved['checkin_present'])) $groups=[];
        $row=function (array $group,string $index) use ($airport,$template): string {
            $base='checkin['.$index.']';
            $service=$group['service']??'all';
            $html='<fieldset class="fd-counter-group fd-edit-group" data-checkin-row><legend>'.$this->t('checkin_assignment').'</legend>'
                .$this->counterPicker($base.'[counters][]',$group['counters']??[],$airport).'<div class="fd-grid">';
            foreach (['service'=>$this->serviceOptions(),'state'=>$this->opts(FidsCheckin::STATES)] as $key=>$values) {
                $html.='<label>'.$this->t($key==='state'?'status':'checkin_service').'<select name="'.$base.'['.$key.']" data-checkin-'.$key.'>';
                foreach ($values as $value=>$label) $html.='<option value="'.View::e($value).'"'
                    .($value===($group[$key]??($key==='service'?'all':'open'))?' selected':'').'>'.View::e($label).'</option>';
                $html.='</select></label>';
            }
            $html.=$this->serviceLogoSelect($base.'[service_logo]',$group['service_logo']??'');
            foreach (['en','zh','it'] as $lang) $html.='<label data-custom-service'.($service!=='custom'?' hidden':'').'>'
                .$this->t('name_'.$lang).'<input maxlength="60" name="'.$base.'[name_'.$lang.']" value="'
                .View::e($group['name_'.$lang]??$group['names'][$lang]??'').'"></label>';
            if (!$template) foreach (['start','end'] as $field)
                $html.='<label>'.$this->t('checkin_'.$field).'<input type="datetime-local" name="'.$base.'['.$field.']" value="'
                    .View::e($group[$field]??'').'"></label>';
            return $html.'</div><button type="button" class="button" data-checkin-remove>'.$this->t('marketing_remove').'</button></fieldset>';
        };
        $html='<fieldset class="wide fd-checkin-editor fd-edit-group" data-checkin-editor data-mark-catalog="'.$this->serviceLogoCatalog().'" data-mark-carrier="'.View::e($carrier).'" data-max-groups="'.FidsCheckin::limits($this->op)['groups'].'"><legend>'.$this->t($template?'checkin_templates':'checkin_assignments').'</legend>'
            .'<p class="fd-meta">'.$this->t($template?'checkin_template_help':'checkin_help').'</p>'
            .$this->hidden('checkin_present',1).'<div data-checkin-rows>';
        foreach (array_values($groups?:[[]]) as $index=>$group) $html.=$row($group,(string)$index);
        return $html.'</div><template data-checkin-template>'.$row([],'row').'</template>'
            .'<button type="button" class="button" data-checkin-add>'.$this->t('checkin_add_group').'</button>'
            .(!$template?$this->field('apply_checkin_template','checkbox',0,false,'checkin_apply_template'):'').'</fieldset>';
    }

    private function checkinTemplates(): string {
        $id=Fids::num($_GET['airline']??0,0);
        $terminal=$this->query('terminal');
        $this->fields=['airline'=>$id,'terminal'=>$terminal];
        $airlines=[''=>'—'];
        foreach ($this->op->catalog['airline']??[] as $code=>$airline) $airlines[$airline['id']]=$code.' · '.$this->name($airline);
        $selector='<form class="fd-grid">'.$this->hidden('airport',$this->airport)
            .$this->field('airline',$airlines,'',true).$this->resource('terminal',true,true,$this->specificAirport())
            .$this->end('edit');
        if (!$id || $terminal==='') return $this->section('checkin_templates',$selector);
        $this->op->ref('terminal',$terminal);
        if ($this->specificAirport()!=='' && Fids::airportOf($terminal)!==$this->airport) Fids::deny();
        $airline=$this->op->row('resources',$id);
        if ($airline['kind']!=='airline') Fids::deny();
        return $this->section('checkin_templates',$selector.$this->form('checkin_template',$airline,'fd-editor-form fd-grid')
            .$this->hidden('template_terminal',$terminal).$this->checkinEditor($airline['checkin_templates'][$terminal]??[],Fids::airportOf($terminal),true,$airline['code'])
            .$this->end());
    }
}
