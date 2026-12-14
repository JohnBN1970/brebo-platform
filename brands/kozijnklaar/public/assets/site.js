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
  let currentType = 'kozijn', snapshot = null;
  function read() {
    const d = new FormData(form);
    const product = d.get('product'), color = d.get('color');
    const w = Number(d.get('width')), h = Number(d.get('height'));
    if (!types[product] || !colors[color] || !Number.isInteger(w) || w < 400 || w > 6000 || !Number.isInteger(h) || h < 400 || h > 3500) return null;
    return {product, color, width:w, height:h, material:String(d.get('material')), layout:String(d.get('layout')), layoutLabel:layout.selectedOptions[0]?.textContent || '', area:w*h/1e6};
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
      return;
    }
    const frame = colors[c.color][1], ratio = Math.min(290/c.width,220/c.height);
    const w = c.width*ratio, h = c.height*ratio, x = 220-w/2, y = 154-h/2;
    const f = Math.max(3,Math.min(11,Math.min(w,h)*.085));
    const ix=x+f, iy=y+f, iw=w-2*f, ih=h-2*f;
    const defs=svg('defs',{});
    const grad=svg('linearGradient',{id:'glass',x1:'0%',y1:'0%',x2:'100%',y2:'100%'},defs);
    svg('stop',{offset:'0%','stop-color':'#e6f4fb'},grad);
    svg('stop',{offset:'100%','stop-color':'#a7c7da'},grad);
    rect(x+4,y+5,w,h,'#23384416','none');
    rect(x,y,w,h,frame,'#697781',{'stroke-width':1.6});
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
    $('#window-preview').setAttribute('aria-label',`Schematische weergave: ${types[c.product].label}, ${c.layoutLabel}, ${c.width} bij ${c.height} millimeter, ${colors[c.color][0]}`);
    $('#preview-title').textContent=`${types[c.product].label} · ${colors[c.color][0]}`;
    $('#preview-size').textContent=`${c.width} × ${c.height} mm`;
    $('#preview-area').textContent=`${fmt.format(c.area)} m²`;
  }
  function invalidate() {
    if (!panel.hidden) {
      panel.hidden=true;
      snapshot=null;
      $('#request-status').textContent='';
    }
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
  document.querySelectorAll('.product-select').forEach(link=>link.addEventListener('click',()=>{
    invalidate();changeType(link.dataset.product,true);
  }));
  function rows(c) {
    return [ ['Type',types[c.product].label],['Afmetingen',`${c.width} × ${c.height} mm`],['Materiaal',c.material],['Indeling',c.layoutLabel],['Buitenkleur',colors[c.color][0]],['Indicatief oppervlak',`${fmt.format(c.area)} m²`] ];
  }
  form.addEventListener('submit',event=>{
    event.preventDefault();
    const c=read();if(!c||!form.reportValidity())return;
    snapshot=c;summary.replaceChildren();
    for(const [key,value] of rows(c)) {
      const row=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');
      dt.textContent=key;dd.textContent=value;row.append(dt,dd);summary.append(row);
    }
    panel.hidden=false;$('#request-status').textContent='';
    $('#request-title').focus({preventScroll:true});panel.scrollIntoView({block:'start'});
  });
  $('#edit-config').addEventListener('click',()=>{
    panel.hidden=true;snapshot=null;
    $('#configurator').scrollIntoView();widthInput.focus({preventScroll:true});
  });
  $('#request-form').addEventListener('submit',event=>{
    event.preventDefault();if(!snapshot||!event.currentTarget.reportValidity())return;
    const d=new FormData(event.currentTarget);
    const quantity=Number(d.get('quantity'));
    if(!Number.isInteger(quantity)||quantity<1||quantity>100)return;
    const note=String(d.get('notes')).trim().slice(0,500);
    const content=['KOZIJN KLAAR — FICTIEVE TESTAANVRAAG','Dit is een oriëntatie, geen offerte of verzonden aanvraag.','',...rows(snapshot).map(([k,v])=>`${k}: ${v}`),`Situatie: ${d.get('situation')}`,`Aantal: ${quantity}`,`Toelichting: ${note||'Geen'}`,'','Geen gegevens naar CompanyControl verstuurd.'].join('\r\n');
    const url=URL.createObjectURL(new Blob(['\ufeff',content],{type:'text/plain;charset=utf-8'}));
    const a=document.createElement('a');a.href=url;a.download='kozijn-klaar-testaanvraag.txt';document.body.appendChild(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),2000);
    $('#request-status').textContent='Samenvatting gedownload. Er is niets verzonden.';
  });
  changeType('kozijn',false);
})();
