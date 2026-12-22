import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { performance } from 'node:perf_hooks';
import { setTimeout as wait } from 'node:timers/promises';
const products=Array.from({length:50},(_,i)=>({id:i+1,name:'Товар '+(i+1),price:1000+(i+1)*150}));
const buckets=[.005,.01,.025,.05,.1,.25,.5,1,2.5,5,10];
let requests={},hist=Object.fromEntries(buckets.map(x=>[x,0])),sum=0,count=0;
const spec={openapi:'3.0.3',info:{title:'Demo API',version:'1.0.0'},paths:{'/api/products':{get:{summary:'Каталог товаров',responses:{200:{description:'OK'}}}},'/api/products/{id}':{get:{summary:'Товар по ID',parameters:[{name:'id',in:'path',required:true,schema:{type:'integer'}}],responses:{200:{description:'OK'}}}},'/api/orders':{get:{summary:'Список заказов',responses:{200:{description:'OK'}}}},'/health':{get:{summary:'Состояние сервиса',responses:{200:{description:'OK'}}}}}};
const memoryLimit=(()=>{try{const n=Number(readFileSync('/sys/fs/cgroup/memory.max','utf8').trim());return Number.isFinite(n)&&n>0?n:null}catch{return null}})();
let prevCpu=process.cpuUsage(),prevTime=performance.now(),cpuPct=0;
setInterval(()=>{let t=performance.now(),delta=process.cpuUsage(prevCpu);cpuPct=Math.min(100,(delta.user+delta.system)/(Math.max(1,t-prevTime)*1000)*100);prevCpu=process.cpuUsage();prevTime=t},1000).unref();
createServer(async(req,res)=>{
 const url=new URL(req.url,'http://localhost'),p=url.pathname,start=performance.now();const send=(status,body)=>{res.writeHead(status,{'Content-Type':'application/json'});res.end(JSON.stringify(body));};
 if(p==='/health')return send(200,{status:'ok'});
 if(p==='/openapi.json')return send(200,spec);
 if(p==='/metrics'){res.writeHead(200,{'Content-Type':'text/plain; version=0.0.4'});let lines=['# TYPE http_requests_total counter',...Object.entries(requests).map(([s,n])=>'http_requests_total{status="'+s+'"} '+n),'# TYPE http_request_duration_seconds histogram',...buckets.map(b=>'http_request_duration_seconds_bucket{le="'+b+'"} '+hist[b]),'http_request_duration_seconds_bucket{le="+Inf"} '+count,'http_request_duration_seconds_sum '+sum,'http_request_duration_seconds_count '+count,'pulse_cpu_percent '+cpuPct.toFixed(3),...(memoryLimit?['pulse_ram_percent '+(process.memoryUsage().rss/memoryLimit*100).toFixed(3)]:[])];return res.end(lines.join('\n')+'\n');}
 res.on('finish',()=>{const elapsed=(performance.now()-start)/1000;requests[res.statusCode]=(requests[res.statusCode]||0)+1;for(const b of buckets)if(elapsed<=b)hist[b]++;count++;sum+=elapsed});
 await wait(20+Math.random()*45);
 if(req.method!=='GET'&&req.method!=='HEAD')return send(405,{error:'method not allowed'});
 if(p==='/api/products')return send(200,products);
 if(/^\/api\/products\/\d+$/.test(p)){const id=Number(p.split('/').at(-1));return products[id-1]?send(200,products[id-1]):send(404,{error:'not found'})}
 if(p==='/api/orders')return send(200,[{id:1,status:'new'},{id:2,status:'delivered'}]);
 return send(404,{error:'not found'});
}).listen(8080,'0.0.0.0');
