#!/usr/bin/env node
// נעילת דף קונספט בסיסמה: התוכן מוצפן (AES-GCM + PBKDF2) ונפתח רק בדפדפן אחרי הזנת סיסמה.
// שימוש:
//   node tools_lock.js lock   <path/index.html> <password> "<שם הלקוח>"
//   node tools_lock.js unlock <path/index.html> <password>      (מחזיר את המקור לעריכה)
const fs = require('fs');
const crypto = require('crypto');
const ITER = 250000;

const [, , cmd, file, pass, label] = process.argv;
if (!cmd || !file || !pass) { console.error('usage: lock|unlock file password [label]'); process.exit(1); }
const html = fs.readFileSync(file, 'utf8');

if (cmd === 'unlock') {
  const m = html.match(/<script id="mula-lock-data" type="application\/json">([\s\S]*?)<\/script>/);
  if (!m) { console.error('not locked'); process.exit(1); }
  const d = JSON.parse(m[1]);
  const key = crypto.pbkdf2Sync(pass, Buffer.from(d.s, 'base64'), d.i, 32, 'sha256');
  const buf = Buffer.from(d.c, 'base64');
  const dec = crypto.createDecipheriv('aes-256-gcm', key, Buffer.from(d.v, 'base64'));
  dec.setAuthTag(buf.subarray(buf.length - 16));
  fs.writeFileSync(file, Buffer.concat([dec.update(buf.subarray(0, buf.length - 16)), dec.final()]));
  console.log('unlocked', file); process.exit(0);
}

if (html.includes('mula-lock-data')) { console.error('already locked'); process.exit(1); }
const salt = crypto.randomBytes(16), iv = crypto.randomBytes(12);
const key = crypto.pbkdf2Sync(pass, salt, ITER, 32, 'sha256');
const enc = crypto.createCipheriv('aes-256-gcm', key, iv);
const ct = Buffer.concat([enc.update(html, 'utf8'), enc.final(), enc.getAuthTag()]);
const data = JSON.stringify({ s: salt.toString('base64'), v: iv.toString('base64'), i: ITER, c: ct.toString('base64') });
const name = label || 'הקונספט';
const wa = 'https://wa.me/972508249824?text=' + encodeURIComponent(`היי משה, אשמח לראות את הקונספט של ${name}`);

const page = `<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
<!--mula-clean-url--><script>(function(){var p=location.pathname;if(/\\.html$/i.test(p)&&!/\\/404\\.html$/i.test(p)){location.replace(p.replace(/\\/index\\.html$/i,"/").replace(/\\.html$/i,"")+location.search+location.hash);}})();</script>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<title>קונספט נעול | MULA DIGITAL</title>
<link rel="icon" href="/assets/favicon.png">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Heebo:wght@400;500;700;900&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
html,body{height:100%}
body{font-family:Heebo,system-ui,sans-serif;background:#0B0B0F;color:#fff;display:grid;place-items:center;padding:24px;overflow:hidden;direction:rtl}
body:before{content:"";position:fixed;inset:-30%;background:radial-gradient(40% 40% at 70% 30%,rgba(232,0,61,.28),transparent 70%),radial-gradient(45% 45% at 25% 75%,rgba(123,47,190,.32),transparent 70%);filter:blur(40px);animation:drift 14s ease-in-out infinite alternate;z-index:-1}
@keyframes drift{to{transform:translate3d(4%,-3%,0) scale(1.08)}}
@media (prefers-reduced-motion:reduce){body:before{animation:none}}
.card{width:100%;max-width:440px;text-align:right;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.1);border-radius:24px;padding:40px 32px;backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);box-shadow:0 30px 80px rgba(0,0,0,.45)}
.lock{width:58px;height:58px;border-radius:16px;display:grid;place-items:center;background:linear-gradient(120deg,#E8003D,#7B2FBE);margin-bottom:24px}
.lock svg{width:28px;height:28px}
.k{font-size:13px;font-weight:700;letter-spacing:.04em;color:rgba(255,255,255,.55);margin-bottom:10px}
h1{font-size:30px;line-height:1.2;font-weight:900;margin-bottom:12px}
p.sub{font-size:16px;line-height:1.6;color:rgba(255,255,255,.72);margin-bottom:28px}
.btns{display:grid;gap:10px;margin-bottom:28px}
.btn{display:flex;align-items:center;justify-content:center;gap:10px;height:52px;border-radius:14px;font:700 16px Heebo;text-decoration:none;transition:transform .2s,background .2s}
.btn svg{width:20px;height:20px;flex:none}
.wa{background:#fff;color:#0B0B0F}
.wa:hover{transform:translateY(-2px)}
.tel{border:1px solid rgba(255,255,255,.2);color:#fff}
.tel:hover{background:rgba(255,255,255,.07)}
.tel span{direction:ltr;unicode-bidi:isolate}
details{border-top:1px solid rgba(255,255,255,.1);padding-top:20px}
summary{cursor:pointer;font-size:14px;color:rgba(255,255,255,.6);list-style:none}
summary::-webkit-details-marker{display:none}
summary:hover{color:#fff}
form{display:flex;gap:8px;margin-top:14px}
input{flex:1;min-width:0;height:48px;border-radius:12px;border:1px solid rgba(255,255,255,.18);background:rgba(0,0,0,.3);color:#fff;padding:0 14px;font:500 16px Heebo;text-align:right}
input:focus{outline:2px solid #E8003D;outline-offset:1px}
button{height:48px;padding:0 20px;border:0;border-radius:12px;background:linear-gradient(120deg,#E8003D,#7B2FBE);color:#fff;font:700 15px Heebo;cursor:pointer}
button:disabled{opacity:.6}
.err{min-height:20px;font-size:14px;color:#ff6b8a;margin-top:8px}
.brand{margin-top:26px;font-size:13px;color:rgba(255,255,255,.45);text-align:center}
.brand a{color:rgba(255,255,255,.7);text-decoration:none}
@media (max-width:420px){.card{padding:32px 22px}h1{font-size:26px}}
</style>
</head>
<body>
<main class="card" aria-labelledby="t">
 <div class="lock" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg></div>
 <div class="k">קונספט פרטי של MULA DIGITAL</div>
 <h1 id="t">הקונספט הזה נעול</h1>
 <p class="sub">בניתי אותו במיוחד בשביל ${name}.<br>רוצים לראות? דברו איתי ואראה לכם אותו בעצמי.</p>
 <div class="btns">
  <a class="btn wa" href="${wa}" target="_blank" rel="noopener"><svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm5.3 14.1c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.3-.7-2.8-1.1-4.5-3.9-4.7-4.1-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.8 2c.1.2.1.4 0 .5l-.3.5-.4.4c-.1.2-.3.3-.1.6.2.3.8 1.3 1.7 2.1 1.1 1 2.1 1.3 2.4 1.5.3.1.5.1.6-.1l.9-1.1c.2-.3.4-.2.7-.1l1.9.9c.3.1.5.2.5.3.1.2.1.7-.1 1.2Z"/></svg>לדבר עם משה בוואטסאפ</a>
  <a class="btn tel" href="tel:0508249824"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>להתקשר <span>050-824-9824</span></a>
 </div>
 <details>
  <summary>קיבלתם ממני סיסמה?</summary>
  <form id="f" autocomplete="off">
   <input id="p" type="password" placeholder="הסיסמה" aria-label="סיסמה">
   <button id="b" type="submit">כניסה</button>
  </form>
  <div class="err" id="e" role="alert"></div>
 </details>
 <div class="brand">משה מולה · <a href="https://muladigital.co.il/">MULA DIGITAL</a></div>
</main>
<script id="mula-lock-data" type="application/json">${data}</script>
<script>
(function(){
 var D=JSON.parse(document.getElementById('mula-lock-data').textContent);
 var K='mula-lock:'+location.pathname;
 function b64(s){return Uint8Array.from(atob(s),function(c){return c.charCodeAt(0)})}
 async function open(pw,silent){
  try{
   var base=await crypto.subtle.importKey('raw',new TextEncoder().encode(pw),'PBKDF2',false,['deriveKey']);
   var key=await crypto.subtle.deriveKey({name:'PBKDF2',salt:b64(D.s),iterations:D.i,hash:'SHA-256'},base,{name:'AES-GCM',length:256},false,['decrypt']);
   var pt=await crypto.subtle.decrypt({name:'AES-GCM',iv:b64(D.v)},key,b64(D.c));
   try{localStorage.setItem(K,pw)}catch(x){}
   var h=new TextDecoder().decode(pt);
   document.open();document.write(h);document.close();
  }catch(x){
   try{localStorage.removeItem(K)}catch(y){}
   if(!silent){document.getElementById('e').textContent='הסיסמה לא נכונה. אפשר לבקש ממני בוואטסאפ.';document.getElementById('b').disabled=false}
  }
 }
 try{var saved=localStorage.getItem(K);if(saved)open(saved,true)}catch(x){}
 document.getElementById('f').addEventListener('submit',function(ev){
  ev.preventDefault();var pw=document.getElementById('p').value;if(!pw)return;
  document.getElementById('b').disabled=true;document.getElementById('e').textContent='';open(pw,false);
 });
})();
</script>
</body>
</html>
`;
fs.writeFileSync(file, page);
console.log('locked', file, (page.length / 1024).toFixed(0) + 'KB');
