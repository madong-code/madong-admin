'use strict';

const http = require('http');

const port = Number(process.env.HTTP_RELAY_PORT || 50515);
const allowHosts = new Set(
  (process.env.HTTP_RELAY_ALLOW_HOSTS || [
    'graph.qq.com',
    'api.weixin.qq.com',
    'api.weibo.com',
    'open.douyin.com',
    'gitee.com',
    'github.com',
    'api.github.com',
  ].join(',')).split(',').map((host) => host.trim()).filter(Boolean),
);

function sendJson(res, status, data) {
  res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8' });
  res.end(JSON.stringify(data));
}

const server = http.createServer((req, res) => {
  if (req.method === 'GET' && req.url === '/health') {
    sendJson(res, 200, { ok: true });
    return;
  }
  if (req.method !== 'POST' || req.url !== '/relay') {
    sendJson(res, 404, { error: 'not found' });
    return;
  }

  let raw = '';
  req.setEncoding('utf8');
  req.on('data', (chunk) => {
    raw += chunk;
    if (raw.length > 1024 * 1024) {
      req.destroy();
    }
  });
  req.on('end', async () => {
    try {
      const payload = JSON.parse(raw || '{}');
      const url = new URL(String(payload.url || ''));
      if (url.protocol !== 'https:') {
        throw new Error('only https is allowed');
      }
      if (!allowHosts.has(url.hostname)) {
        throw new Error('host not allowed: ' + url.hostname);
      }

      const headers = { ...(payload.headers || {}) };
      delete headers.host;
      delete headers['content-length'];
      delete headers.connection;

      const init = {
        method: payload.method === 'POST' ? 'POST' : 'GET',
        headers,
        redirect: 'manual',
        signal: AbortSignal.timeout(15000),
      };
      if (init.method === 'POST') {
        init.body = typeof payload.body === 'string' ? payload.body : '';
      }

      const upstream = await fetch(url, init);
      const body = await upstream.text();
      sendJson(res, 200, { status: upstream.status, body });
    } catch (error) {
      const message = error instanceof Error ? error.message : 'relay failed';
      sendJson(res, 502, { error: message });
    }
  });
});

server.listen(port, '127.0.0.1', () => {
  console.log(`http-relay listening on http://127.0.0.1:${port}`);
});
