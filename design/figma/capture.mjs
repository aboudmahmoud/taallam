// Saves the running portal's pages (and each of their tabs) as layers for build.mjs:
// node design/figma/capture.mjs <out> "<institution or LOGIN>" "<role or empty>" "/,/levels" "01-إدارة" [width] [height]
import {spawn} from 'child_process';import fs from 'fs';import os from 'os';import path from 'path';
const [dest,at,role,paths,prefix,W='1440',H='900']=process.argv.slice(2);
const OUT=path.join(dest,'layers');fs.mkdirSync(OUT,{recursive:true});
const prof=fs.mkdtempSync(path.join(os.tmpdir(),'fg-'));
const b=spawn(process.env.CHROME??'C:/Program Files/Google/Chrome/Application/chrome.exe',['--headless=new','--remote-debugging-port=0','--user-data-dir='+prof,'--lang=ar','about:blank'],{stdio:['ignore','ignore','pipe']});
const u=await new Promise(r=>b.stderr.on('data',d=>{const m=/ws:\/\/\S+/.exec(String(d));if(m)r(m[0])}));
const t=await (await fetch(`http://${new URL(u).host}/json/new?about:blank`,{method:'PUT'})).json();
const s=new WebSocket(t.webSocketDebuggerUrl);await new Promise(r=>s.addEventListener('open',r));let id=0;const w=new Map();s.addEventListener('message',e=>{const m=JSON.parse(e.data);w.get(m.id)?.(m.result??m.error)});
const send=(m,p={})=>new Promise(r=>{w.set(++id,r);s.send(JSON.stringify({id,method:m,params:p}))});
const run=async e=>{const r=await send('Runtime.evaluate',{expression:e,awaitPromise:true,returnByValue:true});if(r.exceptionDetails)console.log('ERR',r.exceptionDetails.exception?.description?.slice(0,200));return r.result?.value};
const z=ms=>new Promise(r=>setTimeout(r,ms));
const settle=async()=>{let a='',n=0;for(let i=0;i<40;i++){await z(250);const x=await run(`document.body.innerText+document.querySelectorAll('*').length`);if(x===a&&!/جارٍ التحميل|Loading/.test(x)){if(++n===2)return}else n=0;a=x}};
await send('Emulation.setDeviceMetricsOverride',{width:+W,height:+H,deviceScaleFactor:1,mobile:+W<600});
await send('Emulation.setEmulatedMedia',{features:[{name:'prefers-color-scheme',value:'light'},{name:'prefers-reduced-motion',value:'reduce'}]});
await send('Page.navigate',{url:'http://localhost:5174/'});await z(600);await run(`sessionStorage.clear();localStorage.setItem('i18nextLng','ar');location.href='/'`);await settle();
const SNAP=fs.readFileSync(path.join(import.meta.dirname,"layers.js"),"utf8");
const save=async(name,label)=>{const x=await run(SNAP);if(!x){console.log('!! none',prefix,name);return}if(x.login&&at!=='LOGIN'){console.log('!! LOGIN SHOWN',prefix,name);return}const n=JSON.stringify(x).split('"k":"').length-1;fs.writeFileSync(`${OUT}/${prefix}-${name}.json`,JSON.stringify({group:prefix,label:x.title+(label?' / '+label:''),...x}));console.log(prefix,name,x.title,label??'',x.err?('!! '+x.err):'',n+' layers',x.H)};
if(at==='LOGIN'){await save('login')}else{
await run(`[...document.querySelectorAll('.choice-grid button')].find(x=>x.innerText.includes('${at}')).click()`);await z(300);
await run(role?`[...document.querySelectorAll('.people button')].find(x=>x.innerText.includes('${role}')).click()`:`document.querySelector('.enter').click()`);await settle();
for(let k=0;k<3&&await run("!!document.querySelector('.choice-grid')");k++){await z(3000);await run(role?`[...document.querySelectorAll('.people button')].find(x=>x.innerText.includes('${role}')).click()`:`document.querySelector('.enter').click()`);await settle()}
for(const p of paths.split(',')){await send('Page.navigate',{url:'http://localhost:5174'+p});await settle();const n=p.replace(/\W+/g,'_').replace(/^_/,'')||'home';
const got=await run('location.pathname');if(got!==p.split('?')[0]){console.log(prefix,p,'-> redirected',got);continue}
const tabs=await run(`[...(document.querySelector('main .tabs[role=tablist]')?.querySelectorAll('.tab')??[])].map(x=>x.innerText)`)??[];
if(p==='/students'&&!role){const h=await run(`document.querySelector('main tbody a')?.getAttribute('href')`);if(h){await save(n);await send('Page.navigate',{url:'http://localhost:5174'+h});await settle();const tt=await run(`[...(document.querySelector('main .tabs')?.querySelectorAll('.tab,a,button')??[])].map(x=>x.innerText)`)??[];await save('student-profile','ملف الطالب');console.log('profile tabs',tt.length);continue}}
if(tabs.length<2){await save(n);continue}
for(let i=0;i<tabs.length;i++){await run(`document.querySelector('main .tabs[role=tablist]').querySelectorAll('.tab')[${i}].click()`);await settle();await save(`${n}-${i}`,tabs[i])}}}
b.kill();setTimeout(()=>process.exit(),300);
