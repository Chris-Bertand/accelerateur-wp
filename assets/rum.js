(function(){var c=window.awpRum;if(!c||Math.random()*100>=c.s||!window.PerformanceObserver||!navigator.sendBeacon||document.visibilityState==='hidden')return;var m={},cls=0,win=0,first=0,last=0,ev={},sent=false;
function on(t,f,o){try{new PerformanceObserver(function(l){l.getEntries().forEach(f)}).observe(Object.assign({type:t,buffered:true},o||{}))}catch(e){}}
on('largest-contentful-paint',function(e){m.LCP=Math.round(e.startTime)});
on('layout-shift',function(e){if(e.hadRecentInput)return;if(win&&e.startTime-last<1000&&e.startTime-first<5000){win+=e.value}else{win=e.value;first=e.startTime}last=e.startTime;if(win>cls)cls=win});
on('event',function(e){if(e.interactionId)ev[e.interactionId]=Math.max(ev[e.interactionId]||0,e.duration)},{durationThreshold:40});
on('first-input',function(e){if(e.interactionId)ev[e.interactionId]=Math.max(ev[e.interactionId]||0,e.duration)});
function send(){if(sent)return;sent=true;var n=performance.getEntriesByType('navigation')[0],v=Object.keys(ev).map(function(k){return ev[k]}).sort(function(a,b){return b-a});if(n&&n.responseStart>0)m.TTFB=Math.round(n.responseStart);if(m.LCP)m.CLS=Math.round(cls*1000)/1000;if(v.length)m.INP=Math.round(v[Math.min(v.length-1,Math.floor(v.length/50))]);if(Object.keys(m).length)navigator.sendBeacon(c.u,JSON.stringify({p:location.pathname,d:matchMedia('(max-width:767px)').matches?1:0,m:m}))}
document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')send()});addEventListener('pagehide',send)})();
