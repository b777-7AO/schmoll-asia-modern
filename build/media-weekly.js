#!/usr/bin/env node
// Weekly media run (launchd: com.schmoll.media-weekly, Mondays 10:30).
//   1. LinkedIn: runs build/linkedin-sync.js --deploy
//   2. WeChat:   if Safari has a logged-in mp.weixin.qq.com tab, reads the published articles (read only)
//                into site/assets/data/wechat.json and pushes that file
//   3. asks www.schmoll-asia.com to refresh its feed and checks that the newest post is on /news/
//
// Add one article by hand:  node build/media-weekly.js --add https://mp.weixin.qq.com/s/...
// (title and cover are read from the article; --dry shows them without saving)
'use strict';
const fs = require('fs');
const path = require('path');
const { execFileSync, spawnSync } = require('child_process');
const crypto = require('crypto');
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
    for (const t of [node.trim(), node.replace(/&quot;/g, '"').trim()]) { // inner lists are HTML-escaped
      if (!/^[[{]/.test(t)) continue;
      try { articles(JSON.parse(t), out); break; } catch { /* plain text */ }
    }
  } else if (Array.isArray(node)) node.forEach((n) => articles(n, out));
  else if (node && typeof node === 'object') {
    const url = String(node.link || node.content_url || '').replace(/&amp;/g, '&').replace(/^http:/, 'https:').replace(/#.*$/, '');
    if (node.title && !node.is_deleted && /^https:\/\/mp\.weixin\.qq\.com\/s[/?]/.test(url)) out.push({ url, title: String(node.title), cover: String(node.cover || node.pic_cdn_url_16_9 || '') });
    Object.values(node).forEach((v) => articles(v, out));
  }
  return out;
}

// Title and cover from the article page; the cover is stored next to the other site pictures.
async function complete(a, save) {
  const UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
  const r = await fetch(a.url, { headers: { 'User-Agent': UA } });
  const h = await r.text();
  const meta = (k) => ((h.match(new RegExp(`<meta property="${k}" content="([^"]*)"`)) || [])[1] || '').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
  const out = { url: a.url, title: meta('og:title') || a.title || '', account: ((h.match(/id="js_name"[^>]*>\s*([^<]+?)\s*</) || [])[1] || '') };
  const cover = (meta('og:image') || a.cover || '').replace(/^http:/, 'https:');
  if (!out.title) throw new Error('no title found for ' + a.url);
  if (/^https:\/\/[\w.-]+\.qpic\.cn\//.test(cover)) {
    const p = await fetch(cover, { headers: { 'User-Agent': UA } });
    const ext = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'image/gif': 'gif' }[(p.headers.get('content-type') || '').split(';')[0]];
    if (p.ok && ext) {
      out.image = 'assets/img/wechat/' + crypto.createHash('md5').update(a.url).digest('hex') + '.' + ext;
      if (save) { fs.mkdirSync(path.join(ROOT, 'site/assets/img/wechat'), { recursive: true }); fs.writeFileSync(path.join(ROOT, 'site', out.image), Buffer.from(await p.arrayBuffer())); }
    }
  }
  return out;
}

async function store(found) {
  const file = path.join(ROOT, WX);
  const old = JSON.parse(fs.readFileSync(file, 'utf8')).articles;
  const seen = new Set(old.map((a) => a.url));
  const fresh = [];
  for (const a of found.filter((a) => !seen.has(a.url) && seen.add(a.url)).slice(0, 12)) {
    try { fresh.push(await complete(a, true)); } catch (e) { bad++; say('WeChat:', e.message); }
  }
  say(`WeChat: ${found.length} published articles read, ${fresh.length} new`);
  if (!fresh.length) return;
  fs.writeFileSync(file, JSON.stringify({ articles: [...fresh, ...old] }, null, 1) + '\n');
  const files = [WX, ...fresh.filter((a) => a.image).map((a) => 'site/' + a.image)];
  const git = (...a) => execFileSync('git', a, { cwd: ROOT, stdio: 'inherit' });
  git('add', ...files);
  git('commit', '-m', 'Add new WeChat articles', '--', ...files);
  git('push', 'origin', 'main');
}

async function wechat() {
  if (spawnSync('/usr/bin/pgrep', ['-x', 'Safari']).status !== 0) return say('WeChat: Safari is not open, skipped');
  const r = spawnSync('/usr/bin/osascript', ['-l', 'JavaScript', '-e', JXA, IN_TAB], { encoding: 'utf8', timeout: 60000 });
  const t = (r.stdout || '').trim();
  if (r.status !== 0) return say('WeChat: Safari could not be read, skipped:', (r.stderr || 'no answer').trim().slice(0, 200));
  if (t === 'NOTAB' || t === 'LOGIN') return say('WeChat: no logged-in mp.weixin.qq.com tab in Safari, skipped');
  let found = [];
  try { found = articles(JSON.parse(t)); } catch { return say('WeChat: unexpected answer, skipped:', t.slice(0, 120)); }
  await store(found);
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
  const add = process.argv.indexOf('--add');
  if (add > 0) {
    const url = String(process.argv[add + 1] || '').replace(/^http:/, 'https:').replace(/#.*$/, '');
    if (!/^https:\/\/mp\.weixin\.qq\.com\/s[/?]/.test(url)) throw new Error('not a WeChat article link');
    if (process.argv.includes('--dry')) return say(await complete({ url }, false));
    await store([{ url }]);
    await website();
    process.exit(bad ? 1 : 0);
  }
  linkedin();
  try { await wechat(); } catch (e) { bad++; say('WeChat step FAILED:', e.message); }
  await website();
  say(bad ? 'finished with ' + bad + ' problem(s)' : 'finished');
  process.exit(bad ? 1 : 0);
})().catch((e) => { console.error('media-weekly FAILED:', e.message); process.exit(1); });
