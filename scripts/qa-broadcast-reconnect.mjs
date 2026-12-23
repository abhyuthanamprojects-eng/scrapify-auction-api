import { spawn, execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { createHmac } from 'node:crypto';
import { setTimeout as delay } from 'node:timers/promises';

const run = promisify(execFile);
const php = process.argv[2];
if (!php || process.env.DB_HOST !== '127.0.0.1' || process.env.DB_PORT !== '33316'
  || process.env.DB_DATABASE !== 'scrapify_qa' || process.env.REVERB_HOST !== '127.0.0.1'
  || process.env.REVERB_PORT !== '38081' || process.env.BROADCAST_CONNECTION !== 'reverb') {
  throw new Error('Isolated QA settings required');
}
const server = spawn(php, ['artisan', 'reverb:start', '--host=127.0.0.1', '--port=38081'],
  { windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
let serverLog = '';
server.stderr.on('data', d => { serverLog += d; });
server.stdout.on('data', d => { serverLog += d; });
const execute = args => run(php, args, { windowsHide: true, timeout: 30000 });
async function connect(code) {
  return new Promise((resolve, reject) => {
    const ws = new WebSocket('ws://127.0.0.1:38081/app/qa-key?protocol=7&client=qa&version=1.0');
    const timer = setTimeout(() => { ws.close(); reject(new Error('Subscription timeout')); }, 5000);
    ws.onerror = () => { clearTimeout(timer); reject(new Error('Connection failed')); };
    ws.onmessage = ({ data }) => {
      const message = JSON.parse(data);
      if (message.event === 'pusher:connection_established') {
        const socket = JSON.parse(message.data).socket_id;
        const channel = 'private-auction.' + code;
        const signature = createHmac('sha256', process.env.REVERB_APP_SECRET)
          .update(socket + ':' + channel).digest('hex');
        ws.send(JSON.stringify({ event: 'pusher:subscribe',
          data: { channel, auth: 'qa-key:' + signature } }));
      } else if (message.event === 'pusher_internal:subscription_succeeded') {
        clearTimeout(timer);
        resolve(ws);
      } else if (message.event === 'pusher:error') {
        clearTimeout(timer); ws.close(); reject(new Error(data));
      }
    };
  });
}
async function receive(ws) {
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('Broadcast timeout')), 15000);
    ws.onmessage = ({ data }) => {
      const message = JSON.parse(data);
      if (message.event === 'auction.state') {
        clearTimeout(timer);
        resolve(JSON.parse(message.data));
      }
    };
  });
}
let ws;
try {
  let ready = false;
  for (let i = 0; i < 30; i++) {
    try { const r = await fetch('http://127.0.0.1:38081'); ready = true; break; }
    catch { await delay(500); }
  }
  if (!ready) throw new Error('Reverb failed to start: ' + serverLog.slice(-1500));
  // The first dispatch identifies the isolated fixture. Drain it before subscribing.
  const { stdout } = await execute(['scripts/qa-broadcast-event.php']);
  const code = stdout.trim();
  await execute(['artisan', 'queue:work', 'database', '--queue=qa-broadcast', '--once', '--no-interaction']);
  for (let round = 1; round <= 2; round++) {
    ws = await connect(code);
    const received = receive(ws);
    await execute(['scripts/qa-broadcast-event.php']);
    await execute(['artisan', 'queue:work', 'database', '--queue=qa-broadcast', '--once', '--no-interaction']);
    const payload = await received;
    if (payload.reason !== 'qa-reconnect' || payload.auction?.code !== code) throw new Error('Unexpected payload');
    console.log('Private broadcast received, connection ' + round);
    ws.close();
    await delay(250);
  }
} finally {
  ws?.close();
  server.kill();
}
