// Run tests/fixture.html in headless Chrome via the DevTools protocol, in real time.
// Usage: node tests/run-fixture.mjs <chrome executable> <file:// URL of tests/fixture.html?autorun=1> <empty temp profile dir>
import { spawn } from 'node:child_process';

const [chrome, url, profile] = process.argv.slice(2);
const port = 9333;
const proc = spawn(chrome, [
  '--headless=new', '--disable-gpu', '--no-first-run', `--user-data-dir=${profile}`,
  `--remote-debugging-port=${port}`, 'about:blank',
], { stdio: 'ignore' });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let exitCode = 1;
const consoleLines = [];
try {
  let targets;
  for (let i = 0; i < 50; i++) {
    try { targets = await (await fetch(`http://127.0.0.1:${port}/json`)).json(); break; } catch { await sleep(200); }
  }
  const page = targets.find((t) => t.type === 'page');
  const ws = new WebSocket(page.webSocketDebuggerUrl);
  await new Promise((r) => ws.addEventListener('open', r, { once: true }));
  let id = 0;
  const pending = new Map();
  ws.addEventListener('message', (e) => {
    const msg = JSON.parse(e.data);
    if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); }
    if (msg.method === 'Runtime.exceptionThrown') console.log('PAGE EXCEPTION:', msg.params.exceptionDetails.exception?.description);
    if (msg.method === 'Runtime.consoleAPICalled') {
      const text = msg.params.args.map((a) => a.value !== undefined ? (typeof a.value === 'string' ? a.value : JSON.stringify(a.value)) : (a.preview ? JSON.stringify(Object.fromEntries(a.preview.properties.map((p) => [p.name, p.value]))) : a.description)).join(' ');
      consoleLines.push(`${msg.params.type}: ${text}`);
    }
  });
  const send = (method, params = {}) => new Promise((r) => { const n = ++id; pending.set(n, r); ws.send(JSON.stringify({ id: n, method, params })); });
  const evaluate = async (expr) => (await send('Runtime.evaluate', { expression: expr, returnByValue: true })).result?.result?.value;

  await send('Runtime.enable');
  await send('Page.enable');
  await send('Page.navigate', { url });
  for (let i = 0; i < 120; i++) {
    await sleep(500);
    const title = await evaluate('document.title');
    if (title && title.startsWith('DONE')) break;
  }
  console.log(await evaluate('document.getElementById("results").textContent'));
  const title = await evaluate('document.title');
  console.log(`\nCONSOLE (${consoleLines.length} lines, first 12):`);
  consoleLines.slice(0, 12).forEach((l) => console.log('  ' + l));
  const leaked = consoleLines.filter((l) => /segreteria|parola\d|First page|not bold/.test(l));
  console.log(leaked.length ? `LEAK: reply text found in console:\n${leaked.join('\n')}` : 'No reply text in console logs.');
  console.log('TITLE:', title);
  exitCode = title === 'DONE PASS' ? 0 : 1;
  ws.close();
} finally {
  proc.kill();
  process.exit(exitCode);
}
