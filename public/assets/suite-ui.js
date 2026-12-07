'use strict';
window.RBSuite=(()=>{
  const E=window.RBEditor.escape;
  // Les liens de profil utilisent l’identifiant du membre, même lorsque son pseudo contient des espaces.
  function memberLink(id,name){
    const memberId=Number(id),label=E(name);
    if(!name||!Number.isSafeInteger(memberId)||memberId<=0)return label;
    return '<a class="username" href="#member/'+memberId+'">'+label+'</a>';
  }
  const titles={overview:'Vue d’ensemble',topics:'Sujets ouverts',hub:'Flux et affichage',search:'Recherche avancée',calendar:'Calendrier',online:'Membres en ligne',profile:'Mes préférences',inbox:'Messagerie privée',notices:'Notifications',bookmarks:'Mes favoris',following:'Sujets suivis',rules:'Hiérarchie et permissions',security:'Sécurité et groupes',appearance:'Personnalisation',data:'Gestion des données'};
  const url=(tab,params={})=>'#plus?'+new URLSearchParams({tab,...params});
  const link=(name,href)=>'<a class="btn" href="'+E(href)+'">'+E(name)+'</a>';
  const list=a=>a.length?'<ul class="acplist">'+a.map(x=>'<li>'+x+'</li>').join('')+'</ul>':'<p class="empty">Aucun élément à afficher.</p>';
  const wrap=html=>'<div class="panelbody">'+html+'</div>';
  const input=(label,name,val='',type='text',extra='')=>'<label>'+E(label)+'<input type="'+type+'" name="'+name+'" value="'+E(val)+'" '+extra+'></label>';
  const area=(label,name,val='',extra='')=>'<label>'+E(label)+'<textarea name="'+name+'" '+extra+'>'+E(val)+'</textarea></label>';
  const check=(label,name,value=false)=>'<label class="check"><input type="checkbox" name="'+name+'" value="1" '+(value?'checked':'')+'> '+E(label)+'</label>';
  const hidden=(k,v)=>'<input type="hidden" name="'+k+'" value="'+E(v)+'">';
  const select=(label,key,opts,selected)=>'<label>'+E(label)+'<select name="'+key+'">'+opts.map(([k,v])=>'<option value="'+E(k)+'" '+(String(k)===String(selected)?'selected':'')+'>'+E(v)+'</option>').join('')+'</select></label>';
  const options=a=>(a||[]).map(f=>[f.id,f.title]);
  const stream=(fmt,id=0)=>'api.php?'+new URLSearchParams({action:'stream',format:fmt,id});
  const defaults={accent:'#37658f',template:'classic',lang:'fr',smileys:'classic',codes:'',fields:'Ville, Site personnel',groups:'VIP, Rédaction',plugins:['rank'],packs:''};
  const layout=[['classic','Classique'],['compact','Compact'],['cards','Cartes']];
  const csv=s=>String(s||'').split(/[,\n]/).map(s=>s.trim()).filter(Boolean);
  const adminModules=['rules','security','appearance','data'];
  const dashboard=['Tableau de bord','#admin?tab=dashboard'];
  const reports=['Signalements','#admin?tab=reports'];
  const adminBranches=[
    ['forums','Organisation du forum',[
      ['Forums et catégories','#admin?tab=forums'],[titles.rules,url('rules')]
    ]],
    ['members','Gestion des membres',[
      ['Membres et groupes','#admin?tab=people'],
      ['Groupes supplémentaires',url('security',{part:'groups'})],
      ['Avertissements et sanctions',url('security',{part:'discipline'})]
    ]],
    ['moderation','Modération et sécurité',[
      reports,[titles.security,url('security')],
      ['Activité antispam',url('security',{part:'spam'})],['Journal des actions','#admin?tab=log']
    ]],
    ['settings','Configuration',[
      [titles.appearance,url('appearance')],[titles.data,url('data')],
      ['Importer des sujets',url('data',{part:'import'})],['Archivage et délestage',url('data',{part:'prune'})]
    ]]
  ];
  let foldedBranches=new Set();
  try{foldedBranches=new Set(JSON.parse(sessionStorage.getItem('rb-admin-folds')||'[]'));}catch{}

  function adminLayout(meta,current,head,body,reportCount){
    const admin=meta.me?.role==='admin',title=admin?'Panneau d’administration':'Panneau de modération';
    const branches=admin?adminBranches:[['moderation','Modération',[reports]]];
    const all=[dashboard,...branches.flatMap(branch=>branch[2])];
    const tab=current.params.tab||'dashboard',base=current.name==='plus'?url(tab):'#admin?tab='+tab;
    const href=current.name==='plus'&&current.params.part?url(tab,{part:current.params.part}):base;
    const active=all.find(item=>item[1]===href)||all.find(item=>item[1]===base)||dashboard;
    const renderLink=([label,target])=>'<a href="'+E(target)+'"'+(target===active[1]?' aria-current="page"':'')+'><span>'+E(label)+'</span>'+
      (target===reports[1]&&Number(reportCount)>0?'<b aria-hidden="true">'+Number(reportCount)+'</b>':'')+'</a>';
    const tree=branches.map(([id,label,items])=>{
      const open=items.includes(active)||!foldedBranches.has(id);
      return '<details data-admin-branch="'+id+'"'+(open?' open':'')+'><summary>'+E(label)+'</summary><ul>'+
        items.map(item=>'<li>'+renderLink(item)+'</li>').join('')+'</ul></details>';
    }).join('');
    const menu='<aside class="admin-sidebar"><button type="button" class="btn admin-menu-toggle" aria-controls="admin-menu" aria-expanded="false">'+
      '<span aria-hidden="true">☰</span> Menu du panneau</button><nav id="admin-menu" class="admin-tree" aria-labelledby="admin-menu-title">'+
      '<h2 class="bar" id="admin-menu-title">Navigation</h2>'+renderLink(dashboard)+tree+'</nav></aside>';
    const trail=active===dashboard?[[title]]:[[title,dashboard[1]],[active[0]]];
    return head(active===dashboard?title:active[0],trail)+'<div class="acplayout admin-layout">'+menu+
      '<div class="acpcontent">'+body+'</div></div>';
  }

  document.addEventListener('click',event=>{
    const branch=event.target.closest('.admin-tree summary')?.parentElement;
    if(branch){
      const id=branch.dataset.adminBranch;
      if(branch.open)foldedBranches.add(id);else foldedBranches.delete(id);
      try{sessionStorage.setItem('rb-admin-folds',JSON.stringify([...foldedBranches]));}catch{}
    }
    const button=document.querySelector('.admin-menu-toggle');
    if(!button)return;
    if(button.contains(event.target)){
      button.setAttribute('aria-expanded',String(button.getAttribute('aria-expanded')!=='true'));
    }else if(!event.target.closest('.admin-sidebar')||event.target.closest('.admin-tree a')){
      if(button.getAttribute('aria-expanded')==='true'&&event.target.closest('.admin-tree a'))button.focus();
      button.setAttribute('aria-expanded','false');
    }
  });
  document.addEventListener('keydown',event=>{
    if(event.key!=='Escape')return;
    const button=document.querySelector('.admin-menu-toggle[aria-expanded="true"]');
    if(button&&button.offsetWidth){button.setAttribute('aria-expanded','false');button.focus();}
  });
  document.addEventListener('focusin',event=>{
    if(!event.target.closest('.admin-sidebar')){
      document.querySelector('.admin-menu-toggle[aria-expanded="true"]')?.setAttribute('aria-expanded','false');
    }
  });

  const profileTabs=['overview','topics'];
  const personalGroups=[
    ['Échanges',['inbox','notices']],
    ['Discussions',['following','bookmarks']]
  ];
  const communityGroup=['Communauté',['search','calendar','online','hub']];
  const personalTabs=new Set(['profile',...personalGroups.flatMap(([,tabs])=>tabs)]);

  // Les rubriques publiques suivent le membre affiché. Les services personnels suivent la session.
  function profileLayout(meta,tab,body,head,member=meta.me){
    const own=member&&meta.me&&Number(member.id)===Number(meta.me.id);
    const root=member?'#member/'+Number(member.id):url('hub');
    const name=own?'Mon profil':member?member.username:'Communauté';
    const groups=[];
    if(member)groups.push(own?['Mon compte',[...profileTabs,'profile']]:['Profil du membre',profileTabs]);
    if(own)groups.push(...personalGroups);
    groups.push(communityGroup);
    const target=key=>key==='overview'?root:key==='topics'?root+'?tab=topics':key==='following'?'#following':url(key);
    const sections=groups.map(([label,keys])=>'<section><h2>'+E(label)+'</h2><ul>'+keys.map(key=>
      '<li><a href="'+E(target(key))+'"'+(tab===key?' aria-current="page"':'')+'>'+E(titles[key])+'</a></li>'
    ).join('')+'</ul></section>').join('');
    const menu='<nav class="profile-nav" aria-label="'+E(name)+'">'+
      '<button class="btn profile-toggle" type="button" aria-expanded="false" aria-controls="profile-sections">'+
      (member?'Menu du profil':'Menu de la communauté')+'</button><div id="profile-sections">'+sections+'</div></nav>';
    const atRoot=member?tab==='overview':tab==='hub';
    const title=atRoot?name:titles[tab];
    const trail=atRoot?[[name]]:[[name,root],[title]];
    if(member&&!own)trail.unshift(['Membres','#members']);
    return head(title,trail)+
      '<div class="acplayout profile-layout">'+menu+'<div class="acpcontent">'+body+'</div></div>';
  }
  document.addEventListener('click',event=>{
    const toggle=event.target.closest('.profile-toggle');
    if(toggle)toggle.setAttribute('aria-expanded',String(toggle.getAttribute('aria-expanded')!=='true'));
  });
  document.addEventListener('keydown',event=>{
    if(event.key!=='Escape'||!event.target.closest('.profile-nav'))return;
    const toggle=document.querySelector('.profile-toggle[aria-expanded="true"]');
    if(toggle&&toggle.offsetWidth){toggle.setAttribute('aria-expanded','false');toggle.focus();}
  });
  // Construit la vue du service sélectionné par tab à partir des données renvoyées pour la route plus.
  function page(d,c){
    const {meta,current,panel,form,head,topicRows,pages,demo}=c,p=current.params,tab=p.tab||'hub',t={...defaults,...meta.theme};
    const parts=tab==='security'?['groups','discipline','spam']:tab==='data'?['import','prune']:[];
    const showPart=part=>!parts.includes(p.part)||part===p.part;
    let body='';
    const box=(title,html)=>panel(title,wrap(html));
    const make=(title,fields,op,button)=>panel(title,form(fields,op,button));
    if(tab==='hub'){
      body+=box('Flux et affichage','<div class="btnrow">'+(demo?'<button class="btn" data-local-export="rss">RSS</button><button class="btn" data-local-export="atom">Atom</button><button class="btn" data-lite>Lo-Fi</button>':link('RSS',stream('rss'))+link('Atom',stream('atom'))+link('Lo-Fi',stream('lofi')))+'<button class="btn" data-language="fr">Français</button><button class="btn" data-language="en">English</button></div>');
    }else if(tab==='search'){
      body=make(titles[tab],input('Texte intégral','q',p.q||'')+input('Auteur d’un message','author',p.author||'')+select('Rubrique','forum',[['','Toutes les rubriques'],...options(d.forums)],p.forum)+input('Publié depuis','since',p.since||'','date')+check('Sujets non lus','unread',p.unread==='1'),'x_query','Rechercher');
      body+=panel('Résultats',topicRows(d.topics||[],true))+pages(d.paging);
    }else if(tab==='online'){
      body=RBLive.panel(panel,'online',demo);
    }else if(tab==='calendar'){
      const months=new Date(d.month+'-01T12:00:00Z');const adj=n=>{const dt=new Date(months);dt.setUTCMonth(dt.getUTCMonth()+n);return dt.toISOString().slice(0,7);};
      const events=d.events.map(v=>'<span><strong>'+E(v.event_date)+' · '+E(v.title)+'</strong><small>'+E(v.details)+' · '+memberLink(v.member_id,v.username)+'</small></span>');
      body=panel('Agenda · '+d.month,wrap(link('Mois précédent',url(tab,{month:adj(-1)}))+' '+link('Mois suivant',url(tab,{month:adj(1)})))+list(events));
      if(meta.me&&meta.me.role!=='readonly')body+=make('Inscrire un événement',input('Titre','title','','text','required maxlength="120"')+input('Date','date',d.month+'-01','date','required')+area('Détails','details','','maxlength="700"'),'x_event','Ajouter au calendrier');
    }else if(tab==='profile'){
      const v=d.profile||{};
      const publicFields=select('Avatar','avatar',[['','Initiale du pseudo'],...Object.entries(RBEditor.glyphs).map(([k,g])=>[k,g+' '+k])],v.avatar)+
        area('Signature','signature',v.signature,'maxlength="300"')+csv(t.fields).map((field,i)=>input(field,'custom'+i,v.fields?.[field]||'','text','maxlength="120"')).join('');
      const privateFields=input('E-mail privé','email',v.email||'','email')+check('Recevoir les notifications par e-mail','mail',v.mail)+check('Renvoyer le code de confirmation','resend');
      const group=(label,fields)=>'<fieldset class="profile-fields"><legend>'+E(label)+'</legend>'+fields+'</fieldset>';
      body=make('Profil et coordonnées',group('Profil public',publicFields)+group('Coordonnées privées',privateFields),'x_profile','Enregistrer le profil');
      if(v.email&&!v.verified)body+=make('Confirmer mon e-mail',input('Code reçu','code','','text','required'),'x_verify','Confirmer');
      if(d.groups?.length)body+=box('Mes groupes',E(d.groups.join(', ')));
      if(d.discipline?.warnings?.length)body+=panel('Avertissements',list(d.discipline.warnings.map(x=>E(x.when+' · '+x.reason))));
    }else if(tab==='inbox'){
      body=panel('Conversations',list(d.peers.map(x=>'<span>'+memberLink(x.id,x.username)+'<small>'+Number(x.unread)+' non lu(s)</small></span>'+link('Ouvrir la conversation',url('inbox',{peer:x.id})))));
      if(d.other)body+=panel('Conversation avec','<div id="chat-history">'+chat(d,meta)+'</div>',{member:[d.other.id,d.other.username]})+pages(d.paging);
      if(meta.me?.role!=='readonly')body+=make('Écrire un message privé',input('Destinataire','recipient',d.other?.username||p.to||'','text','required maxlength="32"')+area('Message privé','body','','required maxlength="4000"'),'x_pm','Envoyer');
      body+=box('Export personnel',demo?'<button class="btn" data-local-export="pm">Exporter mes messages (JSON)</button>':link('Exporter mes messages (JSON)',stream('pm')));
    }else if(tab==='notices'){
      body=panel('Notifications',list(d.items.map(x=>'<span>'+(Number(x.seen)?'':'<b>● </b>')+(x.topic_id?'<a href="#topic/'+Number(x.topic_id)+'">'+E(x.label)+'</a>':x.sender_id?'Message privé de '+memberLink(x.sender_id,x.sender_name):E(x.label))+'<small>'+E(x.created_at)+'</small></span>'))+form('','x_read_notifications','Tout marquer comme lu'));
    }else if(tab==='bookmarks'){
      body=panel('Messages enregistrés',list(d.items.map(x=>'<a href="#topic/'+Number(x.topic_id)+'?post='+Number(x.post_id)+'">'+E(x.title)+'</a><button class="btn" data-plus="x_bookmark" data-id="'+Number(x.post_id)+'" data-value="0">Retirer</button>')));
    }else if(tab==='rules'){
      const r=d.current||{},all=d.rules||[];
      body=box('Choisir une rubrique','<ul class="rubriclinks">'+all.map(f=>'<li><a href="'+E(url('rules',{fid:f.id}))+'">'+E(f.title)+'</a></li>').join('')+'</ul>');
      if(r.id)body+=make(r.title,hidden('id',r.id)+select('Rubrique parente','parent',[['0','À la racine'],...options(all.filter(f=>f.id!==r.id))],r.parent)+select('Type','type',[['forum','Forum'],['redirect','Redirection'],['trash','Corbeille réservée à l’équipe']],r.type)+input('Adresse de redirection','redirect',r.redirect||'','url')+input('Groupes autorisés à lire','read',(r.read||[]).join(', '))+input('Groupes autorisés à publier','write',(r.write||[]).join(', '))+'<span class="hint">Séparez les groupes par des virgules. Une liste vide hérite du parent. Groupes de base : guests, members, moderator, admin.</span>'+input('Modérateurs de cette rubrique (pseudos)','mods',d.mods)+check('Autoriser les modérateurs à modifier les messages','edit_posts',r.edit_posts)+check('Autoriser les modérateurs à supprimer les messages','delete_posts',r.delete_posts)+select('Gabarit de rubrique','template',[['','Utiliser le gabarit global'],...layout],r.template),'x_rule','Enregistrer les permissions');
    }else if(tab==='security'){
      const s=d.security;
      if(showPart('protection'))body=make('Protection des inscriptions et publications',check('CAPTCHA visuel','captcha',s.captcha)+check('Question de contrôle','qa',s.qa)+input('Question','question',s.question)+input('Réponse attendue','answer',s.answer)+input('Délai entre publications (secondes)','flood',s.flood,'number','min="0" max="180"')+input('Seuil du filtre antispam','threshold',s.threshold,'number','min="1" max="30"')+area('Liste noire de mots et pseudos','blacklist',s.blacklist)+area('Adresses IP bloquées','ips',s.ips),'x_security','Enregistrer la protection');
      if(showPart('groups'))body+=make('Groupes supplémentaires',input('Pseudo','username','','text','required')+input('Groupes, séparés par des virgules','groups')+'<span class="hint">'+E(t.groups)+'</span>','x_groups','Attribuer les groupes');
      if(showPart('discipline'))body+=make('Avertir ou sanctionner un membre',input('Pseudo','username','','text','required')+select('Mesure','mode',[['warn','Avertissement'],['suspend','Suspension de publication'],['ban','Bannissement'],['spammer','Marquer comme spammeur'],['lift','Lever les restrictions']],'warn')+input('Durée de suspension en jours','days',7,'number','min="1" max="365"')+input('Motif','reason','','text','required minlength="3"'),'x_discipline','Appliquer la mesure');
      if(showPart('spam'))body+=panel('Activité du service antispam',list(d.spam.map(x=>'<span>'+memberLink(x.member_id,x.username)+' · '+E(x.reason)+'<small>'+E(x.created_at)+'</small></span>')));
    }else if(tab==='appearance'){
      body=make('Thème global et extensions',input('Couleur des bandeaux','accent',t.accent,'color')+select('Gabarit global','template',layout,t.template)+select('Langue par défaut','lang',[['fr','Français'],['en','English']],t.lang)+select('Pack d’émoticônes','smileys',[['classic','Classique'],['space','Espace'],['custom','Personnalisé']],t.smileys)+area('Émoticônes personnalisées (code=emoji, une par ligne)','packs',t.packs)+area('BBCodes personnalisés (nom=strong, em, u, s, mark ou blockquote)','codes',t.codes)+input('Champs de profil, séparés par des virgules','fields',t.fields)+input('Groupes supplémentaires disponibles','groups',t.groups)+input('Plugins activés, séparés par des virgules','plugins',(t.plugins||[]).join(', '))+'<span class="hint">'+E(d.plugins.map(x=>x.id+' · '+x.name).join(' / '))+'</span>','x_theme','Appliquer le thème');
    }else if(tab==='data'){
      const choices=options(d.forums);
      if(showPart('backup')){
        const json=d.backup_format==='json';
        const zipped=demo?'<a class="btn primary" download="vision-power-board-exemple.zip" href="'+E(d.exampleZip)+'">Télécharger un exemple SQL en ZIP</a>':
          !d.zip_available?'<span class="hint">Activez l’extension PHP zip pour '+(json?'sauvegarder le forum':'compresser la sauvegarde')+'.</span>':
          json?link('Exporter en JSON (ZIP)',stream('jsonzip')):link('Exporter le SQL en ZIP',stream('sqlzip'));
        const plain=demo||json?'':link('Exporter le SQL sans compression',stream('sql'));
        body=box('Sauvegardes et statistiques','<div class="btnrow">'+zipped+plain+link('Statistiques','#admin')+'</div><p class="hint">'+Number(d.pending_mail||0)+' e-mail(s) en attente.</p>');
      }
      if(showPart('import'))body+=make('Importer des sujets',select('Rubrique de destination','forum',choices)+select('Format','format',[['json','JSON'],['csv','CSV']])+area('Données à importer','records','','required placeholder="title,body"')+'<span class="hint">JSON : liste d’objets title et body. CSV : en-tête title,body. Maximum 500 sujets.</span>','x_import','Importer le lot');
      if(showPart('prune'))body+=make('Archivage et délestage',select('Rubrique source','forum',choices)+input('Inactivité minimale en jours','days',365,'number','required min="1"')+select('Traitement','mode',[['archive','Archiver en lecture seule'],['trash','Déplacer dans la corbeille']])+input('Tapez CONFIRMER pour appliquer','confirm','','text','required pattern="CONFIRMER"')+'<span class="hint">Les sujets épinglés et importants sont exclus du traitement.</span>','x_maintain','Appliquer le traitement');
    }
    if(adminModules.includes(tab))return adminLayout(meta,current,head,body);
    return profileLayout(meta,tab,body,head);
  }
  function chat(d,meta){return (d.messages||[]).map(x=>'<article class="chatline"><b>'+memberLink(x.sender,Number(x.sender)===Number(meta.me?.id)?meta.me.username:d.other?.username)+'</b><small>'+E(x.created_at)+' UTC</small><p>'+E(x.body)+'</p></article>').join('')||'<p class="empty">Aucun message.</p>';}
  function action(name,id,label,value=1,extra=''){return '<button class="btn" data-plus="'+name+'" data-id="'+Number(id)+'" data-value="'+Number(value)+'" '+extra+'>'+E(label)+'</button>';}
  function postExtra(p,t,me,canMod,demo){
    const files=p.files||[],signature=p.profile?.signature;
    let html=files.length?'<div class="attachments">'+files.map(f=>'<a '+(demo?'download="'+E(f.name||f.filename)+'" href="data:application/octet-stream;base64,'+E(f.data||'')+'"':'href="'+E(stream('file',f.id))+'"')+'>'+E(f.filename||f.name)+' ('+Math.ceil((f.size||0)/1024)+' Kio)</a>').join(' · ')+'</div>':'';
    if(signature)html+='<div class="signature">'+E(signature)+'</div>';
    if(Number(t.solution)===Number(p.id))html+='<strong class="solved">✓ Réponse retenue</strong>';
    if(me){html+='<div class="postfoot toolsmini">'+action('x_bookmark',p.id,p.bookmarked?'Retirer le favori':'Ajouter aux favoris',!p.bookmarked)+(Number(me.id)!==Number(p.member_id)?action('x_karma',p.id,p.liked?'Retirer mon avis':'Utile +1',!p.liked):'')+((canMod||Number(me.id)===Number(t.member_id))&&me.role!=='readonly'?action('x_solve',t.id,Number(t.solution)===Number(p.id)?'Annuler la solution':'Marquer comme solution',1,'data-post="'+(Number(t.solution)===Number(p.id)?0:Number(p.id))+'"'):'')+'</div>';}
    return html;
  }
  return {page,chat,memberLink,profileLayout,personalTabs,url,titles,link,postExtra,action,defaults,stream,adminLayout,adminModules};
})();
