/* Lets the ordering page run on the website: the same calls the page makes on claude.ai
   are answered here from the site's own storage. */
(function(){
'use strict';
var C=window.__INTEX_SUPPLY||{},docs={},rev=-1,subs=[],errs=[],busy=0,wseq=0,dead=false,first=null;
var copy=function(v){return v===undefined?undefined:JSON.parse(JSON.stringify(v))};
function die(code){if(dead)return;dead=true;errs.forEach(function(f){try{f({code:code})}catch(e){}})}
function call(q,body){
  return fetch(C.api+q,{method:body?'POST':'GET',credentials:'same-origin',cache:'no-store',
    headers:body?{'X-Intex-Supply':'1','Content-Type':'application/json'}:{'X-Intex-Supply':'1'},
    body:body?JSON.stringify(body):undefined}).then(function(r){
      if(r.status===401||r.status===403){die('revoked');throw{code:'revoked',message:'Signed out'}}
      if(r.status===409)throw{code:'not allowed for this account',message:'Rejected'};
      if(r.status===404||r.status===400||r.status===413)throw{code:'invalid_argument',message:'Rejected ('+r.status+')'};
      if(!r.ok)throw{code:'unavailable',message:'Server error '+r.status};
      return r.json()},function(e){if(e&&e.code)throw e;throw{code:'unavailable',message:'Offline'}})}
function notify(){subs.slice().forEach(function(f){try{f()}catch(e){console.error(e)}})}
function pull(force){
  var seq=wseq;if(busy&&!force)return Promise.resolve();
  return call('?rev='+(force?-1:rev)).then(function(j){
    if(seq!==wseq||busy)return rev<0?pull(true):undefined; // a save happened meanwhile: this copy may be older
    if(j.docs){docs=j.docs;rev=j.rev;notify()}else rev=j.rev})}
function load(){return first||(first=pull(true).catch(function(e){first=null;throw e}))}
function snap(path){var d=docs[path];return{id:path.split('/').pop(),exists:d!==undefined,data:function(){return copy(d)},metadata:{fromCache:false,hasPendingWrites:false}}}
function write(op,path,data){
  busy++;wseq++;
  return call('',{op:op,path:path,data:data}).then(function(j){
    if(op==='delete')delete docs[path];else docs[path]=j.data;
    busy--;notify()},function(e){busy--;throw e})}
function listen(make,next,err){
  var on=true,f=function(){if(on)next(make())};subs.push(f);if(err)errs.push(err);
  load().then(f,function(e){if(err)err(e)});
  return function(){on=false;subs=subs.filter(function(x){return x!==f})}}
var db={
  doc:function(path){return{path:path,id:path.split('/').pop(),
    get:function(){return load().then(function(){return snap(path)})},
    set:function(d){return write('set',path,d)},
    update:function(d){return write('update',path,d)},
    delete:function(){return write('delete',path)},
    onSnapshot:function(next,err){return listen(function(){return snap(path)},next,err)}}},
  collection:function(c){return{
    onSnapshot:function(next,err){return listen(function(){
      var l=Object.keys(docs).filter(function(k){return k.indexOf(c+'/')===0}).sort().map(snap);
      return{docs:l,size:l.length,empty:!l.length,docChanges:function(){return[]},metadata:{fromCache:false}}},next,err)}}}};
var downloads={save:function(o){
  var b=o.data instanceof Blob?o.data:new Blob([o.data],{type:/\.csv$/i.test(o.filename)?'text/csv;charset=utf-8':'application/octet-stream'});
  var a=document.createElement('a'),u=URL.createObjectURL(b);a.href=u;a.download=o.filename||'download';
  document.body.appendChild(a);a.click();a.remove();setTimeout(function(){URL.revokeObjectURL(u)},30000);
  return Promise.resolve({status:'saved'})}};
/* Claude, through the site, with the owner's own key */
function b64(blob){return new Promise(function(ok,no){var r=new FileReader();r.onload=function(){ok({type:blob.type||'image/jpeg',data:String(r.result).split(',')[1]||''})};r.onerror=function(){no({code:'unreadable image'})};r.readAsDataURL(blob)})}
function ask(input,o){o=o||{};
  var prompt=typeof input==='string'?input:(input||[]).map(function(m){return m.content}).join('\n\n');
  return Promise.all((o.images||[]).map(b64)).then(function(imgs){
    return fetch(C.api+'?a=ai',{method:'POST',credentials:'same-origin',cache:'no-store',signal:o.signal,
      headers:{'X-Intex-Supply':'1','Content-Type':'application/json'},body:JSON.stringify({prompt:prompt,images:imgs,tier:o.modelTier||'default'})})})
  .then(function(r){return r.json().catch(function(){return{}}).then(function(j){
    var e=j.error||'';
    if(r.ok&&!e&&typeof j.text==='string')return j;
    throw{code:r.status===401||r.status===403?'session_expired':e==='rate_limited'?'rate_limited':e==='refused'?'refused':
      e==='bad_key'?'Claude key not accepted, check it in Settings':e==='no_key'?'no Claude key in Settings':
      r.status===524||r.status===504?'took too long':'error '+r.status,message:j.message||e}})},
    function(e){throw e&&e.name==='AbortError'?{code:'cancelled'}:e&&e.code?e:{code:'offline'}})}
function loose(t){
  t=String(t||'').trim().replace(/^```[a-z]*\s*/i,'').replace(/\s*```$/,'');
  try{return JSON.parse(t)}catch(e){}
  var a=t.search(/[{[]/),z=Math.max(t.lastIndexOf('}'),t.lastIndexOf(']'));
  if(a>=0&&z>a){try{return JSON.parse(t.slice(a,z+1))}catch(e){}}
  return t}
function sample(input,o){return ask(input,o).then(function(j){if(o&&o.onText)o.onText({text:j.text,delta:j.text});return{text:j.text,truncated:!!j.truncated}})}
sample.json=function(input,o){return ask(input,o).then(function(j){return loose(j.text)})};
sample.limits=function(){return Promise.resolve({images:{maxCount:6}})};
var caps={db:db,downloads:downloads,user:{can:function(){return Promise.resolve(true)}},sample:C.ai?sample:null};
window.claude={use:function(n){return Promise.resolve(caps[n]||null)}};

/* salesperson logins (owner only, in Settings) */
function el(t,x,css){var e=document.createElement(t);if(x)e.textContent=x;if(css)e.style.cssText=css;return e}
function team(){
  var box=el('div','','margin-top:28px;max-width:560px;display:grid;gap:10px'),h=el('h2','Salespeople');h.style.fontSize='20px';
  var d=el('p','Each salesperson signs in on this same page with their own username. They can scan and type invoices, add and edit customers, and see the wholesale price list. They never get your costs, factory prices, orders or stock, and they cannot delete an invoice.','margin:0');d.className='muted';
  var list=el('div'),st=el('p','','margin:0;font-weight:600');list.id='isTeam';st.setAttribute('role','status');
  var f=el('form','','display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px');f.autocomplete='off';
  function inp(ph,type,name){var i=el('input');i.placeholder=ph;i.type=type;i.name=name;i.setAttribute('aria-label',ph);i.autocomplete=type==='password'?'new-password':'off';i.style.minHeight='44px';f.appendChild(i);return i}
  var n=inp('Name','text','sname'),u=inp('Username','text','slogin'),w=inp('Password (8 or more)','password','spass'),b=el('button','Add salesperson');b.className='pri';f.appendChild(b);
  var E={login:'Type a name, and a username of 3 or more English letters or numbers.',short:'The password needs 8 or more characters.',taken:'That username is already used on this website. Choose another.',unknown:'That account is not a salesperson any more.'};
  function go(body,ok){st.textContent='';return fetch(C.api+'?a=sellers',{method:'POST',credentials:'same-origin',headers:{'X-Intex-Supply':'1','Content-Type':'application/json'},body:JSON.stringify(body)})
    .then(function(r){return r.json().then(function(j){if(!r.ok)throw j;return j})}).then(function(j){draw(j.sellers||[]);if(ok)st.textContent=ok;return true},function(j){st.textContent=E[j&&j.error]||'That did not work. Try again.';return false})}
  function draw(l){list.textContent='';if(!l.length)list.appendChild(el('p','No salespeople yet.','margin:0'));
    l.forEach(function(x){var r=el('div');r.className='orow';var t=el('div'),a=el('div','','display:flex;gap:6px;flex-wrap:wrap');t.appendChild(el('b',x.name));t.appendChild(el('small','Username: '+x.login));
      var p=el('button','New password'),k=el('button','Remove');p.type=k.type='button';
      p.onclick=function(){if(p.nextSibling&&p.nextSibling.tagName==='INPUT'){var v=p.nextSibling.value;if(v)go({do:'pass',id:x.id,pass:v},'New password saved. '+x.name+' has to sign in again.');return}
        var i=el('input');i.type='password';i.autocomplete='new-password';i.placeholder='New password';i.setAttribute('aria-label','New password for '+x.name);p.textContent='Save password';a.insertBefore(i,k);i.focus()};
      k.onclick=function(){if(k.dataset.sure){go({do:'remove',id:x.id},x.name+' can no longer open this page.')}else{k.dataset.sure='1';k.textContent='Press again to remove'}};
      a.appendChild(p);a.appendChild(k);r.appendChild(t);r.appendChild(a);list.appendChild(r)})}
  f.onsubmit=function(e){e.preventDefault();b.disabled=true;go({do:'add',name:n.value,login:u.value.trim(),pass:w.value},'Added. Give them the username and password.').then(function(ok){b.disabled=false;if(ok)f.reset()})};
  [h,d,list,f,st].forEach(function(x){box.appendChild(x)});go({do:'list'});return box}

/* pick up changes made on another device */
setInterval(function(){if(!dead&&document.visibilityState==='visible'&&rev>=0)pull().catch(function(){})},25000);
document.addEventListener('visibilitychange',function(){if(!dead&&document.visibilityState==='visible'&&rev>=0)pull().catch(function(){})});

document.addEventListener('DOMContentLoaded',function(){
  var s=document.getElementById('v-settings');if(!s||!C.logout)return;
  var p=document.createElement('p');p.className='muted';p.style.marginTop='24px';
  p.appendChild(document.createTextNode('Signed in as '+(C.who||'you')+'. '));
  var a=document.createElement('a');a.href=C.logout;a.textContent='Sign out';p.appendChild(a);
  var host=s.querySelector('.wrap')||s;
  if(C.role==='seller'){host=document.querySelector('main .wrap')||s;host.appendChild(p);return}
  host.appendChild(team());
  var box=document.createElement('div');box.style.cssText='margin-top:28px;max-width:560px;display:grid;gap:10px';
  var h=document.createElement('h2');h.style.fontSize='20px';h.textContent='Claude key';
  var d=document.createElement('p');d.className='muted';d.style.margin='0';
  d.textContent='The invoice scanner, the stock scanner and the typed order instructions use Claude. On this website they need your own Anthropic API key (console.anthropic.com). Use is billed to that key, separately from a claude.ai subscription.';
  var st=document.createElement('p');st.style.cssText='margin:0;font-weight:600';st.id='isKeyState';
  st.textContent=C.ai?'A key is saved. Scanner and instructions are on.':'No key saved. Scanner and instructions are off.';
  var row=document.createElement('div');row.style.cssText='display:flex;flex-wrap:wrap;gap:8px';
  var inp=document.createElement('input');inp.type='password';inp.id='isKey';inp.autocomplete='off';inp.placeholder='sk-ant-…';inp.setAttribute('aria-label','Claude API key');inp.style.cssText='flex:1 1 240px;min-height:44px';
  var sv=document.createElement('button');sv.type='button';sv.id='isKeySave';sv.className='pri';sv.textContent='Save key';
  var rm=document.createElement('button');rm.type='button';rm.id='isKeyDel';rm.textContent='Remove key';rm.hidden=!C.ai;
  function send(key){st.textContent='Saving…';
    fetch(C.api+'?a=key',{method:'POST',credentials:'same-origin',headers:{'X-Intex-Supply':'1','Content-Type':'application/json'},body:JSON.stringify({key:key})})
    .then(function(r){return r.json().then(function(j){if(!r.ok)throw j;return j})})
    .then(function(){location.reload()},function(j){st.textContent=j&&j.error==='format'?'That does not look like an Anthropic key. It starts with sk-ant-':'Could not save the key. Try again.'})}
  sv.onclick=function(){var k=inp.value.trim();if(!k){st.textContent='Paste the key first.';return}send(k)};
  rm.onclick=function(){send('')};
  row.appendChild(inp);row.appendChild(sv);row.appendChild(rm);box.appendChild(h);box.appendChild(d);box.appendChild(st);box.appendChild(row);host.appendChild(box);
  host.appendChild(p)});
})();
