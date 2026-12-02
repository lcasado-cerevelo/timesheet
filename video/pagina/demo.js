var DATA = {"total": 562.5, "chapters": [{"id": "introduccion", "title": "Introducción", "t": 0, "subs": []}, {"id": "consultor", "title": "El consultor", "t": 15.6, "subs": [{"t": 30.4, "title": "Su hoja de la semana", "id": "consultor-hoja"}, {"t": 39.7, "title": "Horas de cada día", "id": "consultor-dia"}, {"t": 48.6, "title": "Enviar a aprobación", "id": "consultor-enviar"}, {"t": 59.7, "title": "Todas sus semanas", "id": "consultor-semanas"}, {"t": 71.6, "title": "Mis comisiones", "id": "consultor-comisiones"}, {"t": 85.0, "title": "Crear su factura", "id": "consultor-facturas"}, {"t": 94.5, "title": "Historial de facturas", "id": "consultor-historial"}, {"t": 101.7, "title": "Reportes", "id": "consultor-reporte"}]}, {"id": "empleado", "title": "El empleado", "t": 108.2, "subs": [{"t": 123.8, "title": "Su hoja de la semana", "id": "empleado-hoja"}, {"t": 132.1, "title": "Códigos de tiempo", "id": "empleado-codigo"}, {"t": 141.6, "title": "Total y horas de la semana", "id": "empleado-total"}, {"t": 150.2, "title": "Todas sus semanas", "id": "empleado-semanas"}, {"t": 157.0, "title": "Comisiones", "id": "empleado-comisiones"}]}, {"id": "aprobador-interno", "title": "El aprobador interno", "t": 162.7, "subs": [{"t": 181.1, "title": "Hojas pendientes", "id": "aprobador-interno-pendientes"}, {"t": 190.4, "title": "Horas y notas", "id": "aprobador-interno-detalle"}, {"t": 195.6, "title": "Quién aprobó y firmas", "id": "aprobador-interno-firmas"}, {"t": 206.3, "title": "Aprobar o devolver", "id": "aprobador-interno-decidir"}, {"t": 215.8, "title": "Firma con contraseña", "id": "aprobador-interno-aprobada"}, {"t": 225.8, "title": "Historial", "id": "aprobador-interno-historial"}, {"t": 231.7, "title": "Tareas de los proyectos", "id": "aprobador-interno-tareas"}]}, {"id": "aprobador-externo", "title": "El aprobador externo", "t": 239.6, "subs": [{"t": 255.5, "title": "Hojas del cliente", "id": "aprobador-externo-pendientes"}, {"t": 264.6, "title": "Detalle de la semana", "id": "aprobador-externo-detalle"}, {"t": 273.0, "title": "Marcar varias semanas", "id": "aprobador-externo-varias"}, {"t": 280.2, "title": "Una sola contraseña", "id": "aprobador-externo-clave"}, {"t": 285.0, "title": "Aprobadas", "id": "aprobador-externo-aprobadas"}, {"t": 291.9, "title": "Lo ya aprobado", "id": "aprobador-externo-historial"}]}, {"id": "gerente-de-proyecto", "title": "El gerente de proyecto del cliente", "t": 297.9, "subs": [{"t": 317.0, "title": "Avance del proyecto", "id": "gerente-de-proyecto-avance"}, {"t": 324.4, "title": "Tareas y semanas", "id": "gerente-de-proyecto-tareas"}, {"t": 334.2, "title": "Reporte de horas", "id": "gerente-de-proyecto-reporte"}, {"t": 340.1, "title": "Por persona y estado", "id": "gerente-de-proyecto-persona"}, {"t": 349.6, "title": "Hoja para el cliente", "id": "gerente-de-proyecto-hoja"}, {"t": 355.8, "title": "Descargar PDF, Excel o CSV", "id": "gerente-de-proyecto-previa"}]}, {"id": "oficina", "title": "La oficina", "t": 365.4, "subs": [{"t": 384.2, "title": "Hojas de todas las personas", "id": "oficina-aprobaciones"}, {"t": 392.8, "title": "Horas sin enviar", "id": "oficina-curso"}, {"t": 400.1, "title": "Avance de proyectos", "id": "oficina-avance"}, {"t": 406.2, "title": "Comisiones pagadas", "id": "oficina-comisiones"}, {"t": 414.4, "title": "Facturas de consultores", "id": "oficina-facturas"}, {"t": 421.7, "title": "Reporte de la compañía", "id": "oficina-reporte"}, {"t": 426.6, "title": "Exportaciones", "id": "oficina-exportar"}]}, {"id": "dueno", "title": "El dueño", "t": 436.2, "subs": [{"t": 451.5, "title": "Personas y roles", "id": "dueno-personas"}, {"t": 460.4, "title": "Tipo, tarifa y retención", "id": "dueno-persona"}, {"t": 470.4, "title": "Condiciones de cobro", "id": "dueno-cobro"}, {"t": 478.3, "title": "Aprobadores del cliente", "id": "dueno-aprobadores"}, {"t": 485.4, "title": "Clientes", "id": "dueno-clientes"}, {"t": 489.7, "title": "Proyectos", "id": "dueno-proyectos"}, {"t": 493.8, "title": "Tarifa, presupuesto y personas", "id": "dueno-proyecto"}, {"t": 501.1, "title": "Servicios y tipo de aprobación", "id": "dueno-servicios"}, {"t": 513.1, "title": "Completar una tarea", "id": "dueno-completar"}, {"t": 519.4, "title": "Liberar comisiones", "id": "dueno-liberar"}, {"t": 526.1, "title": "Reglas de ajustes", "id": "dueno-reglas"}, {"t": 536.0, "title": "Marca", "id": "dueno-marca"}, {"t": 545.3, "title": "Integración contable", "id": "dueno-integracion"}]}, {"id": "cierre", "title": "Cierre", "t": 550.8, "subs": []}]};
(function(){
  var v=document.getElementById('v'), lista=document.getElementById('lista'), ahora=document.getElementById('ahora');
  var items=[], flat=[], actualId=null;
  function fmt(s){s=Math.round(s);return Math.floor(s/60)+':'+('0'+(s%60)).slice(-2)}
  DATA.chapters.forEach(function(c,i){
    var box=document.createElement('div'); box.className='cap'; box.id='c-'+c.id;
    var b=document.createElement('button'); b.type='button';
    b.innerHTML='<span class="n">'+(i===0||i===DATA.chapters.length-1?'•':i)+'</span><span>'+c.title+'</span><span class="tm">'+fmt(c.t)+'</span>';
    b.addEventListener('click',function(){go(c.id,c.t,true)});
    box.appendChild(b);
    var sw=document.createElement('div'); sw.className='subs';
    c.subs.forEach(function(s){
      var sb=document.createElement('button'); sb.type='button'; sb.className='sub'; sb.id='s-'+s.id;
      sb.innerHTML='<span>'+s.title+'</span><span class="tm">'+fmt(s.t)+'</span>';
      sb.addEventListener('click',function(){go(s.id,s.t,true)});
      sw.appendChild(sb); flat.push({id:s.id,t:s.t,el:sb,cap:box,title:s.title,ctitle:c.title});
    });
    box.appendChild(sw); lista.appendChild(box);
    items.push({id:c.id,t:c.t,el:box,title:c.title}); flat.push({id:c.id,t:c.t,el:null,cap:box,title:c.title,ctitle:c.title,isCap:true});
  });
  var all=flat.slice().sort(function(a,b){return a.t-b.t});
  function go(id,t,play){
    v.currentTime=t; if(play){var p=v.play(); if(p&&p.catch)p.catch(function(){})}
    try{history.replaceState(null,'','#'+id)}catch(e){}
    mark(t);
  }
  function mark(t){
    var capNow=null; items.forEach(function(c){ if(c.t<=t+0.05) capNow=c });
    items.forEach(function(c){ var on=(c===capNow); c.el.classList.toggle('on',on); if(on) c.el.classList.add('open'); else c.el.classList.remove('open') });
    var subNow=null; flat.forEach(function(s){ if(!s.isCap && s.t<=t+0.05 && (!capNow||s.cap===capNow.el)) subNow=s });
    flat.forEach(function(s){ if(!s.isCap) s.el.classList.toggle('on',s===subNow) });
    actualId=subNow?subNow.id:(capNow?capNow.id:null);
    if(capNow) ahora.innerHTML='Ahora: <b>'+capNow.title+'</b>'+(subNow?' · '+subNow.title:'');
  }
  v.addEventListener('timeupdate',function(){mark(v.currentTime)});
  v.addEventListener('seeked',function(){mark(v.currentTime)});
  function fromHash(){
    var id=decodeURIComponent((location.hash||'').slice(1)); if(!id) return false;
    var f=all.filter(function(x){return x.id===id})[0]; if(!f) return false;
    var t=f.t, start=function(){v.currentTime=t; mark(t)};
    if(v.readyState>0) start(); else v.addEventListener('loadedmetadata',start,{once:true});
    return true;
  }
  window.addEventListener('hashchange',fromHash);
  var aviso=document.getElementById('aviso'), tAviso;
  function decir(t){ aviso.textContent=t; clearTimeout(tAviso); tAviso=setTimeout(function(){aviso.textContent=''},2500) }
  document.getElementById('pant').addEventListener('click',function(){
    if(v.requestFullscreen) v.requestFullscreen();
    else if(v.webkitRequestFullscreen) v.webkitRequestFullscreen();
    else if(v.webkitEnterFullscreen) v.webkitEnterFullscreen();
    else decir('Tu navegador no permite pantalla completa desde aquí: usa el botón del reproductor.');
  });
  document.getElementById('copiar').addEventListener('click',function(){
    var url=location.href.split('#')[0]+(actualId?'#'+actualId:'');
    function listo(){ decir('Enlace copiado') }
    function respaldo(){ var ta=document.createElement('textarea'); ta.value=url; ta.style.position='fixed'; ta.style.opacity='0'; document.body.appendChild(ta); ta.select(); var ok=false; try{ok=document.execCommand('copy')}catch(e){} document.body.removeChild(ta); if(ok) listo(); else decir('No se pudo copiar. Copia la dirección de la barra del navegador.') }
    if(navigator.clipboard&&navigator.clipboard.writeText) navigator.clipboard.writeText(url).then(listo,respaldo); else respaldo();
  });
  if(!fromHash()){ items[0].el.classList.add('open','on') }
})();
