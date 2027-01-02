import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, rm, readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

async function fixture(t,{elicitation=true,env={}}={}){
 const child=spawn(process.execPath,[fileURLToPath(new URL('../fixtures/adapter-fixture.mjs',import.meta.url))],{stdio:['pipe','pipe','inherit'],env:{...process.env,...env}});
 const kill=()=>child.kill();t.after(kill);
 let id=0;const pending=new Map(),prompts=[],waiters=[];
 createInterface({input:child.stdout}).on('line',line=>{const msg=JSON.parse(line);if(msg.method==='elicitation/create'){const w=waiters.shift();if(w)w(msg);else prompts.push(msg);return}pending.get(msg.id)?.(msg);pending.delete(msg.id)});
 const send=m=>child.stdin.write(JSON.stringify({jsonrpc:'2.0',...m})+'\n');
 const rpc=(method,params={})=>new Promise(resolve=>{pending.set(++id,resolve);send({id,method,params})});
 const init=await rpc('initialize',{protocolVersion:'2025-11-25',capabilities:elicitation?{elicitation:{form:{}}}:{},clientInfo:{name:'test',version:'1'}});
 assert.equal(init.result.serverInfo.version,'0.5.2');send({method:'notifications/initialized'});
 return {kill,list:async()=> (await rpc('tools/list')).result.tools,call:async(name,args={})=>(await rpc('tools/call',{name,arguments:args})).result,
  prompt:()=>prompts.length?Promise.resolve(prompts.shift()):new Promise(r=>waiters.push(r)),
  answer:(p,value,abandon=false)=>send({id:p.id,result:value==='cancel'?{action:'cancel'}:{action:'accept',content:{resolved:value,abandon}}})};
}
test('discover and forward arbitrary tools; invalid arguments remain correctable',{timeout:8000},async t=>{
 const f=await fixture(t);assert.deepEqual((await f.list()).map(t=>t.name).sort(),['uai-call','uai-connect']);
 assert.equal((await f.call('uai-connect')).structuredContent.connected,true);
 assert.equal((await f.list()).find(t=>t.name==='fixture-tool').description,'Description entirely from wiki fixture.');
 assert.deepEqual((await f.call('fixture-tool',{word:'abc'})).structuredContent,{echo:'abc'});
 assert.ok((await f.call('uai-call',{tool:'fixture-tool',arguments:{wrong:'abc'}})).isError);
 assert.deepEqual((await f.call('uai-call',{tool:'fixture-tool',arguments:{word:'def'}})).structuredContent,{echo:'def'});
});
test('native error triggers real user prompt, blocks every new call, rejects cancellation, and never replays',{timeout:8000},async t=>{
 const f=await fixture(t);await f.call('uai-connect');
 let finished=false;const original=f.call('fixture-tool',{word:'native-error'}).then(r=>{finished=true;return r});
 const p=await f.prompt();assert.match(p.params.message,/badcategory/);assert.doesNotMatch(p.params.message,/SECRET/);assert.equal(finished,false);
 const parallel=f.call('fixture-tool',{word:'x'});const p2=await f.prompt();f.answer(p2,'cancel');assert.equal((await parallel).structuredContent.status,'stopped');
 f.answer(p,'cancel');assert.equal((await original).structuredContent.acknowledged,false);
 const retry=f.call('uai-connect');const p3=await f.prompt();f.answer(p3,true);
 assert.equal((await retry).structuredContent.acknowledged,true);
 assert.ok((await f.call('fixture-tool',{word:'x'})).isError);
 assert.equal((await f.call('uai-connect')).structuredContent.workAllowed,true);
 assert.equal((await f.call('fixture-tool',{word:'count'})).structuredContent.count,2);
});
test('persistent missing tool stop survives restart; only user acknowledgement and verified catalog recovery or explicit abandonment',{timeout:12000},async t=>{
 const dir=await mkdtemp(join(tmpdir(),'uai-stop-test-'));t.after(()=>rm(dir,{recursive:true,force:true}));
 const env={UAI_FIXTURE_STOP:join(dir,'stop.json')};
 const a=await fixture(t,{env});await a.call('uai-connect');
 const interrupted=a.call('uai-call',{tool:'missing-tool'});const p=await a.prompt();assert.match(p.params.message,/missing-tool/);
 assert.equal(JSON.parse(await readFile(env.UAI_FIXTURE_STOP,'utf8')).acknowledged,false);
 a.kill();void interrupted;
 const b=await fixture(t,{env});const connect=b.call('uai-connect');const p2=await b.prompt();b.answer(p2,true);assert.equal((await connect).structuredContent.acknowledged,true);
 const stillMissing=b.call('uai-connect');const p3=await b.prompt();assert.match(p3.params.message,/missing-tool/);b.answer(p3,false,true);assert.equal((await stillMissing).structuredContent.abandoned,true);
 assert.equal((await b.call('uai-connect')).structuredContent.workAllowed,true);
 assert.deepEqual((await b.call('fixture-tool',{word:'abc'})).structuredContent,{echo:'abc'});
});
test('no client dialog support: structured stop; cannot silently reconnect',{timeout:8000},async t=>{
 const f=await fixture(t,{elicitation:false});const first=await f.call('uai-call');
 assert.equal(first.structuredContent.reason,'connection-required');assert.equal(first.structuredContent.workAllowed,false);
 assert.equal((await f.call('uai-connect')).structuredContent.status,'stopped');
});
test('pending is a normal wait, same link, no error dialog; lost connection still stops',{timeout:8000},async t=>{
 const f=await fixture(t,{env:{UAI_FIXTURE_PENDING:'1'}});
 const first=await f.call('uai-connect');assert.equal(first.structuredContent.status,'pending');assert.equal(first.structuredContent.workAllowed,false);assert.equal(first.isError,undefined);
 const blocked=await f.call('uai-call');assert.equal(blocked.structuredContent.status,'pending');assert.equal(blocked.structuredContent.workAllowed,false);
 const second=await f.call('uai-connect',{fresh:true});assert.equal(second.structuredContent.status,'pending');assert.equal(second.structuredContent.approvalUrl,first.structuredContent.approvalUrl);assert.equal(second.structuredContent.code,first.structuredContent.code);
 assert.equal((await f.call('uai-connect')).structuredContent.workAllowed,true);
 await f.call('fixture-tool',{word:'disconnect'});
 const stopped=f.call('fixture-tool',{word:'abc'});const p=await f.prompt();assert.match(p.params.message,/Keine bestätigte/);f.answer(p,true);assert.equal((await stopped).structuredContent.reason,'connection-required');
 assert.equal((await f.call('uai-connect')).structuredContent.workAllowed,true);
 assert.equal((await f.call('fixture-tool',{word:'count'})).structuredContent.count,2);
});
