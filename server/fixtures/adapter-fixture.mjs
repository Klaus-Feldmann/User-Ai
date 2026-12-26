import { serveStdio } from '@modelcontextprotocol/server/stdio';
import { createSessionServer } from '../src/server.mjs';
let connected=false;
serveStdio(()=>createSessionServer({wiki:'fixture.invalid',verifyConnection:async()=>connected,
 reconnect:async()=>{connected=true;return {status:'active',definitions:[
 {name:'fixture-tool',description:'Description entirely from wiki fixture.',inputSchema:{type:'object',properties:{word:{type:'string'}},required:['word'],additionalProperties:false},annotations:{readOnlyHint:true},invoke:async args=>({echo:args.word})}
 ]};}}));
