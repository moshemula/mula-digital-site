/* במת תלת ממד ותנועה לפי גלילה בעמודי הקייסים */
(function(){
var root=document.querySelector('.cs');if(!root)return;
var red=matchMedia('(prefers-reduced-motion: reduce)').matches,D=document,base=D.currentScript?D.currentScript.src.replace(/case-stage\.js.*/,''):'/assets/';
var q=function(s,c){return Array.prototype.slice.call((c||root).querySelectorAll(s));},cl=function(x){return Math.min(1,Math.max(0,x));};
var stage=root.querySelector('.cs-stage'),steps=q('.cs-step'),laps=q('.cs-lap'),rings=q('.cs-ring'),pairs=q('.cs-pair,.cs-off'),quote=root.querySelector('.cs-q p');
if(quote){quote.innerHTML=quote.textContent.split(' ').map(function(w){return '<span>'+w+'</span>';}).join(' ');var qs=q('.cs-q p span');}
rings.forEach(function(r){r._d=0;if(!red){var u0=r.querySelector('ul'),o0=Array.prototype.slice.call(u0.children);while(u0.children.length<11)o0.forEach(function(x){var c=x.cloneNode(true);c.setAttribute('aria-hidden','true');c.querySelector('img').alt='';u0.appendChild(c);});}var l=r.querySelectorAll('li'),n=l.length,u=r.querySelector('ul');u.style.setProperty('--n',n);l.forEach(function(x,i){x.style.setProperty('--i',i);});
 r._z=function(){r.style.setProperty('--r',Math.round(l[0].offsetWidth/2/Math.tan(Math.PI/n)*1.08)+'px');};r._z();
 var d=null;r.addEventListener('pointerdown',function(e){d=e.clientX;});addEventListener('pointermove',function(e){if(d===null)return;r._d+=(e.clientX-d)*.22;d=e.clientX;ask();});['pointerup','pointercancel'].forEach(function(n){addEventListener(n,function(){d=null;});});});
function view(e,a,b){var r=e.getBoundingClientRect(),h=innerHeight;return cl((h*a-r.top)/(h*(a-b)));}
function fx(){if(red)return;
 laps.forEach(function(e){var k=view(e,.98,.3);k=1-Math.pow(1-k,2);e.style.setProperty('--lid',(-86*(1-k)).toFixed(2)+'deg');e.style.setProperty('--gl',(1-k).toFixed(3));e.style.setProperty('--ph',((1-view(e,.6,.1))*70).toFixed(1)+'px');});
 rings.forEach(function(e){var r=e.getBoundingClientRect(),k=(innerHeight-r.top)/(innerHeight+r.height);e.querySelector('ul').style.setProperty('--a',(-(k-.5)*150+e._d).toFixed(2)+'deg');});
 pairs.forEach(function(e){e.style.setProperty('--k',(1-view(e,.95,.35)).toFixed(3));});
 if(quote){var k=view(quote,.85,.3)*(qs.length+4);qs.forEach(function(s,i){s.style.setProperty('--v',cl((k-i)/4).toFixed(2));});}
}
var pend=0;function ask(){if(!pend){pend=1;requestAnimationFrame(function(){pend=0;fx();});}}
addEventListener('scroll',ask,{passive:true});addEventListener('resize',function(){rings.forEach(function(r){r._z();});ask();});fx();
/* שלבי הטקסט */
var target=0,cur=0,on=0;function prog(){var r=stage.getBoundingClientRect();return cl(-r.top/Math.max(1,r.height-innerHeight));}
var W=[[-1,-1,.2,.27],[.33,.4,.58,.65],[.71,.78,2,2]];
function text(p){steps.forEach(function(s,i){var w=W[i],a=i?cl((p-w[0])/(w[1]-w[0])):1,b=cl((p-w[2])/(w[3]-w[2])),o=a*(1-b);s.style.setProperty('--o',o.toFixed(3));s.style.setProperty('--y',((1-a)*36-b*36).toFixed(1)+'px');s.classList.toggle('on',o>.02);});stage.style.setProperty('--p',p.toFixed(3));}
var live=root.classList.contains('cs-live');if(live){cur=target=prog();text(cur);addEventListener('scroll',function(){target=prog();if(!on){cur=target;text(cur);}},{passive:true});}
/* מנגנון התלת ממד נטען אחרי שהטקסט כבר על המסך */
function start(){import(base+'case3d.js?v=1').then(function(m){
 q('[data-c3]').forEach(function(el){var studio=el.dataset.c3==='studio',k;
  try{k=m.mount(el,{scene:el.dataset.c3,plain:studio||!live?1:0});}catch(e){(studio?el.closest('.cs-stu'):el).style.display='none';return;}
  if(!studio)on=1;var vis=false,t0=performance.now(),run=0;
  if(studio&&k.st){var S=k.st,set=function(){S.open=+D.getElementById('csO').value/100;S.w=+D.getElementById('csW').value/100;S.h=+D.getElementById('csH').value/100;D.getElementById('csOo').textContent=Math.round(S.open*100)+'%';D.getElementById('csWo').textContent=Math.round(S.w*100)+' ס"מ';var h=6+S.h*13,hh=Math.floor(h);D.getElementById('csHo').textContent=(hh<10?'0':'')+hh+':'+(h%1>=.5?'30':'00');if(red)k.draw(1,0);};
   ['csO','csW','csH'].forEach(function(i){D.getElementById(i).addEventListener('input',set);});q('.cs-sw button').forEach(function(b){b.addEventListener('click',function(){q('.cs-sw button').forEach(function(x){x.setAttribute('aria-pressed',x===b);});S.col=b.dataset.c;if(red)k.draw(1,0);});});set();}
  function frame(t){run=0;if(!vis)return;if(!studio&&live){cur+=(target-cur)*.14;if(Math.abs(target-cur)<.0004)cur=target;text(cur);}k.draw(studio||!live?1:cur,red?0:(t-t0)/1000);el.classList.add('on');if(!red)go();}
  function go(){if(!run)run=requestAnimationFrame(frame);}
  new IntersectionObserver(function(e){vis=e[0].isIntersecting;if(vis)go();},{rootMargin:'80px'}).observe(el);
  if(red)addEventListener('resize',go);
 });
}).catch(function(){q('.cs-stu').forEach(function(e){e.style.display='none';});});}
if(D.readyState==='complete')start();else addEventListener('load',start);
})();
