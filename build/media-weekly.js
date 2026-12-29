#!/usr/bin/env node
// Weekly media run (launchd: com.schmoll.media-weekly, Mondays 10:30).
//   1. LinkedIn: runs build/linkedin-sync.js --deploy
//   2. WeChat:   if Safari has a logged-in mp.weixin.qq.com tab, reads the published articles (read only)
//                into site/assets/data/wechat.json and pushes that file
//   3. asks www.schmoll-asia.com to refresh its feed and checks that the newest post is on /news/
'use strict';
const fs = require('fs');
const path = require('path');
const { execFileSync, spawnSync } = require('child_process');
const ROOT = path.join(__dirname, '..');
const WX = 'site/assets/data/wechat.json';
const SITE = 'https://schmoll-asia.com';
const say = (...a) => console.log(...a);
const wait = (s) => new Promise((r) => setTimeout(r, s * 1000));
let bad = 0;

function linkedin() {
  const r = spawnSync(process.execPath, ['build/linkedin-sync.js', '--deploy'], { cwd: ROOT, encoding: 'utf8', timeout: 600000 });
  say((r.stdout + r.stderr).trim().split('\n').slice(-4).join('\n'));
  if (r.status !== 0) { bad++; say('LinkedIn step FAILED'); }
}

// Runs inside the WeChat admin tab: only GET requests to its list of published posts.
const IN_TAB = `(function(){
  var token=(location.search.match(/token=(\\d+)/)||[])[1]; if(!token) return "LOGIN";
  var x=new XMLHttpRequest();
  x.open("GET","/cgi-bin/appmsgpublish?sub=list&begin=0&count=10&token="+token+"&lang=zh_CN&f=json&ajax=1",false); x.send();
  return x.status===200 ? x.responseText : "HTTP "+x.status;
})()`;
const JXA = `function run(a){var s=Application("Safari");var ws=s.windows();for(var i=0;i<ws.length;i++){var ts=ws[i].tabs();for(var j=0;j<ts.length;j++){if((ts[j].url()||"").indexOf("https://mp.weixin.qq.com/cgi-bin/")===0)return s.doJavaScript(a[0],{in:ts[j]})}}return "NOTAB"}`;

// The list nests JSON in strings; walk through it and pick everything with a title and a public link.
function articles(node, out = []) {
  if (typeof node === 'string') {
    const t = node.replace(/&quot;/g, '"').trim();
    if (/^[[{]/.test(t)) { try { articles(JSON.parse(t), out); } catch { /* plain text */ } }
  } else if (Array.isArray(node)) node.forEach((n) => articles(n, out));
  else if (node && typeof node === 'object') {
    const url = String(node.link || node.content_url || '').replace(/&amp;/g, '&').replace(/^http:/, 'https:').replace(/#.*$/, '');
    if (node.title && !node.is_deleted && /^https:\/\/mp\.weixin\.qq\.com\/s[/?]/.test(url)) out.push({ url, title: String(node.title), cover: String(node.cover || node.pic_cdn_url_16_9 || '') });
    Object.values(node).forEach((v) => articles(v, out));
  }
  return out;
}

function wechat() {
  if (spawnSync('/usr/bin/pgrep', ['-x', 'Safari']).status !== 0) return say('WeChat: Safari is not open, skipped');
  const r = spawnSync('/usr/bin/osascript', ['-l', 'JavaScript', '-e', JXA, IN_TAB], { encoding: 'utf8', timeout: 60000 });
  const t = (r.stdout || '').trim();
  if (r.status !== 0) return say('WeChat: Safari could not be read, skipped:', (r.stderr || 'no answer').trim().slice(0, 200));
  if (t === 'NOTAB' || t === 'LOGIN') return say('WeChat: no logged-in mp.weixin.qq.com tab in Safari, skipped');
  let found = [];
  try { found = articles(JSON.parse(t)); } catch { return say('WeChat: unexpected answer, skipped:', t.slice(0, 120)); }
  const file = path.join(ROOT, WX);
  const old = JSON.parse(fs.readFileSync(file, 'utf8')).articles;
  const seen = new Set(old.map((a) => a.url));
  const fresh = found.filter((a) => !seen.has(a.url) && seen.add(a.url));
  say(`WeChat: ${found.length} published articles read, ${fresh.length} new`);
  if (!fresh.length) return;
  fs.writeFileSync(file, JSON.stringify({ articles: [...fresh, ...old] }, null, 1) + '\n');
  const git = (...a) => execFileSync('git', a, { cwd: ROOT, stdio: 'inherit' });
  git('add', WX);
  git('commit', '-m', 'Add new WeChat articles', '--', WX);
  git('push', 'origin', 'main');
}

async function website() {
  await wait(process.env.FEED_WAIT ? +process.env.FEED_WAIT : 330); // GitHub caches raw files for five minutes
  let r = await fetch(SITE + '/wp-json/sap/v1/feed-refresh', { method: 'POST' });
  if (r.status === 429) { await wait(310); r = await fetch(SITE + '/wp-json/sap/v1/feed-refresh', { method: 'POST' }); }
  say('website:', r.status, (await r.text()).slice(0, 400));
  const posts = JSON.parse(fs.readFileSync(path.join(ROOT, 'site/assets/data/linkedin.json'), 'utf8')).posts;
  const newest = posts.find((p) => !p.hidden && p.approved !== false);
  const page = await (await fetch(SITE + '/news/?nc=' + Date.now())).text();
  if (page.includes(newest.id)) say('check: newest LinkedIn post is on the Media page');
  else { bad++; say('check FAILED: newest LinkedIn post ' + newest.id + ' is not on the Media page'); }
}

(async () => {
  say('--- media-weekly', new Date().toISOString());
  linkedin();
  try { wechat(); } catch (e) { bad++; say('WeChat step FAILED:', e.message); }
  await website();
  say(bad ? 'finished with ' + bad + ' problem(s)' : 'finished');
  process.exit(bad ? 1 : 0);
})().catch((e) => { console.error('media-weekly FAILED:', e.message); process.exit(1); });
