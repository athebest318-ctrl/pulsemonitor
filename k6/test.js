import http from 'k6/http';
import { sleep } from 'k6';
const vu = Math.min(500, Math.max(1, Number(__ENV.VUS || 10)));
const d = Math.max(5, Math.min(300, Number(__ENV.DURATION_SECONDS || 30)));
const profile = __ENV.PROFILE || 'constant';
const sec = n => Math.max(1, Math.floor(n)) + 's';
const stage1 = Math.max(1, Math.floor(d / 4));
const stage2 = Math.max(1, Math.floor(d / 2));
export const options = {
  discardResponseBodies: true,
  maxRedirects: 0,
  summaryTrendStats: ['avg','min','med','max','p(90)','p(95)','p(99)'],
  scenarios: profile === 'ramp' ? {load:{executor:'ramping-vus',startVUs:1,stages:[{duration:sec(d),target:vu}],gracefulRampDown:'0s',gracefulStop:'0s'}} :
    profile === 'spike' ? {load:{executor:'ramping-vus',startVUs:1,stages:[{duration:sec(stage1),target:vu},{duration:sec(stage2),target:vu},{duration:sec(d-stage1-stage2),target:1}],gracefulRampDown:'0s',gracefulStop:'0s'}} :
    {load:{executor:'constant-vus',vus:vu,duration:sec(d),gracefulStop:'0s'}}
};
export default function() {
  const method = __ENV.HTTP_METHOD || 'GET';
  http.request(method,__ENV.TARGET_URL,__ENV.HTTP_BODY || null,{timeout:'5s',redirects:0,headers:{'Content-Type':'application/json'}});
  sleep(0.15);
}
