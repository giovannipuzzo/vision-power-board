'use strict';
(() => {
  const content = document.querySelector('#content');
  const sessionLine = document.querySelector('#sessionline');
  const demo = window.retroPreview;
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const num = n => Number(n || 0).toLocaleString('fr-FR');
  const flag = n => Number(n) > 0;
  let meta = {me:null, timezone:'Europe/Brussels'};
  let chatTimer=null;
  let current = null, payload = {}, renderId = 0, flash = '', quote = null;
  let collapsed = new Set();
  try { collapsed = new Set(JSON.parse(localStorage.getItem('retroboard-fold') || '[]')); } catch {}

  function url(name, id, fields = {}) {
    const search = new URLSearchParams(Object.entries(fields).filter(([,v]) => v !== null && v !== undefined && v !== ''));
    return '#' + name + (id ? '/' + encodeURIComponent(id) : '') + (search.size ? '?' + search : '');
  }
  function route() {
    const [path, query] = (location.hash.slice(1) || document.documentElement.dataset.start || 'home').split('?');
    const [name,id] = path.split('/');
    return {name,id:Number(id) || 0,params:Object.fromEntries(new URLSearchParams(query)),path:location.hash || '#home'};
  }
  function go(hash) {
    if (location.hash === hash) render(); else location.hash = hash;
  }
  function safeReturn(link) {
    if(typeof link!=='string')return '#home';
    if(/^#plus\?[^#]+$/.test(link)&&RBSuite.personalTabs.has(new URLSearchParams(link.slice(6)).get('tab')))return link;
    return /^#(?:home|forum|topic|new|reply|member|members|search|following)(?:\/\d+)?(?:\?[^#]*)?$/.test(link) ? link : '#home';
  }
  function date(value, mode='short') {
    if (!value) return '';
    const when = new Date(String(value).replace(' ','T').replace(/Z?$/,'Z'));
    let zone = meta.timezone; try { new Intl.DateTimeFormat('fr',{timeZone:zone}); } catch { zone='UTC'; }
    const options = {timeZone:zone};
    if (mode === 'day') return when.toLocaleDateString('fr-FR',{...options,day:'numeric',month:'short',year:'numeric'});
    const day = d=>d.toLocaleDateString('fr-FR',{...options,day:'2-digit',month:'2-digit',year:'numeric'});
    const label = day(when) === day(new Date()) ? 'Aujourd’hui' : day(when);
    return label + ' à ' + when.toLocaleTimeString('fr-FR',{...options,hour:'2-digit',minute:'2-digit'});
  }
  // Point commun de l’aperçu et du forum installé. Un corps fourni sélectionne le POST JSON sur le serveur.
  async function request(action, params={}, body=null) {
    if (demo) return demo.request(action,params,body);
    const target=new URL('api.php',document.baseURI);
    target.search=new URLSearchParams({action,...params});
    const options={credentials:'same-origin',cache:'no-store'};
    if (body !== null) Object.assign(options,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':meta.csrf || ''},body:JSON.stringify(body)});
    let response, result;
    try { response=await fetch(target,options); }
    catch { throw Error('Connexion au forum impossible. Vérifiez votre connexion, puis réessayez.'); }
    try { result=await response.json(); } catch { throw Error('Le serveur doit exécuter PHP. Consultez le guide d’installation livré avec le forum.'); }
    const timing=response.headers.get('Server-Timing')?.match(/(?:^|,)\s*app;dur=(\d+(?:\.\d+)?)/);
    result.serverMs=timing?Number(timing[1]):null;
    if (!response.ok || !result.ok) {
      const error=Error(result.message || 'Le serveur n’a pas pu terminer cette opération.');
      error.status=response.status;
      error.serverMs=result.serverMs;
      error.footer=result.footer;
      throw error;
    }
    return result;
  }
  function nav() {
    const me=meta.me;
    const today=new Date().toLocaleDateString('fr-FR',{weekday:'long',day:'numeric',month:'long',year:'numeric'});
    const back=esc(url('login',0,{to:safeReturn(current.path)}));
    const signup=esc(url('register',0,{to:safeReturn(current.path)}));
    let links;
    if(me){
      links='Connecté en tant que '+memberLink(me.id,me.username);
      if(staff()||meta.localmod)links+=' <span class="divider">|</span> <a href="#admin">'+(me.role==='admin'?'Administration':'Modération')+'</a>';
      links+=' <span class="divider">|</span> '+linkButton('logout','Déconnexion');
    }else{
      links='Bienvenue, <b>invité</b> <span class="divider">|</span> <a href="'+back+'">Connexion</a> <span class="divider">·</span> <a href="'+signup+'">Inscription</a>';
    }
    if(demo && me?.role!=='admin')links+=' <span class="divider">|</span> '+linkButton('demo_admin','Essayer l’administration');
    if(me)links+=' <a id="rb-pm" href="#plus?tab=inbox"'+(Number(meta.pm)?'':' hidden')+'>Messagerie ('+Number(meta.pm||0)+')</a> <a id="rb-alert" aria-live="polite" href="#plus?tab=notices" hidden></a>';
    sessionLine.innerHTML='<span>'+links+'</span><time>'+esc(today)+'</time>';
    const profileLink=document.querySelector('[data-section="plus"]');
    profileLink.href=me?url('member',me.id):RBSuite.url('hub');
    profileLink.querySelector('span').textContent=me?'Mon profil':'Communauté';
    const inPanel=current.name==='admin'||(current.name==='plus'&&RBSuite.adminModules.includes(current.params.tab));
    const ownProfile=current.name==='member'&&me&&Number(me.id)===current.id;
    const section=inPanel?'admin':ownProfile?'plus':({member:'members',members:'members',search:'search',help:'help',plus:'plus',following:'plus'})[current.name]||'home';
    document.querySelectorAll('[data-section]').forEach(a=>{a.classList.toggle('active',a.dataset.section===section);if(a.dataset.section===section)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');});
  }
  const icon = name => '<i aria-hidden="true" class="ico '+name+'"></i>';
  const mail = fresh => '<i class="mail '+(fresh?'new':'old')+'" role="img" aria-label="'+(fresh?'Nouveaux messages':'Aucun nouveau message')+'"></i>';
  const memberLink = RBSuite.memberLink;
  const avatar = m => '<span aria-hidden="true" class="avatar tone'+(Math.abs(Number(m.color)||0)%6)+'">'+esc(RBEditor.glyphs[m.profile?.avatar||m.avatar]||Array.from(m.username)[0].toLocaleUpperCase('fr-FR'))+'</span>';
  const roleName = m => ({admin:'Administrateur',moderator:'Modérateur',readonly:'Lecture seule',member:'Membre'})[m.role] || 'Membre';
  const staff = () => ['admin','moderator'].includes(meta.me?.role);
  const btn = (label,href,primary=false) => '<a class="btn'+(primary?' primary':'')+'" href="'+esc(href)+'">'+esc(label)+'</a>';
  const tag = t => (Number(t.solution)?'<span class="tag solved">Résolu</span>':'')+(t.important?'<span class="tag pin">Important</span>':'')+(t.archived?'<span class="tag">Archivé</span>':'')+(flag(t.pinned)?'<span class="tag pin">Épinglé</span>':'')+(flag(t.locked)?'<span class="tag">Fermé</span>':'');
  const empty = text => '<div class="empty"><p>'+esc(text)+'</p></div>';
  const linkButton = (cmd,label) => '<button class="link" data-do="'+cmd+'">'+esc(label)+'</button>';
  const errbox = '<p class="formerr" role="alert"></p>';
  function panel(title,html,options={}) {
    const id=options.fold, folded=id && collapsed.has(String(id));
    const author=options.member?' '+memberLink(...options.member):'';
    let header='<h2>'+(options.href?'<a href="'+esc(options.href)+'">'+esc(title)+'</a>':esc(title))+author+'</h2>';
    if(id) header+='<button class="fold" data-fold="'+id+'" aria-controls="group-'+id+'" aria-expanded="'+!folded+'" aria-label="'+esc((folded?'Déplier ':'Replier ')+title)+'">'+(folded?'+':'−')+'</button>';
    return '<section class="panel"><div class="bar">'+header+'</div><div'+(id?' id="group-'+id+'"':'')+(folded?' hidden':'')+'>'+html+'</div></section>';
  }
  function head(title,trail=[],right='',sub='') {
    document.title=title+' • Vision Power Board';
    const crumbs=trail.map(([text,href])=>' <span class="sep">›</span> '+(href?'<a href="'+esc(href)+'">'+esc(text)+'</a>':'<span>'+esc(text)+'</span>')).join('');
    return '<nav class="crumbs" aria-label="Fil d’Ariane">'+icon('home')+'<a href="#home">Vision Power Board</a>'+crumbs+'</nav><div class="heading"><div><h1>'+esc(title)+'</h1>'+(sub?'<p>'+esc(sub)+'</p>':'')+'</div>'+right+'</div>';
  }
  function lastCell(row,topicId,title) {
    if (!row.last_at) return '<td class="last">Aucun message</td>';
    return '<td class="last"><a class="threadlink" title="'+esc(title)+'" href="'+esc(url('topic',topicId,{page:'last',latest:1}))+'"><span class="go" aria-hidden="true">»</span> '+esc(title)+'</a>'+esc(date(row.last_at))+' · '+memberLink(row.last_member_id,row.last_name)+'</td>';
  }
  function categoryTable(cat,forums,index){
      const local=forums.filter(f=>Number(f.category_id)===Number(cat.id));
      const parents=new Set(local.map(f=>Number(f.id)));
      const rows=local.filter(f=>!parents.has(Number(f.parent))).map(f=>{
        const mobile='<span class="mobilemeta">'+num(f.topic_count)+' sujet(s)'+(f.last_topic_id?' · <a href="'+esc(url('topic',f.last_topic_id,{page:'last',latest:1}))+'">Dernier message</a> · '+memberLink(f.last_member_id,f.last_name):'')+'</span>';
        return '<tr><td class="status">'+mail(flag(f.unread))+'</td><td><a class="forum-title" href="'+url('forum',f.id)+'">'+esc(f.title)+'</a><span class="desc">'+esc(f.description)+'</span>'+forums.filter(child=>Number(child.parent)===Number(f.id)).map(child=>'<a class="subref" href="'+url('forum',child.id)+'">↳ '+esc(child.title)+'</a>').join('')+mobile+'</td><td class="num">'+num(f.topic_count)+'</td><td class="num">'+num(f.post_count)+'</td>'+lastCell(f,f.last_topic_id,f.last_title)+'</tr>';
      }).join('');
      const href=index&&local.length?url('category',cat.id):null;
      const readers=href?'<div class="category-readers"><a href="'+href+'"><span>Lecteurs dans cette catégorie</span> · <b data-live-category="'+Number(cat.id)+'">…</b></a></div>':'';
      return panel(index?cat.title:'Rubriques','<table class="boardtable" aria-label="'+esc(cat.title)+'"><colgroup><col class="statuscol"><col><col class="numcol"><col class="numcol"><col class="lastcol"></colgroup><thead><tr><th colspan="2">Forum</th><th class="num">Sujets</th><th class="num">Messages</th><th class="last">Dernier message</th></tr></thead><tbody>'+rows+'</tbody></table>'+readers,index?{fold:cat.id,href}:{});
  }
  function category(d){
    return head(d.category.title,[['Index des forums','#home'],[d.category.title]])+categoryTable(d.category,d.forums,false);
  }
  function home(d) {
    const legend='<div class="legend"><span>'+mail(true)+' Nouveaux messages</span><span>'+mail(false)+' Forum lu</span></div>';
    let html=head('Index des forums',[],legend);
    if(d.home_note)html+=panel('Note d’accueil','<div class="panelbody"><p class="home-note-text">'+esc(d.home_note)+'</p></div>');
    for(const cat of d.categories)html+=categoryTable(cat,d.forums,true);
    const s=d.stats;
    html+='<div class="boardlinks">'+linkButton('mark','Marquer tous les forums comme lus')+'</div>';
    html+=panel('Statistiques du forum','<div class="statsline">'+icon('stats')+'<div><p><strong>'+num(s.posts)+'</strong> messages dans <strong>'+num(s.topics)+'</strong> sujets · <strong>'+num(s.members)+'</strong> membres inscrits</p>'+(s.newest?'<p>Dernier membre inscrit : '+memberLink(s.newest.id,s.newest.username)+'</p>':'')+'</div></div>');
    return html;
  }
  function pages(p) {
    if (!p || p.pages<2) return '';
    const href=n=>esc(url(current.name,current.id,{...current.params,page:n,latest:null,post:null}));
    return '<nav class="pages" aria-label="Pagination">'+(p.page>1?'<a href="'+href(p.page-1)+'">Précédente</a>':'')+'<b>Page '+p.page+' sur '+p.pages+'</b>'+(p.page<p.pages?'<a href="'+href(p.page+1)+'">Suivante</a>':'')+'</nav>';
  }
  function topicRows(items,showForum=false) {
    if (!items.length) return empty('Aucun sujet à afficher.');
    const rows=items.map(t=>'<tr><td class="status num">'+mail(flag(t.unread))+'</td><td>'+tag(t)+'<a class="topicname" href="'+url('topic',t.id)+'">'+esc(t.title)+'</a><div class="rowmeta">Ouvert par '+memberLink(t.author_id,t.author)+(showForum?' · <a href="'+url('forum',t.forum_id)+'">'+esc(t.forum_title)+'</a>':'')+'</div></td><td class="num">'+num(t.replies)+'</td>'+lastCell(t,t.id,'Dernier message')+'</tr>').join('');
    return '<table class="listtable"><colgroup><col class="statuscol"><col><col class="countcol"><col class="lastcol"></colgroup><thead><tr><th colspan="2">Sujet et auteur</th><th class="num">Réponses</th><th class="last">Dernier message</th></tr></thead><tbody>'+rows+'</tbody></table>';
  }
  function forum(d) {
    const f=d.forum;
    if(f.type==='redirect')return head(f.title,[[f.category,url('category',f.category_id)],[f.title]])+panel('Rubrique de redirection','<div class="panelbody">'+btn('Ouvrir le site associé',f.redirect)+'</div>');
    const sub=(d.sub||[]).length?panel('Sous-forums','<ul class="acplist">'+d.sub.map(x=>'<li>'+btn(x.title,url('forum',x.id))+'</li>').join('')+'</ul>'):'';
    const shadows=(d.shadows||[]).length?panel('Sujets déplacés','<ul class="acplist">'+d.shadows.map(x=>'<li>'+btn(x.title,url('topic',x.id))+'</li>').join('')+'</ul>'):'';
    return head(f.title,[[f.category,url('category',f.category_id)], [f.title]],'',f.description)+sub+shadows+'<div class="actions">'+btn('Nouveau sujet',url('new',f.id),true)+pages(d.paging)+'</div>'+panel('Sujets de discussion',topicRows(d.topics))+pages(d.paging);
  }
  const message=text=>RBEditor.rich(text,meta.theme||{});
  function topic(d) {
    const t=d.topic,f=d.forum,locked=flag(t.locked)||!!t.archived;
    const canMod=staff()||d.can_moderate;
    const readonly=meta.me?.role==='readonly';
    const answer=locked||readonly?'<span class="tag">'+(locked?'Sujet fermé':'Lecture seule')+'</span>':btn('Répondre',url('reply',t.id),true);
    const rows=d.posts.map((p,i)=>{
      const report=meta.me?'<a class="link" href="'+esc(url('report',t.id,{post:p.id}))+'">Signaler</a>':'';
      const edit = d.post_rights?.edit ? '<a class="link" href="'+esc(url('edit_post',t.id,{post:p.id}))+'">Modifier</a>' : '';
      const remove = d.post_rights?.delete ? '<a class="link" href="'+esc(url('delete_post',t.id,{post:p.id}))+'">Supprimer</a>' : '';
      const cite=!locked&&!readonly?'<button class="link" data-quote="'+Number(p.id)+'">Citer ce message</button>':'';
      return '<article class="post" id="post-'+Number(p.id)+'"><aside class="author">'+memberLink(p.member_id,p.username)+avatar(p)+'<b>'+roleName(p)+'</b>'+((meta.theme?.plugins||['rank']).includes('rank')?'<span class="rankbadge">'+(p.member_posts>=100?'Vétéran':p.member_posts>=10?'Habitué':'Nouveau membre')+'</span>':'')+'<span>Karma · '+Number(p.karma||0)+'</span><span>'+num(p.member_posts)+' message(s)</span><span class="join">Inscrit le '+esc(date(p.joined_at,'day'))+'</span></aside><div class="postmain"><div class="postmeta"><time>'+esc(date(p.created_at))+'</time><span>#'+(d.paging.offset+i+1)+'</span></div><div class="posttext">'+message(p.body)+'</div>'+RBSuite.postExtra(p,t,meta.me,canMod,demo)+'<div class="postfoot">'+report+cite+edit+remove+'</div></div></article>';
    }).join('');
    let mod='';
    if(canMod){
      const options=d.destinations.filter(o=>Number(o.id)!==Number(f.id)).map(o=>'<option value="'+Number(o.id)+'">'+esc(o.title)+'</option>').join('');
      const move=options?form('<label>Rubrique de destination<select name="forum">'+options+'</select></label><label class="check"><input type="checkbox" name="shadow" value="1"> Laisser un lien dans la rubrique d’origine</label>','move_topic','Déplacer le sujet',true):'';
      mod=panel('Modération du sujet','<div class="panelbody btnrow"><button class="btn" data-mod="pinned">'+(flag(t.pinned)?'Désépingler':'Épingler')+'</button><button class="btn" data-mod="locked">'+(locked?'Rouvrir le sujet':'Fermer le sujet')+'</button>'+RBSuite.action('x_important',t.id,t.important?'Retirer la priorité':'Marquer important',!t.important)+RBSuite.action('x_archive',t.id,t.archived?'Désarchiver':'Archiver',!t.archived)+RBSuite.action(t.original_forum?'x_restore':'x_trash',t.id,t.original_forum?'Restaurer':'Vers la corbeille')+'</div>'+move+'<details class="panelbody"><summary>Scinder le sujet</summary>'+form(field('Titre du nouveau sujet','title','text','minlength="3" maxlength="120"')+field('Identifiants des réponses à déplacer','posts','text','placeholder="12, 14"')+'<p class="hint">'+d.posts.map(p=>'#'+Number(p.id)+' · '+memberLink(p.member_id,p.username)).join(' / ')+'</p>','x_split','Scinder')+'</details>');
    }
    const follow=meta.me?'<button class="btn" data-do="follow">'+(d.followed?'Ne plus suivre':'Suivre ce sujet')+'</button>':'';
    return head(t.title,[[f.title,url('forum',f.id)],['Sujet']])+'<div class="actions"><div class="btnrow">'+answer+follow+'</div>'+pages(d.paging)+'</div>'+poll(d)+panel('Discussion',rows)+'<div class="actions">'+btn('Retour à la rubrique',url('forum',f.id))+pages(d.paging)+'</div>'+mod+(demo?'':'<p class="under"><a href="sujet/'+Number(t.id)+'/'+encodeURIComponent(t.title.normalize('NFKD').replace(/[^a-z0-9]+/gi,'-').toLowerCase())+'">Lien permanent</a> · <a href="permalink.php?id='+Number(t.id)+'">Lien court</a></p>');
  }
  function poll(d){
    if(!d.choices?.length)return '';
    const total=d.choices.reduce((s,c)=>s+Number(c.votes),0);
    const canVote=meta.me && meta.me.role!=='readonly' && !flag(d.topic.locked) && !Number(d.voted);
    const choices=d.choices.map(c=>{
      const pct=total?Math.round(Number(c.votes)*100/total):0;
      const radio=canVote?'<input type="radio" name="option" value="'+Number(c.id)+'" required> ':'';
      const mine=Number(c.id)===Number(d.voted)?' · votre choix':'';
      return '<label class="pollchoice"><span>'+radio+esc(c.label)+'</span><span>'+num(c.votes)+' · '+pct+' %'+mine+'</span><progress max="100" value="'+pct+'"></progress></label>';
    }).join('');
    const summary='<p class="hint">'+num(total)+(total>1?' votes exprimés':' vote exprimé')+(!meta.me?' · Connectez-vous pour voter.':'')+'</p>';
    return panel('Sondage',canVote?form(choices+summary,'vote','Voter'):'<div class="panelbody">'+choices+summary+'</div>');
  }
  function moderateMessage(d, deleting) {
    const post = d.posts.find(p => Number(p.id) === Number(current.params.post));
    const title = deleting ? 'Supprimer un message' : 'Modifier un message';
    const back = url('topic', current.id, post ? {post:post.id} : {});
    const heading = head(title, [[d.topic.title,back],[title]]);
    if (!post || !d.post_rights?.[deleting ? 'delete' : 'edit'])
      return heading + panel(title, empty('Cette action de modération ne vous est pas accordée dans cette rubrique.'));
    const cancel = '<a class="link" href="'+esc(back)+'">Annuler et revenir au message</a>';
    let fields;
    if (deleting) {
      const warning = Number(d.paging.total) === 1
        ? 'C’est le dernier message. Sa suppression retirera aussi le sujet.'
        : 'Ce message et ses éventuelles pièces jointes seront supprimés définitivement.';
      fields = '<div class="posttext reportquote">'+message(post.body)+'</div><p>'+warning+'</p>';
    } else {
      fields = '<label>Votre message<textarea name="body" required maxlength="10000" rows="8">'+esc(post.body)+'</textarea></label>';
    }
    return heading + panel('Message de',form(fields+cancel,
      deleting?'x_delete_post':'x_edit_post',deleting?'Confirmer la suppression':'Enregistrer les modifications'),{member:[post.member_id,post.username]});
  }


  function report(d){
    const p=d.posts.find(post=>Number(post.id)===Number(current.params.post));
    const title='Signaler un message';
    if(!p||!meta.me)return head(title)+panel(title,empty('Connectez-vous puis choisissez un message à signaler.'));
    return head(title,[[d.topic.title,url('topic',current.id,{post:p.id})],[title]])+panel('Message de','<div class="panelbody reportquote">'+esc(p.body)+'</div>',{member:[p.member_id,p.username]})+panel('Prévenir les modérateurs',form('<label>Motif du signalement<textarea name="reason" minlength="3" maxlength="500" required></textarea></label>','report','Envoyer le signalement'));
  }
  function members(d) {
    const cards=d.members.map(m=>'<a class="membercard" href="'+url('member',m.id)+'">'+avatar(m)+'<span><strong class="username">'+esc(m.username)+'</strong><small>'+roleName(m)+' · '+num(m.member_posts)+' message(s)</small></span></a>').join('');
    return head('Liste des membres',[['Membres']])+panel('Membres inscrits','<div class="membersgrid">'+cards+'</div>')+pages(d.paging);
  }
  function member(d) {
    const m=d.member;
    const ownProfile=meta.me&&Number(meta.me.id)===Number(m.id);
    const canContact=meta.me&&!ownProfile&&meta.me.role!=='readonly';
    const details=Object.entries(m.fields||{}).map(([k,v])=>v?'<p><b>'+esc(k)+'</b> '+esc(v)+'</p>':'').join('')+
      (m.signature?'<p class="signature">'+esc(m.signature)+'</p>':'')+
      (canContact?btn('Message privé',RBSuite.url('inbox',{to:m.username})):'');
    const tab=current.params.tab==='topics'?'topics':'overview';
    let body=panel('Profil du membre','<div class="membercard">'+avatar(m)+'<div><strong class="username">'+esc(m.username)+'</strong><small>'+roleName(m)+' · Inscrit le '+esc(date(m.joined_at,'day'))+' · '+num(m.member_posts)+' message(s)</small></div></div>');
    if(tab==='overview'&&details)body+=panel('Informations du membre','<div class="panelbody">'+details+'</div>');
    body+=panel('Sujets ouverts par '+m.username,topicRows(d.topics,true))+pages(d.paging);
    return RBSuite.profileLayout(meta,tab,body,head,m);
  }
  function following(d){
    const body=panel('Discussions suivies',d.topics.length?topicRows(d.topics,true):empty('Pour retrouver une discussion ici, ouvrez-la puis cliquez sur « Suivre ce sujet ».'))+pages(d.paging);
    return RBSuite.profileLayout(meta,'following',body,head);
  }
  function search(d) {
    const q=d.query || '';
    return head('Recherche',[['Recherche']])+'<div class="actions">'+btn('Recherche avancée',RBSuite.url('search'))+btn('Sujets non lus',RBSuite.url('search',{unread:1}))+'</div>'+panel('Rechercher dans les discussions','<div class="panelbody"><form class="searchform" data-form="search"><label class="sr" for="query">Mots à rechercher</label><input id="query" type="search" name="q" minlength="2" maxlength="80" required placeholder="Titre ou contenu d’un message" value="'+esc(q)+'"><button class="btn primary">Rechercher</button></form></div>')+(q?panel('Résultats pour « '+q+' »',topicRows(d.topics,true))+pages(d.paging):'');
  }
  function field(label,name,type='text',extra='') {
    return '<label>'+label+'<input type="'+type+'" name="'+name+'" required '+extra+'></label>';
  }
  function form(inner,action,label,narrow=false) {
    return '<div class="panelbody"><form class="formgrid'+(narrow?' narrow':'')+'" data-form="'+action+'">'+inner+errbox+'<button class="btn primary" type="submit">'+esc(label)+'</button></form></div>';
  }
  function auth(isRegister=false) {
    const to=safeReturn(current.params.to), title=isRegister?'Inscription':'Connexion';
    if (meta.me) return head(title,[[title]])+panel('Espace membre','<div class="panelbody">Vous êtes connecté en tant que '+memberLink(meta.me.id,meta.me.username)+'.</div>');
    let fields=field('Pseudo','username','text','minlength="'+(isRegister||demo?3:1)+'" maxlength="32" autocomplete="username"');
    if (demo) fields='<p class="hint">Cet aperçu fonctionne sur votre appareil. Choisissez un pseudo temporaire pour essayer les discussions.</p>'+fields;
    else fields+=field('Mot de passe','password','password',(isRegister?'minlength="10" autocomplete="new-password"':'autocomplete="current-password"'))+(isRegister?'<span class="hint">Au moins 10 caractères, dans la limite de 72 octets.</span>':'');
    if(isRegister&&!demo&&meta.challenge){const ch=meta.challenge;if(ch.png)fields+='<img class="captchaimg" src="data:image/png;base64,'+esc(ch.png)+'" alt="Code visuel à cinq chiffres">'+field('Code visuel','captcha','text','inputmode="numeric" maxlength="5"');if(ch.question)fields+=field(esc(ch.question),'answer');}
    let html=form(fields,isRegister?'register':'login',demo?'Entrer dans l’aperçu':(isRegister?'Créer mon compte':'Se connecter'),true);
    if(!isRegister && !demo) html+='<div class="panelbody under">Pas encore membre ? <a href="'+esc(url('register',0,{to}))+'">Créer un compte</a></div>';
    return head(title,[[title]])+panel(demo?'Participer à l’aperçu':(isRegister?'Créer un compte membre':'Accès membre'),html);
  }
  function compose(d,isReply) {
    const parent=isReply?d.topic:d.forum; const target=url(isReply?'topic':'forum',parent.id);
    const title=isReply?'Répondre au sujet':'Nouveau sujet';
    const header=head(title,[[parent.title,target],[title]]);
    if(isReply && flag(parent.locked)) return header+panel('Sujet fermé',empty('Ce sujet est fermé aux réponses.'));
    if(meta.me?.role==='readonly')return header+panel('Lecture seule',empty('Votre compte peut consulter les discussions.'));
    if(!meta.me) return header+panel('Participation','<div class="panelbody"><p>Connectez-vous pour '+(isReply?'répondre à ce sujet.':'ouvrir un sujet dans cette rubrique.')+'</p><div class="btnrow">'+btn('Connexion',url('login',0,{to:current.path}),true)+btn('Inscription',url('register',0,{to:current.path}))+'</div></div>');
    let text='';
    if(isReply && quote && quote.topic===current.id) text=Array.from(quote.text).slice(0,8000).join('').split('\n').map(l=>'> '+l).join('\n')+'\n\n';
    const options=isReply?'':'<details class="polledit"><summary>Joindre un sondage</summary><label>Réponses possibles<textarea name="options" maxlength="650" rows="4" placeholder="Une réponse par ligne"></textarea></label><span class="hint">Le titre du sujet sert de question. Proposez deux à six choix.</span></details>';
    return header+panel(parent.title,form((isReply?'':field('Titre du sujet','title','text','minlength="3" maxlength="120"'))+'<label>Votre message<textarea name="body" required maxlength="10000" rows="8">'+esc(text)+'</textarea></label>'+options,isReply?'reply':'create',isReply?'Publier la réponse':'Publier le sujet'));
  }
  function installation() {
    return head('Installation de Vision Power Board',[['Installation']])+panel('Créer le forum',form('<span class="hint">Utilisez la clé définie dans votre configuration, puis choisissez votre compte administrateur.</span>'+field('Clé d’installation','key','password','autocomplete="off"')+field('Pseudo administrateur','username','text','minlength="3" maxlength="32" autocomplete="username"')+field('Mot de passe administrateur','password','password','minlength="10" autocomplete="new-password"')+'<label class="check"><input name="examples" type="checkbox" checked> Ajouter les discussions et les membres d’exemple</label>','install','Installer le forum',true));
  }
  const acp=(tab,params={})=>url('admin',0,{tab,...params});
  const hiddenId=id=>'<input type="hidden" name="id" value="'+Number(id)+'">';
  function acpForums(d){
    const edit=d.forums.find(f=>Number(f.id)===Number(current.params.edit));
    const cat=d.categories.find(c=>Number(c.id)===Number(current.params.cat));
    const catOptions=d.categories.map(c=>'<option value="'+Number(c.id)+'"'+(edit&&Number(edit.category_id)===Number(c.id)?' selected':'')+'>'+esc(c.title)+'</option>').join('');
    const pos=value=>field('Ordre d’affichage','position','number','min="0" max="9999" value="'+Number(value)+'"');
    let html='';
    if(cat)html=panel('Modifier la catégorie',form(hiddenId(cat.id)+field('Nom de la catégorie','title','text','maxlength="80" value="'+esc(cat.title)+'"')+pos(cat.position),'edit_category','Enregistrer la catégorie'));
    if(edit)html=panel('Modifier la rubrique',form(hiddenId(edit.id)+'<label>Catégorie<select name="category">'+catOptions+'</select></label>'+field('Nom de la rubrique','title','text','maxlength="90" value="'+esc(edit.title)+'"')+field('Description','description','text','maxlength="220" value="'+esc(edit.description)+'"')+pos(edit.position),'edit_forum','Enregistrer la rubrique'));
    for(const c of d.categories){
      const rows=d.forums.filter(f=>Number(f.category_id)===Number(c.id)).map(f=>'<li><span>'+icon('forums')+' '+esc(f.title)+'</span><a href="'+esc(acp('forums',{edit:f.id}))+'">Modifier<span class="sr"> '+esc(f.title)+'</span></a></li>').join('');
      html+=panel(c.title,'<ul class="acplist">'+rows+'</ul><div class="acpfoot"><a href="'+esc(acp('forums',{cat:c.id}))+'">Modifier la catégorie</a></div>');
    }
    return html+panel('Ajouter une rubrique',form('<label>Catégorie<select name="category">'+catOptions+'<option value="new">Créer une catégorie…</option></select></label><div id="new-category" hidden>'+field('Nouvelle catégorie','category_title','text','minlength="2" maxlength="80" disabled')+'</div>'+field('Nom de la rubrique','title','text','minlength="2" maxlength="90"')+field('Description','description','text','maxlength="220"'),'add_forum','Créer la rubrique'));
  }
  function acpPeople(d){
    const search='<form class="searchform" data-form="find_members"><label class="sr" for="find-person">Rechercher un pseudo</label><input id="find-person" name="q" maxlength="32" placeholder="Rechercher un pseudo" value="'+esc(current.params.q||'')+'"><button class="btn">Filtrer</button></form>';
    const rows=d.people.map(m=>{
      const roles=['member','moderator','readonly'].map(r=>'<option value="'+r+'"'+(r===m.role?' selected':'')+'>'+roleName({role:r})+'</option>').join('');
      const change=m.role==='admin'?'<b>Administrateur</b>':'<form class="roleform" data-form="set_role">'+hiddenId(m.id)+'<select name="role" aria-label="Groupe de '+esc(m.username)+'">'+roles+'</select><button type="submit" class="btn">Appliquer</button><span class="formerr" role="alert"></span></form>';
      return '<li><span>'+memberLink(m.id,m.username)+'<small>Inscrit le '+esc(date(m.joined_at,'day'))+'</small></span>'+change+'</li>';
    }).join('');
    return panel('Membres et groupes','<div class="panelbody">'+search+'</div>'+(rows?'<ul class="acplist">'+rows+'</ul>':empty('Aucun membre trouvé.')))+pages(d.paging);
  }
  function acpReports(d){
    const done=current.params.state==='done';
    const tabs='<div class="reportfilters">'+btn('À traiter ('+num(d.open)+')',acp('reports'),!done)+btn('Traités',acp('reports',{state:'done'}),done)+'</div>';
    const rows=d.reports.map(r=>'<article class="reportitem"><a class="topicname" href="'+esc(url('topic',r.topic_id,{post:r.post_id}))+'">'+esc(r.title)+'</a><div class="rowmeta">Signalé par '+memberLink(r.reporter_id,r.reporter)+' · '+esc(date(r.created_at))+'</div><p>'+esc(r.reason)+'</p>'+(done?'<span class="rowmeta">Traité par '+memberLink(r.handled_by,r.handler)+' · '+esc(date(r.handled_at))+'</span>':'<form data-form="resolve">'+hiddenId(r.id)+errbox+'<button type="submit" class="btn">Marquer comme traité</button></form>')+'</article>').join('');
    return panel('Signalements',tabs+(rows||empty(done?'Aucun signalement traité.':'Aucun signalement en attente.')))+pages(d.paging);
  }
  function homeNoteEditor(note){
    const text=note?.text??'';
    const published=note?.published??true;
    const fields='<label>Texte de la note<textarea name="text" rows="3" maxlength="2000">'+esc(text)+'</textarea></label>'+
      '<label class="check"><input type="checkbox" name="published" value="1"'+(published?' checked':'')+'> Afficher sur l’accueil pour tous les visiteurs</label>';
    return panel('Note d’accueil',form(fields,'x_home_note','Enregistrer la note'));
  }
  function admin(d){
    const tab=current.params.tab||'dashboard';
    let main='';
    if(tab==='dashboard'){
      const s=d.stats;
      const metrics=[[s.members,'Membres'],[s.topics,'Sujets'],[s.posts,'Messages'],[d.open,'Signalements ouverts']];
      main=panel('Activité du forum','<div class="metrics">'+metrics.map(([n,label])=>'<div><strong>'+num(n)+'</strong><span>'+label+'</span></div>').join('')+'</div>');
      if(meta.me?.role==='admin')main+=homeNoteEditor(d.home_note);
      main+=panel('Modération','<div class="panelbody"><p>'+(!Number(d.open)?'Tous les signalements sont traités.':num(d.open)+(Number(d.open)===1?' signalement':' signalements')+' en attente de traitement.')+'</p>'+btn('Ouvrir les signalements',acp('reports'),true)+'</div>');
    }else if(tab==='forums')main=acpForums(d);
    else if(tab==='people')main=acpPeople(d);
    else if(tab==='reports')main=acpReports(d);
    else if(tab==='log'){
      const logs=d.log.map(l=>'<li><span>'+esc(l.detail)+'<small>'+memberLink(l.actor_id,l.username)+' · '+esc(date(l.created_at))+'</small></span></li>').join('');
      main=panel('Journal des actions',logs?'<ol class="acplist">'+logs+'</ol>':empty('Aucune action enregistrée.'))+pages(d.paging);
    }
    return RBSuite.adminLayout(meta,current,head,main,d.open);
  }
  function help() {
    return head('Aide du forum',[['Aide']])+panel('Utiliser Vision Power Board','<div class="panelbody helptext"><h3>Parcourir les discussions</h3><p>Depuis l’index, choisissez une rubrique, puis un sujet. Le lien dans la colonne « Dernier message » vous emmène à la contribution la plus récente.</p><h3>Participer</h3><p>Inscrivez-vous avec un pseudo, puis utilisez « Nouveau sujet » dans une rubrique ou « Répondre » dans une discussion. Pour reprendre les mots d’un membre, cliquez sur « Citer ce message ».</p><h3>Repérer les nouveautés</h3><p>Une enveloppe bleue signale des messages à lire. Une enveloppe grise indique que la lecture est à jour. Vous pouvez aussi marquer l’ensemble du forum comme lu depuis l’index.</p><h3>Retrouver un message ou un membre</h3><p>La <a href="#search">recherche</a> parcourt les titres et le contenu des messages. La <a href="#members">liste des membres</a> donne accès aux profils et aux sujets ouverts par chacun.</p></div>');
  }
  const views={edit_post:d=>moderateMessage(d,false),delete_post:d=>moderateMessage(d,true),plus:d=>RBSuite.page(d,{meta,current,panel,form,head,topicRows,pages,demo}),home,category,forum,topic,search,members,member,help,admin,report,following,new:d=>compose(d,false),reply:d=>compose(d,true),login:()=>auth(false),register:()=>auth(true)};
  // Chaque navigation reçoit un numéro. Une réponse plus ancienne ne doit pas remplacer la page que le lecteur vient d’ouvrir.
  async function render() {
    const started=performance.now(),footer=document.getElementById('page-performance');
    let serverMs=null,cacheState=null,cacheBuildMs=null;
    footer.hidden=true;
    RBLive.stop();
    clearInterval(chatTimer);const token=++renderId, r=route(); current=r;
    content.setAttribute('aria-busy','true');
    const resource=({edit_post:'topic',delete_post:'topic',new:'forum',reply:'topic',report:'topic',register:'session',login:'session',help:'session'})[r.name] || r.name;
    try {
      const params={id:r.id,page:r.params.page || 1};
      if(r.name==='plus')Object.assign(params,r.params);
      if(r.name==='admin')Object.assign(params,{tab:r.params.tab||'dashboard',q:r.params.q||'',state:r.params.state||'open'});
      if(['topic','report','edit_post','delete_post'].includes(r.name)&&r.params.post)params.post=r.params.post;
      if(r.name==='search')params.q=r.params.q || '';
      const result=await request(resource,{...params,page_footer:1});
      if(token!==renderId)return;
      serverMs=result.serverMs;
      cacheState=result.data?.index_cache;
      cacheBuildMs=result.data?.cache_build_ms;
      meta=result.meta; payload=result.data;
      nav();
      const draw=views[r.name]; if(!draw)throw Error('Page introuvable.');
      content.innerHTML=(flash?'<div class="notice" role="status">'+(typeof flash==='string'?esc(flash):esc(flash.greeting)+memberLink(flash.member.id,flash.member.username)+' !')+'</div>':'')+(meta.installed?draw(payload):installation());
      if(meta.installed){
        if(['home','category','forum','topic'].includes(r.name))content.insertAdjacentHTML('beforeend',RBLive.panel(panel,r.name,demo));
        RBLive.start(r,meta,request,payload.online);
      }
      const theme={...RBSuite.defaults,...meta.theme};
      if(meta.temporaryOnly){const warn=document.createElement('p');warn.className='notice';warn.textContent='Le stockage de cet onglet est plein ou désactivé. Les derniers essais seront perdus au rechargement.';content.prepend(warn);}
      RBEditor.mount(content.querySelector('form[data-form="create"],form[data-form="reply"],form[data-form="x_edit_post"]'),theme);
      document.documentElement.style.setProperty('--rb-accent',/^#[a-f0-9]{6}$/i.test(theme.accent)?theme.accent:'#37658f');
      document.body.dataset.layout=payload.forum?.template||theme.template;
      for(const plugin of (meta.extensions||[])){if(plugin.hook===r.name&&theme.plugins.includes(plugin.id)){const note=document.createElement('p');note.className='notice';note.textContent=plugin.text;content.append(note);}}
      if(r.name==='plus'&&r.params.tab==='inbox'&&payload.other&&Number(r.params.page||1)===1){
        let pending=false;chatTimer=setInterval(async()=>{if(pending||document.hidden)return;pending=true;try{const next=await request('plus',params);if(token===renderId){const el=document.querySelector('#chat-history');if(el)el.innerHTML=RBSuite.chat(next.data,meta);}}catch{}finally{pending=false;}},5000);
      }
      window.RBLang?.apply(theme.lang);
      flash='';
      window.scrollTo(0,0);
      if(r.name==='topic' && (r.params.latest || r.params.post)){
        const el=r.params.post?document.getElementById('post-'+Number(r.params.post)):content.querySelector('.post:last-child');
        el?.scrollIntoView({block:'center'});
      }
    } catch (e) {
      if(token!==renderId)return;
      const personal=r.name==='following'||(r.name==='plus'&&RBSuite.personalTabs.has(r.params.tab));
      if(personal&&(e.status===401||(demo&&e.message.startsWith('Connectez-vous')))){
        go(url('login',0,{to:safeReturn(r.path)}));return;
      }
      serverMs=e.serverMs??serverMs;
      cacheState=e.footer?.index_cache??cacheState;
      cacheBuildMs=e.footer?.cache_build_ms??cacheBuildMs;
      nav(); content.innerHTML=head('Forum indisponible',[['Information']])+panel('Information','<div class="panelbody"><p>'+esc(e.message)+'</p>'+btn('Revenir à l’index','#home')+' <button class="btn" data-do="retry">Réessayer</button></div>');
      RBLive.start({name:'other',params:{}},meta,request);
    } finally {
      if(token===renderId){
        content.setAttribute('aria-busy','false');
        const server=Number.isFinite(serverMs),english=document.documentElement.lang==='en';
        const label=server?(english?'Server generation':'Génération serveur'):demo?(english?'Local generation':'Génération locale'):(english?'Browser display':'Affichage navigateur');
        const duration=(server?serverMs:performance.now()-started).toLocaleString(english?'en':'fr',{maximumFractionDigits:1,minimumFractionDigits:1});
        const cacheLabels=english?{hit:'Cache hit',filled:'Cache populated',available:'Index cache available',stale:'Index cache awaiting refresh',bypass:'Index not cached'}:
          {hit:'Cache réutilisé',filled:'Cache alimenté',available:'Cache de l’index disponible',stale:'Cache de l’index à actualiser',bypass:'Index non mis en cache'};
        footer.textContent=label+' · '+duration+' ms'+(Object.hasOwn(cacheLabels,cacheState)?' · '+cacheLabels[cacheState]:'');
        if(Number.isFinite(cacheBuildMs)&&cacheBuildMs>=0){
          const value=cacheBuildMs<0.01?(english?'< 0.01':'< 0,01'):cacheBuildMs.toLocaleString(english?'en':'fr',{maximumFractionDigits:2});
          const caption=cacheState==='bypass'?(english?'Index calculated in':'Calcul de l’index en'):(english?'Last cache build':'Dernière génération du cache en');
          footer.textContent+=' · '+caption+' '+value+' ms';
        }else{
          footer.textContent+=' · '+(english?'Cache timing unavailable':'Mesure du cache indisponible');
        }
        footer.hidden=false;
      }
    }
  }
  function showError(text,el=null) {
    const box=el?.querySelector('.formerr');
    if(box)box.textContent=text;
    else {const msg=document.createElement('p');msg.className='formerr';msg.setAttribute('role','alert');msg.textContent=text;content.prepend(msg);}
  }
  document.addEventListener('change',e=>{
    if(e.target.name==='category'){
      const el=e.target.form?.querySelector('#new-category');if(!el)return;
      el.hidden=e.target.value!=='new';el.querySelector('input').disabled=el.hidden;
    }
  });
  document.addEventListener('submit',async e=>{
    const f=e.target.closest('form[data-form]'); if(!f)return;
    e.preventDefault();
    // Le champ body contient déjà la source synchronisée par l’éditeur. Pour create et reply, les pièces sont lues avant l’envoi.
    const action=f.dataset.form, body=Object.fromEntries(new FormData(f));
    if(action==='x_query'){go(RBSuite.url('search',body));return;}
    if(action==='search'){go(url('search',0,{q:body.q.trim()}));return;}
    if(action==='find_members'){go(acp('people',{q:body.q.trim()}));return;}
    const button=f.querySelector('button[type="submit"]'); if(button.disabled)return; button.disabled=true;
    const original=current;
    try {
      if(['create','reply'].includes(action)){body.files=await RBEditor.files(f);delete body.uploads;}
      if (action === 'x_rule') {
        body.edit_posts = f.elements.edit_posts.checked;
        body.delete_posts = f.elements.delete_posts.checked;
      }
      if (action === 'x_edit_post' || action === 'x_delete_post') {
        const post = payload.posts.find(p=>Number(p.id)===Number(original.params.post));
        body.id = post.id;
        body.topic_id = original.id;
        body.original_body = post.body;
        body.confirm_last = action === 'x_delete_post' && Number(payload.paging.total) === 1;
      }
      if(action==='x_split')body.id=original.id;
      if(action==='install')body.examples=f.elements.examples.checked;
      if(['reply','create','move_topic','vote'].includes(action))body.id=original.id;
      if(action==='report')body.id=Number(original.params.post);
      const result=await request(action,{},body); meta=result.meta;
      if(current!==original){render();return;}
      if (action === 'x_edit_post' || action === 'x_delete_post') {
        flash = action === 'x_edit_post' ? 'Le message a été modifié.' : 'Le message a été supprimé.';
        if (result.data.topic_removed) go(url('forum',result.data.forum_id));
        else go(url('topic',result.data.id,{post:result.data.post_id}));
        return;
      }
      if(action.startsWith('x_')){
        flash=action==='x_maintain'?String(result.data.count)+' sujet(s) traités.':'Modification enregistrée.';
        if(action==='x_home_note')flash=body.published?'La note est publiée sur l’accueil.':'La note est masquée sur l’accueil.';
        if(action==='x_pm')go(RBSuite.url('inbox',{peer:result.data.peer}));
        else if(action==='x_split')go(url('topic',result.data.id));
        else await render();
      }else if(action==='register'||action==='login'){flash={greeting:'Bienvenue, ',member:meta.me};go(safeReturn(original.params.to));}
      else if(action==='install'){flash={greeting:'Le forum est installé. Bienvenue, ',member:meta.me};go('#home');}
      else if(['add_forum','edit_forum','edit_category'].includes(action)){flash='Les rubriques ont été mises à jour.';go(acp('forums'));}
      else if(['set_role','resolve','move_topic','vote'].includes(action)){flash=({set_role:'Le groupe du membre a été enregistré.',resolve:'Le signalement a été traité.',move_topic:'Le sujet a été déplacé.',vote:'Votre vote a été enregistré.'})[action];await render();}
      else if(action==='report'){flash='Votre signalement a été transmis à l’équipe.';go(url('topic',original.id,{post:original.params.post}));}
      else {quote=null;flash='Votre message a été publié.';go(url('topic',result.data.id,{page:'last',post:result.data.post_id}));}
    } catch(err){showError(err.message,f);} finally{button.disabled=false;}
  });
  document.addEventListener('click',async e=>{
    if(e.target.closest('.skip')){e.preventDefault();content.focus();return;}
    const btn=e.target.closest('button');
    if(!btn)return;
    if(btn.dataset.plus){btn.disabled=true;try{
      const data={id:Number(btn.dataset.id),value:Number(btn.dataset.value)===1,post:Number(btn.dataset.post||0)};
      await request(btn.dataset.plus,{},data);flash='Modification enregistrée.';await render();
    }catch(err){showError(err.message);}finally{btn.disabled=false;}return;}
    if(btn.dataset.language){window.RBLang.set(btn.dataset.language);render();return;}
    if(btn.hasAttribute('data-lite')){document.body.classList.toggle('rb-lite');return;}
    if(btn.dataset.localExport){demo?.download(btn.dataset.localExport);return;}
    if(btn.dataset.fold){
      const id=btn.dataset.fold, group=document.getElementById('group-'+id);
      group.hidden=!group.hidden;
      if(group.hidden)collapsed.add(id);else collapsed.delete(id);
      btn.textContent=group.hidden?'+':'−';btn.setAttribute('aria-expanded',String(!group.hidden));
      btn.setAttribute('aria-label',(group.hidden?'Déplier ':'Replier ')+btn.parentElement.querySelector('h2').textContent);
      try{localStorage.setItem('retroboard-fold',JSON.stringify([...collapsed]));}catch{}
      return;
    }
    if(btn.dataset.quote){
      const p=payload.posts.find(x=>Number(x.id)===Number(btn.dataset.quote));if(!p)return;
      quote={topic:current.id,text:p.username+' a écrit :\n'+p.body};go(url('reply',current.id));return;
    }
    const cmd=btn.dataset.do,mod=btn.dataset.mod;
    if(cmd==='retry'){render();return;}
    if(!mod && !['logout','mark','follow','demo_admin'].includes(cmd))return;
    btn.disabled=true;
    try {
      const body=mod?{id:current.id,field:mod,value:!flag(payload.topic[mod])}:(cmd==='follow'?{id:current.id,value:!payload.followed}:{});
      const result=await request(mod?'moderate':cmd,{},body);
      meta=result.meta;
      if(cmd==='demo_admin'){go(acp('dashboard'));}
      else if(cmd==='follow'){flash=body.value?'Ce sujet a été ajouté à votre suivi.':'Ce sujet a été retiré de votre suivi.';await render();}
      else if(cmd==='logout'){quote=null;flash='Vous êtes déconnecté.';go('#home');}
      else{flash=mod?'La modération du sujet a été mise à jour.':'Tous les forums sont marqués comme lus.';await render();}
    } catch(err){showError(err.message);}finally{btn.disabled=false;}
  });
  let polling=false;
  setInterval(async()=>{
    if(!meta.me||document.hidden||polling)return;polling=true;
    try{const uid=meta.me.id;const next=await request('plus',{tab:'pulse'});if(uid!==meta.me?.id)return;
      const pm=document.getElementById('rb-pm'),notice=document.getElementById('rb-alert');
      if(pm){pm.hidden=!Number(next.data.pm);pm.textContent=(document.documentElement.lang==='en'?'Messages':'Messagerie')+' ('+Number(next.data.pm||0)+')';}
      if(notice){notice.hidden=!Number(next.data.notices);notice.textContent='Notifications ('+Number(next.data.notices||0)+')';}
    }catch{}finally{polling=false;}
  },15000);
  window.addEventListener('hashchange',render);
  render();
})();
