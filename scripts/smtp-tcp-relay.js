'use strict';

const net = require('net');

const listenPort = Number(process.env.SMTP_RELAY_LISTEN_PORT || 10465);
const targetHost = process.env.SMTP_RELAY_TARGET_HOST || 'smtp.qq.com';
const targetPort = Number(process.env.SMTP_RELAY_TARGET_PORT || 465);

const server = net.createServer((local) => {
  const upstream = net.createConnection({ host: targetHost, port: targetPort });

  local.on('data', (chunk) => {
    if (!upstream.destroyed) upstream.write(chunk);
  });
  upstream.on('data', (chunk) => {
    if (!local.destroyed) local.write(chunk);
  });
  local.on('end', () => {
    if (!upstream.destroyed) upstream.end();
  });
  upstream.on('end', () => {
    if (!local.destroyed) local.end();
  });

  const closeBoth = () => {
    if (!local.destroyed) local.destroy();
    if (!upstream.destroyed) upstream.destroy();
  };
  local.on('error', closeBoth);
  upstream.on('error', closeBoth);
});

server.listen(listenPort, '127.0.0.1', () => {
  console.log(`smtp-tcp-relay listening on 127.0.0.1:${listenPort} -> ${targetHost}:${targetPort}`);
});
