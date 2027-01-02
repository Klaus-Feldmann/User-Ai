import {test} from 'node:test';
import assert from 'node:assert/strict';
import {classify, stopError} from '../src/stop-state.mjs';
import {createUaiClient} from '../src/client.mjs';
import {supervisorSession} from '../src/supervisor.mjs';
test('technical causes are distinct and raw exception text is not retained',()=>{
 assert.equal(classify(Object.assign(new Error('secret'),{name:'TimeoutError'})).reason,'timeout');
 assert.equal(classify({status:401}).reason,'authorization');
 assert.equal(classify({code:'userai-editor-required'}).reason,'authorization');
 assert.equal(classify({code:'userai-connection-required'}).reason,'approval-required');
 assert.equal(classify(stopError('approval-expired')).reason,'approval-expired');
 assert.equal(classify({code:'userai-tool-unavailable'}).reason,'tool-unavailable');
 assert.doesNotMatch(JSON.stringify(classify(new Error('secret'))),/secret/);
});
test('native diagnostics and stop envelope survive reference client transport',async()=>{
 const client=createUaiClient({action:async()=>({errors:[{code:'userai-native-error',data:{uaiStop:{required:true,reason:'native-error'},mediaWikiDiagnostics:[{type:'error',code:'fixture-error',module:'categorymembers'}]}}]})});
 await assert.rejects(client.context(),e=>e.code==='userai-native-error'&&classify(e).diagnostics[0].code==='fixture-error');
});
test('known approval expiry is distinguished without another claim',async()=>{
 const proof='a'.repeat(32)+'.'+'b'.repeat(64);let time=1000000,claims=0;
 const session=supervisorSession({wikiUrl:'https://fixture.invalid/api.php',now:()=>time,approvalCache:{read:async()=>({proof,expiresAt:1001})},
 actionFor:()=>async params=>{assert.equal(params.operation,'connection-claim');claims++;return {userai:{version:1,status:'active',expiresAt:1001}}}});
 assert.equal((await session.connect()).status,'active');assert.equal(claims,1);
 time=1002000;assert.equal(await session.isActive(),false);assert.equal(session.failureReason(),'approval-expired');assert.equal(claims,1);
});

test('same pending proof survives delayed supervisor approval and adapter restart',async()=>{
 let time=1000000,stored,requests=0,claims=0,approved=false;
 const proof='a'.repeat(32)+'.'+'b'.repeat(64);
 const cache={read:async()=>stored,write:async v=>{stored=structuredClone(v)}};
 const opts={wikiUrl:'https://fixture.invalid/api.php',now:()=>time,approvalCache:cache,
  actionFor:p=>async ({operation})=>{
   if(operation==='connection-request'){requests++;return {userai:{version:1,connectionProof:proof,code:'aaaaaaaa',approvalUrl:'https://fixture.invalid/approve',expiresAt:1600}};}
   assert.equal(p,proof);claims++;return {userai:{version:1,status:approved?'active':'pending',expiresAt:approved?9000:1600}};
  }};
 let session=supervisorSession(opts);
 const first=await session.connect();assert.equal(first.status,'pending');time+=180000;
 assert.deepEqual(await session.connect({fresh:true}),first);assert.equal(requests,1);
 // The supervisor approves just before the original expiry; later claim still succeeds.
 approved=true;time=1610000;session=supervisorSession(opts);
 const result=await session.connect();assert.equal(result.status,'active');assert.equal(requests,1);assert.equal(claims,2);
});

test('closed and expired pending requests never create a second request in the same verification',async()=>{
 for(const expired of [false,true]){
  let time=1000000,stored,requests=0;
  const proof='a'.repeat(32)+'.'+'b'.repeat(64);
  const session=supervisorSession({wikiUrl:'https://fixture.invalid/api.php',now:()=>time,
   approvalCache:{read:async()=>stored,write:async v=>{stored=structuredClone(v)}},
   actionFor:()=>async ({operation})=>{
    if(operation==='connection-request'){requests++;return {userai:{version:1,connectionProof:proof,code:'aaaaaaaa',approvalUrl:'https://fixture.invalid/approve',expiresAt:1600}};}
    return {userai:{version:1,status:'closed'}};
   }});
  assert.equal((await session.connect()).status,'pending');
  if(expired)time=1601000;
  assert.equal((await session.connect()).status,expired?'expired':'closed');assert.equal(requests,1);
 }
});
