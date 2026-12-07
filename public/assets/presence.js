'use strict';
window.RBLive=(()=>{
  const escape=window.RBEditor.escape;
  const titles={home:'Membres en ligne',category:'Membres dans cette catégorie',forum:'Membres dans cette rubrique',topic:'Qui lit cette discussion ?',online:'Activité des membres'};
  const labels={category:'Consulte la catégorie',forum:'Parcourt la rubrique',topic:'Lit la discussion'};
  let context=null,busy=false,pending=false;

  function panel(makePanel,place,demo){
    const directory=place==='online'?'':'<a href="#plus?tab=online">Voir toute l’activité</a>';
    return makePanel(titles[place],'<div class="live-body"><div data-live-list><p class="quiet">Actualisation…</p></div>'+
      '<div class="live-footer"><span>Activité des 15 dernières minutes</span>'+directory+'</div>'+
      (demo?'<small class="live-demo">L’aperçu inclut des lecteurs simulés.</small>':'')+'</div>');
  }
  function activity(a){
    if(a.kind==='home')return '<a href="#home">Consulte l’index</a>';
    if(!Object.hasOwn(labels,a.kind))return '<span>Parcourt le forum</span>';
    return '<a href="#'+a.kind+'/'+Number(a.id)+'"><span>'+labels[a.kind]+'</span> « '+escape(a.title)+' »</a>';
  }
  function display(ctx,rows){
    const counts=new Map();
    for(const row of rows)counts.set(Number(row.category_id),(counts.get(Number(row.category_id))||0)+1);
    for(const node of document.querySelectorAll('[data-live-category]'))node.textContent=String(counts.get(Number(node.dataset.liveCategory))||0);
    const list=document.querySelector('[data-live-list]');
    if(!list)return;
    const compact=ctx.place==='topic';
    const html=rows.length?'<ul class="live-roster'+(compact?' live-compact':'')+'">'+rows.map(m=>
      '<li><a class="live-name" href="#member/'+Number(m.id)+'">'+escape(m.username)+'</a>'+
      (compact?'':'<span class="live-activity">'+activity(m.activity)+'</span>')+
      (ctx.place==='online'?'<time datetime="'+escape(m.last_seen.replace(' ','T'))+'Z">'+escape(m.last_seen.slice(11,16))+' UTC</time>':'')+'</li>').join('')+'</ul>':
      '<p class="quiet">Aucun membre actif ici ces 15 dernières minutes.</p>';
    if(list.liveHtml===html)return;
    const focused=list.contains(document.activeElement)?document.activeElement.getAttribute('href'):null;
    list.innerHTML=html;list.liveHtml=html;
    if(focused)Array.from(list.querySelectorAll('a')).find(a=>a.getAttribute('href')===focused)?.focus({preventScroll:true});
    window.RBLang?.apply(ctx.language);
  }
  // La page active d’un membre peut annoncer sa présence par POST. Les consultations utilisent GET. La réponse est appliquée au contexte de navigation qui l’a demandée.
  async function refresh(){
    if(!context||document.hidden)return;
    const ctx=context;
    const publish=ctx.member&&document.hasFocus();
    if(!publish&&ctx.place==='other')return;
    if(busy){pending=true;return;}
    busy=true;
    try{
      const location={place:ctx.place,id:ctx.id};
      const result=await ctx.request('presence',publish?{}:location,publish?location:null);
      if(ctx===context)display(ctx,result.data.online);
    }catch{
      const list=document.querySelector('[data-live-list]');
      if(ctx===context&&list){
        list.textContent='Activité momentanément indisponible.';list.liveHtml=null;
        for(const count of document.querySelectorAll('[data-live-category]'))count.textContent='—';
        window.RBLang?.apply(ctx.language);
      }
    }finally{
      busy=false;
      if(pending){pending=false;refresh();}
    }
  }
  function start(route,meta,request,initialRows){
    const place=Object.hasOwn(titles,route.name)&&route.name!=='online'?route.name:
      route.name==='plus'&&route.params.tab==='online'?'online':'other';
    context={place,id:route.id||0,member:!!meta.me,language:meta.theme?.lang,request};
    if(place==='online'&&Array.isArray(initialRows))display(context,initialRows);
    refresh();
  }
  setInterval(refresh,30000);
  window.addEventListener('focus',refresh);
  document.addEventListener('visibilitychange',refresh);
  return {panel,start,stop(){context=null;pending=false;}};
})();
