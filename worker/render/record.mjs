// Nahrání videoprezentace do WebM: node record.mjs <složka rozbaleného balíčku> <výstup.webm> [--headed] [--max-minutes=120]
// Spustí místní server nad offline balíčkem, otevře Kino v Chromu (?render=1), zachytí kartu i se zvukem
// (getDisplayMedia + MediaRecorder) a průběžně ukládá na disk. Převod do MP4 dělá worker přes ffmpeg.
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright-core';

const [dir, out] = process.argv.slice(2).filter(a => !a.startsWith('--'));
const flag = (n, d) => { const a = process.argv.find(x => x.startsWith(`--${n}=`)); return a ? a.split('=')[1] : d; };
const headed = process.argv.includes('--headed');
const maxMinutes = Number(flag('max-minutes', 120));
const chrome = flag('chrome', process.env.CHROME_PATH || '');
const codec = flag('codec', 'h264'); // h264 (výchozí, na Macu hardwarově) | vp8 | vp9
if (!dir || !out) { console.error('Použití: node record.mjs <složka> <výstup.webm>'); process.exit(2); }

const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.woff2': 'font/woff2',
  '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.png': 'image/png', '.webp': 'image/webp', '.mp4': 'video/mp4', '.mov': 'video/quicktime', '.m4v': 'video/mp4',
  '.webm': 'video/webm', '.m4a': 'audio/mp4', '.mp3': 'audio/mpeg', '.ogg': 'audio/ogg', '.wav': 'audio/wav', '.aac': 'audio/aac' };
const root = path.resolve(dir);
const sink = fs.openSync(out, 'w');
let received = 0;

// místní server: soubory balíčku (s Range kvůli videím) + POST /__chunk pro záznam
const server = http.createServer((req, res) => {
  const url = new URL(req.url, 'http://x');
  if (req.method === 'POST' && url.pathname === '/__chunk') {
    const parts = [];
    req.on('data', c => parts.push(c));
    req.on('end', () => { const b = Buffer.concat(parts); fs.writeSync(sink, b); received += b.length; res.end('ok'); });
    return;
  }
  const file = path.join(root, decodeURIComponent(url.pathname));
  if (!file.startsWith(root) || !fs.existsSync(file) || fs.statSync(file).isDirectory()) { res.statusCode = 404; return res.end(); }
  const size = fs.statSync(file).size, type = TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream';
  const m = /bytes=(\d*)-(\d*)/.exec(req.headers.range || '');
  if (m) {
    const start = m[1] ? +m[1] : size - +m[2], end = m[1] && m[2] ? +m[2] : size - 1;
    res.writeHead(206, { 'Content-Type': type, 'Content-Range': `bytes ${start}-${end}/${size}`, 'Accept-Ranges': 'bytes', 'Content-Length': end - start + 1 });
    return fs.createReadStream(file, { start, end }).pipe(res);
  }
  res.writeHead(200, { 'Content-Type': type, 'Content-Length': size, 'Accept-Ranges': 'bytes' });
  fs.createReadStream(file).pipe(res);
});
await new Promise(r => server.listen(0, '127.0.0.1', r));
const base = `http://127.0.0.1:${server.address().port}`;

const browser = await chromium.launch({
  headless: !headed,
  ...(chrome ? { executablePath: chrome } : { channel: 'chrome' }),
  args: ['--autoplay-policy=no-user-gesture-required', '--auto-accept-this-tab-capture', '--hide-scrollbars',
    // plynulost: žádné šetření snímků „na pozadí“, vykreslování na GPU (na Macu Metal)
    '--disable-background-timer-throttling', '--disable-renderer-backgrounding', '--disable-backgrounding-occluded-windows',
    '--ignore-gpu-blocklist', '--enable-gpu-rasterization', '--enable-zero-copy', ...(process.platform === 'darwin' ? ['--use-angle=metal'] : [])],
  ignoreDefaultArgs: ['--mute-audio'],
});
const fail = async (msg) => { console.error(msg); await browser.close().catch(() => {}); server.close(); fs.closeSync(sink); process.exit(1); };
const timer = setTimeout(() => fail(`Překročen limit ${maxMinutes} min`), maxMinutes * 60000);

try {
  const page = await browser.newPage({ viewport: { width: 1920, height: 1080 }, deviceScaleFactor: 1 });
  page.on('pageerror', e => console.error('Kino:', e.message));
  await page.goto(`${base}/index.html?render=1`, { waitUntil: 'load' });
  const info = await page.evaluate(() => window.GMRender.ready);
  if (info.error) await fail('Kino se nenačetlo: ' + info.error);
  if (!info.memories) await fail('Videoprezentace nemá žádné vzpomínky.');
  console.log(`Kino připravené: ${info.slides} slajdů, ${info.memories} vzpomínek`);

  // getDisplayMedia potřebuje gesto uživatele → skutečné kliknutí na pomocné tlačítko
  await page.evaluate(codec => {
    window.__codec = codec;
    const b = document.createElement('button'); b.id = '__rec'; b.style.cssText = 'position:fixed;inset:0;opacity:0;z-index:99999';
    b.onclick = async () => {
      b.remove();
      try {
        const stream = await navigator.mediaDevices.getDisplayMedia({ preferCurrentTab: true, audio: { suppressLocalAudioPlayback: false },
          video: { width: { ideal: 1920 }, height: { ideal: 1080 }, frameRate: { ideal: 30, max: 30 } } });
        // H.264 kóduje Mac hardwarově (VideoToolbox) – VP9 v reálném čase zatěžuje procesor a Chrome pak zahazuje snímky
        const order = { h264: ['video/webm;codecs=h264,opus', 'video/mp4;codecs=avc1.640028,mp4a.40.2'], vp8: ['video/webm;codecs=vp8,opus'], vp9: ['video/webm;codecs=vp9,opus'] };
        const mime = [...(order[window.__codec] || []), ...order.h264, ...order.vp8, ...order.vp9, 'video/webm'].find(t => MediaRecorder.isTypeSupported(t));
        const rec = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: 16e6, audioBitsPerSecond: 192e3 });
        // měření plynulosti: kolik snímků vykreslování přišlo pozdě (> 50 ms, tj. ztráta aspoň jednoho snímku při 30 fps)
        const jank = { frames: 0, late: 0, worst: 0, last: 0, on: true };
        const tick = t => { if (jank.last) { const d = t - jank.last; jank.frames++; if (d > 50) jank.late++; jank.worst = Math.max(jank.worst, d); } jank.last = t; if (jank.on) requestAnimationFrame(tick); };
        requestAnimationFrame(tick);
        let chain = Promise.resolve();
        rec.ondataavailable = e => { if (e.data.size) { const d = e.data; chain = chain.then(() => fetch('/__chunk', { method: 'POST', body: d })); } };
        window.__rec = { rec, stream, jank, mime, flushed: () => chain, tracks: stream.getTracks().map(t => t.kind) };
        rec.start(1000);
        window.__recStarted?.(null);
      } catch (e) { window.__recStarted?.(e.message); }
    };
    document.body.append(b);
    window.__recStartedP = new Promise(r => { window.__recStarted = r; });
  }, codec);
  await page.click('#__rec');
  const err = await page.evaluate(() => window.__recStartedP);
  if (err) await fail('Záznam karty se nespustil: ' + err);
  const { tracks, mime } = await page.evaluate(() => ({ tracks: window.__rec.tracks, mime: window.__rec.mime }));
  console.log(`Záznam běží, stopy: ${tracks.join(', ')} (${mime})`);
  if (!tracks.includes('audio')) console.error('Varování: záznam nemá zvukovou stopu');

  await page.waitForTimeout(800); // první snímky bez skoku
  await page.evaluate(() => window.GMRender.start());
  const t0 = Date.now();
  const progress = setInterval(() => console.log(`… ${Math.round((Date.now() - t0) / 1000)} s, ${(received / 1048576).toFixed(1)} MB`), 60000);
  await page.evaluate(() => window.GMRender.ended);
  clearInterval(progress);
  await page.evaluate(async () => {
    const { rec, stream } = window.__rec;
    await new Promise(r => { rec.onstop = r; rec.stop(); });
    stream.getTracks().forEach(t => t.stop());
    await window.__rec.flushed();
  });
  const j = await page.evaluate(() => { window.__rec.jank.on = false; return window.__rec.jank; });
  const fps = j.frames / ((Date.now() - t0) / 1000);
  const secs = (Date.now() - t0) / 1000;
  console.log(`Hotovo: ${Math.round(secs)} s, ${(received / 1048576).toFixed(1)} MB (průměrně ${(received * 8 / secs / 1e6).toFixed(1)} Mb/s)`);
  console.log(`Plynulost: ${fps.toFixed(0)} snímků/s vykreslování, opožděných ${j.late} z ${j.frames} (${(100 * j.late / Math.max(1, j.frames)).toFixed(1)} %), nejhorší ${Math.round(j.worst)} ms`);
} catch (e) {
  await fail('Chyba nahrávání: ' + e.message);
}
clearTimeout(timer);
await browser.close();
server.close();
fs.closeSync(sink);
