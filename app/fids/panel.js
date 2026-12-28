'use strict';
(() => {
  const localFields = ['terminal', 'gate', 'counter', 'belt'];
  const modeTarget = {gate: 'gate', checkin: 'counter', claim: 'belt'};
  const control = (form, name) => form.elements.namedItem(name);

  function markOptions(form,owner){
    const library=form.querySelector('[data-service-logo-library]');
    if(library) return [...library.querySelectorAll('[data-service-logo-row]')].map(row=>[row.dataset.id,row.querySelector('[data-mark-name]').value.trim()||'…']);
    const carrier=owner.dataset.markCarrier||control(form,'operator')?.value||control(form,'airline')?.value||control(form,'brand')?.value||'';
    const catalog=JSON.parse(owner.dataset.markCatalog||'{}');
    return Object.entries(catalog[carrier]||{});
  }
  function markSelect(select,form,owner,selected){
    select.replaceChildren(new Option(select.dataset.none,''));
    for(const [id,name] of markOptions(form,owner))select.add(new Option(name,id));
    select.value=selected||'';
    if(select.selectedIndex<0)select.value='';
    return select.value;
  }
  function setupMarkLibrary(editor){
    const list=editor.querySelector('[data-mark-rows]'),add=editor.querySelector('[data-mark-add]'),form=editor.closest('form');
    const changed=()=>{add.disabled=list.children.length>=Number(editor.dataset.limit);form.dispatchEvent(new Event('fd-service-marks'));};
    add.addEventListener('click',()=>{
      if(add.disabled)return;
      const row=editor.querySelector('template').content.firstElementChild.cloneNode(true);
      const id='s-'+Array.from(crypto.getRandomValues(new Uint8Array(10)),b=>b.toString(16).padStart(2,'0')).join('');
      row.dataset.id=id;row.querySelector('[data-mark-name]').name='service_logos['+id+'][name]';row.querySelector('[data-mark-file]').name='service_logo_'+id;
      list.append(row);changed();row.querySelector('[data-mark-name]').focus();
    });
    list.addEventListener('input',event=>{if(event.target.matches('[data-mark-name]'))changed();});
    list.addEventListener('click',event=>{
      const remove=event.target.closest('[data-mark-remove]');if(!remove)return;
      const row=remove.closest('[data-service-logo-row]');const img=row.querySelector('img');if(img?.src.startsWith('blob:')) URL.revokeObjectURL(img.src);
      row.remove();changed();add.focus();
    });
    list.addEventListener('change',event=>{
      if(!event.target.matches('[data-mark-file]'))return;
      const row=event.target.closest('[data-service-logo-row]'),frame=row.querySelector('.fd-service-logo-preview'),file=event.target.files?.[0];
      if(!file)return;
      const old=frame.querySelector('img');if(old?.src.startsWith('blob:'))URL.revokeObjectURL(old.src);
      const img=document.createElement('img');img.alt='';img.src=URL.createObjectURL(file);frame.replaceChildren(img);
    });
    changed();
  }

  function show(field, visible, required = false, clear = true) {
    if (!field || field.type === 'hidden') return;
    const label = field.closest('label');
    if (!label) return;
    label.hidden = !visible;
    field.disabled = !visible;
    field.required = visible && required;
    if (!visible && clear) {
      if (field.type === 'checkbox') field.checked = false;
      else field.value = '';
    }
  }

  function restrictOptions(select, accepts) {
    if (!(select instanceof HTMLSelectElement)) return;
    for (const option of select.options) {
      option.hidden = option.disabled = option.value !== '' && !accepts(option.value);
    }
    if (select.selectedOptions[0]?.disabled) select.value = '';
  }

  function setupForm(form) {
    const task = control(form, 'task')?.value;
    const find = name => control(form, name);
    const mode = find('mode');
    const refresh = find('refresh');
    const syncPolicy = find('sync_policy');
    const terminalBlank=find('terminal')?.querySelector?.('option[value=""]');
    if(terminalBlank) terminalBlank.dataset.label=terminalBlank.textContent;
    const directionsBox = form.closest('[data-directions]');
    const states = directionsBox ? JSON.parse(directionsBox.dataset.directions) : null;

    function update() {
      const airport = find('operating_airport')?.value || find('airport')?.value || '';
      const anyAirport = airport === '*' || (form.classList.contains('fd-flight-filter') && airport === '');
      const direction = find('direction')?.value;
      const departure = direction === 'departure';

      if (states) {
        const activeStates = states[direction];
        restrictOptions(find('state'), value => activeStates.includes(value));
        if (!find('state').value) find('state').value = 'scheduled';
        const local = find(departure ? 'origin' : 'destination');
        const other = find(departure ? 'destination' : 'origin');
        show(local, false);
        show(other, true, true);
        restrictOptions(other, value => value !== airport);
        show(find('counter'), departure && !form.querySelector('[data-checkin-editor]'), false, false);
        show(find('belt'), !departure);
        for (const key of ['board_time','board_start','board_end','template']) show(find(key), departure);
        if (!find('template').value) find('template').value = 'priority';
        const custom=departure && find('template').value === 'custom';
        show(find('boarding_layout'),departure,false,false);
        const editor=form.querySelector('[data-boarding-editor]');
        if(editor){editor.hidden=!custom;editor.disabled=!custom;}
        find('std').required = departure;
        find('sta').required = !departure;
      }

      if (mode && task === 'screen') {
        show(refresh, syncPolicy?.value === 'custom', true, false);
        const target = modeTarget[mode.value];
        const counterPicker = form.querySelector('[data-screen-counter]');
        if (counterPicker) {
          counterPicker.hidden = mode.value !== 'checkin';
          for (const field of counterPicker.querySelectorAll('input,select,button')) field.disabled = counterPicker.hidden;
        }
        for (const key of ['gate','counter','belt']) show(find(key), key === target && (key !== 'counter' || !counterPicker), key === target, false);
        show(find('brand'), ['checkin','standby'].includes(mode.value), false, false);
        show(find('display_service'), mode.value === 'checkin', false, false);
        const mark=find('display_service_logo'),markBox=mark?.closest('[data-mark-catalog]');
        if(markBox){
          const visible=mode.value==='checkin'&&Boolean(find('brand').value);
          markBox.hidden=!visible;mark.disabled=!visible;
          markSelect(mark,form,markBox,visible?(mark.dataset.selected??mark.value):'');delete mark.dataset.selected;
        }
        find('terminal').required = Boolean(target);
        const terminalSet=form.querySelector('[data-screen-terminal-set]');
        if (terminalSet) {
          const multi=terminalSet.querySelector('select');
          terminalSet.hidden=!['departures','arrivals'].includes(mode.value)||Boolean(find('terminal').value);
          multi.disabled=terminalSet.hidden;
          for (const option of multi.options) {
            option.hidden=option.disabled=option.value.split('/')[0]!==airport;
            if(option.disabled)option.selected=false;
          }
        }
        const blank=find('terminal').querySelector('option[value=""]');
        if(blank) blank.textContent=target?'—':blank.dataset.label||blank.textContent;
        for (const key of ['flight_seconds','slide_seconds']) show(find(key), mode.value==='gate', true, false);
        const help=form.querySelector('.fd-rotation-help');
        if(help) help.hidden=mode.value!=='gate';
      }
      if (task === 'notice') {
        const audience=find('audience').value, local=audience==='local', geographic=audience!=='global';
        show(find('target_mode'),local,false,false);
        form.querySelector('.fd-notice-audience')?.classList.toggle('is-global',!local);
        const scope = form.querySelector('[data-notice-scope]');
        if (scope) scope.textContent = scope.dataset[audience];
        const targets = form.querySelector('[data-notice-local]');
        if (targets) {
          targets.hidden = !local;
          for (const field of targets.querySelectorAll('input,select,button')) field.disabled = !local;
        }
        if (find('any_target')) {
          find('any_target').closest('.fd-target').hidden = !local;
          find('any_target').disabled = !local;
        }
        for (const key of ['airport', ...localFields, 'screen', 'flight']) {
          if (local || (geographic && ['airport','terminal'].includes(key))) show(find(key), true, key === 'airport',false);
          else {
            show(find(key), false, false, false);
          }
        }
        const isPoster=find('style').value==='poster';
        const isSlide=isPoster||find('style').value==='slide';
        const poster=find('poster');
        show(poster,isPoster,isPoster&&!poster?.dataset.existing);
        show(find('priority'),!isSlide);
        show(find('confirm'), Boolean(find('priority')?.checked), true);
      }
      if (task === 'flight' || task === 'operate') {
        show(find('confirm'), find('state')?.value === 'cancelled', true);
      }
      const terminal = find('terminal');
      if (terminal instanceof HTMLSelectElement) {
        restrictOptions(terminal, value => anyAirport || Boolean(airport) && value.split('/')[0] === airport);
        const terminalSet=form.querySelector('[data-screen-terminal-set]');
        if(terminalSet && mode) {
          terminalSet.hidden=!['departures','arrivals'].includes(mode.value)||Boolean(terminal.value);
          terminalSet.querySelector('select').disabled=terminalSet.hidden;
        }
      }
      for (const key of localFields.slice(1)) {
        const field = find(key);
        if (!field) continue;
        const filterWithoutTerminal = !terminal?.value && form.classList.contains('fd-flight-filter');
        restrictOptions(field, value => filterWithoutTerminal
          ? (anyAirport || value.split('/')[0] === airport)
          : Boolean(terminal?.value) && value.slice(0, value.lastIndexOf('/')) === terminal.value);
      }
      if (task === 'notice' && find('audience').value === 'local') {
        const meta=form.querySelector('[data-notice-profile-meta]');
        const profiles=JSON.parse(meta?.dataset.noticeProfileMeta||'{}');
        const devices=JSON.parse(meta?.dataset.noticeDeviceMeta||'{}');
        const targetMode=find('target_mode')?.value||'';
        const selectedTerminal=terminal?.value||'';
        const eligible=profile=>profile && profile.airport===airport &&
          String(profile.simulation)===find('simulation').value &&
          (!targetMode||profile.mode===targetMode) &&
          (!selectedTerminal||profile.terminal===selectedTerminal||
            (!profile.terminal&&['departures','arrivals','announcement','checkin_directory'].includes(profile.mode)&&
              (!profile.terminals?.length||profile.terminals.includes(selectedTerminal))));
        const screens=find('screen');
        for (const option of screens.options)
          option.hidden=option.disabled=option.value!=='0'&&!eligible(profiles[option.value]);
        if (!screens.value||screens.selectedOptions[0]?.disabled) screens.value='0';
        for(const target of form.querySelectorAll('select[data-notice-target]')){
          const source=target.name==='notice_devices[]'?devices:profiles;
          for(const option of target.options){
            option.hidden=option.disabled=!eligible(source[option.value]);
            if(option.disabled)option.selected=false;
          }
        }
      }
    }

    if (states || ['screen','notice','resource','resource_range','operate'].includes(task) || form.classList.contains('fd-flight-filter')) {
      form.addEventListener('change', event => {
        update();
        if (['terminal','airport','operating_airport'].includes(event.target.name))
          form.querySelectorAll('[data-counter-picker]').forEach(picker=>picker.dispatchEvent(new Event('fd-scope')));
      });
      update();
    }
    if (task==='screen_delete') {
      const mode=find('device_disposition');
      const setReplacement=()=>{
        const moving=mode.value==='move';
        show(find('replacement_screen'),moving,moving,false);
        show(find('confirm_airport'),moving,false,false);
      };
      mode.addEventListener('change',setReplacement);
      setReplacement();
    }
    // Cross-airport consent is relevant only when the selected destination crosses the source airport.
    const management=form.closest('[data-management-airport]');
    if (management && ['device_reassign','screen_delete'].includes(task)) {
      const source=management.dataset.managementAirport;
      const destination=find(task==='screen_delete'?'replacement_screen':'screen');
      const disposition=find('device_disposition');
      const cross=find('confirm_airport');
      const updateCross=(changed=false)=>{
        const selected=destination.selectedOptions[0];
        const move=task!=='screen_delete'||disposition.value==='move';
        const crosses=Boolean(move&&source&&selected?.value&&selected.text.split(' · ')[0]!==source);
        if (changed) {
          cross.checked=false;
          find('confirm').checked=false;
          if (find('confirm_delete')) find('confirm_delete').checked=false;
        }
        show(cross,crosses,crosses);
      };
      destination.addEventListener('change',()=>updateCross(true));
      disposition?.addEventListener('change',()=>updateCross(true));
      updateCross();
    }
    const confirmation=form.querySelector('[data-confirm-delete]');
    if (confirmation) form.addEventListener('submit',event=>{
      if (!window.confirm(confirmation.dataset.confirmDelete)) event.preventDefault();
    });
    for (const wrap of form.querySelectorAll('[data-notice-limit]')) {
      const field=wrap.querySelector('textarea'), count=wrap.querySelector('[data-character-count]');
      const max=Number(wrap.dataset.noticeLimit);
      const measure=()=>{
        const chars=[...field.value].length;
        count.textContent=chars+' / '+max;
        field.setCustomValidity(chars>max?wrap.dataset.maxError:'');
      };
      field.addEventListener('input',measure);
      measure();
    }
    if (task==='resource_range' && find('confirm')) {
      form.addEventListener('input',event=>{
        if (event.target===find('confirm')) return;
        find('confirm').checked=false;
        show(find('confirm'),false);
        form.querySelector('.notice')?.remove();
        form.querySelector('button[type=submit]').textContent=document.documentElement.lang.startsWith('zh')?'预览':document.documentElement.lang.startsWith('it')?'Anteprima':'Preview';
      });
    }
    if (form.method === 'post') {
      form.addEventListener('submit', event => {
        // A cancelled permanent-delete confirmation must not lock the form.
        if (event.defaultPrevented) return;
        if (form.dataset.sending === '1') {
          event.preventDefault();
          return;
        }
        form.dataset.sending = '1';
        // Defer this change so successful controls are serialized normally.
        setTimeout(() => form.querySelectorAll('button[type=submit],button:not([type])').forEach(button => { button.disabled = true; }));
      });
      window.addEventListener('pageshow', event => {
        if (!event.persisted || form.dataset.sending !== '1') return;
        delete form.dataset.sending;
        form.querySelectorAll('button[type=submit],button:not([type])').forEach(button => { button.disabled = false; });
      });
    }
  }

  function rangeCodes(text,maxCounters) {
    const tokens = text.toUpperCase().split(/[,，]/).map(value => value.trim()).filter(Boolean);
    const codes = new Set();
    for (const token of tokens) {
      const match = /^([A-Z]*)([0-9]{1,6})\s*[-–—]\s*([A-Z]*)([0-9]{1,6})$/.exec(token);
      if (!match) { codes.add(token); continue; }
      const [, prefix, first, lastPrefix, last] = match;
      const start = Number(first), end = Number(last);
      if ((lastPrefix && lastPrefix !== prefix) || end < start || end - start >= maxCounters) throw new RangeError();
      const width = first.startsWith('0') || last.startsWith('0') ? Math.max(first.length,last.length) : 0;
      for (let index = start; index <= end; index++) codes.add(prefix + String(index).padStart(width,'0'));
    }
    return codes;
  }

  function rangeLabel(values) {
    const codes = values.map(value => value.split('/').pop()).sort((a,b) => a.localeCompare(b,undefined,{numeric:true}));
    const parse = code => /^([A-Z]*)([0-9]+)$/.exec(code);
    const labels = [];
    for (let i = 0; i < codes.length; ) {
      const start = i;
      let first = parse(codes[i++]);
      while (first && i < codes.length) {
        const next = parse(codes[i]);
        if (!next || next[1] !== first[1] || Number(next[2]) !== Number(first[2])+1 ||
            (first[2].startsWith('0') && first[2].length !== next[2].length)) break;
        first = next;
        i++;
      }
      labels.push(i - start > 1 ? codes[start]+'–'+codes[i-1] : codes[start]);
    }
    return labels.join(', ');
  }

  function setupCounters(root) {
    const form=root.closest('form'), list=root.querySelector('[data-counter-list]');
    const search=root.querySelector('[data-counter-search]'), area=root.querySelector('select[data-counter-area]');
    const range=root.querySelector('[data-counter-range]'), preview=root.querySelector('[data-counter-preview]');
    const options=[...list.options], maxCounters=Number(root.dataset.maxCounters);
    const terminal=()=>control(form,'template_terminal')?.value || control(form,'terminal')?.value || '';
    const scoped=()=>options.filter(option=>option.value.slice(0,option.value.lastIndexOf('/'))===terminal());
    const selected=()=>options.filter(option=>option.selected&&!option.disabled);
    const words = ({
      zh:['请先选择航站楼','当前航站楼暂无可用柜台','没有符合筛选条件的柜台','已选','可见'],
      it:['Seleziona un terminal','Nessun banco disponibile nel terminal','Nessun banco corrisponde ai filtri','Selezionati','Visibili']
    })[document.documentElement.lang.slice(0,2)] || ['Select a terminal first','No counters available in this terminal','No matching counters','Selected','Visible'];
    const grid=document.createElement('div'), empty=document.createElement('span');
    grid.className='ops-counters';
    grid.setAttribute('role','group');
    grid.setAttribute('aria-label',list.parentElement.firstChild.textContent.trim());
    empty.className='ops-empty';
    grid.append(empty);
    const buttons=options.map(option=>{
      const b=document.createElement('button');
      b.type='button';
      b.textContent=option.text;
      b.addEventListener('click',()=>{
        if(option.disabled || option.hidden || list.disabled)return;
        if(!option.selected && selected().length>=maxCounters){update(root.dataset.limit);return;}
        option.selected=!option.selected;
        list.dispatchEvent(new Event('change',{bubbles:true}));
      });
      grid.append(b);
      return b;
    });
    const label=list.parentElement;
    const caption=document.createElement('div');
    caption.className='ops-caption';
    caption.textContent=label.firstChild.textContent;
    label.before(caption,grid);
    label.hidden=true;
    const all=root.querySelector('[data-counter-all]'), clear=root.querySelector('[data-counter-clear]');
    function update(message='') {
      const valid = new Set(scoped());
      const query=search.value.toLowerCase();
      for (const option of options) {
        option.disabled=!valid.has(option);
        option.hidden=option.disabled || (Boolean(area.value) && option.dataset.counterArea!==area.value) ||
          (Boolean(query)&&!option.text.toLowerCase().includes(query));
        if (option.disabled) option.selected=false;
      }
      const values=selected().map(option=>option.value);
      let visible=0;
      options.forEach((option,i)=>{
        const b=buttons[i];
        b.hidden=option.hidden;
        b.disabled=option.disabled || list.disabled;
        b.setAttribute('aria-pressed',String(option.selected));
        if(!b.hidden)visible++;
      });
      empty.hidden=visible!==0;
      empty.textContent=words[!terminal()?0:!valid.size?1:2];
      all.disabled=!visible || list.disabled;
      clear.disabled=!values.length || list.disabled;
      preview.classList.toggle('ops-error',Boolean(message));
      preview.textContent=(message?message+' · ':'')+words[3]+' '+values.length+' / '+maxCounters+' · '+words[4]+' '+visible+(values.length?' — '+rangeLabel(values):'');
    }
    let lastTerminal=terminal();
    function refreshScope(){
      if(lastTerminal!==terminal()){
        lastTerminal=terminal();
        search.value=area.value=range.value='';
      }
      update();
    }
    root.addEventListener('fd-scope',refreshScope);
    form.addEventListener('change',event=>{
      if(event.target.name==='template_terminal' && root.isConnected)refreshScope();
    });
    search.addEventListener('input',()=>update());
    area.addEventListener('change',()=>update());
    list.addEventListener('change',()=>update());
    root.querySelector('[data-counter-clear]').addEventListener('click',()=> { for (const option of options) option.selected=false; update(); });
    function apply(matches,migrate) {
      if (new Set([...selected(),...matches]).size>maxCounters) {update(root.dataset.limit);return;}
      if (migrate) for (const option of selected()) {
        if (option.value.split('/').pop().toUpperCase()===range.value.trim().toUpperCase()) option.selected=false;
      }
      for (const option of matches) option.selected=true;
      update();
    }
    root.querySelector('[data-counter-all]').addEventListener('click',()=>apply(options.filter(option=>!option.hidden)));
    root.querySelector('[data-range-add]').addEventListener('click',()=> {
      const matching = new Map(scoped().map(option=>[option.value.split('/').pop().toUpperCase(),option]));
      try {
        const codes=rangeCodes(range.value,maxCounters);
        if (!codes.size || [...codes].some(code=>!matching.has(code))) {update(root.dataset.missing);return;}
        apply([...codes].map(code=>matching.get(code)),true);
      } catch (error) {
        if (!(error instanceof RangeError)) throw error;
        update(root.dataset.limit);
      }
    });
    range.addEventListener('keydown',event=> {
      if (event.key==='Enter') {event.preventDefault();root.querySelector('[data-range-add]').click();}
    });
    update();
  }

  function setupCheckin(editor) {
    const list=editor.querySelector('[data-checkin-rows]'), add=editor.querySelector('[data-checkin-add]');
    const form=editor.closest('form'), direction=control(form,'direction');
    function update() {
      editor.hidden=Boolean(direction&&direction.value!=='departure');
      editor.disabled=editor.hidden;
      add.disabled=list.children.length>=Number(editor.dataset.maxGroups);
      [...list.children].forEach((row,index)=>{
        const custom=row.querySelector('[data-checkin-service]').value==='custom';
        for (const label of row.querySelectorAll('[data-custom-service]')) {
          label.hidden=!custom;
          label.firstElementChild.disabled=!custom;
        }
        const mark=row.querySelector('[data-service-mark]');
        if(mark){markSelect(mark,form,editor,mark.dataset.selected??mark.value);delete mark.dataset.selected;}
        for (const field of row.querySelectorAll('[name]')) field.name=field.name.replace(/^checkin\[[^\]]+\]/,'checkin['+index+']');
      });
    }
    add.addEventListener('click',()=>{
      list.append(editor.querySelector('template').content.cloneNode(true));
      const picker=list.lastElementChild.querySelector('[data-counter-picker]');
      setupCounters(picker);
      update();
      picker.querySelector('[data-counter-search]').focus();
    });
    list.addEventListener('click',event=>{
      const remove=event.target.closest('[data-checkin-remove]');
      if (!remove) return;
      remove.closest('[data-checkin-row]').remove();
      update();
      add.focus();
    });
    form.addEventListener('formdata',event=>{
      if (editor.disabled) return;
      const fields=event.formData, groups=[...list.children].map(()=>({counters:[]}));
      for (const name of new Set(fields.keys())) {
        const match=/^checkin\[(\d+)\]\[([a-z_]+)\](\[\])?$/.exec(name);
        if (!match) continue;
        const [,index,key,multi]=match;
        groups[Number(index)][key]=multi?fields.getAll(name):fields.get(name);
        fields.delete(name);
      }
      fields.set('checkin',JSON.stringify(groups));
    });
    editor.addEventListener('change',update);
    direction?.addEventListener('change',update);
    for(const field of ['operator','airline'])control(form,field)?.addEventListener('change',update);
    update();
  }

  function setupBatch(form) {
    const rows = [...form.querySelectorAll('[data-flight]')];
    const section = form.querySelector('.fd-batch-controls');
    const labels = JSON.parse(form.querySelector('[data-batch-labels]').dataset.batchLabels);
    const fields = name => control(form, name);
    const clear = form.querySelector('[data-clear-selection]');
    const apply = form.querySelector('button[type=submit]');
    const confirmArea = form.querySelector('[data-batch-confirm]');
    const summary = form.querySelector('[data-batch-summary]');
    const fill = (text, values) => Object.entries(values).reduce((s, [key,value]) => s.replaceAll('{'+key+'}',String(value)), text);
    const dateAfter = (day, offset) => {
      const date = new Date(day+'T00:00:00Z');
      date.setUTCDate(date.getUTCDate()+offset);
      return date.toISOString().slice(0,10);
    };
    let confirmationKey = '';
    function render() {
      const selection = rows.filter(row => row.checked);
      const data = selection.map(row => JSON.parse(row.dataset.flight));
      const count = data.length;
      const op = fields('op').value;
      section.hidden = !count;
      form.querySelector('[data-selected-count]').textContent = fill(labels.count,{count});
      show(fields('days'), op === 'copy' && count>0, true, false);
      show(fields('batch_copy_checkin'),op==='copy' && data.some(row=>row.checkin),false,true);
      show(fields('state'), op === 'update' && count>0, true, false);
      const updating=op==='update' && count>0;
      const messages=form.querySelector('.fd-messages');
      messages.hidden=!updating;
      show(fields('replace_messages'),updating,false,false);
      for (const key of ['message_zh','message_en','message_it'])
        show(fields(key),updating&&fields('replace_messages').checked,false,false);
      const allowed = value => data.length>0 && data.every(row => row.states.includes(value));
      restrictOptions(fields('state'), allowed);
      const cancel = op === 'update' && fields('state').value === 'cancelled';
      const needsConfirm = count>0 && (op !== 'update' || cancel);
      const nextKey = selection.map(row=>row.name).join('|')+'|'+op+'|'+fields('days').value+'|'+fields('state').value+'|'+fields('batch_copy_checkin').checked;
      if (nextKey !== confirmationKey) fields('confirm').checked = false;
      confirmationKey = nextKey;
      confirmArea.hidden = !needsConfirm;
      const confirmationLabel = fields('confirm').closest('label');
      confirmationLabel.lastChild.textContent = cancel ? labels.cancel_confirm : op === 'copy' ? labels.copy_confirm : labels.archive_confirm;
      show(fields('confirm'), needsConfirm, needsConfirm);
      const days = Number(fields('days').value);
      const daysValid = Number.isInteger(days) && days>=1 && days<=31 && days*count<=100;
      const archive = data.every(row=>row.archive);
      summary.textContent = '';
      if (count && op === 'copy' && daysValid) {
        const range = data.flatMap(row=>[dateAfter(row.day,1),dateAfter(row.day,days)]).sort();
        summary.textContent = fill(labels.copy,{count:days*count,from:range[0],to:range.at(-1)});
      } else if (count && op === 'archive') summary.textContent = archive ? labels.archive_ok : labels.archive_no;
      else if (count && op === 'update' && ![...fields('state').options].some(o=>o.value && !o.disabled)) summary.textContent = labels.mixed;
      apply.disabled = !count || (op === 'copy' && !daysValid) || (op === 'archive' && !archive)
        || (op === 'update' && !fields('state').value);
    }
    form.querySelector('[data-select-page]').addEventListener('click', () => { rows.forEach(row=>{ row.checked = true; }); render(); });
    clear.addEventListener('click', () => {
      rows.forEach(row=>{ row.checked = false; });
      render();
      form.querySelector('[data-select-page]').focus();
    });
    form.addEventListener('change', render);
    form.addEventListener('input', render);
    form.addEventListener('submit', event => {
      if (!rows.some(row=>row.checked) || apply.disabled) event.preventDefault();
    });
    render();
  }

  function setupBoardingEditor(editor){
    const labels=JSON.parse(editor.dataset.labels), airline=editor.dataset.airline==='1';
    const hidden=editor.querySelector('[name=boarding_groups_json]'), list=editor.querySelector('[data-boarding-list]');
    const add=editor.querySelector('[data-boarding-add]');
    const languages=['en','zh','it'];
    const newId=()=> 'g-'+(globalThis.crypto?.randomUUID?.().replaceAll('-','').slice(0,20)||Math.random().toString(36).slice(2)+Date.now().toString(36));
    const blank=()=>({en:'',zh:'',it:''});
    const form=editor.closest('form');
    const newGroup=()=>({id:newId(),types:[blank()]});
    let raw;try{raw=JSON.parse(hidden.value);}catch{raw=[];}
    const rows=(Array.isArray(raw)?raw:[]).slice(0,12).filter(r=>r&&typeof r==='object').map(r=>({
      id:typeof r.id==='string'&&/^[a-z0-9_-]{1,32}$/.test(r.id)?r.id:newId(),
      types:(Array.isArray(r.types)&&r.types.length?r.types:[blank()]).slice(0,8).map(t=>({...Object.fromEntries(languages.map(l=>[l,typeof t?.[l]==='string'?t[l].slice(0,120):''])),...(typeof t?.service_logo==='string'&&t.service_logo?{service_logo:t.service_logo}:{})}))
    }));
    if(!airline&&!rows.length)rows.push(newGroup());
    const make=(tag,cls,text)=>{const el=document.createElement(tag);if(cls)el.className=cls;if(text!==undefined)el.textContent=text;return el;};
    const save=()=>hidden.value=JSON.stringify(rows);
    function button(key,cls,fn,disabled=false){
      const b=make('button','button '+cls,labels[key]);b.type='button';b.disabled=disabled;b.addEventListener('click',fn);return b;
    }
    function render(focus,typeIndex=0){
      list.replaceChildren();add.disabled=rows.length>=12;
      if(!rows.length) list.append(make('p','fd-boarding-empty',labels.boarding_empty));
      rows.forEach((g,i)=>{
        const card=make('section','fd-boarding-card');card.dataset.groupId=g.id;
        const top=make('div','fd-boarding-card-head'), heading=make('h3','',labels.boarding_group+' '+(i+1));
        const actions=make('div','fd-boarding-controls');
        actions.append(button('boarding_move_up','fd-boarding-small',()=>{[rows[i-1],rows[i]]=[rows[i],rows[i-1]];render(g.id);},i===0),
          button('boarding_move_down','fd-boarding-small',()=>{[rows[i+1],rows[i]]=[rows[i],rows[i+1]];render(g.id);},i===rows.length-1),
          button('boarding_remove_group','fd-boarding-remove',()=>{rows.splice(i,1);render();},!airline&&rows.length===1));
        top.append(heading,actions);card.append(top);
        g.types.forEach((type,j)=>{
          const line=make('div','fd-boarding-type-row');line.dataset.typeIndex=String(j);
          const title=make('div','fd-boarding-type-head');
          const grip=make('button','fd-type-grip','⠿ '+labels.boarding_type+' '+(j+1));
          const dragLabel=({zh:'拖动排序',it:'Trascina per riordinare',en:'Drag to reorder'})[document.documentElement.lang.slice(0,2)]||'Drag to reorder';
          grip.type='button';grip.disabled=g.types.length<2;grip.title=dragLabel;
          grip.setAttribute('aria-label',grip.textContent+' · '+dragLabel);
          function move(to){
            if(to===j||to<0||to>=g.types.length)return;
            g.types.splice(to,0,g.types.splice(j,1)[0]);
            render();
            const target=list.children[i].querySelectorAll('.fd-type-grip')[to];
            target.focus({preventScroll:true});target.scrollIntoView({block:'nearest'});
            hidden.dispatchEvent(new Event('change',{bubbles:true}));
          }
          grip.onkeydown=e=>{
            if(['ArrowUp','ArrowDown'].includes(e.key)){e.preventDefault();move(j+(e.key==='ArrowUp'?-1:1));}
          };
          grip.onpointerdown=e=>{
            if(!e.isPrimary||e.button!==0||grip.disabled)return;
            e.preventDefault();
            const id=e.pointerId, items=[...card.querySelectorAll('.fd-boarding-type-row')];
            let y=e.clientY,x=e.clientX,to=j,frame,done=false;
            grip.setPointerCapture(id);
            line.classList.add('fd-lifting');
            function mark(){
              const box=card.getBoundingClientRect();
              to=j;
              items.forEach(el=>el.classList.remove('fd-before','fd-after'));
              if(x<box.left||x>box.right||y<box.top||y>box.bottom)return;
              const k=items.findIndex(el=>y<el.getBoundingClientRect().bottom);
              to=k<0?items.length-1:k;
              if(to!==j)items[to].classList.add(to<j?'fd-before':'fd-after');
            }
            function scroll(){
              if(done)return;
              if(!grip.isConnected)return finish(false);
              const box=card.getBoundingClientRect();
              if(y<55&&box.top<0)window.scrollBy(0,-12);
              if(y>innerHeight-55&&box.bottom>innerHeight)window.scrollBy(0,12);
              mark();frame=requestAnimationFrame(scroll);
            }
            function cancel(ev){if(ev.key==='Escape'||ev.type==='blur')finish(false);}
            function finish(commit){
              if(done)return;
              done=true;cancelAnimationFrame(frame);
              window.removeEventListener('keydown',cancel);window.removeEventListener('blur',cancel);
              grip.onpointermove=grip.onpointerup=grip.onpointercancel=grip.onlostpointercapture=null;
              if(grip.hasPointerCapture(id))grip.releasePointerCapture(id);
              items.forEach(el=>el.classList.remove('fd-lifting','fd-before','fd-after'));
              if(commit)move(to);
            }
            window.addEventListener('keydown',cancel);window.addEventListener('blur',cancel);
            grip.onpointermove=ev=>{if(ev.pointerId===id){x=ev.clientX;y=ev.clientY;}};
            grip.onpointerup=ev=>{if(ev.pointerId===id){x=ev.clientX;y=ev.clientY;mark();finish(true);}};
            grip.onpointercancel=grip.onlostpointercapture=()=>finish(false);
            frame=requestAnimationFrame(scroll);
          };
          const tools=make('div','fd-boarding-controls');
          title.append(grip,tools);
          tools.append(button('boarding_move_up','fd-boarding-small',()=>move(j-1),j===0),
            button('boarding_move_down','fd-boarding-small',()=>move(j+1),j===g.types.length-1),
            button('boarding_remove_type','fd-boarding-remove fd-boarding-small',()=>{g.types.splice(j,1);render(g.id);},g.types.length===1));
          const fields=make('div','fd-boarding-type-fields');
          languages.forEach(l=>{
            const label=make('label','',labels['boarding_type_'+l]);
            const input=make('textarea');input.rows=2;input.maxLength=120;input.required=l==='en';input.value=type[l];input.dataset.typeLang=l;
            input.addEventListener('input',()=>{type[l]=input.value;save();});
            label.append(input);fields.append(label);
          });
          const markLabel=make('label','fd-boarding-mark',labels.service_logo);
          const mark=make('select');mark.dataset.boardingServiceLogo='';mark.dataset.none=labels.service_logo_none;
          function selectMark(value){if(value)type.service_logo=value;else delete type.service_logo;}
          selectMark(markSelect(mark,form,editor,type.service_logo));
          mark.addEventListener('change',()=>{selectMark(mark.value);save();});
          markLabel.append(mark);
          line.append(title,fields,markLabel);card.append(line);
        });
        card.append(button('boarding_add_type','fd-boarding-add-type',()=>{g.types.push(blank());render(g.id,g.types.length-1);},g.types.length>=8));
        list.append(card);
      });
      save();
      if(focus){
        const card=[...list.children].find(el=>el.dataset.groupId===focus);
        if(card){const inputs=card.querySelectorAll('[data-type-lang=en]');(inputs[typeIndex]||inputs[0])?.focus();}
      }
    }
    add.addEventListener('click',()=>{if(rows.length<12){const g=newGroup();rows.push(g);render(g.id);}});
    function updateMarks(){
      list.querySelectorAll('[data-boarding-service-logo]').forEach(select=>{
        const row=select.closest('[data-type-index]'),group=rows.find(g=>g.id===row.closest('[data-group-id]').dataset.groupId),type=group.types[Number(row.dataset.typeIndex)];
        const id=markSelect(select,form,editor,type.service_logo);
        if(id)type.service_logo=id;else delete type.service_logo;
      });
      save();
    }
    form.addEventListener('fd-service-marks',updateMarks);
    for(const name of ['airline','operator'])control(form,name)?.addEventListener('change',updateMarks);
    render();
  }

  for (const form of document.querySelectorAll('.fd form')) {
    if (form.classList.contains('fd-batch')) setupBatch(form);
    setupForm(form);
    for(const library of form.querySelectorAll('[data-service-logo-library]'))setupMarkLibrary(library);
    for (const editor of form.querySelectorAll('[data-boarding-editor]')) setupBoardingEditor(editor);
  }
  for (const action of document.querySelectorAll('.fd-management-action')) {
    action.addEventListener('toggle',()=>{
      if (!action.open) for (const field of action.querySelectorAll('input[name=confirm],input[name=confirm_airport],input[name=confirm_delete]')) field.checked=false;
    });
  }
  for (const editor of document.querySelectorAll('.fd-codeshares')) {
    const list=editor.querySelector('[data-marketing-list]');
    const template=editor.querySelector('template');
    const add=editor.querySelector('[data-marketing-add]');
    const refresh=()=>{
      const rows=[...list.children];
      rows.forEach((row,index)=>row.querySelectorAll('[data-marketing-field]').forEach(field=>{
        field.name='marketing['+index+']['+field.dataset.marketingField+']';
      }));
      add.disabled=rows.length>=Number(editor.dataset.marketingLimit);
    };
    add.addEventListener('click',()=>{
      list.append(template.content.cloneNode(true));
      refresh();
      list.lastElementChild.querySelector('select').focus();
    });
    list.addEventListener('click',event=>{
      const button=event.target.closest('[data-marketing-remove]');
      if (!button) return;
      const row=button.closest('[data-marketing-row]');
      const focus=row.nextElementSibling?.querySelector('select')??row.previousElementSibling?.querySelector('select')??add;
      row.remove();
      refresh();
      focus.focus();
    });
    const legacy=editor.querySelector('[data-legacy-text]');
    const note=editor.querySelector('[data-legacy-status]');
    editor.querySelector('[data-legacy-clear]').addEventListener('click',()=>{
      legacy.value='';note.textContent='';legacy.focus();
    });
    editor.querySelector('[data-legacy-convert]').addEventListener('click',()=>{
      const limit=Number(editor.dataset.marketingLimit);
      const carriers=[...template.content.querySelector('select').options].filter(option=>option.value);
      const suffix=(code,number)=>{
        const option=carriers.find(value=>value.value===code);
        for(const prefix of [code,option?.dataset.icao].filter(Boolean)){
          const end=number.slice(prefix.length);
          if(number.startsWith(prefix)&&/^[0-9]{1,5}[A-Z]?$/.test(end))return end;
        }
        return '';
      };
      const form=editor.closest('form');
      const main=[form.elements.airline.value,form.elements.number.value.trim().toUpperCase()];
      const entries=()=>[...list.children].map(row=>[row.querySelector('select').value,row.querySelector('input').value.trim().toUpperCase()]);
      let count=0;
      for(const token of legacy.value.toUpperCase().split(/[ ,;\/\s]+/)){
        const options=carriers.filter(option=>suffix(option.value,token));
        if(options.length!==1)continue;
        const code=options[0].value;
        const end=suffix(code,token);
        if([main,...entries()].some(([other,number])=>number===token||(other===code&&suffix(code,number)===end)))continue;
        let row=[...list.children].find(entry=>!entry.querySelector('select').value&&!entry.querySelector('input').value);
        if(!row){
          if(list.children.length>=limit)break;
          list.append(template.content.cloneNode(true));
          row=list.lastElementChild;
        }
        row.querySelector('select').value=code;
        row.querySelector('input').value=token;
        count++;
      }
      refresh();
      note.textContent=count?note.dataset.added.replace('{count}',String(count)):note.dataset.none;
    });
    refresh();
  }

  for (const editor of document.querySelectorAll('[data-logo-form]')) {
    const input=editor.querySelector('input[type=file]');
    const drop=editor.querySelector('[data-logo-drop]');
    const preview=editor.querySelector('[data-logo-preview]');
    const selected=editor.querySelector('[data-logo-new]');
    const clear=editor.querySelector('[data-logo-clear]');
    const status=editor.querySelector('[data-logo-status]');
    const theme=editor.querySelector('[data-logo-theme]');
    const removal=editor.querySelector('[name=remove_logo]');
    theme.addEventListener('click',()=>{
      const dark=editor.classList.toggle('fd-logo-dark');
      theme.setAttribute('aria-pressed',String(dark));
    });
    removal?.addEventListener('change',()=>{
      if(removal.checked){input.value='';reset();}
    });
    let objectURL='';
    function reset() {
      if (objectURL) URL.revokeObjectURL(objectURL);
      objectURL='';
      preview.removeAttribute('src');
      selected.hidden=clear.hidden=true;
      status.textContent='';
    }
    function choose() {
      reset();
      const file=input.files[0];
      if (!file) return;
      if(removal)removal.checked=false;
      const extension=file.name.match(/\.(png|jpe?g|svg)$/i)?.[1]?.toLowerCase();
      if (!extension || !file.size || file.size>524288) {
        input.value='';
        status.textContent=!extension?status.dataset.format:file.size>524288?status.dataset.size:status.dataset.error;
        return;
      }
      objectURL=URL.createObjectURL(file);
      preview.src=objectURL;
      selected.hidden=clear.hidden=false;
      status.textContent=file.name;
    }
    preview.addEventListener('load',()=>{
      const file=input.files[0];
      if(!file||!objectURL)return;
      const type=file.name.split('.').at(-1).toUpperCase().replace(/^JPG$/,'JPEG');
      status.textContent=type+' · '+(file.size/1024).toFixed(1)+' KiB · '+preview.naturalWidth+' × '+preview.naturalHeight+' px';
    });
    input.addEventListener('change',choose);
    preview.addEventListener('error',()=>{
      if (!objectURL) return;
      input.value='';
      reset();
      status.textContent=status.dataset.error;
    });
    clear.addEventListener('click',()=>{input.value='';reset();input.focus();});
    drop.addEventListener('dragover',event=>{event.preventDefault();drop.classList.add('fd-dragging');});
    drop.addEventListener('dragleave',()=>drop.classList.remove('fd-dragging'));
    drop.addEventListener('drop',event=>{
      event.preventDefault();
      drop.classList.remove('fd-dragging');
      if (event.dataTransfer.files.length!==1) {status.textContent=status.dataset.error;return;}
      input.files=event.dataTransfer.files;
      choose();
    });
    addEventListener('pagehide',event=>{if (!event.persisted) reset();});
  }

  document.querySelectorAll('[data-counter-picker]').forEach(setupCounters);
  document.querySelectorAll('[data-checkin-editor]').forEach(setupCheckin);

  const alert = document.querySelector('.fd-error');
  if (alert) {
    alert.tabIndex = -1;
    alert.focus();
  }
})();
document.querySelectorAll('[data-copy-key]').forEach(button=>button.addEventListener('click',async event=>{
  const button=event.currentTarget, code=button.previousElementSibling;
  try { await navigator.clipboard.writeText(code.textContent); button.textContent=button.dataset.ok; }
  catch { window.getSelection().selectAllChildren(code); }
 }));
for (const wizard of document.querySelectorAll('[data-pair-status]')) {
  const state=wizard.querySelector('[data-pair-state]'), clock=wizard.querySelector('[data-pair-countdown]');
  const secret=wizard.querySelector('[data-pair-secret]'), form=wizard.querySelector('form');
  let expires=Number(wizard.dataset.pairExpires)*1000, done=false, next=0;
  async function check() {
    if (document.hidden || done) return;
    if (Date.now()>=expires) {
      done=true;
      state.textContent=state.dataset.expired;
      secret.remove();
      form.hidden=false;
      return;
    }
    if (Date.now()<next) return;
    next=Infinity;
    try {
      const response=await fetch(wizard.dataset.pairStatus,{cache:'no-store',credentials:'same-origin',signal:AbortSignal.timeout(6000)});
      if (!response.ok) throw new Error();
      const status=await response.json();
      if (status.revoked) expires=0;
      if (status.paired) {
        secret.remove();
        state.textContent=status.online?state.dataset.online:state.dataset.paired;
        done=status.online;
        if (done) clock.textContent='';
      } else {
        expires=Math.min(expires,status.expires*1000);
        state.textContent=state.dataset.waiting;
      }
    } catch { state.textContent=state.dataset.failed; }
    next=Date.now()+4000;
  }
  form.hidden=true;
  const interval=setInterval(()=>{
    if (done) {clearInterval(interval);clock.textContent='';return;}
    const seconds=Math.max(0,Math.ceil((expires-Date.now())/1000));
    clock.textContent=String(Math.floor(seconds/60))+':'+String(seconds%60).padStart(2,'0');
    void check();
  },500);
}

// Keep the unpinned "today" view on the operating airports' calendar dates.
for (const daybar of document.querySelectorAll('[data-day-rollover]')) {
  const zones=JSON.parse(daybar.dataset.dayRollover), base=Number(daybar.dataset.dayServer)*1000, started=performance.now();
  const formats=zones.map(({zone,day})=>({day,fmt:new Intl.DateTimeFormat('en-CA',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit'})}));
  const rollover=()=>{
    if (document.hidden || document.querySelector('.fd-batch input[name^="selected["]:checked')) return;
    if (document.activeElement?.matches('input,select,textarea')) return;
    const now=new Date(base+performance.now()-started);
    if(formats.some(({day,fmt})=>{const parts=Object.fromEntries(fmt.formatToParts(now).map(p=>[p.type,p.value]));return day!==parts.year+'-'+parts.month+'-'+parts.day;})) {
      const url=new URL(location.href); url.searchParams.delete('page');location.replace(url);
    }
  };
  setInterval(rollover,15000);document.addEventListener('visibilitychange',rollover);
}

for (const draft of document.querySelectorAll('[data-flight-draft]')) {
  const form=draft.closest('form'), find=name=>form.elements.namedItem(name), date=draft.querySelector('[data-draft-date]');
  const panel=form.querySelector('[data-flight-suggestions]'), labels=JSON.parse(draft.dataset.draftLabels), zones=JSON.parse(draft.dataset.draftZones);
  const number=find('number'), airport=find('operating_airport'), direction=find('direction'), simulation=find('simulation');
  const times=['std','sta','etd','eta','atd','ata','board_time','board_start','board_end'];
  const primary=()=>find(direction.value==='arrival'?'sta':'std');
  const formatDay=zone=>{const p=Object.fromEntries(new Intl.DateTimeFormat('en-CA',{timeZone:zone,year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(new Date()).map(x=>[x.type,x.value]));return p.year+'-'+p.month+'-'+p.day;};
  let lastDay=primary().value.slice(0,10)||draft.dataset.draftDay, edited=false, pinned=new URL(location.href).searchParams.has('service_day');
  date.value=lastDay;
  let timer=0, controller=null, seq=0, active=false;
  function setDay(next, skip=null) {
    if(!/^\d{4}-\d{2}-\d{2}$/.test(next))return;
    const days=(Date.parse(next+'T00:00:00Z')-Date.parse(lastDay+'T00:00:00Z'))/86400000;
    const checkinTimes=[...form.querySelectorAll('[data-checkin-rows] input[type="datetime-local"]')];
    if(Number.isFinite(days)) for(const field of [...times.map(find),...checkinTimes]) {
      if(!field?.value||field===skip)continue;
      const shifted=new Date(Date.parse(field.value.slice(0,10)+'T00:00:00Z')+days*86400000);
      field.value=shifted.toISOString().slice(0,10)+field.value.slice(10);
    }
    if(!primary().value) primary().value=next+'T12:00';
    date.value=lastDay=next;
  }
  function hide(){panel.hidden=true;panel.replaceChildren();}
  function schedule(){
    clearTimeout(timer);controller?.abort();seq++;hide();
    const n=number.value.trim().toUpperCase();
    if(!active||!airport.value||!date.value||!/^[A-Z0-9]{2,12}$/.test(n))return;
    const request=seq;
    timer=setTimeout(async()=>{
      controller=new AbortController();
      try{
        const q=new URLSearchParams({airport:airport.value,number:n,direction:direction.value,simulation:simulation.checked?'1':'0',service_day:date.value});
        const resp=await fetch('/flight-suggestions?'+q,{cache:'no-store',credentials:'same-origin',signal:controller.signal});
        if(!resp.ok)throw Error();
        const results=await resp.json();if(request!==seq||!Array.isArray(results)||!results.length)return;
        const title=document.createElement('strong');title.textContent=labels.reuse_title;panel.append(title);
        const help=document.createElement('p');help.textContent=labels.reuse_help;panel.append(help);
        for(const row of results){
          const line=document.createElement('div');line.className='fd-suggestion';
          const summary=document.createElement('div'), head=document.createElement('b'), detail=document.createElement('small');
          head.textContent=row.number+' · '+row.route;detail.textContent=row.day+' · '+row.time;summary.append(head,detail);
          const action=document.createElement(row.existing?'a':'button');action.className='button secondary';action.textContent=row.existing?labels.reuse_exists:labels.reuse_apply;
          if(row.existing) action.href='/detail?'+new URLSearchParams({id:row.id,airport:airport.value});
          else {action.type='button';action.addEventListener('click',()=>{
            const navigate=mode=>{
              if(edited&&!window.confirm(labels.reuse_confirm))return;
              const url=new URL('/flight',location.origin);url.search=new URLSearchParams({airport:airport.value,service_day:date.value,template_from:row.id,copy_checkin:mode});location.assign(url);
            };
            if(!row.has_checkin){navigate('none');return;}
            // Explicit alternatives instead of browser OK/Cancel (which confuses skipping with dismissal).
            panel.querySelector('.fd-reuse-options')?.remove();
            const choices=document.createElement('div');choices.className='fd-reuse-options';
            const question=document.createElement('strong');question.textContent=labels.reuse_checkin_question;choices.append(question);
            for(const [mode,key] of [['all','reuse_checkin_all'],['times','reuse_checkin_times'],['none','reuse_checkin_none']]){
              const button=document.createElement('button');button.type='button';button.className='button '+(mode==='all'?'primary':'secondary');
              button.textContent=labels[key];button.addEventListener('click',()=>navigate(mode));choices.append(button);
            }
            const back=document.createElement('button');back.type='button';back.className='button secondary';back.textContent=labels.reuse_checkin_back;
            back.addEventListener('click',()=>{choices.remove();action.focus();});choices.append(back);
            line.after(choices);choices.querySelector('button').focus();
          });}
          line.append(summary,action);panel.append(line);
        }
        panel.hidden=false;
      }catch(e){if(request===seq&&e.name!=='AbortError'){panel.textContent=labels.reuse_error;panel.hidden=false;}}
    },280);
  }
  const dismiss=()=>{clearTimeout(timer);controller?.abort();seq++;hide();};
  form.addEventListener('keydown',event=>{if(event.key==='Escape'&&!panel.hidden){event.preventDefault();dismiss();number.focus();dismiss();}});
  document.addEventListener('pointerdown',event=>{if(!panel.hidden&&!panel.contains(event.target)&&event.target!==number)dismiss();});
  number.addEventListener('input',()=>{active=true;schedule();});
  number.addEventListener('focus',()=>{if(number.value){active=true;schedule();}});
  date.addEventListener('change',()=>{pinned=true;setDay(date.value);schedule();});
  airport.addEventListener('change',()=>{if(!pinned&&zones[airport.value])setDay(formatDay(zones[airport.value]));schedule();});
  direction.addEventListener('change',()=>{if(!primary().value)primary().value=date.value+'T12:00';else date.value=lastDay=primary().value.slice(0,10);schedule();});
  simulation.addEventListener('change',schedule);
  for(const key of ['std','sta']) find(key).addEventListener('change',()=>{
    if(find(key)===primary()&&primary().value){setDay(primary().value.slice(0,10),primary());pinned=true;schedule();}
  });
  form.addEventListener('input',event=>{if(![number,date,airport,direction,simulation].includes(event.target))edited=true;});
  form.addEventListener('submit',()=>{if(primary().value)date.value=primary().value.slice(0,10);});
}
document.querySelectorAll('.fd-pair-wizard a[href="/pair"]').forEach(a=>a.textContent=a.href);
window.addEventListener('DOMContentLoaded',()=>{
 const link=document.querySelector('.fd-pair-wizard a[href="/pair"]');
 if(!link||typeof qrcode!=='function')return;
 const qr=qrcode(0,'M');
 qr.addData(link.href);qr.make();
 const img=new Image(156,156);
 img.alt=link.href;img.src=qr.createDataURL(5,20);
 link.closest('.fd-pair-wizard').prepend(img);
});

;(() => {
  const panel = document.querySelector('.fd[data-fids-build]');
  if (!panel) return;
  const toggle = panel.querySelector('.ops-toggle');
  const nav = panel.querySelector('#ops-nav');
  if (toggle && nav) {
    toggle.hidden = false;
    const narrow = matchMedia('(max-width: 979px)');
    function setMenu(open) {
      nav.hidden = !open;
      toggle.setAttribute('aria-expanded', String(open));
      panel.classList.toggle('ops-fold', !open);
    }
    setMenu(!narrow.matches);
    toggle.addEventListener('click', () => setMenu(nav.hidden));
    narrow.addEventListener?.('change', () => setMenu(!narrow.matches));
  }
  const clock = panel.querySelector('time[data-zone]');
  if (clock) {
    try {
      const format = new Intl.DateTimeFormat('en-GB', {
        timeZone: clock.dataset.zone, hour:'2-digit', minute:'2-digit', second:'2-digit'
      });
      const tick = () => { clock.textContent = format.format(new Date()); };
      tick();
      setInterval(tick, 1000);
    } catch { clock.hidden = true; }
  }
  const strips = [...panel.querySelectorAll('.ops-strip')];
  const buttons = [];
  for (const link of panel.querySelectorAll('a[data-focus]')) {
    const target = strips.find(item => item.id === link.dataset.focus);
    if (!target) continue;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'ops-number';
    button.textContent = link.textContent;
    button.setAttribute('aria-controls', target.id);
    button.setAttribute('aria-pressed', String(!target.hidden));
    link.replaceWith(button);
    buttons.push(button);
    button.addEventListener('click', () => {
      for (const strip of strips) strip.hidden = strip !== target;
      for (const other of buttons) other.setAttribute('aria-pressed', String(other === button));
      if (target.getBoundingClientRect().top < 0) target.scrollIntoView({block:'nearest'});
    });
  }
})();

;(() => {
  // check-in, boarding, delayed, cancelled, completed
  const paths=[
    'M5 8h14a2 2 0 0 1 2 2v9H3v-9a2 2 0 0 1 2-2ZM9 8V5h6v3M7 9v9m10-9v9M7 19v2m10-2v2',
    'M3 5h18v5a2 2 0 0 0 0 4v5H3v-5a2 2 0 0 0 0-4ZM15 6v2m0 3v2m0 3v2M7 12l2 2 3-4',
    'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0ZM12 6v6l4 2',
    'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0ZM9 9l6 6m0-6-6 6',
    'M21 12a9 9 0 1 1-18 0 9 9 0 1 1 18 0ZM7.5 12l3 3 6-6'
  ];
  const metrics=document.querySelectorAll('.fd .fd-metrics > div');
  if(metrics.length!==7)return;
  paths.forEach((d,i)=>{
    const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
    const path=document.createElementNS(svg.namespaceURI,'path');
    path.setAttribute('d',d);
    svg.setAttribute('viewBox','0 0 24 24');
    svg.setAttribute('aria-hidden','true');
    svg.setAttribute('class','ops-metric');
    svg.append(path);
    metrics[i+2].prepend(svg);
  });
})();
