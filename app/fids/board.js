'use strict';
(() => {
 const main=document.querySelector('#board'), bar=document.querySelector('#connection');
 const surface=main.querySelector('[data-board-surface]'), footer=main.querySelector('footer');
 const lanes=footer.querySelector('[data-notice-lanes]'), checked=footer.querySelector('[data-board-stamp]');
 const passenger=footer.querySelector('[data-passenger-lanes]')||footer.insertBefore(document.createElement('div'),lanes);
 passenger.setAttribute('data-passenger-lanes','');
 let passengerKey='',passengerEnd=0,passengerPage=0;
 const feed=document.body.dataset.feed, words=JSON.parse(document.body.dataset.labels);
 const MAX_STALE_MS=180000, MIN_DELAY=3, MAX_DELAY=120;
 const start=performance.now();
 let data, lastWall=0, lastMonotonic=0, serverTime=0, tokenUntil=0, recheck=0, cursor='';
 let failures=0, stopped=false, lang='en', dual=false, signature='', slidesKey='', slidesStart=0;
 let pollTimer=0, inFlight=false, wakePending=false, retryUntil=0;
 const identities=new Map();
 let lastPaint=performance.now(), visibleFlightKeys=[];
 let receipt='', presented='', queuedFrame='', lastReport=-Infinity, lastFailure='';
 const failedPosters=new Map();
 let tickerKey='', tickerEnd=0, tickerIndex=0, tickerNotice='', tickerUrgent='';
 let brandKey='', brandStart=0;
 let announcementKey='', announcementStart=0, announcementPages=[];
 let tickerStart=0, interruptedNotice=null;
 const esc=s=>String(s??'').replace(/[&<>"']/g,c=>'&#'+c.charCodeAt(0)+';');
 const tr=k=>esc(words[lang][k]||k)+(dual&&words.en[k]!==words[lang][k]?' / '+esc(words.en[k]||k):'');
 const short=s=>esc((s||'').split('/').pop()||'—');
 const label=(r,k,field='name')=>{
    const a=r.labels[k]||{}, local=a[field+'_'+lang]||a[field]||(field==='city'?(a['name_'+lang]||a.name):'')||r[k];
    const english=a[field]||(field==='city'?a.name:'')||r[k];
    const format=value=>String(value??'').toUpperCase();
    const v=format(local), en=format(english);
    return esc(v)+(dual&&en!==v?' / '+esc(en):'');
 };
 let formatZone='', clockFormat;
 const dates=new Map();
 function formats(){
    if(formatZone!==data.zone){
      formatZone=data.zone;dates.clear();
      clockFormat=new Intl.DateTimeFormat('en-GB',{timeZone:formatZone,hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
    }
    if(!dates.has(lang))dates.set(lang,new Intl.DateTimeFormat(lang,{timeZone:formatZone,month:'short',day:'numeric'}));
    return dates.get(lang);
 }
 const clock=t=>{formats();return t?clockFormat.format(t):'';};
 const time=t=>clock(t*1000);
 const state=r=>'<strong class="status '+esc(r.state)+'">'+(r.moved?'':tr(r.state))+(r.old?' <em>'+tr('changed')+' '+short(r.old)+' → '+short(r.gate)+'</em>':'')+(r.delayed&&!['delayed','cancelled'].includes(r.state)&&!r.moved?' <em>'+tr('delayed')+'</em>':'')+'</strong>';
 // Prefer the selected language; use legacy text or another provided language
 // if a translation is missing. In bilingual mode avoid repeating identical text.
 function passengerText(r){
    const value=code=>r['message_'+code]||r.message||r.message_en||r.message_zh||r.message_it||'';
    if(['cancelled','closed','departed'].includes(r.state)||r.moved)return '';
    const first=value(lang), english=dual?value('en'):'';
    return esc(first)+(english&&english!==first?' / '+esc(english):'');
 }
 const logo=code=>/^data:image\/(?:png|svg\+xml);base64,/.test(data.media[code]||'')?'<img alt="" src="'+esc(data.media[code])+'">':'<b class="air">'+esc(code)+'</b>';
 function carrierName(labels,code){
    const value=labels?.['name_'+lang]||labels?.name||code;
    return esc(value)+(dual&&labels.name&&labels.name!==value?' / '+esc(labels.name):'');
 }
 const identity=r=>'<div class="flight-identity" data-identity="'+esc(r.key)+'"></div>';
 function identify(rows,seconds){
    const byKey=new Map(rows.map(row=>[row.key,row]));
    for(const box of main.querySelectorAll('[data-identity]')){
      const row=byKey.get(box.dataset.identity);
      if(!row) continue;
      const active=identities.get(row.key)??0;
      identities.set(row.key,active);
      visibleFlightKeys.push(row.key);
      const slot=Math.floor(active/(seconds*1000))%(row.marketing.length+1);
      const alternate=row.marketing[slot-1];
      const carrier=alternate?.airline??row.airline;
      const number=alternate?.number??row.number;
      const name=carrierName(alternate?.labels??row.labels.airline,carrier);
      const operator=row.operator||row.airline;
      const by=carrierName(row.operator?row.labels.operator:row.labels.airline,operator);
      const key=[data.ver,number,lang,dual].join('/');
      if(box.dataset.current===key) continue;
      box.dataset.current=key;
      box.innerHTML=logo(carrier)+'<div class="identity-detail"><b class="flight-number">'+esc(number)+'</b><span>'+name+'</span>'
        +(operator!==carrier?'<small class="operated">'+tr('operated_by')+' '+by+'</small>':'')
        +(row.codeshare?'<small class="legacy-codeshare">'+esc(row.codeshare)+'</small>':'')+'</div>';
      fit(box.querySelector('.flight-number'));
    }
    for(const key of identities.keys()) if(!byKey.has(key)) identities.delete(key);
 }
 const stamp=r=>{
    const changed=r.estimated&&Math.floor(r.estimated/60)!==Math.floor(r.planned/60);
    const cancelled=r.state==='cancelled', delayed=r.state==='delayed'||r.delayed===true||Number(r.delayed)===1;
    const original=time(r.planned);
    const date=formats();
    const replacement=changed?time(r.estimated)+(date.format(r.planned*1000)!==date.format(r.estimated*1000)?' · '+esc(date.format(r.estimated*1000)):''):'';
    if(cancelled)return '<span class="time time-cancelled"><s>'+original+'</s></span>';
    if(delayed)return '<span class="time time-delayed"><s>'+original+'</s><small>'+ (changed?replacement:tr('time_tbd'))+'</small></span>';
    return '<span class="time">'+original+(changed?'<small>'+tr('estimate')+' '+replacement+'</small>':'')+'</span>';
 };
 const noticeText=n=>{
    if(!n)return '';
    const first=n[lang]||n.en||n.zh||n.it||'',english=dual?n.en:'';
    return esc(first)+(english&&english!==first?' / '+esc(english):'');
 };
 const posterUrl=hash=>{
    const url=new URL(feed,location.href);
    url.searchParams.set('poster',hash);
    return esc(url.href);
 };
 function slide(n){
    const text=noticeText(n);
    if(n.style==='poster'&&/^[a-f0-9]{64}$/.test(n.poster||'')){
      return '<section class="notice-slide poster-slide"><img class="poster-image" alt="" src="'+posterUrl(n.poster)+'">'+(text?'<p>'+text+'</p>':'')+'</section>';
    }
    return '<section class="notice-slide text-slide"><span>'+text+'</span></section>';
 }
 // The dedicated announcement screen always presents notices in its main reading area.
 // Cache layout by notice content, configured languages and viewport, never by polling version.
 function graphemes(text,code){
    return typeof Intl.Segmenter==='function'?[...new Intl.Segmenter(code,{granularity:'grapheme'}).segment(text)].map(x=>x.segment):Array.from(text);
 }
 function centreAnnouncement(active,s,paint,vertical){
    const urgent=active.filter(n=>Number(n.priority));
    const selected=urgent.length?urgent:active;
    const order=s.notice_languages?.length?s.notice_languages:['zh','en','it'];
    const key=JSON.stringify([selected,order,vertical,innerWidth,innerHeight,[...failedPosters.keys()]]);
    if(key!==announcementKey){
      announcementKey=key;announcementStart=paint;announcementPages=[];
      // Measure the actual card geometry (including title, priority strip, margins and page counter).
      const probeShell=document.createElement('section');
      probeShell.className='announcement-shell announcement-probe-shell';
      const headerHeight=main.querySelector('header')?.getBoundingClientRect().height||innerHeight*(vertical?.09:.12);
      probeShell.style.height=Math.max(50,main.clientHeight-headerHeight-footer.getBoundingClientRect().height-4)+'px';
      probeShell.innerHTML='<div class="announcement-card"><div class="announcement-top"></div><div class="announcement-copy"></div><div class="announcement-pages">88 / 88</div></div>';
      main.append(probeShell);
      const card=probeShell.querySelector('.announcement-card'), probe=card.querySelector('.announcement-copy'), top=card.querySelector('.announcement-top');
      const measure=text=>{
        probe.textContent=text;
        const css=getComputedStyle(card), gap=parseFloat(css.rowGap)||0;
        const children=[...card.children].filter(el=>getComputedStyle(el).display!=='none');
        const used=children.reduce((n,el)=>n+el.getBoundingClientRect().height,0)+gap*(children.length-1)
          +parseFloat(css.paddingTop)+parseFloat(css.paddingBottom);
        return used<=card.clientHeight-2;
      };
      const minDwell=Math.max(10000,(Number(s.interval)||10)*1000);
      for(const notice of selected){
        const poster=notice.style==='poster'&&/^[a-f0-9]{64}$/.test(notice.poster||'')&&!failedPosters.has(notice.poster);
        if(poster)announcementPages.push({notice,poster:notice.poster,text:'',duration:minDwell});
        const messages=[];
        for(const code of order){
          const value=String(notice[code]||'').trim();
          if(value&&!messages.some(m=>m.text===value))messages.push({code,text:value});
        }
        if(!messages.length){
          for(const code of ['zh','en','it']){
            const value=String(notice[code]||'').trim();
            if(value&&!messages.some(m=>m.text===value))messages.push({code,text:value});
          }
        }
        if(!messages.length&&!poster&&notice.title)messages.push({code:lang,text:String(notice.title)});
        probeShell.classList.toggle('urgent',Boolean(Number(notice.priority)));
        top.innerHTML=(Number(notice.priority)?'<strong class="priority-marker">'+tr('priority')+'</strong>':'')+(notice.title?'<h2>'+esc(notice.title)+'</h2>':'');
        // If the configured translations are short enough, keep the entire multilingual notice together.
        // Fall back to whole-language pages (then text pages) only when the combined text cannot fit.
        if(messages.length>1){
          const combined=messages.map(m=>m.text).join('\n\n');
          probe.style.fontSize='';
          const max=parseFloat(getComputedStyle(probe).fontSize);
          const min=Math.min(max,Math.max(14,Math.min(innerWidth*(vertical?.035:.018),innerHeight*.032)));
          probe.style.fontSize=min+'px';
          if(measure(combined)){
            let lo=min,hi=max;
            for(let i=0;i<11;i++){const mid=(lo+hi)/2;probe.style.fontSize=mid+'px';if(measure(combined))lo=mid;else hi=mid;}
            const duration=Math.max(minDwell,4500+messages.reduce((n,m)=>n+m.text.length*(m.code==='zh'?210:65),0));
            announcementPages.push({notice,text:combined,messages,code:messages[0].code,font:Math.floor(lo*10)/10,duration});continue;
          }
        }
        for(const message of messages){
          probe.style.fontSize='';
          const max=parseFloat(getComputedStyle(probe).fontSize);
          const min=Math.min(max,Math.max(14,Math.min(innerWidth*(vertical?.035:.018),innerHeight*.032)));
          const dwell=text=>Math.max(minDwell,4500+text.length*(message.code==='zh'?210:65));
          const setSize=size=>{probe.style.fontSize=size+'px';};
          setSize(max);
          if(measure(message.text)){
            announcementPages.push({notice,text:message.text,code:message.code,font:max,duration:dwell(message.text)});continue;
          }
          setSize(min);
          if(measure(message.text)){
            // Use the largest readable font that fits the complete message.
            let lo=min,hi=max;
            for(let i=0;i<11;i++){const mid=(lo+hi)/2;setSize(mid);if(measure(message.text))lo=mid;else hi=mid;}
            announcementPages.push({notice,text:message.text,code:message.code,font:Math.floor(lo*10)/10,duration:dwell(message.text)});continue;
          }
          // Only overflow at the readable minimum triggers pagination.
          const glyphs=graphemes(message.text,message.code);
          let offset=0;
          while(offset<glyphs.length){
            let lo=1, hi=glyphs.length-offset, count=1;
            while(lo<=hi){
              const mid=Math.floor((lo+hi)/2);
              if(measure(glyphs.slice(offset,offset+mid).join(''))){count=mid;lo=mid+1;}else hi=mid-1;
            }
            if(message.code!=='zh'&&offset+count<glyphs.length){
              for(let i=count-1;i>count*.7;i--)if(/\s/.test(glyphs[offset+i])){count=i+1;break;}
            }
            const text=glyphs.slice(offset,offset+count).join('').trim();
            offset+=count;
            if(text)announcementPages.push({notice,text,code:message.code,font:min,duration:dwell(text)});
          }
        }
      }
      probeShell.remove();
    }
    const total=announcementPages.reduce((n,p)=>n+p.duration,0);
    if(!total)return null;
    let elapsed=(paint-announcementStart)%total;
    let index=0;
    for(;index<announcementPages.length-1;index++){
      if(elapsed<announcementPages[index].duration)break;
      elapsed-=announcementPages[index].duration;
    }
    return {...announcementPages[index],index,count:announcementPages.length};
 }
 function announcementBody(page){
    const urgent=Number(page.notice.priority), title=page.notice.title||'';
    const titleText=title&&title!==page.text?'<h2>'+esc(title)+'</h2>':'';
    return '<section class="announcement-shell'+(urgent?' urgent':'')+(page.poster?' with-poster':'')+'">'+
      '<div class="announcement-card">'+
      '<div class="announcement-top">'+(urgent?'<strong class="priority-marker">'+tr('priority')+'</strong>':'')+titleText+'</div>'+
      (page.poster?'<img class="poster-image" alt="'+esc(title)+'" src="'+posterUrl(page.poster)+'">':'<div class="announcement-copy" style="font-size:'+Number(page.font)+'px" lang="'+esc(page.code||lang)+'">'+(page.messages?page.messages.map(m=>'<span lang="'+esc(m.code)+'">'+esc(m.text)+'</span>').join('\n\n'):esc(page.text))+'</div>')+
      (page.count>1?'<div class="announcement-pages">'+(page.index+1)+' / '+page.count+'</div>':'')+
      '</div></section>';
 }
 function groupLabel(r,i){
    const labels=r.boarding_labels?.[i]||{};
    const value=labels[lang]||labels.en||r.order[i];
    return esc(value)+(dual&&labels.en&&labels.en!==value?' / '+esc(labels.en):'');
 }
 // The stored asset stays untouched. Tighten only the display rectangle around a
 // logo, preserving internal white elements and transparent artwork.
 const serviceCrops=new Map();
 function serviceMarkSource(carrier,id){
    const src=id&&data?.media?.['service:'+carrier+':'+id];
    return typeof src==='string'&&/^data:image\/(?:png|svg\+xml);base64,/.test(src)?src:'';
 }
 function serviceMarkImage(src){
    return src?'<img class="service-mark" alt="" src="'+esc(src)+'">':'';
 }
 function serviceMark(carrier,id){return serviceMarkImage(serviceMarkSource(carrier,id));}
 function groupHeading(r,i,compact=false){
    const label=compact?'<strong class="structured-number">'+tr('boarding_group')+' '+(i+1)+'</strong>':
      '<span class="group-index">'+tr('boarding_group')+' <b>'+(i+1)+'</b></span>';
    if(!r.boarding_structured)return label;
    const marks=[...new Set((r.boarding_types?.[i]||[]).map(t=>serviceMarkSource(r.operator||r.airline,t.service_logo)).filter(Boolean))];
    if(!marks.length)return label;
    return '<span class="boarding-group-heading">'+label+'<span class="boarding-group-marks">'+marks.map(serviceMarkImage).join('')+'</span></span>';
 }
 // The browser's default SVG image viewport can differ from its viewBox.
 // In particular, preserveAspectRatio="slice" can clip the outer artwork before
 // the pixel scanner even sees it. Use a separate, complete viewBox render for
 // display only; never edit the uploaded image or inject SVG into the document.
 function serviceSvgRenderSource(src){
    if(!src.startsWith('data:image/svg+xml;base64,'))return src;
    try{
      const payload=src.slice(src.indexOf(',')+1);
      const xml=new TextDecoder('utf-8',{fatal:true}).decode(Uint8Array.from(atob(payload),c=>c.charCodeAt(0)));
      const root=new DOMParser().parseFromString(xml,'image/svg+xml').documentElement;
      if(root.localName!=='svg'||root.namespaceURI!=='http://www.w3.org/2000/svg')return src;
      const viewBox=(root.getAttribute('viewBox')||'').trim().split(/[\s,]+/).map(Number);
      if(viewBox.length!==4||!viewBox.every(Number.isFinite)||viewBox[2]<=0||viewBox[3]<=0)return src;
      const factor=1024/Math.max(viewBox[2],viewBox[3]);
      root.setAttribute('width',String(Math.max(1,viewBox[2]*factor)));
      root.setAttribute('height',String(Math.max(1,viewBox[3]*factor)));
      root.setAttribute('preserveAspectRatio','xMidYMid meet');
      const bytes=new TextEncoder().encode(new XMLSerializer().serializeToString(root));
      let binary='';
      for(let i=0;i<bytes.length;i+=8192)binary+=String.fromCharCode(...bytes.subarray(i,i+8192));
      return 'data:image/svg+xml;base64,'+btoa(binary);
    }catch(error){return src;}
 }
 function cropServiceMark(src){
    if(serviceCrops.has(src))return serviceCrops.get(src);
    const promise=new Promise(resolve=>{
      const imageSource=serviceSvgRenderSource(src);
      const img=new Image();
      img.onerror=()=>resolve(src);
      img.onload=()=>{
        try{
          if(!img.naturalWidth||!img.naturalHeight)return resolve(src);
          const isVector=src.startsWith('data:image/svg+xml;base64,');
          const limit=1024/Math.max(img.naturalWidth,img.naturalHeight);
          const scale=isVector?limit:Math.min(1,limit);
          const w=Math.max(1,Math.round(img.naturalWidth*scale)),h=Math.max(1,Math.round(img.naturalHeight*scale));
          const canvas=document.createElement('canvas');canvas.width=w;canvas.height=h;
          const ctx=canvas.getContext('2d',{willReadFrequently:true});
          if(!ctx)return resolve(src);
          ctx.drawImage(img,0,0,w,h);
          const {data:px}=ctx.getImageData(0,0,w,h);
          const empty=()=>({l:w,t:h,r:-1,b:-1});
          const alpha=empty(),color=empty();
          const include=(box,x,y)=>{box.l=Math.min(box.l,x);box.t=Math.min(box.t,y);box.r=Math.max(box.r,x);box.b=Math.max(box.b,y);};
          for(let y=0;y<h;y++)for(let x=0;x<w;x++){
            const k=(y*w+x)*4,a=px[k+3];
            if(a>0)include(alpha,x,y);
            // Conservative white threshold: keep faint outlines and antialiased edges.
            // Never remove white pixels within the retained artwork.
            if(a>0 && (255-Math.min(px[k],px[k+1],px[k+2]))*a/255>2)include(color,x,y);
          }
          if(alpha.r<alpha.l)return resolve(src);
          // Keep the entire opaque/alpha silhouette for transparent artwork,
          // including white text. Only trim white when the alpha box is a
          // genuinely white-backed rectangle (four opaque white corners).
          const white=(x,y)=>{const k=(y*w+x)*4;return px[k+3]>=247&&Math.min(px[k],px[k+1],px[k+2])>=245;};
          const whiteFrame=white(alpha.l,alpha.t)&&white(alpha.r,alpha.t)&&white(alpha.l,alpha.b)&&white(alpha.r,alpha.b);
          const box=whiteFrame&&color.r>=color.l?color:alpha;
          if(box.l===0&&box.t===0&&box.r===w-1&&box.b===h-1)return resolve(imageSource);
          const cw=box.r-box.l+1,ch=box.b-box.t+1;
          const cropped=document.createElement('canvas');cropped.width=cw;cropped.height=ch;
          cropped.getContext('2d').drawImage(canvas,box.l,box.t,cw,ch,0,0,cw,ch);
          resolve(cropped.toDataURL('image/png'));
        }catch(error){resolve(imageSource);}
      };
      img.src=imageSource;
    });
    serviceCrops.set(src,promise);
    if(serviceCrops.size>24)serviceCrops.delete(serviceCrops.keys().next().value);
    return promise;
 }
 function trimVisibleServiceMarks(){
    for(const img of surface.querySelectorAll('img.service-mark')){
      const original=img.getAttribute('src');
      if(!original)continue;
      cropServiceMark(original).then(cropped=>{
        if(img.isConnected&&img.getAttribute('src')===original&&cropped!==original)img.src=cropped;
      });
    }
 }
 function typeList(r,i){
    const types=r.boarding_types?.[i]||[];
    return '<ul class="boarding-types">'+types.map(t=>{
      const value=t[lang]||t.en||'';
      return '<li><span>'+esc(value)+(dual&&t.en!==value?' / '+esc(t.en):'')+'</span></li>';
    }).join('')+'</ul><small class="boarding-type-pages" aria-hidden="true"></small>';
 }
 // Use the same mark size in "boarding now" and "next group". When two
 // groups are called, allocate their rows by content instead of shrinking
 // just their marks. Only reduce the shared size if a small screen cannot fit
 // even the group header and one line of passenger text.
 function fitSplitBoardingRows(){
    const split=main.querySelector('.boarding-split');
    const holder=split?.querySelector('.boarding-current-cards');
    if(!holder)return;
    const active=[...holder.querySelectorAll(':scope > .structured-group')];
    if(active.length!==2)return;
    const upcoming=split.querySelector('.boarding-upcoming > .structured-group');
    const all=upcoming?[...active,upcoming]:active;
    const number=v=>parseFloat(v)||0;
    const height=el=>el.getBoundingClientRect().height;
    const available=Math.floor(height(holder));
    if(available<=0)return;
    function measure(card,full=false){
      const list=card.querySelector('.boarding-types');
      const style=getComputedStyle(card), listStyle=getComputedStyle(list);
      const font=number(listStyle.fontSize);
      const minFont=Math.min(font,Math.max(12,Math.min(innerWidth*.012,innerHeight*.023)));
      const ratio=number(listStyle.lineHeight)/font||1.18;
      const fixed=number(style.paddingTop)+number(style.paddingBottom)+number(style.borderTopWidth)+number(style.borderBottomWidth)+
        number(style.rowGap)*Math.max(0,card.children.length-1)+[...card.children].filter(el=>el!==list).reduce((sum,el)=>sum+height(el),0);
      const minimum=Math.ceil(fixed+minFont*ratio+3);
      if(!full)return minimum;
      const prev=list.style.cssText;
      list.style.flex='0 0 0px';list.style.height='0px';list.style.maxHeight='0px';
      const natural=list.scrollHeight;
      list.style.cssText=prev;
      return {min:minimum,ideal:Math.max(minimum,Math.ceil(fixed+natural+2))};
    }
    const mark=split.querySelector('.boarding-group-marks .service-mark');
    if(mark){
      const preferred=height(mark);
      const minimum=Math.min(preferred,16);
      const fits=()=>active.reduce((sum,c)=>sum+measure(c),0)<=available&&(!upcoming||measure(upcoming)<=height(upcoming)+1);
      if(!fits()){
        // Constrain the entire split, not just the called groups.
        let lo=minimum,hi=preferred;
        split.style.setProperty('--split-service-mark-height',lo+'px');
        if(fits()){
          for(let i=0;i<8;i++){
            const mid=(lo+hi)/2;
            split.style.setProperty('--split-service-mark-height',mid+'px');
            if(fits())lo=mid;else hi=mid;
          }
          split.style.setProperty('--split-service-mark-height',Math.floor(lo)+'px');
        }
      }
    }
    const [a,b]=active.map(c=>measure(c,true));
    const half=available/2;
    let first=half;
    if(a.ideal+b.ideal<=available){
      first=Math.max(a.ideal,Math.min(half,available-b.ideal));
    }else if(a.min+b.min<=available){
      const room=available-a.min-b.min;
      const da=a.ideal-a.min,db=b.ideal-b.min;
      first=a.min+room*(da+db?da/(da+db):.5);
    }
    // Preserve equal rows if both minimums cannot fit. Font fitting/paging
    // remains the final fallback for unusually small displays.
    first=Math.max(1,Math.min(available-1,Math.round(first)));
    holder.style.gridTemplateRows=first+'px minmax(0,1fr)';
 }
 // When a group has many categories, prefer showing them all. On smaller screens,
 // page through the category text within that group, retaining its group number/status.
 function fitTypeLists(slot){
    for(const list of main.querySelectorAll('.boarding-types')){
      const values=[...list.children].map(li=>({text:li.textContent})), marker=list.nextElementSibling;
      const max=parseFloat(getComputedStyle(list).fontSize), min=Math.min(max,Math.max(12,Math.min(innerWidth*.012,innerHeight*.023)));
      const size=n=>list.style.fontSize=n+'px';
      const set=items=>{list.replaceChildren(...items.map(item=>{const el=document.createElement('li'),span=document.createElement('span');span.textContent=item.text;el.append(span);return el;}));};
      const fits=()=>list.scrollHeight<=list.clientHeight+1 && list.scrollWidth<=list.clientWidth+1;
      if(fits()) continue;
      size(min);
      if(fits()){
        let lo=min,hi=max;
        for(let i=0;i<8;i++){const mid=(lo+hi)/2;size(mid);if(fits())lo=mid;else hi=mid;}
        size(lo);continue;
      }
      const pages=[];let current=[];
      for(const value of values){
        set([...current,value]);
        if(fits()){current.push(value);continue;}
        if(current.length){pages.push(current);current=[];}
        set([value]);
        if(fits()){current=[value];continue;}
        const chars=graphemes(value.text,lang);
        let offset=0;
        while(offset<chars.length){
          let lo=1,hi=chars.length-offset,n=1;
          while(lo<=hi){const mid=(lo+hi)>>1;set([{text:chars.slice(offset,offset+mid).join('')}]);if(fits()){n=mid;lo=mid+1;}else hi=mid-1;}
          if(lang!=='zh'&&offset+n<chars.length)for(let i=n-1;i>n*.7;i--)if(/\s/.test(chars[offset+i])){n=i+1;break;}
          const piece=chars.slice(offset,offset+n).join('').trim();offset+=n;
          if(piece)pages.push([{text:piece}]);
        }
      }
      if(current.length)pages.push(current);
      const index=slot%Math.max(1,pages.length);
      set(pages[index]||values);marker.textContent=pages.length>1?(index+1)+' / '+pages.length:'';
    }
 }
 function boardingSplit(r,slot){
    const groups=(r.order||[]).map((_,i)=>({i,state:r.progress?.[i]||'waiting'}));
    const active=groups.filter(g=>g.state==='active');
    const upcoming=groups.find(g=>g.state==='waiting');
    const paused=groups.some(g=>g.state==='paused');
    const current=active.slice((slot%Math.max(1,Math.ceil(active.length/2)))*2,((slot%Math.max(1,Math.ceil(active.length/2)))+1)*2);
    const groupCard=g=>'<article class="boarding-group-card'+(r.boarding_structured?' structured-group':'')+'">'+groupHeading(r,g.i)+(r.boarding_structured?typeList(r,g.i):'<strong>'+groupLabel(r,g.i)+'</strong>')+'</article>';
    return '<div class="boarding-split"><section class="boarding-current'+(active.length?' is-called':'')+'"><h2>'+tr(active.length?'boarding_now':paused?'paused':'boarding_not_called')+'</h2>'+
      (current.length?'<div class="boarding-current-cards">'+current.map(groupCard).join('')+'</div>':'<div class="boarding-wait">'+tr(paused?'paused':'waiting')+'</div>')+'</section>'+
      '<section class="boarding-upcoming"><h2>'+tr('boarding_next')+'</h2>'+(upcoming?groupCard(upcoming):'<div class="boarding-wait">'+tr('boarding_no_next')+'</div>')+'</section></div>';
 }
 function gate(rows,slot,rotation){
    const [r,...next]=rows;
    const groups=(r.order||[]).map((g,i)=>[groupLabel(r,i),r.progress?.[i]||'waiting',i]).sort((a,b)=>(b[1]==='active')-(a[1]==='active'));
    const first=groups.filter(g=>g[1]==='active').slice(0,3);
    const rest=groups.slice(first.length), room=4-first.length;
    const chunk=first.concat(rest.slice(slot%Math.max(1,Math.ceil(rest.length/room))*room).slice(0,room));
    const later=next.filter(f=>!f.moved&&f.state!=='departed').slice(0,2);
    const pos=rotation%Math.max(1,later.length), o=later[pos];
    const heading=dual?'后续 / Next':({zh:'后续航班',it:'Prossimo volo',en:'Next flight'}[lang]||tr('next'));
    const city=o?label(o,'destination','city'):'';
    const day=o&&formats().format(o.planned*1000)!==formats().format(r.planned*1000)?esc(formats().format(o.planned*1000)):'';
    const split=r.boarding_layout==='split'&&!r.moved&&['boarding','final_call'].includes(r.state);
    const flight='<div class="hero-feature"><div class="destination"><h1>'+label(r,'destination','city')+'</h1>'+(label(r,'destination','city')!==esc(r.destination)?'<small class="city-code">'+esc(r.destination)+'</small>':'')+'</div>'+
      '<div class="departure-time"><small>'+tr('scheduled')+'</small>'+stamp(r)+'</div></div>';
    const status='<div class="gate-status">'+state(r)+
      (r.board&&!r.moved&&!['cancelled','closed','departed'].includes(r.state)?'<span class="boarding-time">'+tr('board_time')+' <b>'+time(r.board)+'</b></span>':'')+'</div>';
    return '<section class="hero'+(split?' hero-boarding':'')+'"><div class="brand">'+identity(r)+'</div>'+
      (split?'<div class="boarding-workspace"><div class="boarding-flight">'+flight+status+'</div>'+boardingSplit(r,slot)+'</div>':
        flight+status+'<div class="groups'+(r.boarding_structured?' groups-structured':'')+'">'+chunk.map(([g,s,i])=>'<div class="'+esc(s)+'">'+(r.boarding_structured?groupHeading(r,i,true)+typeList(r,i):g)+'<small>'+tr(s)+'</small></div>').join('')+'</div>')+'</section>'+
      (o?'<div class="next"><small>'+heading+(later.length>1?' · '+(pos+1)+'/2':'')+'</small>'+
      '<b>'+esc(o.number)+'</b><span class="following-city">'+city+(city!==esc(o.destination)?' · '+esc(o.destination):'')+'</span>'+
      '<div class="following-clock">'+(o.state==='cancelled'?tr('cancelled')+' ':'')+day+stamp(o)+'</div></div>':'');
 }
 // A separate persistent lane is not recreated when the flight board rotates languages,
 // marketing carriers, boarding groups or receives unchanged polling data.
 function passengerTicker(r,s,paint){
    const eligible=r&&!r.moved&&!['cancelled','closed','departed'].includes(r.state);
    const order=s.notice_languages?.length?s.notice_languages:['zh','en','it'];
    const values=eligible?[...new Set([...order,...['zh','en','it'].filter(code=>!order.includes(code))].map(code=>r['message_'+code]).filter(Boolean))]:[];
    if(eligible&&!values.length&&r.message)values.push(r.message);
    const text=values.join('    |    ');
    const speed=Math.max(25,Math.min(180,Number(s.notice_speed)||70));
    const reduced=matchMedia('(prefers-reduced-motion: reduce)').matches;
    const key=JSON.stringify([r?.key,text,speed,innerWidth,innerHeight,s.orientation,reduced]);
    if(key===passengerKey && (!reduced||paint<passengerEnd))return;
    if(key!==passengerKey)passengerPage=0;
    passengerKey=key;
    passenger.replaceChildren();
    if(!text){passengerEnd=Infinity;return;}
    const lane=document.createElement('div'),content=document.createElement('span');
    lane.className='ticker-lane passenger-ticker';lane.append(content);passenger.append(lane);
    content.textContent=text;
    if(content.scrollWidth<=lane.clientWidth){passengerEnd=Infinity;return;}
    if(reduced){
      // Reduced motion still presents every character, in measured pages rather than clipping.
      const chars=Array.from(text), pages=[];
      let offset=0;
      while(offset<chars.length){
        let lo=1, hi=chars.length-offset, n=1;
        while(lo<=hi){const mid=Math.floor((lo+hi)/2);content.textContent=chars.slice(offset,offset+mid).join('');
          if(content.scrollWidth<=lane.clientWidth){n=mid;lo=mid+1;}else hi=mid-1;}
        pages.push(chars.slice(offset,offset+n).join(''));offset+=n;
      }
      content.textContent=pages[passengerPage++%pages.length];passengerEnd=paint+Math.max(7000,content.textContent.length*110);return;
    }
    const distance=content.scrollWidth;
    const duration=2600+Math.max(3000,1000*distance/speed);
    content.animate([{transform:'translateX(0px)',offset:0},{transform:'translateX(0px)',offset:2600/duration},
      {transform:'translateX(-'+distance+'px)',offset:1}],{duration,iterations:Infinity,easing:'linear'});
 }
 function pageSize(rows,s,vertical){
    const split=s.mode==='checkin_directory'&&!vertical&&rows.length>7;
    return {split, size:vertical?10:split?5:7};
 }
 function table(rows,s,slot,vertical){
    const directory=s.mode==='checkin_directory';
    const dep=s.mode==='departures'||directory, city=dep?'destination':'origin';
    const target={departures:'gate',arrivals:'belt',checkin_directory:'counter',claim:'belt'}[s.mode];
    const {split,size}=pageSize(rows,s,vertical);
    const from=slot*size*(split?2:1);
    const multi=['departures','arrivals'].includes(s.mode);
    const columns=multi?['scheduled','number',city,'terminal',target,'state']:['scheduled','number',city,target,'state'];
    const col=offset=>'<section><div class="row heading">'+columns.map(k=>'<span>'+tr(k)+'</span>').join('')+'</div>'+
      rows.slice(offset,offset+size).map(r=>'<div class="row">'+stamp(r)+identity(r)+'<span>'+label(r,city,'city')+'<small>'+esc(r[city])+' '+passengerText(r)+'</small></span>'+
      (multi?'<b class="flight-terminal">'+short(r.terminal)+'</b>':'')+'<b>'+(directory?esc(r.counter_label):short(r[target]))+(multi?'':'<small>'+short(r.terminal)+'</small>')+'</b>'+
      (directory?'<span class="directory-status"><strong class="state-'+esc(r.checkin_status)+'">'+tr('checkin_'+r.checkin_status)+'</strong>'+state(r)+'</span>':state(r))+'</div>').join('')+'</section>';
    return '<div class="list '+(multi?'terminal-list ':'')+(directory?'directory ':'')+(split?'split':'')+'">'+col(from)+(split?col(from+size):'')+'</div>';
 }
 function counterBoards(rows,s,paint){
    const groups=new Map();
    const order=['open','paused','preparing','closed'];
    for(const row of rows){
      const carrier=row.operator||row.airline;
      for(const group of row.checkin??[]){
        const key=JSON.stringify([carrier,group.service,group.names??{},group.service_logo||'']);
        if(!groups.has(key)) groups.set(key,{...group,key,carrier,labels:row.operator?row.labels.operator:row.labels.airline,flights:new Map()});
        const entry=groups.get(key);
        if(order.indexOf(group.status)<order.indexOf(entry.status)) entry.status=group.status;
        entry.flights.set(row.key,row);
      }
    }
    const candidates=[...groups.values()];
    const byStatus=status=>candidates.filter(group=>group.status===status);
    const active=order.map(byStatus).find(group=>group.length)??[];
    const key=JSON.stringify(active.map(group=>group.key));
    if(key!==brandKey){brandKey=key;brandStart=paint;}
    const period=Math.max(5,Number(s.codeshare_seconds)||5)*1000;
    const phase=Math.floor((paint-brandStart)/period);
    const group=active.length?active[phase%active.length]:null;
    const flights=[...(group?.flights.values()??[])];
    const page=Math.floor(phase/Math.max(1,active.length))%Math.max(1,Math.ceil(flights.length/4));
    return {group,flights:flights.slice(page*4,page*4+4),key:key+'|'+phase};
 }
 function counterBoard(s,current){
    const {group,flights}=current;
    const carrier=group?.carrier||s.brand||'';
    const service=group?.service||s.service||'all';
    const name=group?.names?.[lang]||group?.names?.en;
    const labels=group?.labels||s.brand_labels||{};
    const status=group?.status||'closed';
    const brand=carrier?logo(carrier):'';
    const mark=serviceMark(carrier,group?group.service_logo:s.service_logo);
    const ticket=brand?'<div class="counter-logo'+(mark?' has-service-mark':'')+'">'+brand+(mark?'<div class="counter-secondary-mark">'+mark+'</div>':'')+'</div>':'';
    const carrierLine=carrier?'<p class="counter-airline">'+carrierName(labels,carrier)+'</p>':'';
    const statusLine='<strong class="counter-state state-'+esc(status)+'"><i aria-hidden="true"></i>'+tr('checkin_'+status)+'</strong>';
    const heading='<div class="counter-brand">'+ticket+'<div class="counter-service">'+carrierLine+'<h1>'+(name?esc(name):tr('service_'+service))+'</h1>'+statusLine+'</div></div>';
    const list=flights.map(row=>'<li class="counter-flight">'+identity(row)+'<span>'+label(row,'destination','city')
      +' <small>'+esc(row.destination)+' '+passengerText(row)+'</small></span>'+stamp(row)+'</li>').join('');
    return '<section class="counter-board service-'+esc(service)+(list?' has-flights':'')+'">'+heading
      +(list?'<div class="counter-flight-panel"><ul class="counter-flights">'+list+'</ul></div>':'')+'</section>';
 }
 function ticker(active,s,paint){
    const layout=s.notice_layout||'continuous';
    const order=s.notice_languages||['zh','en','it'];
    const speed=Math.max(25,Math.min(180,Number(s.notice_speed)||70));
    const keyFor=n=>JSON.stringify([n.id??n.title??'',n.style,Boolean(Number(n.priority)),...order.map(code=>n[code]),n.title]);
    const urgent=active.filter(n=>Number(n.priority));
    const priorityKey=JSON.stringify(urgent.map(keyFor));
    const entries=[...urgent,...active.filter(n=>!Number(n.priority))];
    const current=entries.find(n=>keyFor(n)===tickerNotice);
    const config=JSON.stringify([layout,order,speed,innerWidth,innerHeight]);
    const interrupt=urgent.length && tickerUrgent!==priorityKey;
    if(interrupt&&current&&!Number(current.priority)) interruptedNotice={key:tickerNotice,played:Math.max(0,paint-tickerStart)};
    tickerUrgent=priorityKey;
    if(current&&config===tickerKey&&paint<tickerEnd&&!interrupt)return;
    const index=current?entries.indexOf(current):tickerIndex-1;
    let choice=entries.length?(interrupt?0:((!current||paint>=tickerEnd?index+1:index)%entries.length+entries.length)%entries.length):0;
    let played=0;
    if(!interrupt&&interruptedNotice&&!Number(entries[choice]?.priority)){
      const resume=entries.findIndex(n=>keyFor(n)===interruptedNotice.key);
      if(resume>=0){choice=resume;played=interruptedNotice.played;}
      interruptedNotice=null;
    }
    const next=entries[choice];
    if(!next){
      if(tickerNotice!==''||lanes.childNodes.length){lanes.replaceChildren();tickerNotice='';}
      footer.classList.remove('alert');
      footer.classList.remove('multi');
      return;
    }
    tickerNotice=keyFor(next);tickerKey=config;tickerIndex=choice;tickerStart=paint-played;
    footer.classList.toggle('alert',Boolean(Number(next.priority)));
    footer.classList.toggle('multi',layout==='multiline');
    let parts=[...new Set(order.map(code=>next[code]).filter(Boolean))];
    if(!parts.length)parts=[...new Set(['zh','en','it'].map(code=>next[code]).filter(Boolean))];
    if(!parts.length&&next.title)parts.push(next.title);
    const lines=layout==='multiline'?parts:layout==='single'?parts.slice(0,1):[parts.join('   |   ')];
    const reduced=matchMedia('(prefers-reduced-motion: reduce)').matches;
    const hold=next.style==='fixed' && lines.every(text=>text.length<=52);
    lanes.replaceChildren();
    tickerEnd=paint+5000;
    for(const text of lines){
      const lane=document.createElement('div'), content=document.createElement('span');
      lane.className='ticker-lane';lane.append(content);lanes.append(lane);
      content.textContent=text;
      if(reduced||(hold&&content.scrollWidth<=lane.clientWidth)){
        lane.classList.add('ticker-static');
        tickerEnd=Math.max(tickerEnd,paint+Math.max(7000,1000*content.scrollWidth/speed));
      }else{
        // The beginning of a new message is immediately readable on the left.
        // Hold briefly, then scroll each line through its entire content.
        const pause=2600, duration=pause+Math.max(3000,1000*content.scrollWidth/speed);
        const animation=content.animate([{transform:'translateX(0px)',offset:0},{transform:'translateX(0px)',offset:pause/duration},
          {transform:'translateX(-'+content.scrollWidth+'px)',offset:1}],
          {duration,fill:'both',easing:'linear'});
        if(played)animation.currentTime=Math.min(duration,played);
        tickerEnd=Math.max(tickerEnd,paint+duration-played);
      }
    }
 }
 function fit(element){
    const base=parseFloat(getComputedStyle(element).fontSize);
    const cap=element.clientHeight;
    let size=base;
    while(size>9&&(element.scrollWidth>element.clientWidth+1||element.scrollHeight>cap+1)){
      size*=.92;
      element.style.fontSize=Math.max(size,9)+'px';
    }
 }
 const elapsed=()=>Math.max(0,Date.now()-lastWall,performance.now()-lastMonotonic);
 const currentTime=()=>serverTime+elapsed();
 function clearDisplay(message){
    data=null;
    visibleFlightKeys=[];receipt='';presented='';queuedFrame='';
    cursor='';
    signature='';slidesKey='';failedPosters.clear();identities.clear();
    surface.replaceChildren();
    lanes.replaceChildren();passenger.replaceChildren();passengerKey='';footer.hidden=true;tickerNotice='';brandKey='';announcementKey='';announcementPages=[];interruptedNotice=null;
    delete main.dataset.version;
    delete main.dataset.applied;
    delete main.dataset.appliedAt;
    bar.textContent=tr(message);
 }
 function endPairing(expired){
    stopped=true;
    tokenUntil=0;
    clearDisplay(expired?'token_expired':'revoked');
    if(!feed.includes('?preview=')){
      const link=document.createElement('a');
      link.href='/pair';
      link.textContent=words[lang].pair_prompt;
      bar.append(' · ',link);
    }
 }
 function tick(){
    if(stopped)return;
    const paint=performance.now();
    if(!document.hidden){
      for(const key of visibleFlightKeys) identities.set(key,(identities.get(key)??0)+Math.min(paint-lastPaint,500));
    }
    visibleFlightKeys=[];
    lastPaint=paint;
    const now=currentTime();
    if(tokenUntil && now>=tokenUntil){
      tokenUntil=0;
      // Hide stale content locally. An authenticated response decides whether pairing is required.
      clearDisplay('expired');
      wake();
      return;
    }
    if(data&&elapsed()>=MAX_STALE_MS)clearDisplay('expired');
    if(!data)return;
    const {screen:s,rows,notices}=data;
    const slot=Math.floor((performance.now()-start)/(1000*s.interval)),langs=s.languages.split(',');
    dual=s.languages==='zh+en';lang=dual?'zh':langs[slot%langs.length];
    const active=notices.filter(n=>n.until*1000>now);
    for(const [hash,retry] of failedPosters) if(paint>=retry) failedPosters.delete(hash);
    const urgent=active.filter(n=>Number(n.priority));
    const slides=active.filter(n=>['slide','poster'].includes(n.style)&&!Number(n.priority)&&!failedPosters.has(n.poster));
    const regular=active.filter(n=>!['slide','poster'].includes(n.style)||n.global||failedPosters.has(n.poster));
    const pageSlot=Math.floor(slot/(dual?1:langs.length));
    const keyOf=JSON.stringify(slides.map(n=>[n.style,n.until,n.poster,n.zh,n.en,n.it]));
    if(slidesKey!==keyOf){slidesKey=keyOf;slidesStart=performance.now();}
    const since=Math.max(0,(performance.now()-slidesStart)/1000);
    const flightSeconds=Math.min(120,Math.max(10,Number(s.flight_seconds)||20));
    const slideSeconds=Math.min(60,Math.max(5,Number(s.slide_seconds)||10));
    const critical=rows.some(r=>r.moved||['soon','gate_open','boarding','final_call'].includes(r.state))||['closed','cancelled','departed'].includes(rows[0]?.state);
    const cycle=Math.floor(since/(flightSeconds+slideSeconds));
    let full=null;
    if(s.mode==='gate'&&!urgent.length&&!critical&&slides.length&&since%(flightSeconds+slideSeconds)>=flightSeconds){
      full=slides[cycle%slides.length];
      // Each slide cycles languages across successive rotations, independently of flight language.
      if(!dual)lang=langs[Math.floor(cycle/slides.length)%langs.length];
    }
    const v=s.orientation==='portrait'||(s.orientation==='auto'&&innerHeight>innerWidth);
    main.className=s.theme+(v?' tall':'')+' mode-'+s.mode+(s.mode==='checkin'?' counter-mode':'');
    footer.hidden=false;
    passengerTicker(s.mode==='gate'?rows[0]:null,s,paint);
    ticker(s.mode==='announcement'?[]:regular,s,paint);
    const centre=s.mode==='announcement'?centreAnnouncement(active,s,paint,v):null;
    const {split,size}=pageSize(rows,s,v);
    const groups=rows[0]?.order??[];
    const pinned=Math.min(3,(rows[0]?.progress??[]).filter(value=>value==='active').length);
    const splitBoard=s.mode==='gate'&&rows[0]?.boarding_layout==='split'&&['boarding','final_call'].includes(rows[0]?.state);
    const pages=s.mode==='gate'?(splitBoard?Math.ceil((rows[0]?.progress??[]).filter(p=>p==='active').length/2):Math.ceil((groups.length-pinned)/(4-pinned))):Math.ceil(rows.length/(size*(split?2:1)));
    const page=pageSlot%Math.max(1,pages);
    const board=s.mode==='checkin'?counterBoards(rows,s,paint):null;
    const key=JSON.stringify([data.ver,lang,s.mode==='gate'&&rows.length>2?pageSlot%2:null,full?[full.style,full.poster,noticeText(full)]:page,board?.key,centre?[announcementKey,centre.index]:null,v,innerWidth,innerHeight,s.mode==='gate'&&rows[0]?.boarding_structured?[pageSlot,footer.clientHeight]:null]);
    footer.hidden=false;
    if(key!==signature){
      document.documentElement.lang=lang;
      const place=s.gate||s.counter||s.belt||s.airport||s.terminal;
      const body=centre?announcementBody(centre):full?slide(full):board?counterBoard(s,board):
        !rows.length?'<section class="standby"><h1>'+tr(s.waiting_assignment?'waiting_assignment':s.mode==='announcement'?'no_current_notices':'standby')+'</h1>'+(s.airport?'<small>'+esc(s.airport)+(s.terminal?' · '+short(s.terminal):'')+'</small>':'')+'</section>':
        s.mode==='gate'?gate(rows,page,pageSlot):table(rows,s,page,v);
      const oldPoster=main.querySelector('.poster-image');
      const placeText=s.mode==='checkin'&&s.counter_label?esc(s.counter_label):short(place);
      const demo=Number(s.simulation)?'<em>DEMO · '+tr('simulation')+'</em>':'';
      const resourceMode=['gate','checkin','claim'].includes(s.mode);
      const terminalText=s.terminal?short(s.terminal):(['departures','arrivals','announcement'].includes(s.mode)?
        (s.terminals?.length?s.terminals.map(short).join(' / '):tr('all_terminals')):'');
      const airport=s.identity||{};
      const airportName=airport['name_'+lang]||airport.name||'';
      const mark=airport.airport_logo?'<img class="airport-mark" alt="" src="'+esc(airport.airport_logo)+'">':'';
      const locationText=airportName?esc(airportName)+(terminalText?' · '+terminalText:''):resourceMode?(esc(s.airport)+(terminalText?' · '+terminalText:'')):terminalText;
      const header='<header class="board-header'+(resourceMode?' resource-header':'')+'"><div class="place-code">'+mark+'<b>'+placeText+'</b></div><div class="header-info"><strong>'+tr(s.mode==='checkin'?'checkin_counter':s.mode)+'</strong>'+
        (locationText?'<span>'+locationText+'</span>':'')+'</div>'+demo+'<time>'+clock(now)+'</time></header>';
      surface.innerHTML=header+body;
      trimVisibleServiceMarks();
      signature=key;
      const poster=main.querySelector('.poster-image');
      if(poster && oldPoster?.src===poster.src) poster.replaceWith(oldPoster);
      else poster?.addEventListener('error',()=>{
        // Failed/missing media never leaves the gate without flight information.
        if(full?.poster||centre?.poster)failedPosters.set(full?.poster||centre.poster,performance.now()+30000);
        signature='';tick();
      },{once:true});
      main.querySelectorAll('.groups:empty,.hint:empty,.next:empty,.brand small:empty').forEach(el=>el.remove());
      main.querySelectorAll('.row>*,.hero h1,.gate-status>.status,.brand span,.brand small,.groups:not(.groups-structured) div,.boarding-group-card:not(.structured-group) strong,.boarding-current h2,.boarding-upcoming h2,.following-city,.hint,.standby h1,.text-slide span,.counter-service h1,.counter-airline,.counter-state,header b,header strong').forEach(el=>{
        const base=parseFloat(getComputedStyle(el).fontSize);
        let size=base;
        const fraction=el.matches(".text-slide span") ? .9 : 1;
        while ((el.scrollHeight>el.parentElement.clientHeight*fraction+1||el.scrollWidth>el.clientWidth+1) && size>Math.max(12,base*.42)){
          size*=.94;
          el.style.fontSize=size+'px';
        }
      });
      const dest=main.querySelector('.hero-boarding .destination'), title=dest?.querySelector('h1'), code=dest?.querySelector('.city-code');
      if(title){
        let size=parseFloat(getComputedStyle(title).fontSize);
        const gap=parseFloat(getComputedStyle(dest).rowGap)||0;
        while(title.offsetHeight+(code?code.offsetHeight+gap:0)>dest.clientHeight+1 && size>12){
          size*=.94;title.style.fontSize=size+'px';
        }
      }
      if(s.mode==='gate'&&rows[0]?.boarding_structured){
        fitSplitBoardingRows();
        fitTypeLists(Math.floor(pageSlot/Math.max(1,pages)));
      }
    }
    if(!full&&!centre) identify(rows,Math.max(3,Number(s.codeshare_seconds)||5));
    main.dataset.version=data.ver;
    // The second animation frame acknowledges the preceding visible render opportunity.
    const version=data.ver;
    if((!full||!rows.length)&&!document.hidden&&queuedFrame!==version&&main.dataset.applied!==version){
      queuedFrame=version;
      requestAnimationFrame(()=>requestAnimationFrame(()=>{
        if(queuedFrame!==version||data?.ver!==version||document.hidden||Boolean(main.querySelector('.notice-slide')&&data.rows.length)){if(queuedFrame===version)queuedFrame='';return;}
        main.dataset.applied=version;
        main.dataset.appliedAt=String(Date.now());
        if(receipt)presented=receipt+'.'+main.dataset.appliedAt;
      }));
    }
    checked.innerHTML=esc(s.airport)+' · '+tr('updated')+' '+clock(serverTime);
    main.querySelector('time').textContent=formats().format(now)+'   '+clock(now);
 }
 function normalDelay(){
    // Even an empty board must notice newly assigned flights promptly.
    const interval=Math.min(MAX_DELAY,Math.max(MIN_DELAY,Number(data.screen.refresh)||8));
    const delay=document.hidden?Math.max(10,interval):interval;
    return recheck>serverTime ? Math.max(MIN_DELAY,Math.min(delay,Math.ceil((recheck-serverTime)/1000))) : delay;
 }
 async function request(){
    const endpoint=new URL(feed,location.href);
    if(data)endpoint.searchParams.set('v',data.ver);
    const headers=cursor?{'X-WAPM-Board-Cursor':cursor}:{};
    const report=performance.now()-lastReport>=15000 || Boolean(presented||lastFailure);
    const applied=presented, failureCode=lastFailure;
    if(report)headers['X-WAPM-Board-Sample']='1';
    if(applied)headers['X-WAPM-Board-Applied']=applied;
    if(failureCode)headers['X-WAPM-Board-Failure']=failureCode;
    const controller=new AbortController();
    const timeout=setTimeout(()=>controller.abort(),12000);
    try{
      const response=await fetch(endpoint,{cache:'no-store',redirect:'error',headers,signal:controller.signal});
      if(response.status===410 && response.headers.get('X-WAPM-Board-Access')==='expired'){
        endPairing(true);
        return null;
      }
      if([401,404,410].includes(response.status)||response.headers.get('X-WAPM-Board-Access')==='denied'){
        endPairing(false);
        return null;
      }
      // A hosting challenge may return 403 or return HTML with HTTP 200.
      if(response.status===429 || response.status===503){
        const retry=response.headers.get('Retry-After');
        const seconds=retry!==null && /^\d+$/.test(retry.trim()) ? Number(retry) : (Date.parse(retry)-Date.now())/1000;
        const failure=new Error('Temporarily unavailable');
        failure.status=String(response.status);
        failure.retry=Number.isFinite(seconds)?Math.min(MAX_DELAY,Math.max(MIN_DELAY,seconds)):0;
        throw failure;
      }
      if(!response.ok)throw Object.assign(new Error('Display response unavailable'),{status:'http'});
      const now=Number(response.headers.get('X-WAPM-Board-Time'))*1000;
      const until=Number(response.headers.get('X-WAPM-Board-Token-Until'))*1000;
      if(!Number.isSafeInteger(now)||now<=0||!Number.isSafeInteger(until)||until<0)throw new Error('Invalid display clock');
      if(response.status===204){
        if(!data)throw new Error('No matching display snapshot');
      }else{
        if(response.status!==200 || !/^application\/json\b/i.test(response.headers.get('Content-Type')||''))throw new Error('Invalid display response');
        const fresh=await response.json();
        if(!/^[a-f0-9]{64}$/.test(fresh.ver)||!fresh.screen||!Array.isArray(fresh.rows)||!Array.isArray(fresh.notices))throw new Error('Invalid display data');
        if(!data||data.ver!==fresh.ver)failedPosters.clear();
        data=fresh;
        receipt=response.headers.get('X-WAPM-Board-Receipt')||'';
      }
      if(stopped)return null;
      if(report&&response.headers.get('X-WAPM-Board-Sampled')==='1'){
        lastReport=performance.now();
        if(presented===applied)presented='';
        if(lastFailure===failureCode)lastFailure='';
      }
      lastWall=Date.now();
      lastMonotonic=performance.now();
      serverTime=now;
      tokenUntil=until;
      recheck=Number(response.headers.get('X-WAPM-Board-Recheck'))*1000;
      cursor=response.headers.get('X-WAPM-Board-Cursor')||'';
      failures=0;
      retryUntil=0;
      if(bar.textContent)bar.textContent='';
      tick();
      return stopped?null:normalDelay();
    }finally{
      clearTimeout(timeout);
    }
 }
 function schedule(milliseconds){
    clearTimeout(pollTimer);
    if(!stopped)pollTimer=setTimeout(poll,milliseconds);
 }
 async function poll(){
    if(stopped||inFlight)return;
    const remaining=retryUntil-performance.now();
    if(remaining>0){schedule(remaining);return;}
    if(!navigator.onLine){schedule(4000);return;}
    inFlight=true;
    const began=performance.now();
    let wait;
    try{
      // One in-flight request per tab, and shared locking where the browser supports it.
      wait=navigator.locks ? await navigator.locks.request('wapm-fids:'+feed,{ifAvailable:true},lock=>lock?request():MIN_DELAY) : await request();
    }catch(error){
      failures++;
      lastFailure=error.status||((error.name==='AbortError')?'timeout':'network');
      wait=Math.max(error.retry||0,Math.min(MAX_DELAY,MIN_DELAY*2**Math.min(failures-1,5)));
      retryUntil=performance.now()+wait*1000;
      if(!stopped)bar.textContent=tr(lastWall&&!data?'expired':'offline');
    }finally{
      inFlight=false;
    }
    const resume=wakePending;
    wakePending=false;
    if(stopped||wait===null)return;
    const now=performance.now();
    const next=retryUntil>now?retryUntil:began+wait*1000;
    schedule(resume&&retryUntil<=now?0:Math.max(300,next-now)+Math.random()*180);
 }
 function wake(){
    if(stopped)return;
    if(inFlight){wakePending=true;return;}
    // Browser transitions do not bypass an explicit Retry-After or error backoff.
    schedule(Math.max(0,retryUntil-performance.now()));
 }
 addEventListener('offline',()=>{lastFailure='network';if(!stopped)bar.textContent=tr('offline');});
 addEventListener('online',()=>{failedPosters.clear();wake();});
 addEventListener('pageshow',wake);
 document.addEventListener('visibilitychange',()=>{lastPaint=performance.now();if(!document.hidden){tick();wake();}else visibleFlightKeys=[];});
 document.fonts?.ready.then(()=>{signature='';announcementKey='';tick();});
 addEventListener('resize',()=>{signature='';tick();});
 addEventListener('dblclick',()=>document.documentElement.requestFullscreen?.().catch(()=>{}));
 setInterval(tick,250);
 schedule(Math.random()*550);
})();
