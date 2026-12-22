import Redis from 'ioredis';
import { WebSocketServer, WebSocket } from 'ws';
const redis = new Redis(process.env.REDIS_URL || 'redis://redis:6379');
const wss = new WebSocketServer({ port:8081, path:'/ws' });
redis.subscribe('pulse_updates','pulse:pulse_updates').catch(console.error);
redis.on('message',(_,message)=>{for(const ws of wss.clients)if(ws.readyState===WebSocket.OPEN)ws.send(message)});
wss.on('connection',ws=>ws.send(JSON.stringify({type:'connected'})));
const heartbeat=setInterval(()=>{for(const ws of wss.clients)ws.ping()},30000);
wss.on('close',()=>clearInterval(heartbeat));
