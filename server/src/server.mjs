import { fromJsonSchema, McpServer, inputRequired, acceptedContent } from '@modelcontextprotocol/server';
import { memoryStopStore, newStop, publicStop, stopError } from './stop-state.mjs';
export const serverInfo = { name: 'uai-catalog-adapter', version: '0.5.2' };
const policy = 'A pending wiki approval is a normal wait state: do not work until active, do not request another approval or show a technical-error dialogue; show the same link once and verify it after the user approves (or poll at intervals of at least 20 seconds). STOP on actual connection, approval, required-tool or technical failure. UAI requests a real user response; no alternate wiki access or source substitution; never replay a failed operation automatically. If a prompt is unsupported, report the stop and wait for the user.';
const confirmation=fromJsonSchema({type:'object',properties:{resolved:{type:'boolean',title:'Ursache geklärt / Freigabe erfolgt; Verbindung erneut prüfen'},abandon:{type:'boolean',title:'Fehlgeschlagenen Auftrag ausdrücklich beenden (nicht fortsetzen)'}},required:['resolved']});

export async function connectToWiki(client, { expectedActorId, allowWrites = false } = {}) {
 const catalog = await client.loadCatalog();
 const tools = catalog.tools;
 const context = await client.context();
 if (!Number.isSafeInteger(context?.actorId) || context.actorId !== expectedActorId ||
  context.catalogVersion !== catalog.version) throw stopError('invalid-response','UAI_CONTEXT_MISMATCH');
 const definitions = tools.filter(entry => entry.annotations?.readOnlyHint === true || allowWrites)
  .map(({name,description,inputSchema,annotations}) => ({
   name, description, inputSchema, annotations,
   invoke: args => client.invoke(catalog,name,args),
  }));
 return {definitions,context};
}

const response = data => ({ structuredContent: typeof data === 'object' && data !== null && !Array.isArray(data) ? data : {data},
 content:[{type:'text',text:JSON.stringify(data)}] });
const failure = data => ({...response(data),isError:true});
const invalidArgs=()=>failure({status:'invalid-arguments',workAllowed:false,message:'Arguments do not match tool schema. Correct the arguments; do not use other access paths.'});

/** All content calls share a fail-closed gate, independent of the authenticated catalog. */
export function createSessionServer({wiki,reconnect,verifyConnection,stopStore=memoryStopStore()}) {
 const server = new McpServer(serverInfo,{capabilities:{tools:{listChanged:true}},instructions:policy});
 const tools = new Map(), registrations=[];
 let busy=false, volatileStop=null;
 async function recordStop(error,name,extra={}){
  const record=newStop(error,name,extra);
  volatileStop=record;
  await stopStore.write(record);
  volatileStop=null;
  return record;
 }
 function prompt(record,ctx){
  const state=publicStop(record),key='stop_'+record.id;
  const responses=ctx.mcpReq.inputResponses;
  if(responses&&Object.hasOwn(responses,key)){
   const answer=acceptedContent(responses,key,confirmation);
   return {answer:answer?.resolved===true||answer?.abandon===true,abandoned:answer?.abandon===true,state};
  }
  // SDK 2.4 bridges input_required to elicitation/create for legacy clients.
  return {dialog:inputRequired({inputRequests:{[key]:inputRequired.elicit({
   message:state.message+'\nBearbeitung angehalten. Nach Klärung die erneute Verbindungsprüfung bestätigen.',
   requestedSchema:confirmation
  })}})};
 }
 function pendingResponse(record){
  return response({status:'pending',workAllowed:false,connected:false,approvalUrl:record.approvalUrl,
   code:record.approvalCode,expiresAt:record.expiresAt,userResponseRequired:true,
   fallbackAllowed:false,automaticReplayAllowed:false,
   message:'Verbindung wartet auf die Freigabe im Wiki. Dieselbe Anfrage bleibt bestehen; nach Freigabe uai-connect zur Prüfung aufrufen. Kein anderer Wiki-Zugriff.'});
 }
 async function held(record,ctx,canReconnect){
  // Pending is not a failure. Only the authenticated wiki decision can unlock it.
  if(record.reason==='approval-pending')return canReconnect?null:pendingResponse(record);
  if(record.acknowledged){
   if(canReconnect)return null;
   return failure({...publicStop(record),message:publicStop(record).message+'\nBenutzerantwort liegt vor. Zuerst uai-connect zur Wiederaufnahme aufrufen.'});
  }
  const capabilities=server.server.getClientCapabilities();
  if(capabilities && (!capabilities.elicitation || (Object.hasOwn(capabilities.elicitation,'url') && !Object.hasOwn(capabilities.elicitation,'form')))) {
   return failure({...publicStop(record),message:publicStop(record).message+'\nDer Client unterstützt keinen UAI-Benutzerdialog. Bearbeitung bleibt gesperrt; mit einem dialogfähigen Client erneut verbinden.'});
  }
  let decision;
  try{decision=prompt(record,ctx)}catch{return failure({...publicStop(record),message:publicStop(record).message+'\nDer Benutzerdialog konnte nicht erstellt werden. Stopp bleibt bestehen.'})}
  if(decision.dialog)return decision.dialog;
  if(decision.answer){
   const confirmed={...record,acknowledged:true,abandoned:decision.abandoned};
   volatileStop=confirmed;await stopStore.write(confirmed);volatileStop=null;
   // Never replay the original call, including a failed write or connect.
   return failure({...publicStop(confirmed),message:publicStop(confirmed).message+'\nBestätigt. Jetzt uai-connect zur Überprüfung aufrufen.'});
  }
  return failure(publicStop(record));
 }
 async function gate(name,ctx,operation,canReconnect=false){
  if(busy)return failure({status:'busy',workAllowed:false,message:'UAI verarbeitet bereits einen Aufruf. Keine parallelen Zugriffe; auf dessen Ergebnis warten.'});
  busy=true;
  try{
   return await stopStore.coordinate(async()=>{
    let record=await stopStore.read();
    // A failed disk write must not permit work within this process.
    if(volatileStop){record=volatileStop;await stopStore.write(record);volatileStop=null}
    if(record){
     const blocked=await held(record,ctx,canReconnect);
     if(blocked)return blocked;
    }
    try{
     const result=await operation(record);
     if(ctx.mcpReq.signal?.aborted && !result?.isError && !result?.inputRequests && result?.structuredContent?.status!=='pending'){
      const stopped=await recordStop(stopError('technical-failure','UAI_CLIENT_CANCELLED'),name);
      return failure(publicStop(stopped));
     }
     return result;
    }
    catch(error){
     const stopped=await recordStop(error,name);
     return held(stopped,ctx,false);
    }
   });
  }catch(error){
   if(error?.message==='UAI_STOP_BUSY')return failure({status:'busy',workAllowed:false,message:'Eine andere UAI-Sitzung verarbeitet einen Aufruf. Auf dessen Ergebnis warten.'});
   volatileStop??=newStop(stopError('storage-failure'),name);
   // Cannot safely acknowledge a stop if storage is broken.
   return failure({...publicStop(volatileStop),reason:'storage-failure',message:'UAI angehalten: Stoppspeicher nicht sicher verfügbar. Speicher prüfen; keine weiteren Zugriffe. '+policy});
  }finally{busy=false}
 }
 async function checkedConnection(){
  if(!(await verifyConnection()))throw stopError('connection-required');
 }
 async function forward(name,args){
  await checkedConnection();
  const tool=tools.get(name);
  if(!tool)throw stopError('tool-unavailable','UAI_TOOL_NOT_IN_CATALOG');
  const validation=await tool.validator['~standard'].validate(args);
  if(validation.issues)return invalidArgs();
  const data=await tool.invoke(validation.value);
  if(data===undefined||Buffer.byteLength(JSON.stringify(data),'utf8')>2000000)throw stopError('invalid-response','UAI_RESPONSE_LIMIT_OR_MISSING');
  // Server-side order checkpoints remain authoritative; do not replay uncertain writes.
  if(['order-run','order-run-package','refresh-page-links'].includes(name) && (data?.uaiStop?.required===true||['halted','stop-requested'].includes(data?.state))){
   throw Object.assign(stopError('order-paused','UAI_ORDER_'+data.state),{orderId:data.orderId,next:data.next});
  }
  return response(data);
 }
 function publish(definitions){
  for(const r of registrations.splice(0))r.remove();
  tools.clear();
  for(const definition of definitions){
   const {name,description,annotations,inputSchema}=definition;
   const validator=fromJsonSchema(inputSchema);
   tools.set(name,{...definition,validator});
   registrations.push(server.registerTool(name,{description,annotations,inputSchema:validator},async(args,ctx)=>gate(name,ctx,()=>forward(name,args))));
  }
 }
 server.registerTool('uai-connect',{
  description:'Connect to the configured UAI wiki and reload its authenticated tool catalog. Reuse approval unless fresh is explicitly requested. '+policy+' Acknowledged stops require a new verified connection before work resumes.',
  annotations:{readOnlyHint:true},
  inputSchema:fromJsonSchema({type:'object',additionalProperties:false,properties:{fresh:{type:'boolean'},waitSeconds:{type:'integer',minimum:0,maximum:25},locale:{type:'string',maxLength:64}}})
 },async({fresh=false,waitSeconds=0,locale},ctx)=>gate('uai-connect',ctx,async previous=>{
  const result=await reconnect({fresh:previous?.reason==='approval-pending'?false:fresh,waitSeconds,locale,ask:params=>ctx.mcpReq.elicitInput(params),signal:ctx.mcpReq.signal});
  if(result.status==='pending'){
   const recoveryTool=previous?.recoveryTool??(previous?.reason==='tool-unavailable'&&!previous.abandoned?previous.tool:undefined);
   const extra={approvalUrl:result.approvalUrl,approvalCode:result.code,expiresAt:result.expiresAt,...(recoveryTool?{recoveryTool}:{})};
   const record=previous?.reason==='approval-pending'&&previous.approvalCode===result.code
    ? {...previous,...extra} : await recordStop(stopError('approval-pending'),'uai-connect',extra);
   if(record.id===previous?.id)await stopStore.write(record);
   return pendingResponse(record);
  }
  if(result.status!=='active'){
   const reason=result.status==='expired'?'approval-expired':result.status==='closed'?'approval-closed':'approval-required';
   const stopped=await recordStop(stopError(reason),'uai-connect',previous?.recoveryTool?{recoveryTool:previous.recoveryTool}:{});
   return held(stopped,ctx,false);
  }
  if(!Array.isArray(result.definitions))throw stopError('invalid-response','UAI_CATALOG_MISSING');
  publish(result.definitions);
  const requiredTool=previous?.abandoned?undefined:previous?.recoveryTool??(previous?.reason==='tool-unavailable'?previous.tool:undefined);
  if(requiredTool&&!tools.has(requiredTool)){
   const stopped=await recordStop(stopError('tool-unavailable','UAI_TOOL_NOT_IN_CATALOG'),requiredTool);
   return held(stopped,ctx,false);
  }
  if(previous){await stopStore.clear();volatileStop=null}
  const {definitions,proof,...publicResult}=result;
  return response({...publicResult,connected:true,workAllowed:true,wiki,serverVersion:serverInfo.version,toolCount:tools.size});
 },true));
 server.registerTool('uai-call',{
  description:'List the authenticated catalog or invoke one catalog tool by exact name and arguments. Connect first. If a necessary tool is missing, name it here to trigger the stop dialogue. '+policy,
  annotations:{readOnlyHint:false},
  inputSchema:fromJsonSchema({type:'object',additionalProperties:false,properties:{tool:{type:'string'},arguments:{type:'object',additionalProperties:true}}})
 },async({tool,arguments:args={}},ctx)=>gate(tool??'uai-call',ctx,async()=>{
  if(tool)return forward(tool,args);
  await checkedConnection();
  return response({tools:[...tools.values()].map(({name,description,inputSchema,annotations})=>({name,description,inputSchema,annotations}))});
 }));
 return server;
}
