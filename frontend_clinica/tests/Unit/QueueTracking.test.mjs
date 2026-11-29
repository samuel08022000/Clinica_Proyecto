import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';
import { build } from 'vite';
const bundle = async (entry,name) => {
    const r=await build({configFile:false,logLevel:'silent',build:{write:false,minify:false,
        lib:{entry:fileURLToPath(new URL(entry,import.meta.url)),name,formats:['iife']}}});
    return r[0].output.find(x=>x.type==='chunk').code;
};
const source=await bundle('../../resources/js/queue-tracking.js','QueueTracking');
const coordinated=await bundle('../../resources/js/clinical-live.js','ClinicalLive');
const at='2026-11-27T10:00:00.000-04:00';
const item=(state='En Espera',wait=600,service=null)=>JSON.stringify({state,wait,service,position:state==='En Espera'?2:null,range:state==='En Espera'?[10,20]:null});
function setup({coordinator=false,codes=['C1'],onFetch}={}){
    let clock=0,hidden=false,focused=null,mode='ok';const timers=[],events={},windowEvents={},calls=[],dispatches=[];
    const add=(map,type,fn)=>(map[type]??=[]).push(fn);
    const el=()=>({hidden:false,textContent:'',dataset:{},children:[],setAttribute(k,v){this[k]=v;},append(...nodes){this.children.push(...nodes);},remove(){},contains(n){return n===this;}});
    const roots=codes.map(code=>{
        const root=el();root.dataset={queueEndpoint:'/paciente/seguimiento',queueKey:code,queueAppointment:code};
        root.content=el();root.fresh=el();root.note=el();root.login=el();root.counters=[];root.model=null;
        root.content.contains=()=>focused===root.content;
        root.content.replaceChildren=(...nodes)=>{
            root.model=nodes[0].model;root.content.children=nodes;root.counters=[];
            const value=root.model.wait??root.model.service;
            if(value!==null&&value!==undefined){const counter=el();counter.dataset.queueCounter=String(value);root.counters.push(counter);}
        };
        root.querySelector=s=>({'[data-queue-content]':root.content,'[data-queue-freshness]':root.fresh,'[data-queue-notice]':root.note,'[data-queue-login]':root.login,
            '[data-queue-observed-state]':root.model?{dataset:{queueObservedState:root.model.state}}:null})[s]??null;
        root.querySelectorAll=s=>s==='[data-queue-counter]'?root.counters:[];
        return root;
    });
    const badges=roots.map((root,i)=>Object.assign(el(),{dataset:{appointmentState:codes[i]}}));
    const sensitive=el(), body=el(), form={value:'Datos sin guardar',dataset:{clinicalDirty:'true'}}, camera={active:true}, qr={value:'QR conservado'}, flash={text:'No borrar'};
    const doc={body,get hidden(){return hidden;},get activeElement(){return focused;},
        querySelector(s){return s==='[data-queue-page]'?{}:null;},
        querySelectorAll(s){if(s==='[data-queue-stream]')return roots;if(s==='[data-appointment-state]')return badges;
            if(s==='[data-clinical-live-content], [data-queue-sensitive]')return[sensitive];return[];},
        createElement:el,addEventListener(t,fn){add(events,t,fn);},
        dispatchEvent(e){dispatches.push(e.type);for(const fn of events[e.type]??[])fn(e);}
    };
    const payload=(models={})=>({data:{},fragments:Object.fromEntries(codes.map(c=>[c,models[c]??item()])),
        meta:{captured_at:at,server_time:at,session_expires_at:'2026-11-27T12:00:00-04:00',stale_after_seconds:20}});
    let data=payload();
    const context={document:doc,performance:{now:()=>clock},URL,AbortController,Event:class{constructor(type){this.type=type;}},
        window:{location:{href:'https://clinic.test/paciente/citas'},setInterval(fn,ms){timers.push({fn,ms});},setTimeout(){return 1;},clearTimeout(){},
            addEventListener(t,fn){add(windowEvents,t,fn);}},
        DOMParser:class{parseFromString(html){return{body:{childNodes:[{model:JSON.parse(html)}]},querySelectorAll:()=>[]};}},
        fetch:async(url,options)=>{calls.push({url,options});if(onFetch)return onFetch(url,options,data);if(mode==='offline')throw new TypeError('offline');
            if(mode==='expired')return{ok:false,status:401};if(mode==='bad')return{ok:false,status:503};
            return{ok:true,status:200,json:async()=>data};},
    };
    // setTimeout is a deadline stub; it must not fire synchronously.
    context.window.setTimeout=()=>1;
    vm.createContext(context);
    vm.runInContext(coordinator?coordinated:source,context);
    const refresh=coordinator?()=>timers.find(t=>t.ms===8000).fn():context.QueueTracking.setupQueueTracking();
    return{context,roots,badges,timers,calls,events,windowEvents,sensitive,form,camera,qr,flash,dispatches,
        refresh,tick:()=>timers.find(t=>t.ms===1000).fn(),setTime:(v)=>{clock=v;},setHidden:(v)=>{hidden=v;},
        focus:(node)=>{focused=node;},setMode:v=>{mode=v;},setPayload:(v)=>{data=v;},payload,
        emit:async(t)=>{for(const fn of events[t]??[])fn({type:t});await Promise.resolve();},
        windowEmit:async(t)=>{for(const fn of windowEvents[t]??[])await fn({type:t});},
        reevaluate:()=>vm.runInContext(coordinated,context)};
}
test('el contador usa la captura del servidor y un reloj monotónico',async()=>{
    const s=setup();await s.refresh();assert.equal(s.roots[0].counters[0].textContent,'10 min 00 s');
    s.setTime(5000);s.tick();assert.equal(s.roots[0].counters[0].textContent,'10 min 05 s');
    assert.equal(s.calls.length,1);assert.equal(s.calls[0].options.cache,'no-store');
    assert.deepEqual(s.timers.map(t=>t.ms),[1000]);
});
test('inicio y cierre retiran espera y posición, conservando datos reales del nuevo fragmento',async()=>{
    const s=setup();await s.refresh();
    s.setPayload(s.payload({C1:item('En Atención',null,120)}));await s.refresh();
    assert.equal(s.roots[0].model.position,null);assert.equal(s.badges[0].textContent,'En Atención');
    assert.equal(s.roots[0].counters[0].textContent,'2 min 00 s');
    s.setPayload(s.payload({C1:item('Atendida',null,null)}));await s.refresh();
    assert.equal(s.roots[0].counters.length,0);assert.equal(s.badges[0].textContent,'Atendida');
});
test('rangos e insuficiencia se actualizan sin inventar cifras',async()=>{
    const s=setup();await s.refresh();assert.deepEqual(s.roots[0].model.range,[10,20]);
    const x=JSON.parse(item());x.range=null;s.setPayload(s.payload({C1:JSON.stringify(x)}));await s.refresh();
    assert.equal(s.roots[0].model.range,null);assert.equal(s.roots[0].model.wait,600);
});
test('desconexión conserva y congela la captura y la recuperación la reemplaza',async()=>{
    const s=setup();await s.refresh();s.setMode('offline');await s.refresh();s.setTime(10000);s.tick();
    assert.equal(s.roots[0].counters[0].textContent,'10 min 00 s');assert.equal(s.roots[0].dataset.queueStale,'true');
    s.setMode('ok');s.setPayload(s.payload({C1:item('En Espera',640)}));await s.refresh();
    assert.equal(s.roots[0].dataset.queueStale,'false');assert.equal(s.roots[0].counters[0].textContent,'10 min 40 s');
});
test('una captura antigua se identifica y no continúa un contador como si fuera actual',async()=>{
    const s=setup();const p=s.payload();p.meta.server_time='2026-11-27T10:01:00-04:00';s.setPayload(p);await s.refresh();
    assert.equal(s.roots[0].dataset.queueStale,'true');assert.match(s.roots[0].fresh.textContent,/desactualizada/);
});
test('sesión expirada oculta datos sensibles y detiene la fuente',async()=>{
    const s=setup();await s.refresh();s.setMode('expired');await s.refresh();const n=s.calls.length;await s.refresh();
    assert.equal(s.calls.length,n);assert.equal(s.roots[0].content.hidden,true);assert.equal(s.sensitive.hidden,true);
    assert.equal(s.roots[0].login.hidden,false);assert.ok(s.dispatches.includes('clinical-session-expired'));
});
test('la expiración conocida del servidor también retira información sin esperar otro sondeo',async()=>{
    const s=setup();const p=s.payload();p.meta.session_expires_at='2026-11-27T10:00:03-04:00';s.setPayload(p);await s.refresh();
    s.setTime(4000);s.tick();assert.equal(s.context.window.__clinicalSessionExpired,true);
});
test('pestaña oculta pausa contador y consultas y después admite una captura nueva',async()=>{
    const s=setup();await s.refresh();s.setHidden(true);s.setTime(3000);await s.refresh();s.tick();
    assert.equal(s.calls.length,1);assert.equal(s.roots[0].counters[0].textContent,'10 min 00 s');
    s.setHidden(false);await s.refresh();assert.equal(s.calls.length,2);
});
test('múltiples citas propias se agrupan en una solicitud',async()=>{
    const s=setup({codes:['C1','C2']});await s.refresh();assert.equal(s.calls.length,1);
    assert.deepEqual(new URL(s.calls[0].url).searchParams.getAll('citas[]'),['C1','C2']);
    assert.equal(s.roots[1].model.state,'En Espera');
});
test('el foco difiere el reemplazo y los formularios, cámara, QR y flash sobreviven',async()=>{
    const s=setup();await s.refresh();s.focus(s.roots[0].content);s.setPayload(s.payload({C1:item('En Atención',null,5)}));await s.refresh();
    assert.equal(s.roots[0].model.state,'En Espera');s.focus(null);await s.emit('focusout');
    assert.equal(s.roots[0].model.state,'En Atención');assert.equal(s.form.value,'Datos sin guardar');
    assert.equal(s.camera.active,true);assert.equal(s.qr.value,'QR conservado');assert.equal(s.flash.text,'No borrar');
});
test('coordinador y reloj se crean una sola vez y una solicitud lenta no se superpone',async()=>{
    let release;const s=setup({coordinator:true,onFetch:()=>new Promise(resolve=>{release=()=>resolve({ok:true,status:200,json:async()=>s.payload()});})});
    await Promise.resolve();assert.equal(s.calls.length,1);await s.refresh();assert.equal(s.calls.length,1);
    s.reevaluate();assert.equal(s.timers.filter(t=>t.ms===8000).length,1);assert.equal(s.timers.filter(t=>t.ms===1000).length,1);
    release();await new Promise(setImmediate);assert.equal(s.roots[0].model.state,'En Espera');
});
test('el coordinador deja de consultar tras expirar y refresca al recuperar visibilidad',async()=>{
    const s=setup({coordinator:true});await new Promise(setImmediate);const n=s.calls.length;
    s.setHidden(true);await s.refresh();assert.equal(s.calls.length,n);
    s.setHidden(false);await s.emit('visibilitychange');await new Promise(setImmediate);assert.equal(s.calls.length,n+1);
    s.setMode('expired');await s.refresh();const stopped=s.calls.length;await s.refresh();assert.equal(s.calls.length,stopped);
});
