import { serveStdio } from '@modelcontextprotocol/server/stdio';
import { createSessionServer } from '../src/server.mjs';
import { fileStopStore, stopError } from '../src/stop-state.mjs';
let connected=false,count=0,pending=process.env.UAI_FIXTURE_PENDING==='1'?2:0;
serveStdio(()=>createSessionServer({wiki:'fixture.invalid',
 ...(process.env.UAI_FIXTURE_STOP?{stopStore:fileStopStore(process.env.UAI_FIXTURE_STOP)}:{}),
 verifyConnection:async()=>connected,
 reconnect:async()=>{
 if(pending>0){pending--;return {status:'pending',approvalUrl:'https://fixture.invalid/approve',code:'12345678',expiresAt:2000000000}}
 connected=true;return {status:'active',definitions:[
 {name:'fixture-tool',description:'Description entirely from wiki fixture.',inputSchema:{type:'object',properties:{word:{type:'string'}},required:['word'],additionalProperties:false},annotations:{readOnlyHint:true},invoke:async args=>{
 count++;if(args.word==='native-error')throw Object.assign(new Error('SECRET_DO_NOT_RETURN'),{code:'userai-native-error',diagnostics:[{type:'error',code:'badcategory',module:'categorymembers'}]});
 if(args.word==='timeout')throw Object.assign(new Error('SECRET_DO_NOT_RETURN'),{name:'TimeoutError'});
 if(args.word==='disconnect')connected=false;
 if(args.word==='count')return {count};
 return {echo:args.word}
 }}
 ]};}}));
