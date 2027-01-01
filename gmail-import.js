/* Al Día: optional Gmail preview; no balance/history writes. */
(() => {
  function init() {
    const gate=document.getElementById('accountGate');
    const sheet=gate?.querySelector('.accountSheet');
    if(!sheet || document.getElementById('gmailImport')) return;
    const box=document.createElement('section');
    box.id='gmailImport'; box.className='accountSection'; box.hidden=true;
    box.innerHTML='<div class="accountSectionTitle">Gmail · Alertas bancarias</div><p>Google permite lectura del buzón. Al Día solo busca remitentes bancarios configurados. No envía ni modifica correos, ni registra movimientos sin revisión.</p><label><input type="checkbox" id="gmailConsent"> Autorizo consultar alertas bancarias.</label><button class="accountAction gold" type="button" id="gmailConnect">Conectar Gmail</button><button class="accountAction" type="button" id="gmailPreview" hidden>Revisar alertas</button><button class="accountAction" type="button" id="gmailDisconnect" hidden>Desvincular Gmail</button><p id="gmailStatus" role="status"></p><div id="gmailRows"></div>';
    sheet.append(box);
    const $=id=>document.getElementById(id), status=$('gmailStatus'), rows=$('gmailRows');
    const request=(action,extra={})=>apiJSON('/api/gmail-import.php',{method:action?'POST':'GET',cache:'no-store',headers:{'X-AlDia-Gmail':'1'},...(action?{body:JSON.stringify({action,...extra})}:{})});
    let rev=0, modalOpen=false;
    function reset() { rev++; box.hidden=true; rows.replaceChildren(); status.textContent=''; $('gmailConsent').checked=false; }
    async function refresh() {
      reset(); const id=currentUser?.id, seq=rev;
      if(!id) return;
      try {
        const r=await request();
        if(seq!==rev || currentUser?.id!==id || !modalOpen || !r.configured)return;
        box.hidden=false;
        $('gmailConnect').hidden=!!r.connected;
        $('gmailConnect').disabled=false;
        $('gmailConsent').parentElement.hidden=!!r.connected;
        $('gmailPreview').hidden=$('gmailDisconnect').hidden=!r.connected;
        status.textContent=r.connected?'Conectado: '+r.email:'Sin conexión activa.';
      } catch { /* Fail closed; do not affect existing account screens. */ }
    }
    $('gmailConnect').onclick=async()=>{
      if(!$('gmailConsent').checked){status.textContent='Autoriza la búsqueda para continuar.';return;}
      const id=currentUser?.id, seq=rev; $('gmailConnect').disabled=true;
      try {
        const r=await request('start',{consent:true});
        if(seq!==rev||currentUser?.id!==id)return;
        const url=new URL(r.url);
        if(url.origin!=='https://accounts.google.com'||url.pathname!=='/o/oauth2/v2/auth')throw Error('URL inválida');
        location.assign(url.href);
      } catch(e){if(seq===rev){status.textContent=e.message||'No se pudo conectar.';$('gmailConnect').disabled=false;}}
    };
    $('gmailPreview').onclick=async()=>{
      const id=currentUser?.id, seq=++rev; rows.replaceChildren(); $('gmailPreview').disabled=true;
      status.textContent='Buscando alertas recientes…';
      try {
        const r=await request('preview');
        if(seq!==rev||currentUser?.id!==id)return;
        let income=0, expense=0;
        for(const m of r.rows||[]){
          const line=document.createElement('div'), title=document.createElement('b'), detail=document.createElement('p');
          title.textContent=m.bank+' · '+m.description+' · '+moneyCOP(m.amount);
          detail.textContent=m.date+' · '+(m.type==='expense'?'Gasto':'Ingreso')+' · Por confirmar';
          line.append(title,detail); rows.append(line);
          if(m.type==='expense')expense+=m.amount;else income+=m.amount;
        }
        status.textContent='Vista previa · Gastos '+moneyCOP(expense)+' · Ingresos '+moneyCOP(income)+'. '+r.skipped+' no reconocidas.'+(r.more?' Hay más alertas sin revisar.':'')+' No se guardaron movimientos.';
      } catch(e){if(seq===rev&&currentUser?.id===id)status.textContent=e.message||'No se pudieron consultar alertas.';}
      finally{$('gmailPreview').disabled=false;}
    };
    $('gmailDisconnect').onclick=async()=>{
      if(!confirm('¿Desvincular Gmail y revocar el acceso?'))return;
      ++rev; rows.replaceChildren(); $('gmailDisconnect').disabled=true;
      try{await request('revoke');await refresh();}
      catch{status.textContent='No se confirmó la revocación. Reintenta o revoca el acceso desde Google.';}
      finally{$('gmailDisconnect').disabled=false;}
    };
    const inspect=()=>{const open=gate.style.display==='flex'; if(open===modalOpen)return; modalOpen=open; if(open)refresh();else reset();};
    new MutationObserver(inspect).observe(gate,{attributes:true,attributeFilter:['style']});
    inspect();
    const url=new URL(location.href);
    if(url.searchParams.has('gmail')){
      url.searchParams.delete('gmail'); history.replaceState({},'',url.pathname+url.search+url.hash);
      let tries=0; const timer=setInterval(()=>{if(currentUser){clearInterval(timer);openAccountCenter();}else if(++tries>=30)clearInterval(timer);},300);
    }
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
