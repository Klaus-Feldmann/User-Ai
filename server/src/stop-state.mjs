import { randomUUID } from 'node:crypto';
import { constants } from 'node:fs';
import { open, mkdir, rename, rm, writeFile } from 'node:fs/promises';
import { dirname } from 'node:path';
import { withProcessLock } from './process-lock.mjs';

const safeCode = value => typeof value === 'string' && /^[a-zA-Z0-9_.:-]{1,120}$/.test(value) ? value : undefined;
export const stopError = (reason, code) => Object.assign(new Error(reason), { stopReason:reason, code });
const messages = {
 'connection-required': ['Keine bestätigte UAI-Verbindung.', 'UAI erneut verbinden und gegebenenfalls freigeben.'],
 'approval-required': ['Die UAI-Verbindungsfreigabe fehlt oder ist nicht mehr gültig.', 'Verbindung im Wiki prüfen und erneut freigeben.'],
 'approval-closed': ['Die UAI-Verbindungsanfrage wurde geschlossen oder ist nicht mehr gültig.', 'Freigabestatus im Wiki prüfen; bei Bedarf eine neue Anfrage ausdrücklich starten.'],
 'approval-expired': ['Die UAI-Verbindungsfreigabe ist abgelaufen.', 'Verbindungsfreigabe erneuern.'],
 'approval-pending': ['Die UAI-Verbindung wartet auf deine Freigabe.', 'Verbindung im Wiki freigeben.'],
 'authorization': ['Anmeldung, Kontozuordnung oder Berechtigung nicht bestätigt.', 'OAuth-Anmeldung und Wiki-Berechtigungen prüfen.'],
 'tool-unavailable': ['Das erforderliche Werkzeug ist im freigegebenen UAI-Katalog nicht verfügbar.', 'Werkzeug und UAI-Version prüfen; fehlendes Werkzeug gegebenenfalls ergänzen.'],
 'native-error': ['MediaWiki meldet einen Fehler bei der UAI-Operation.', 'Fehlercode und Ursache prüfen.'],
 'timeout': ['Die UAI-Anfrage hat nicht rechtzeitig geantwortet.', 'Verbindung, Wiki und laufende Vorgänge prüfen.'],
 'invalid-response': ['UAI lieferte keine gültige oder vollständige Antwort.', 'UAI-Version und Wiki-Antwort prüfen.'],
 'technical-failure': ['Die UAI-Operation konnte technisch nicht abgeschlossen werden.', 'Fehlerursache prüfen; unbestätigte Schreibvorgänge nicht wiederholen.'],
 'order-paused': ['Der Auftrag ist angehalten oder ein Vorgang ist nicht bestätigt.', 'Auftragsstand im Wiki prüfen; vorhandenen Freigabeablauf zur Wiederaufnahme verwenden.'],
 'storage-failure': ['Der lokale UAI-Stoppzustand ist nicht sicher lesbar oder speicherbar.', 'Lokalen MCP-Speicher und Berechtigungen prüfen; nicht weiterarbeiten.'],
};
export function classify(error) {
 const code=safeCode(error?.code), httpStatus=Number.isInteger(error?.status)?error.status:undefined;
 let reason=error?.stopReason;
 if (!Object.hasOwn(messages,reason)) {
  if(code==='userai-connection-required')reason='approval-required';
  else if(code==='userai-tool-unavailable')reason='tool-unavailable';
  else if(code==='userai-native-error')reason='native-error';
  else if(['userai-denied','userai-editor-required','mwoauth-invalid-authorization','UAI_ACCOUNT_MISMATCH'].includes(code)||[401,403].includes(httpStatus)||error?.constructor?.name==='BrowserLoginRequiredError'||error?.loginDialog===true)reason='authorization';
  else if(error?.name==='TimeoutError'||code==='ETIMEDOUT')reason='timeout';
  else reason='technical-failure';
 }
 const diagnostics=(Array.isArray(error?.diagnostics)?error.diagnostics:[]).slice(0,20).map(d=>({type:d?.type==='warning'?'warning':'error',code:safeCode(d?.code),module:safeCode(d?.module)}));
 return {reason,...(code?{code}:{}),...(httpStatus?{httpStatus}:{}),...(diagnostics.length?{diagnostics}:{})};
}
export function newStop(error,tool,extra={}) {
 const failure=classify(error);
 return {version:1,id:randomUUID(),...failure,tool:safeCode(tool)??'uai',acknowledged:false,...(Number.isSafeInteger(error?.orderId)?{orderId:error.orderId}:{}),...(Number.isSafeInteger(error?.next)?{next:error.next}:{}),...extra};
}
export function publicStop(record) {
 const [problem,action]=messages[record.reason]??messages['technical-failure'];
 const codes=[record.code,...(record.diagnostics??[]).map(d=>d.code)].filter(Boolean);
 const message=[problem,'Werkzeug: '+record.tool,codes.length?'Fehlercode: '+[...new Set(codes)].join(', '):'',(record.diagnostics??[]).some(d=>d.module)?'MediaWiki-Modul: '+[...new Set(record.diagnostics.map(d=>d.module).filter(Boolean))].join(', '):'',record.httpStatus?'HTTP '+record.httpStatus:'',record.approvalUrl?'Freigabe: '+record.approvalUrl:'',record.approvalCode?'Prüfcode: '+record.approvalCode:'',action,'Keine andere Quelle oder Zugriffsmethode verwenden. Keine automatische Wiederholung.'].filter(Boolean).join('\n');
 return {status:'stopped',workAllowed:false,stopRequired:true,userResponseRequired:!record.acknowledged,fallbackAllowed:false,automaticReplayAllowed:false,reason:record.reason,tool:record.tool,code:record.code,httpStatus:record.httpStatus,mediaWikiDiagnostics:record.diagnostics,orderId:record.orderId,next:record.next,message,acknowledged:record.acknowledged,abandoned:record.abandoned===true};
}
export function memoryStopStore(){
 let record=null;
 return {read:async()=>record,write:async value=>{record=value},clear:async()=>{record=null},coordinate:async fn=>fn()};
}
/** Private, atomic, process-coordinated stop record; never contains credentials or page content. */
export function fileStopStore(path){
 return {
  async coordinate(fn){
   await mkdir(dirname(path),{recursive:true,mode:0o700});
   return withProcessLock(path+'.lock','UAI_STOP_BUSY',fn);
  },
  async read(){
   let handle;
   try{handle=await open(path,constants.O_RDONLY|constants.O_NOFOLLOW|constants.O_NONBLOCK)}
   catch(error){if(error.code==='ENOENT')return null;throw error}
   try{
    const stat=await handle.stat();
    if(!stat.isFile()||stat.size>16384||(stat.mode&0o077)!==0||(typeof process.getuid==='function'&&stat.uid!==process.getuid()))throw new Error('Invalid stop file');
    const data=JSON.parse(await handle.readFile('utf8'));
    if(data?.version!==1||!/^[-a-f0-9]{36}$/.test(data.id)||!Object.hasOwn(messages,data.reason)||typeof data.acknowledged!=='boolean'||!safeCode(data.tool))throw new Error('Invalid stop state');
    return data;
   }finally{await handle.close()}
  },
  async write(record){
   const tmp=path+'.'+randomUUID();
   try{await writeFile(tmp,JSON.stringify(record),{mode:0o600,flag:'wx'});await rename(tmp,path)}
   finally{await rm(tmp,{force:true})}
  },
  async clear(){await rm(path,{force:true})},
 };
}
