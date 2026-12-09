(function(){
  var t = window.pharosTranslate || function (message) { return message; };
  const stack=document.createElement('div');stack.className='pharos-toasts';stack.setAttribute('aria-live','polite');stack.setAttribute('aria-atomic','false');document.body.append(stack);
  window.pharosToast=function(message,title=t("Status updated"),kind='success'){
    const toast=document.createElement('div');toast.className='pharos-toast '+kind;
    const mark=document.createElement('span');mark.className='toast-mark';mark.textContent=kind==='warning'?'!':'✓';mark.setAttribute('aria-hidden','true');
    const body=document.createElement('div'), heading=document.createElement('strong'),text=document.createElement('p');heading.textContent=title;text.textContent=message;body.append(heading,text);
    const close=document.createElement('button');close.type='button';close.setAttribute('aria-label',t("Dismiss notification"));close.textContent='×';close.onclick=()=>toast.remove();
    toast.append(mark,body,close);stack.append(toast);
    while(stack.children.length>3)stack.firstElementChild.remove();
    let timer;const schedule=()=>{clearTimeout(timer);timer=setTimeout(()=>{if(!toast.contains(document.activeElement))toast.remove();},12000);};
    toast.addEventListener('mouseenter',()=>clearTimeout(timer));toast.addEventListener('mouseleave',schedule);toast.addEventListener('focusin',()=>clearTimeout(timer));toast.addEventListener('focusout',schedule);schedule();
  };
  const flash=document.querySelector('.flash');if(flash){window.pharosToast(flash.textContent.trim(),t("Saved"));flash.remove();}
  const live=document.getElementById('pharos-live');if(!live || !window.fetch)return;
  const indicator=document.getElementById('live-refresh');
  let pending=false,failed=false;
  function signature(region){
    const copy=region.cloneNode(true);
    copy.querySelectorAll('.when').forEach(el=>el.remove());
    copy.querySelectorAll('details').forEach(el=>el.removeAttribute('open'));
    copy.querySelectorAll('.live-changed,.flash').forEach(el=>el.classList.remove('live-changed','flash'));
    // A day pointed at in the chart is the visitor's doing, not news from the server.
    copy.querySelectorAll('.chart').forEach(el=>{el.removeAttribute('style');el.removeAttribute('data-day');});
    copy.querySelectorAll('.readout').forEach(el=>{el.textContent='';});
    return copy.innerHTML;
  }
  async function refresh(){
    if(document.hidden || pending)return;
    pending=true;
    const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),10000);
    try{
      const response=await fetch(location.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'},signal:controller.signal});
      if(!response.ok || response.redirected)throw new Error('Refresh unavailable');
      const doc=new DOMParser().parseFromString(await response.text(),'text/html'), next=doc.getElementById('pharos-live');
      if(!next)throw new Error('Status page unavailable');
      // Never interrupt a keyboard user interacting with a service or a link.
      if(signature(next)!==signature(live) && !(live.contains(document.activeElement) && document.activeElement.matches(':focus-visible'))){
        const open=new Map(Array.from(live.querySelectorAll('details[id]')).map(el=>[el.id,el.open]));
        next.querySelectorAll('details[id]').forEach(el=>{if(open.has(el.id))el.open=open.get(el.id);});
        const previous=new Map(Array.from(live.querySelectorAll('[data-live-key]')).map(el=>[el.dataset.liveKey,el.dataset.liveValue]));
        // Only a changed status, a new incident update or a maintenance moving on is news: anything else
        // (an uptime figure, a bar of today) is brought up to date without a toast.
        let message=null;
        next.querySelectorAll('[data-live-key]').forEach(el=>{if(previous.get(el.dataset.liveKey)!==el.dataset.liveValue){el.classList.add('live-changed');message=el.dataset.liveMessage||message||t("The latest service status and incident updates are now on this page.");}});
        live.replaceChildren(...next.childNodes);
        document.querySelector('.daytip')?.classList.remove('on');
        if(message)window.pharosToast(message);
      }
      // Parts that only move with the clock ("checked 14:05", "33 min so far", today on a strip, a server's
      // numbers and its 24 hours) are left out of the comparison above and brought up to date here, without
      // a toast. Not under a keyboard: the part it is reading would vanish from under it.
      const stamps=live.querySelectorAll('.when'),fresh=next.querySelectorAll('.when'),reading=document.activeElement;
      const busy=el=>el.contains(reading) && reading.matches(':focus-visible');
      if(stamps.length===fresh.length)stamps.forEach((el,i)=>{if(el.innerHTML!==fresh[i].innerHTML && !busy(el))el.innerHTML=fresh[i].innerHTML;});
      indicator.textContent=t('Checked :time · refreshes every 30 seconds', {time:new Date().toLocaleTimeString(document.documentElement.lang,{hour:'2-digit',minute:'2-digit'})});
      indicator.dataset.offline='false';failed=false;
    }catch(error){
      indicator.textContent=t("Connection interrupted. Retrying automatically.");indicator.dataset.offline='true';
      if(!failed)window.pharosToast(t("The last loaded status is still shown. We will retry automatically."),t("Connection interrupted"),'warning');
      failed=true;
    }finally{clearTimeout(timeout);pending=false;}
  }
  setInterval(refresh,30000);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
  window.addEventListener('online',refresh);
})();
