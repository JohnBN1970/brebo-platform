'use strict';
(() => {
  const $ = (selector, root = document) => root.querySelector(selector);
  const form = $('#config-form');
  const menu = $('.menu-toggle');
  const nav = $('#main-nav');
  menu.addEventListener('click', () => {
    const open = menu.getAttribute('aria-expanded') !== 'true';
    menu.setAttribute('aria-expanded', String(open));
    nav.classList.toggle('open', open);
  });
  nav.addEventListener('click', event => {
    if (event.target.closest('a')) {
      menu.setAttribute('aria-expanded', 'false');
      nav.classList.remove('open');
    }
  });
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && nav.classList.contains('open')) {
      menu.setAttribute('aria-expanded', 'false');
      nav.classList.remove('open');
      menu.focus();
    }
  });
  const types = {
    kozijn: {label:'Kozijn', dimensions:[1500,1400], layouts:[['fixed','Vast glas'],['two','Twee vakken'],['turn','Draai-kiep + vast'],['three','Drie vakken']]},
    raam: {label:'Raam', dimensions:[1000,1200], layouts:[['fixed','Vast raam'],['turn','Draai-kiepraam'],['two','Twee vakken']]},
    deur: {label:'Deur', dimensions:[1000,2200], layouts:[['panel','Paneeldeur'],['half','Half glas'],['glazed','Volledig glas']]},
    schuifpui: {label:'Schuifpui', dimensions:[2800,2200], layouts:[['slide','Twee delen'],['slide3','Drie delen']]}
  };
  const colors = {
    wit:['Wit','#f4f4ef'], antraciet:['Antraciet','#364149'], zwart:['Zwart','#17191c'], creme:['Crème','#e8dfca']
  };
  const widthInput = $('#width'), heightInput = $('#height'), layout = $('#layout');
  const drawing = $('#drawing'), panel = $('#aanvraag'), summary = $('#request-summary');
  const ns = 'http://www.w3.org/2000/svg';
  const fmt = new Intl.NumberFormat('nl-NL',{minimumFractionDigits:2,maximumFractionDigits:2});
  const scaleMode = $('#scale-mode');
  const project = [];
  const projectPanel = $('#project-panel'), projectList = $('#project-list');
  const quantityInput = $('#design-quantity'), locationInput = $('#design-location');
  const MAX_DESIGNS = 30;
  // Same drawing units per millimetre for every allowed size and product.
  const FIXED_SCALE = 0.05;
  let currentType = 'kozijn', snapshot = null, editingId = null, nextId = 1;
  function read() {
    const d = new FormData(form);
    const product = d.get('product'), color = d.get('color');
    const w = Number(d.get('width')), h = Number(d.get('height'));
    if (!types[product] || !colors[color] || !Number.isInteger(w) || w < 400 || w > 6000 || !Number.isInteger(h) || h < 400 || h > 3500) return null;
    const material=String(d.get('material')), arrangement=String(d.get('layout'));
    if (!types[product].layouts.some(([value])=>value===arrangement) || !['Nog te bepalen','Kunststof','Aluminium','Hout'].includes(material)) return null;
    return {product, color, width:w, height:h, material, layout:arrangement, layoutLabel:layout.selectedOptions[0]?.textContent || '', area:w*h/1e6};
  }
  // Fictieve, vervangbare testtarieven. Geen verkoopprijzen.
  const testRates = {
    kozijn: {base:280,area:360}, raam:{base:240,area:380},
    deur:{base:540,area:410}, schuifpui:{base:900,area:490}
  };
  const materialFactor = {'Nog te bepalen':1,Kunststof:1,Aluminium:1.3,Hout:1.2};
  const glassFactor = {fixed:1,two:1.12,turn:1.22,three:1.2,panel:1.08,half:1.14,glazed:1.22,slide:1.3,slide3:1.42};
  const colorFactor = {wit:1,antraciet:1.07,zwart:1.09,creme:1.04};
  function testPrice(c) {
    const rate=testRates[c.product];
    return Math.round((rate.base+rate.area*c.area)*materialFactor[c.material]*glassFactor[c.layout]*colorFactor[c.color]*100)/100;
  }
  function projectPrice() {return Math.round(project.reduce((sum,c)=>sum+testPrice(c)*c.quantity,0)*100)/100;}
  function activePrice() {const c=read();return c?testPrice(c):null;}
  function refreshPrice() {
    const c=read();
    const preview=$('#kk-config-price');
    if(preview) preview.textContent=c?demoMoney(testPrice(c)):'Controleer de maten';
    const net=$('#kk-config-net');
    if(net) {const rate=readBenefit().demoPercent;const amount=c?testPrice(c):null;net.textContent=amount===null?'—':demoMoney(Math.round((amount-Math.round(amount*rate)/100)*100)/100)+' ('+rate+'% voordeel)';}
    if(demoAmountInput) {
      const price=project.length?projectPrice():activePrice();
      demoAmountInput.value=price===null?'':price.toFixed(2);
      const result=readBenefit();
      updateKlikvoordeelRequestSummary(result);
      const live=$('#kk-benefit-live-rate');
      if(live) {
        $('#kk-benefit-live-savings').textContent=result.demoSavings===null?'Prijs niet beschikbaar':'Besparing: '+demoMoney(result.demoSavings);
        $('#kk-benefit-live-total').textContent=result.demoTotal===null?'':'Na korting: '+demoMoney(result.demoTotal);
      }
    }
  }
  function changeType(type, reset) {
    if (!types[type]) return;
    const radio = form.querySelector(`input[name="product"][value="${type}"]`);
    radio.checked = true;
    currentType = type;
    const choices = types[type].layouts;
    layout.replaceChildren(...choices.map(([value, name]) => new Option(name,value)));
    if (type === 'kozijn') layout.value = 'two';
    if (reset) [widthInput.value, heightInput.value] = types[type].dimensions;
    render();
  }
  function svg(tag, attrs, parent = drawing, text) {
    const el = document.createElementNS(ns,tag);
    for (const [k,v] of Object.entries(attrs)) el.setAttribute(k,String(v));
    if (text !== undefined) el.textContent = text;
    parent.appendChild(el);
    return el;
  }
  function rect(x,y,w,h,fill,stroke='#586775',extra={}) {return svg('rect',{x,y,width:Math.max(0,w),height:Math.max(0,h),fill,stroke,'stroke-width':1,...extra});}
  function line(x1,y1,x2,y2,stroke='#526676',extra={}) {return svg('line',{x1,y1,x2,y2,stroke,'stroke-width':1.4,...extra});}
  function txt(x,y,text,attrs={}) {return svg('text',{x,y,'text-anchor':'middle',fill:'#415664','font-size':12,'font-family':'system-ui,sans-serif','font-weight':650,...attrs},drawing,text);}
  function glass(x,y,w,h) {
    rect(x,y,w,h,'url(#glass)',' #82a0b0'.trim());
    if(w>12&&h>12) {
      line(x+w*.14,y+h*.63,x+w*.7,y+h*.11,'#ffffff',{'stroke-width':1.8,opacity:.85});
      line(x+w*.18,y+h*.84,x+w*.9,y+h*.15,'#ffffff',{'stroke-width':1.2,opacity:.6});
    }
  }
  function render() {
    const c = read();
    drawing.replaceChildren();
    if (!c) {
      $('#preview-size').textContent = 'Controleer de afmetingen';
      $('#preview-area').textContent = '—';
      txt(220,170,'Vul geldige maten in.');
      refreshPrice();
      return;
    }
    const fixed = scaleMode.value === 'fixed';
    const frame = colors[c.color][1], ratio = fixed ? FIXED_SCALE : Math.min(290/c.width,220/c.height);
    $('#scale-caption').textContent = fixed
      ? 'Vaste schaal voor alle maten en typen. De maatbalk van 1 meter blijft gelijk.'
      : 'Detailweergave: de schets wordt passend gemaakt. Gebruik vaste schaal om de werkelijke maatverhoudingen te vergelijken.';
    const w = c.width*ratio, h = c.height*ratio, x = 220-w/2, y = 154-h/2;
    const f = Math.max(3,Math.min(11,Math.min(w,h)*.085));
    const ix=x+f, iy=y+f, iw=w-2*f, ih=h-2*f;
    const defs=svg('defs',{});
    const grad=svg('linearGradient',{id:'glass',x1:'0%',y1:'0%',x2:'100%',y2:'100%'},defs);
    svg('stop',{offset:'0%','stop-color':'#e6f4fb'},grad);
    svg('stop',{offset:'100%','stop-color':'#a7c7da'},grad);
    rect(x+4,y+5,w,h,'#23384416','none');
    rect(x,y,w,h,frame,'#697781',{'stroke-width':1.6,'data-frame-outline':'true'});
    const handleColor = c.color === 'wit'||c.color==='creme' ? '#53636c' : '#f1f3f5';
    const divisions = ['two','slide'].includes(c.layout) || (c.layout==='turn'&&c.product==='kozijn') ? 2 : ['three','slide3'].includes(c.layout) ? 3 : 1;
    if(c.product==='deur' && c.layout!=='glazed') {
      rect(ix,iy,iw,ih,frame,'#7c8b93');
      if(c.layout==='half') glass(ix+iw*.15,iy+ih*.08,iw*.7,ih*.48);
      else rect(ix+iw*.15,iy+ih*.12,iw*.7,ih*.72,frame,'#7c8b93',{'stroke-width':1.5});
      line(ix+iw*.77,iy+ih*.55,ix+iw*.91,iy+ih*.55,handleColor,{'stroke-width':3,'stroke-linecap':'round'});
    } else {
      const paneW=(iw-(divisions-1)*f)/divisions;
      for(let i=0;i<divisions;i++) glass(ix+i*(paneW+f),iy,paneW,ih);
      if(c.layout==='turn') {
        const px=ix+(divisions-1)*(paneW+f);
        svg('path',{d:`M${px+2} ${iy+ih/2} L${px+paneW-2} ${iy+2} L${px+paneW-2} ${iy+ih-2} Z`,fill:'none',stroke:'#607787','stroke-width':1.2,'stroke-dasharray':'5 3'});
        line(px+4,iy+ih/2-5,px+4,iy+ih/2+5,handleColor,{'stroke-width':3,'stroke-linecap':'round'});
      }
      if(c.layout.startsWith('slide')) {
        const px=ix+Math.max(0,(divisions-1)*(paneW+f));
        line(px+paneW*.16,iy+ih*.82,px+paneW*.83,iy+ih*.82,'#31536a',{'stroke-width':2});
        svg('path',{d:`M${px+paneW*.69} ${iy+ih*.75} L${px+paneW*.83} ${iy+ih*.82} L${px+paneW*.69} ${iy+ih*.89}`,fill:'none',stroke:'#31536a','stroke-width':2});
      }
      if(c.product==='deur') line(ix+iw*.77,iy+ih*.55,ix+iw*.92,iy+ih*.55,handleColor,{'stroke-width':3,'stroke-linecap':'round'});
    }
    const dim='#6b8494';
    line(x,y+h+8,x,y+h+32,dim);line(x+w,y+h+8,x+w,y+h+32,dim);line(x,y+h+26,x+w,y+h+26,dim);
    txt(220,y+h+44,`${c.width} mm`);
    line(x-8,y,x-30,y,dim);line(x-8,y+h,x-30,y+h,dim);line(x-24,y,x-24,y+h,dim);
    txt(x-35,154,`${c.height} mm`,{transform:`rotate(-90 ${x-35} 154)`});
    if (fixed) {
      // A reference metre remains the same length even when both dimensions change.
      const start=70, end=start+1000*FIXED_SCALE, sy=319;
      line(start,sy,end,sy,'#31536a',{'stroke-width':2,'data-scale-bar':'true'});
      line(start,sy-4,start,sy+4,'#31536a');
      line(end,sy-4,end,sy+4,'#31536a');
      txt((start+end)/2,sy-8,'1 m',{'font-size':11});
    }
    $('#window-preview').setAttribute('aria-label',`Schematische weergave: ${types[c.product].label}, ${c.layoutLabel}, ${c.width} bij ${c.height} millimeter, ${colors[c.color][0]}`);
    $('#preview-title').textContent=`${types[c.product].label} · ${colors[c.color][0]}`;
    $('#preview-size').textContent=`${c.width} × ${c.height} mm`;
    $('#preview-area').textContent=`${fmt.format(c.area)} m²`;
    refreshPrice();
  }
  function invalidate() {
    if (!panel.hidden) {
      panel.hidden=true;
      snapshot=null;
      $('#request-status').textContent='';
    }
    if(editingId!==null) $('#design-status').textContent='Wijzigingen nog niet bewaard.';
  }
  form.addEventListener('change', e => {
    invalidate();
    if(e.target.name==='product' && e.target.value!==currentType) changeType(e.target.value,true);
    else render();
  });
  form.addEventListener('input',e=>{
    invalidate();
    if(e.target.name!=='product') render();
  });
  scaleMode.addEventListener('change',render);
  function rows(c) {
    return [
      ['Type',types[c.product].label],
      ['Afmetingen',String(c.width)+' × '+String(c.height)+' mm'],
      ['Materiaal',c.material],['Indeling',c.layoutLabel],
      ['Buitenkleur',colors[c.color][0]],
      ['Ruimte',c.location || 'Niet opgegeven'],
      ['Aantal',String(c.quantity)],
      ['Testprijs per stuk',demoMoney(testPrice(c))],
      ['Testprijs totaal',demoMoney(testPrice(c)*c.quantity)],
      ['Indicatief oppervlak per stuk',fmt.format(c.area)+' m²'],
      ['Indicatief totaaloppervlak',fmt.format(c.area*c.quantity)+' m²']
    ];
  }
  function totals() {
    return {
      quantity:project.reduce((sum,c)=>sum+c.quantity,0),
      area:project.reduce((sum,c)=>sum+c.area*c.quantity,0)
    };
  }
  function updateEditorLabel() {
    $('#design-mode').textContent=editingId===null
      ? 'Nieuw ontwerp. Kies wat je in gedachten hebt.'
      : 'Je past een eerder bewaard ontwerp aan.';
    $('#save-design').textContent=editingId===null
      ? 'Bewaar ontwerp en ga verder →' : 'Bewaar wijzigingen en ga verder →';
  }
  function focusEditor() {
    $('#configurator').scrollIntoView({block:'start'});
    widthInput.focus({preventScroll:true});
  }
  function newDesign(type='kozijn', scroll=true) {
    panel.hidden=true;
    snapshot=null;
    editingId=null;
    form.reset();
    quantityInput.value='1';
    locationInput.value='';
    changeType(type,true);
    $('#design-status').textContent='';
    updateEditorLabel();
    if(scroll) focusEditor();
  }
  document.querySelectorAll('.product-select').forEach(link=>link.addEventListener('click',()=>{
    newDesign(link.dataset.product,false);
  }));
  function editDesign(id) {
    const c=project.find(item=>item.id===id);
    if(!c) return;
    panel.hidden=true;
    snapshot=null;
    editingId=id;
    changeType(c.product,false);
    widthInput.value=String(c.width);
    heightInput.value=String(c.height);
    $('#material').value=c.material;
    layout.value=c.layout;
    form.querySelector('input[name="color"][value="'+c.color+'"]').checked=true;
    quantityInput.value=String(c.quantity);
    locationInput.value=c.location;
    render();
    $('#design-status').textContent='';
    updateEditorLabel();
    focusEditor();
  }
  function button(label,action,accessible) {
    const el=document.createElement('button');
    el.type='button';
    el.className='text-link project-link';
    el.textContent=label;
    if(accessible) el.setAttribute('aria-label',accessible);
    el.addEventListener('click',action);
    return el;
  }
  function renderProject() {
    projectPanel.hidden=project.length===0;
    projectList.replaceChildren();
    const total=totals();
    $('#project-total').textContent=String(project.length)+' ontwerpen · '+String(total.quantity)+' elementen · '+fmt.format(total.area)+' m² · testprijs '+demoMoney(projectPrice());
    refreshPrice();
    project.forEach((c,index)=>{
      const li=document.createElement('li');
      li.className='project-item';
      li.dataset.designId=String(c.id);
      const number=document.createElement('span');
      number.className='project-number';
      number.textContent=String(index+1).padStart(2,'0');
      const info=document.createElement('div');
      info.className='project-info';
      const title=document.createElement('strong');
      title.textContent=types[c.product].label+(c.location?' · '+c.location:'');
      const meta=document.createElement('small');
      meta.textContent=String(c.width)+' × '+String(c.height)+' mm · '+c.layoutLabel+' · '+c.material+' · '+colors[c.color][0];
      info.append(title,meta);
      const amount=document.createElement('div');
      amount.className='project-amount';
      const count=document.createElement('strong');
      count.textContent=String(c.quantity)+'×';
      const area=document.createElement('small');
      area.textContent=fmt.format(c.area*c.quantity)+' m²';
      amount.append(count,area);
      const actions=document.createElement('div');
      actions.className='project-item-actions';
      actions.append(button('Bewerk',()=>editDesign(c.id),'Bewerk ontwerp '+String(index+1)),
        button('Verwijder',()=>removeDesign(c.id),'Verwijder ontwerp '+String(index+1)));
      li.append(number,info,amount,actions);
      projectList.append(li);
    });
  }
  function review(id) {
    snapshot=project.find(c=>c.id===id)||project[0]||null;
    if(!snapshot) {panel.hidden=true;return;}
    summary.replaceChildren();
    for(const [key,value] of rows(snapshot)) {
      const row=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');
      dt.textContent=key;dd.textContent=value;row.append(dt,dd);summary.append(row);
    }
    const total=totals();
    $('#request-project-count').textContent='De download bevat alle '+String(project.length)+' bewaarde ontwerpen ('+String(total.quantity)+' elementen).';
    panel.hidden=false;
    refreshPrice();
    $('#request-status').textContent='';
    $('#request-title').focus({preventScroll:true});panel.scrollIntoView({block:'start'});
  }
  function removeDesign(id) {
    const index=project.findIndex(c=>c.id===id);
    if(index<0)return;
    project.splice(index,1);
    const reviewing=!panel.hidden;
    if(editingId===id){
      editingId=null;
      updateEditorLabel();
      $('#design-status').textContent='Ontwerp verwijderd. Je kunt een nieuw ontwerp bewaren.';
    }
    renderProject();
    if(reviewing) review(snapshot?.id);
    else if(project.length) $('#project-title').focus({preventScroll:true});
    else focusEditor();
  }
  form.addEventListener('submit',event=>{
    event.preventDefault();
    const c=read();if(!c||!form.reportValidity())return;
    const quantity=Number(quantityInput.value);
    if(!Number.isInteger(quantity)||quantity<1||quantity>100)return;
    const existing=project.findIndex(item=>item.id===editingId);
    if(existing<0 && project.length>=MAX_DESIGNS){
      $('#design-status').textContent='Maximaal '+String(MAX_DESIGNS)+' verschillende ontwerpen. Bewerk of verwijder eerst een ontwerp.';
      return;
    }
    const item={...c,id:existing>=0?editingId:nextId++,quantity,location:locationInput.value.trim().slice(0,60)};
    if(existing>=0)project[existing]=item;
    else project.push(item);
    editingId=item.id;
    updateEditorLabel();
    $('#design-status').textContent='Ontwerp bewaard in deze aanvraag.';
    renderProject();
    review(item.id);
  });
  $('#new-design').addEventListener('click',()=>newDesign());
  $('#review-project').addEventListener('click',()=>review(editingId));
  $('#edit-config').addEventListener('click',()=>{
    if(snapshot) editDesign(snapshot.id);
  });
  // Illustrative only: no commercial or server-authoritative discount calculation.
  const benefitQuestions = [
    ['benefit_dimensions', "Heb je globale maten van de kozijnen beschikbaar?"],
    ['benefit_photos', "Heb je foto's van de bestaande situatie beschikbaar?"],
    ['benefit_combined', "Kunnen de gekozen kozijnen in één werkfase worden geplaatst?"],
    ['benefit_flexible', "Ben je flexibel in het kiezen van een montageperiode?"],
    ['benefit_clear', "Kun je de binnenruimte rond de kozijnen vrijmaken voor montage?"]
  ];
  const benefitForm = $('#request-form');
  const benefitAnswers = {yes:'Ja',no:'Nee',unknown:'Weet ik nog niet'};
  const demoAmountInput = $('#kk-benefit-order-value');
  const demoMoney = value => new Intl.NumberFormat('nl-NL',{style:'currency',currency:'EUR',minimumFractionDigits:2,maximumFractionDigits:2}).format(value);
  function readDemoAmount() {
    if (!demoAmountInput) return null;
    const raw=demoAmountInput.value.trim();
    if (raw==='') return null;
    const value=Number(raw);
    return Number.isFinite(value)&&value>=0&&value<=10000000?value:null;
  }
  function readBenefit() {
    const data=new FormData(benefitForm);
    const answers=benefitQuestions.map(([name,label])=>{
      const raw=data.get(name);
      const value=typeof raw==='string' && Object.hasOwn(benefitAnswers,raw)?raw:null;
      return {label,value};
    });
    const yes=answers.filter(a=>a.value==='yes').length;
    const demoPercent=Math.min(5,yes);
    const demoAmount=project.length?projectPrice():activePrice();
    const demoSavings=demoAmount===null?null:Math.round(demoAmount*demoPercent)/100;
    const demoTotal=demoSavings===null?null:Math.round((demoAmount-demoSavings)*100)/100;
    return {answers,answered:answers.filter(a=>a.value!==null).length,points:Math.min(100,yes*20),demoPercent,demoAmount,demoSavings,demoTotal};
  }
  function updateKlikvoordeelRequestSummary(result) {
    const box=$('#kk-quote-benefit-summary');
    if(!box)return;
    box.hidden=result.answered===0;
    $('#kk-quote-benefit-rate').textContent='Klikvoordeel: '+String(result.demoPercent)+'%';
    $('#kk-quote-benefit-euros').textContent=result.demoSavings===null
      ? 'Stel een kozijn samen om je voordeel te zien.'
      : 'Jouw voordeel: '+demoMoney(result.demoSavings)+' op '+demoMoney(result.demoAmount)+'.';
    $('#kk-quote-benefit-total').textContent=result.demoTotal===null
      ? ''
      : 'Prijs na Klikvoordeel: '+demoMoney(result.demoTotal)+'.';
  }
  function renderBenefit() {
    const result=readBenefit();
    $('#benefit-points').textContent=String(result.points)+' / 100 punten';
    $('#benefit-discount').textContent=String(result.demoPercent)+'%';
    $('#benefit-progress').value=result.points;
    $('#benefit-answered').textContent=String(result.answered)+' van '+String(benefitQuestions.length)+' vragen beantwoord.';
    updateKlikvoordeelRequestSummary(result);
    refreshPrice();
  }
  // One shared picker keeps the selection when switching between both questionnaires.
  const photoPicker=$('#kk-photo-picker'), photoFiles=$('#kk-photo-files');
  const photoStatus=$('#kk-photo-status'), photoRequestSlot=$('#kk-photo-request-slot');
  function clearPhotos() {
    photoFiles.value='';
    photoStatus.textContent='';
  }
  function syncPhotos(inDialog=false) {
    const yes=benefitForm.querySelector('input[name="benefit_photos"]:checked')?.value==='yes';
    if(!yes) clearPhotos();
    const slot=inDialog?$('#kk-photo-dialog-slot'):photoRequestSlot;
    if(photoPicker.parentElement!==slot) slot.append(photoPicker);
    photoPicker.hidden=!yes;
  }
  photoFiles.addEventListener('change',()=>{
    const files=Array.from(photoFiles.files);
    const allowed=['image/jpeg','image/png','image/webp','image/heic','image/heif'];
    if(files.length>10||files.some(file=>file.size>10*1024*1024||!(allowed.includes(file.type)||(!file.type&&/\.(jpe?g|png|webp|heic|heif)$/i.test(file.name))))) {
      clearPhotos();
      photoStatus.textContent='Kies maximaal 10 JPG-, PNG-, WebP- of HEIC/HEIF-foto’s van elk maximaal 10 MB.';
      return;
    }
    photoStatus.textContent=files.length?files.length+' foto’s geselecteerd. Nog niet verzonden.':'';
  });
  $('#kk-photo-clear').addEventListener('click',clearPhotos);
  syncPhotos();
  benefitForm.addEventListener('change',event=>{
    if(event.target.name.startsWith('benefit_')) {
      if(event.target.name==='benefit_photos') syncPhotos(photoPicker.parentElement===$('#kk-photo-dialog-slot'));
      renderBenefit();
      $('#request-status').textContent='';
    }
  });
  $('#benefit-reset').addEventListener('click',()=>{
    for(const [name] of benefitQuestions) {
      benefitForm.querySelectorAll('input[name="'+name+'"]').forEach(el=>{el.checked=false;});
    }
    syncPhotos();
    renderBenefit();
    $('#request-status').textContent='';
  });
  renderBenefit();
  // Header-led Klikvoordeel wizard shares the exact same answers as the request form.
  const kkDialog=$('#kk-klikvoordeel-dialog');
  if(kkDialog) {
    const kkOpen=$('#kk-klikvoordeel-open');
    const kkQuestions=[
      {name:'benefit_dimensions',title:'Heb je globale maten van de kozijnen beschikbaar?'},
      {name:'benefit_photos',title:"Heb je foto's van de bestaande situatie beschikbaar?"},
      {name:'benefit_combined',title:'Kunnen de gekozen kozijnen in één werkfase worden geplaatst?'},
      {name:'benefit_flexible',title:'Ben je flexibel in het kiezen van een montageperiode?'},
      {name:'benefit_clear',title:'Kun je de binnenruimte rond de kozijnen vrijmaken voor montage?'}
    ];
    const kkTitle=$('#kk-benefit-question-title'),kkOptions=$('#kk-benefit-options');
    const kkProgress=$('#kk-benefit-progress'),kkCount=$('#kk-benefit-count');
    const kkBack=$('#kk-benefit-back'),kkNext=$('#kk-benefit-next');
    const kkForm=$('#kk-benefit-form'),kkFinished=$('#kk-benefit-finished');
    let kkIndex=0;
    function updateKlikvoordeelModal() {
      const result=readBenefit();
      $('#kk-benefit-live-rate').textContent=result.demoPercent+'%';
      $('#kk-benefit-live-savings').textContent=result.demoSavings===null
        ? 'Stel een kozijn samen om je voordeel te zien.'
        : 'Jouw voordeel: '+demoMoney(result.demoSavings);
      $('#kk-benefit-live-total').textContent=result.demoTotal===null?'':'Na korting: '+demoMoney(result.demoTotal);
      $('#kk-benefit-result-copy').textContent=result.demoAmount===null
        ? 'Je hebt '+result.answers.filter(a=>a.value==='yes').length+' positieve antwoorden. Stel een kozijn samen om je voordeel in euro’s te zien.'
        : 'Op basis van de berekende prijs '+demoMoney(result.demoAmount)+' is jouw voordeel '+demoMoney(result.demoSavings)+'.';
      $('#kk-benefit-result-rate').textContent=result.demoPercent+'%';
      $('#kk-benefit-result-euros').textContent=result.demoSavings===null?'Nog geen prijs':demoMoney(result.demoSavings);
      $('#kk-benefit-result-total').textContent=result.demoTotal===null?'Stel een kozijn samen':demoMoney(result.demoTotal);
    }
    function renderKlikvoordeelStep() {
      const question=kkQuestions[kkIndex];
      const saved=readBenefit().answers[kkIndex].value;
      kkTitle.textContent=question.title;
      kkOptions.replaceChildren();
      [['yes','Ja'],['no','Nee'],['unknown','Weet ik nog niet']].forEach(([value,labelText])=>{
        const label=document.createElement('label');
        const input=document.createElement('input');
        input.type='radio';input.name='kk-wizard-answer';input.value=value;input.checked=saved===value;
        input.addEventListener('change',()=>{
          const source=benefitForm.querySelector('input[name="'+question.name+'"][value="'+value+'"]');
          if(source){source.checked=true;source.dispatchEvent(new Event('change',{bubbles:true}));}
          renderKlikvoordeelStep();
          updateKlikvoordeelModal();
        });
        const span=document.createElement('span');span.textContent=labelText;
        label.append(input,span);kkOptions.append(label);
      });
      syncPhotos(question.name==='benefit_photos');
      kkProgress.style.width=((kkIndex+1)/kkQuestions.length*100)+'%';
      kkCount.textContent='Vraag '+(kkIndex+1)+' van '+kkQuestions.length;
      kkBack.disabled=kkIndex===0;
      kkNext.textContent=kkIndex===kkQuestions.length-1?'Bekijk mijn voordeel':'Volgende';
      kkNext.disabled=!saved;
      updateKlikvoordeelModal();
    }
    kkOpen.addEventListener('click',()=>{refreshPrice();kkIndex=0;kkForm.hidden=false;kkFinished.hidden=true;kkDialog.showModal();renderKlikvoordeelStep();});
    $('#kk-benefit-close').addEventListener('click',()=>kkDialog.close());
    kkDialog.addEventListener('close',()=>syncPhotos());
    kkDialog.addEventListener('click',event=>{if(event.target===kkDialog)kkDialog.close();});
    kkBack.addEventListener('click',()=>{if(kkIndex>0){kkIndex--;renderKlikvoordeelStep();}});
    kkNext.addEventListener('click',()=>{
      if(!readBenefit().answers[kkIndex].value)return;
      if(kkIndex<kkQuestions.length-1){kkIndex++;renderKlikvoordeelStep();return;}
      kkForm.hidden=true;kkFinished.hidden=false;kkProgress.style.width='100%';
      kkCount.textContent='Alle vragen beantwoord';updateKlikvoordeelModal();
    });
    $('#kk-benefit-restart').addEventListener('click',()=>{kkIndex=0;kkForm.hidden=false;kkFinished.hidden=true;renderKlikvoordeelStep();});
    $('#kk-benefit-to-configurator').addEventListener('click',()=>{
      kkDialog.close();$('#configurator').scrollIntoView({behavior:window.matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth',block:'start'});
    });
    demoAmountInput.readOnly=true;
    demoAmountInput.addEventListener('input',()=>{refreshPrice();updateKlikvoordeelModal();});
  }
  $('#request-form').addEventListener('submit',event=>{
    event.preventDefault();
    if(!project.length||!event.currentTarget.reportValidity())return;
    const d=new FormData(event.currentTarget);
    const note=String(d.get('notes')).trim().slice(0,500);
    const total=totals();
    const content=['KOZIJN KLAAR — FICTIEVE TESTAANVRAAG','Dit is een oriëntatie, geen offerte of verzonden aanvraag.','',
      'Ontwerpen: '+String(project.length),'Totaal aantal elementen: '+String(total.quantity),'Indicatief totaaloppervlak: '+fmt.format(total.area)+' m²',''];
    project.forEach((c,index)=>{
      content.push('ONTWERP '+String(index+1),...rows(c).map(([k,v])=>k+': '+v),'');
    });
    const benefit=readBenefit();
    content.push('KLIKVOORDEEL — UITSLUITEND DEMO',
      'Vragenlijstversie: klikvoordeel-demo-v1',
      ...benefit.answers.map(a=>a.label+' '+(a.value===null?'Niet beantwoord':benefitAnswers[a.value])),
      'Voorbereidingsscore: '+String(benefit.points)+' / 100 punten',
      'Voorbeeldkorting (geen toegekende korting): '+String(benefit.demoPercent)+'%',
      'Voorbeeldbedrag: '+(benefit.demoAmount===null?'Niet ingevuld':demoMoney(benefit.demoAmount)),
      'Jouw voordeel: '+(benefit.demoSavings===null?'Niet berekend':demoMoney(benefit.demoSavings)),
      'Prijs na Klikvoordeel: '+(benefit.demoTotal===null?'Niet berekend':demoMoney(benefit.demoTotal)),
      'Geen recht op korting. Dit is uitsluitend een demonstratie; definitieve prijzen en actievoorwaarden worden later vastgesteld.','');
    content.push('Situatie: '+String(d.get('situation')),'Toelichting: '+(note||'Geen'),'','Geen gegevens naar CompanyControl verstuurd.');
    const url=URL.createObjectURL(new Blob(['\ufeff',content.join('\r\n')],{type:'text/plain;charset=utf-8'}));
    const a=document.createElement('a');a.href=url;a.download='kozijn-klaar-testaanvraag.txt';document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),2000);
    $('#request-status').textContent='Samenvatting gedownload. Er is niets verzonden.';
  });
  // The decorative van follows document scroll progress, not an independent timer.
  const scrollVan = $('#scroll-van');
  const scrollVanVehicle = $('#scroll-van-vehicle');
  if (scrollVan && scrollVanVehicle) {
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    let scrollVanFrame = 0;
    const updateScrollVan = () => {
      scrollVanFrame = 0;
      const inset = 12;
      if (reducedMotion.matches) {
        scrollVan.style.setProperty('--scroll-x', inset + 'px');
        scrollVanVehicle.style.setProperty('--scroll-x', inset + 'px');
        scrollVan.dataset.scrollProgress = '0.000';
        scrollVan.classList.remove('is-driving');
        return;
      }
      const maxScroll = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
      const progress = maxScroll === 0 ? 0 : Math.min(1, Math.max(0, window.scrollY / maxScroll));
      const vehicleWidth = scrollVanVehicle.getBoundingClientRect().width;
      const maxX = Math.max(inset, window.innerWidth - vehicleWidth - inset);
      const x = inset + (maxX - inset) * progress;
      scrollVan.style.setProperty('--scroll-x', x.toFixed(2) + 'px');
      scrollVanVehicle.style.setProperty('--scroll-x', x.toFixed(2) + 'px');
      scrollVan.dataset.scrollProgress = progress.toFixed(3);
      scrollVan.classList.toggle('is-driving', progress > 0.015);
    };
    const scheduleScrollVan = () => {
      if (scrollVanFrame) return;
      scrollVanFrame = window.requestAnimationFrame(updateScrollVan);
    };
    window.addEventListener('scroll', scheduleScrollVan, {passive:true});
    window.addEventListener('resize', scheduleScrollVan, {passive:true});
    window.addEventListener('load', scheduleScrollVan, {once:true});
    if (typeof reducedMotion.addEventListener === 'function') {
      reducedMotion.addEventListener('change', scheduleScrollVan);
    }
    if ('ResizeObserver' in window) {
      new ResizeObserver(scheduleScrollVan).observe(document.documentElement);
    }
    updateScrollVan();
  }
  changeType('kozijn',false);
})();
