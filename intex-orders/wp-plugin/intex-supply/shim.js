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
var caps={db:db,downloads:downloads,user:{can:function(){return Promise.resolve(true)}}};
window.claude={use:function(n){return Promise.resolve(caps[n]||null)}};

/* pick up changes made on another device */
setInterval(function(){if(!dead&&document.visibilityState==='visible'&&rev>=0)pull().catch(function(){})},25000);
document.addEventListener('visibilitychange',function(){if(!dead&&document.visibilityState==='visible'&&rev>=0)pull().catch(function(){})});

document.addEventListener('DOMContentLoaded',function(){
  var s=document.getElementById('v-settings');if(!s||!C.logout)return;
  var p=document.createElement('p');p.className='muted';p.style.marginTop='24px';
  p.appendChild(document.createTextNode('Signed in as '+(C.who||'you')+'. '));
  var a=document.createElement('a');a.href=C.logout;a.textContent='Sign out';p.appendChild(a);
  (s.querySelector('.wrap')||s).appendChild(p)});
})();
