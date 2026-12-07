'use strict';
window.RBEditor=(()=>{
  const escape=s=>String(s??'').replace(/[<>&"']/g,c=>({'<':'&lt;','>':'&gt;','&':'&amp;','"':'&quot;',"'":'&#39;'}[c]));
  const tags={b:'strong',strong:'strong',i:'em',em:'em',u:'u',s:'s',quote:'blockquote',blockquote:'blockquote',code:'pre',pre:'pre',url:'a',a:'a',li:'li',list:'ul',ul:'ul',ol:'ol',p:'p',br:'br',div:'div',mark:'mark'};
  const glyphs={chat:'🐈',lune:'🌙',manette:'🎮',robot:'🤖',fleur:'🌼',disque:'💿'};
  function mapping(lines){return Object.fromEntries(String(lines||'').split('\n').map(l=>l.split('=')).filter(p=>p.length===2).map(([k,v])=>[k.trim(),v.trim()]));}
  function smiles(theme){return theme.smileys==='custom'?mapping(theme.packs):theme.smileys==='space'?{':star:':'⭐',':moon:':'🌙',':rocket:':'🚀'}:{':)':'🙂',':D':'😃',';)':'😉',':(':'🙁',':o':'😮'};}
  function highlight(raw){
    const re=/(\/\/[^\n]*|--[^\n]*|#[^\n]*|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|\b(?:function|return|class|const|let|var|if|else|foreach|while|for|public|private|select|where|from|insert|into|values|update|join|create|table|true|false|null|new|def|import|echo)\b|\b\d+(?:\.\d+)?\b)/gi;
    let out='',pos=0;for(const m of raw.matchAll(re)){out+=escape(raw.slice(pos,m.index));const s=m[0];const kind=/^(\/\/|--|#)/.test(s)?'comment':/^["']/.test(s)?'string':/^\d/.test(s)?'number':'keyword';out+='<span class="syn-'+kind+'">'+escape(s)+'</span>';pos=m.index+s.length;}return out+escape(raw.slice(pos));
  }
  // Convertit la source enregistrée en HTML pour les messages, l’aperçu et le chargement du mode visuel. Garder les balises prises en charge en accord avec sourceOf().
  function rich(raw,theme={}){
    const codes=mapping(theme.codes),emoji=smiles(theme),root=document.createElement('div'),stack=[{name:'',node:root}];
    const output=()=>stack[stack.length-1].node;
    function write(str){for(const [k,v] of Object.entries(emoji))if(k)str=str.split(k).join(v);output().append(document.createTextNode(str));}
    const source=String(raw??'').replace(/^(?:> [^\n]*(?:\n|$))+/gm,s=>'[quote]'+s.trimEnd().split('\n').map(x=>x.slice(2)).join('\n')+'[/quote]\n');
    const token=/(\[code(?:=[a-z0-9+#.-]+)?\]([\s\S]*?)\[\/code\]|<(?:pre|code)>([\s\S]*?)<\/(?:pre|code)>|\[(\/?)([a-z][a-z0-9_]*)(?:=([^\]\n]*))?\]|<(\/?)([a-z]+)([^<>]*?)>)/gi;
    let pos=0;
    for(const m of source.matchAll(token)){
      write(source.slice(pos,m.index));pos=m.index+m[0].length;
      if(m[2]!==undefined||m[3]!==undefined){const pre=document.createElement('pre');pre.className='syntax';pre.innerHTML=highlight(m[2]??m[3]);output().append(pre);continue;}
      const name=(m[5]||m[8]||'').toLowerCase(),closing=m[4]||m[7];
      const native=Object.hasOwn(tags,name)?tags[name]:codes[name];
      if(!['strong','em','u','s','blockquote','a','li','ul','ol','p','br','div','mark','pre'].includes(native)){write(m[0]);continue;}
      if(closing){if(stack.length>1&&stack.at(-1).name===name)stack.pop();else write(m[0]);continue;}
      if(stack.length>32){write(m[0]);continue;}
      let el=document.createElement(native);
      if(native==='a'){const href=m[6]||((m[9]||'').match(/\bhref\s*=\s*["']([^"']+)["']/i)||[])[1];try{const u=new URL(href);if(!['http:','https:'].includes(u.protocol))throw Error();el.href=u.href;el.rel='nofollow noreferrer';el.target='_blank';}catch{el=document.createElement('span');}}
      output().append(el);if(native!=='br')stack.push({name,node:el});
    }
    write(source.slice(pos));return root.innerHTML;
  }
  function encodeChildren(parent) {
    // Browsers mix text nodes and paragraph containers when Enter is pressed.
    const lines = [];
    let inline = '';
    for (const child of parent.childNodes) {
      if (child.nodeType === Node.ELEMENT_NODE && ['DIV','P'].includes(child.tagName)) {
        if (inline) { lines.push(inline); inline = ''; }
        const emptyLine = child.childNodes.length === 1 && child.firstChild.nodeName === 'BR';
        lines.push(emptyLine ? '' : encodeChildren(child));
      } else {
        inline += sourceOf(child);
      }
    }
    if (inline) lines.push(inline);
    return lines.join('\n');
  }

  // Sérialise un nœud de l’éditeur en source de message. Par exemple, une liste ordonnée doit rester une liste [ol] après publication.
  function sourceOf(node) {
    if (node.nodeType === Node.TEXT_NODE) return node.data.replace(/\u00a0/g, ' ');
    if (node.nodeType !== Node.ELEMENT_NODE) return '';
    if (node.tagName === 'BR') return '\n';
    const children = encodeChildren(node);
    const tags = {B:'b',STRONG:'b',I:'i',EM:'i',U:'u',S:'s',STRIKE:'s',DEL:'s',
      PRE:'code',CODE:'code',BLOCKQUOTE:'quote',UL:'list',OL:'ol',LI:'li',MARK:'mark'};
    const tag = tags[node.tagName];
    if (tag) return '[' + tag + ']' + children + '[/' + tag + ']';
    if (node.tagName === 'A') {
      const url = linkURL(node.getAttribute('href'));
      if (url) return '[url=' + url.replace(/\]/g,'%5D') + ']' + children + '[/url]';
    }
    return children;
  }

  function linkURL(value) {
    try {
      const url = new URL(String(value || '').trim());
      return ['https:', 'http:'].includes(url.protocol) ? url.href : '';
    } catch { return ''; }
  }

  // Branche l’éditeur sur un formulaire de sujet ou de réponse. Le textarea reste le champ transmis par FormData, y compris en mode visuel.
  function mount(form, theme = {}) {
    const source = form?.querySelector('textarea[name="body"]');
    if (!source || form.querySelector('.rb-editor')) return;
    const label = source.closest('label');
    const shell = document.createElement('div');
    shell.className = 'rb-editor';
    shell.innerHTML =
      '<div class="editor-head"><div class="editor-modes" role="group" aria-label="Mode de rédaction">' +
      '<button type="button" data-mode="visual">Visuel</button><button type="button" data-mode="source">BBCode</button></div>' +
      '<button class="editor-preview-btn" type="button" aria-expanded="false">Aperçu</button></div>' +
      '<div class="edittools" role="group" aria-label="Mise en forme"></div>' +
      '<div class="editor-link" hidden><label>Texte du lien<input type="text" data-link-text></label>' +
      '<label>Adresse du lien<input type="text" inputmode="url" placeholder="https://…" data-link-url></label>' +
      '<div><button type="button" class="btn" data-link-apply>Insérer</button> <button type="button" class="btn" data-link-cancel>Annuler</button></div>' +
      '<span class="editor-error" role="alert"></span></div>' +
      '<div class="wysibox" contenteditable="true" role="textbox" aria-multiline="true" aria-required="true" aria-label="Votre message"></div>' +
      '<div class="editor-foot"><span>Caractères (BBCode inclus)</span><output aria-live="off"></output></div>' +
      '<section class="editor-preview" aria-label="Aperçu du message" hidden><b>Aperçu du message</b><div class="posttext previewtext"></div></section>';
    label.after(shell);
    const box = shell.querySelector('.wysibox');
    box.before(source);
    source.id = 'rb-message-source';
    box.id = 'rb-message-visual';
    const bar = shell.querySelector('.edittools');
    const linkPanel = shell.querySelector('.editor-link');
    const linkText = linkPanel.querySelector('[data-link-text]');
    const linkAddress = linkPanel.querySelector('[data-link-url]');
    const linkError = linkPanel.querySelector('.editor-error');
    const preview = shell.querySelector('.editor-preview');
    const previewButton = shell.querySelector('.editor-preview-btn');
    const counter = shell.querySelector('output');
    const modeButtons = [...shell.querySelectorAll('[data-mode]')];
    const maxLength = source.maxLength;
    const required = source.required;
    let visual = true;
    let range = null;
    let linkSelection = '';
    let sourceSelection = [0,0];

    function update() {
      const count = Array.from(source.value).length;
      counter.textContent = count.toLocaleString('fr-FR') + ' / ' + maxLength.toLocaleString('fr-FR');
      counter.classList.toggle('over-limit', count > maxLength);
      if (!preview.hidden) preview.querySelector('.previewtext').innerHTML = rich(source.value, theme);
    }
    function sync() {
      source.value = encodeChildren(box);
      update();
    }
    function remember() {
      const selected = window.getSelection();
      if (selected.rangeCount && box.contains(selected.anchorNode) && box.contains(selected.focusNode))
        range = selected.getRangeAt(0).cloneRange();
      if (!visual) return;
      for (const b of bar.querySelectorAll('[data-state]'))
        b.setAttribute('aria-pressed',String(document.queryCommandState(b.dataset.state)));
    }
    // Restaure la sélection après un passage par la barre d’outils, notamment pour appliquer un lien au texte choisi.
    function restore() {
      box.focus();
      const selection = window.getSelection();
      if (!range || !box.contains(range.commonAncestorContainer)) {
        range = document.createRange();
        range.selectNodeContents(box);
        range.collapse(false);
      }
      selection.removeAllRanges();
      selection.addRange(range);
    }
    function closeLink() {
      linkPanel.hidden = true;
      linkError.textContent = '';
      linkAddress.removeAttribute('aria-invalid');
    }
    function setMode(next, focus = true) {
      closeLink();
      visual = next === 'visual';
      if (visual) {
        box.innerHTML = rich(source.value, theme);
        const walker = document.createTreeWalker(box, NodeFilter.SHOW_TEXT);
        const multiline = [];
        while (walker.nextNode()) {
          const node = walker.currentNode;
          if (node.data.includes('\n') && !node.parentElement.closest('pre')) multiline.push(node);
        }
        for (const node of multiline) {
          const fragment = document.createDocumentFragment();
          node.data.split('\n').forEach((line,index) => {
            if (index) fragment.append(document.createElement('br'));
            if (line) fragment.append(line);
          });
          node.replaceWith(fragment);
        }
        range = null;
      } else {
        for (const b of bar.querySelectorAll('[data-state]')) b.setAttribute('aria-pressed','false');
      }
      source.hidden = visual;
      source.required = !visual && required;
      box.hidden = !visual;
      label.htmlFor = visual ? box.id : source.id;
      for (const b of modeButtons) b.setAttribute('aria-pressed',String(b.dataset.mode === next));
      if (focus) (visual ? box : source).focus();
      update();
    }
    for (const b of modeButtons) b.onclick = () => { if ((b.dataset.mode === 'visual') !== visual) setMode(b.dataset.mode); };
    label.addEventListener('click', e => { if (visual) { e.preventDefault(); box.focus(); } });
    box.addEventListener('input', () => { sync(); remember(); });
    for (const event of ['keyup','mouseup','touchend','focusout']) box.addEventListener(event, remember);
    source.addEventListener('input',update);

    function run(command, value = null) {
      restore();
      document.execCommand(command, false, value);
      remember();
      sync();
    }
    function editSource(value, from, to, start, end = start) {
      source.focus();
      source.setSelectionRange(from,to);
      if (!document.execCommand('insertText',false,value)) source.setRangeText(value,from,to,'end');
      source.setSelectionRange(start,end);
      update();
    }
    function wrapSource(tag) {
      const from = source.selectionStart, to = source.selectionEnd;
      const selection = source.value.slice(from,to);
      const isList = tag === 'list' || tag === 'ol';
      const inner = isList ? selection.split('\n').map(line => '[li]' + line + '[/li]').join('') : selection;
      const start = from + tag.length + 2 + (isList ? 4 : 0);
      editSource('[' + tag + ']' + inner + '[/' + tag + ']',from,to,start,start + (isList ? selection.split('\n')[0].length : selection.length));
    }
    function addTool(title, caption, action, attrs = {}) {
      const b = document.createElement('button');
      b.type = 'button'; b.className = 'editor-tool'; b.title = title; b.setAttribute('aria-label',title);
      b.textContent = caption;
      for (const [k,v] of Object.entries(attrs)) b.setAttribute(k,v);
      b.onmousedown = e => e.preventDefault();
      b.onclick = action; bar.append(b);
      return b;
    }
    for (const [command,title,caption] of [['undo','Annuler la dernière action','↶'],['redo','Rétablir la dernière action','↷']]) {
      addTool(title,caption,() => {
        if (visual) run(command);
        else {
          source.focus();
          document.execCommand(command);
          update();
        }
      });
    }
    const formats = [
      ['Gras','G','b','bold'],['Italique','I','i','italic'],['Souligner','S','u','underline'],
      ['Barrer','S','s','strikeThrough'],['Liste à puces','• Liste','list','insertUnorderedList'],
      ['Liste numérotée','1. Liste','ol','insertOrderedList']
    ];
    for (const [label,caption,tag,cmd] of formats)
      addTool(label,caption,() => visual ? run(cmd) : wrapSource(tag),{'data-state':cmd,'aria-pressed':'false'});

    for (const [label,tag,element] of [['Citation','quote','blockquote'],['Code','code','pre']])
      addTool(label,label,() => visual ? run('formatBlock',element) : wrapSource(tag));

    function openLink() {
      if (!linkPanel.hidden) { linkAddress.focus(); return; }
      if (visual) { remember(); linkSelection = range?.toString() || ''; }
      else { sourceSelection = [source.selectionStart,source.selectionEnd]; linkSelection = source.value.slice(...sourceSelection); }
      linkText.value = linkSelection;
      linkAddress.value = linkURL(linkSelection);
      linkPanel.hidden = false;
      linkAddress.focus();
    }
    addTool('Insérer un lien','Lien',openLink);
    function applyLink() {
      const url = linkURL(linkAddress.value);
      if (!url) {
        linkAddress.setAttribute('aria-invalid','true');
        linkError.textContent = 'Saisissez une adresse http:// ou https:// valide.';
        linkAddress.focus(); return;
      }
      const text = linkText.value.trim() || url;
      closeLink();
      if (visual) {
        if (linkSelection && text === linkSelection) run('createLink',url);
        else run('insertHTML','<a href="' + escape(url) + '">' + escape(text) + '</a>');
      } else {
        const [from,to] = sourceSelection;
        const value = '[url=' + url.replace(/\]/g,'%5D') + ']' + text + '[/url]';
        editSource(value,from,to,from+value.length);
      }
    }
    function cancelLink() {
      closeLink();
      if (visual) restore();
      else { source.focus(); source.setSelectionRange(...sourceSelection); }
    }
    linkPanel.querySelector('[data-link-apply]').onclick = applyLink;
    linkPanel.querySelector('[data-link-cancel]').onclick = cancelLink;
    linkPanel.addEventListener('keydown',e => {
      if (e.key === 'Escape') { e.preventDefault(); cancelLink(); }
      if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); applyLink(); }
    });
    for (const target of [box,source]) target.addEventListener('keydown', e => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); openLink(); }
    });
    box.addEventListener('paste', e => {
      e.preventDefault();
      document.execCommand('insertText',false,e.clipboardData.getData('text/plain'));
    });
    box.addEventListener('drop',e => e.preventDefault());

    const select = document.createElement('select');
    select.setAttribute('aria-label','Émoticônes'); select.add(new Option('Émoticônes',''));
    const emoji = smiles(theme);
    for (const [k,v] of Object.entries(emoji)) select.add(new Option(v+' '+k,k));
    select.onchange = () => {
      const key = select.value; select.value = ''; if (!key) return;
      if (visual) run('insertText',emoji[key]);
      else editSource(key,source.selectionStart,source.selectionEnd,source.selectionStart+key.length);
    };
    bar.append(select);
    previewButton.onclick = () => {
      preview.hidden = !preview.hidden;
      previewButton.setAttribute('aria-expanded',String(!preview.hidden));
      update();
    };
    form.addEventListener('submit',e => {
      const length = Array.from(source.value.trim()).length;
      if (!length || length > maxLength || (visual && !box.textContent.trim())) {
        e.preventDefault(); e.stopPropagation();
        form.querySelector('.formerr').textContent = 'Saisissez un message de 1 à 10 000 caractères, BBCode inclus.';
        (visual ? box : source).focus();
      }
    });
    setMode('visual',false);

    if (form.dataset.form === 'x_edit_post') return;
    const uploadLabel=document.createElement('label');uploadLabel.textContent='Pièces jointes (4 fichiers de 512 Kio maximum)';
    const f=document.createElement('input');f.type='file';f.multiple=true;f.name='uploads';f.accept='.png,.jpg,.jpeg,.gif,.webp,.pdf,.txt,.csv,.zip';uploadLabel.append(f);form.querySelector('.formerr').before(uploadLabel);
  }
  async function files(form){
    const list=[...(form.querySelector('[name="uploads"]')?.files||[])];if(list.length>4||list.some(f=>!f.size||f.size>524288))throw Error('Choisissez jusqu’à quatre fichiers de 1 à 524 288 octets.');
    return Promise.all(list.map(f=>new Promise((resolve,reject)=>{const reader=new FileReader();reader.onerror=()=>reject(Error('Lecture du fichier impossible.'));reader.onload=()=>resolve({name:f.name,data:String(reader.result).split(',')[1]});reader.readAsDataURL(f);})));
  }
  return {rich,mount,files,glyphs,escape};
})();
