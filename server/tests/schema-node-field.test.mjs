import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mergeSchemaFields, schemaUpdateTool } from '../src/sws-schema-write.mjs';
import { prepareChanges, verifySchemaWrite } from '../src/order-changes.mjs';
import { wikiTools } from '../src/wiki-tools.mjs';
const schema={id:'S10',propertyDefinitions:{Name:{type:'text'},Geburtsort:{type:'text'}},nodeField:'Name',descriptions:{de:'Test'}};
const revision=(rev,object,parentId)=>({revisionId:rev,parentId,contentModel:'SWSSchema',source:JSON.stringify(object)});
const args={title:'Schema:S10',baseRevisionId:42,comment:'Test',nodeField:'Geburtsort'};
const updated={...schema,nodeField:'Geburtsort'};
const read=async(name,params)=>name==='get-page'?{title:'Schema:S10',pageId:7,revision:{revisionId:42}}:{pageId:7,revision:params.revisionId===42?revision(42,schema,41):revision(43,updated,42)};
test('select, replace and remove only nodeField; preserve unrelated properties and reject unknown keys',()=>{
	assert.deepEqual(mergeSchemaFields(schema,undefined,'Geburtsort'),updated);
	const {nodeField,...without}=schema;
	assert.deepEqual(mergeSchemaFields(schema,undefined,null),without);
	assert.equal(mergeSchemaFields(schema,{Name:{type:'text',required:true}}).nodeField,'Name');
	assert.equal(mergeSchemaFields(schema,{Test:{type:'text'}},'Test').nodeField,'Test');
	assert.throws(()=>mergeSchemaFields(schema,undefined,'missing'),/nicht vorhanden/);
	assert.throws(()=>mergeSchemaFields(schema),/Keine Schemaänderung/);
	assert.equal(schema.nodeField,'Name');
});
test('review and readback verifies nodeField without dropping schema values',async()=>{
	const prepared=await prepareChanges(read,(_name,args)=>args,[{werkzeug:schemaUpdateTool,argumente:args}]);
	const plan=prepared[0];
	assert.deepEqual(plan.diff.Knotenzusatzfeld,{bisher:'Name',vorgesehen:'Geburtsort'});
	assert.deepEqual(await verifySchemaWrite(read,{pageId:7,revisionId:43},plan),{status:'bestaetigt',revisionId:43});
	await assert.rejects(verifySchemaWrite(async(name,p)=>p.revisionId===43?{pageId:7,revision:revision(43,{...updated,descriptions:{}},42)}:read(name,p),{pageId:7,revisionId:43},plan),/weichen/);
});
test('schema modification executes only on reviewed page and revision, with CSRF and no create',async()=>{
	const requests=[];
	const action=async req=>{requests.push(req);
		if(req.action==='edit')return {edit:{result:'Success',pageid:7,title:'Schema:S10',newrevid:43}};
		if(req.meta==='userinfo')return {query:{userinfo:{id:5,name:'Sophos'}}};
		if(req.meta==='tokens')return {query:{tokens:{csrftoken:'test'}}};
		return {query:{pages:[{pageid:7,title:'Schema:S10',ns:7474,lastrevid:42,contentmodel:'SWSSchema',revisions:[{revid:42,slots:{main:{contentmodel:'SWSSchema',content:JSON.stringify(schema)}}}]}]}};
	};
	const tool=wikiTools(action,{allowPageWrites:true,actorId:5}).find(t=>t.name===schemaUpdateTool);
	await assert.rejects(tool.invoke(args),/reviewed schema page/);
	await tool.invoke({...args,schemaPageId:7});
	const edit=requests.find(r=>r.action==='edit');assert.deepEqual(JSON.parse(edit.text),updated);assert.equal(edit.baserevid,42);assert.equal(edit.nocreate,1);assert.equal(edit.assertuser,'Sophos');
});

test('MCP schema accepts a field name or null and does not require propertyDefinitions for node-only changes',async()=>{
	const {fromJsonSchema}=await import('@modelcontextprotocol/server');
	const {wikiPageWriteTools}=await import('../src/wiki-tools.mjs');
	const schema=wikiPageWriteTools().find(t=>t.name===schemaUpdateTool).inputSchema;
	const validate=fromJsonSchema(schema)['~standard'].validate;
	for(const change of [{nodeField:'Name'},{nodeField:null},{propertyDefinitions:{Name:{type:'text'}}}]) {
		const result=await validate({title:'Schema:S10',baseRevisionId:42,comment:'Test',...change});
		assert.equal(result.issues,undefined,JSON.stringify(result));
		assert.deepEqual(result.value,{title:'Schema:S10',baseRevisionId:42,comment:'Test',...change});
	}
	assert((await validate({title:'Schema:S10',baseRevisionId:42,comment:'Test'})).issues);
	assert((await validate({...args,nodeField:123})).issues);
});
test('refuses all excluded types during preparation, including an incompatible replacement of the chosen field', async () => {
	for (const type of ['wikitext', 'wikitextValue', 'relation', 'image']) {
		assert.throws(() => mergeSchemaFields(schema, { Geburtsort: { type } }, 'Geburtsort'), /unzulässig/);
		assert.throws(() => mergeSchemaFields(schema, { Name: { type } }), /unzulässig/);
		assert.equal(mergeSchemaFields(schema, { Name: { type } }, null).nodeField, undefined);
		await assert.rejects(prepareChanges(read, (_name,args)=>args, [{
			werkzeug:schemaUpdateTool, argumente:{...args, propertyDefinitions:{Geburtsort:{type}}},
		}]), /unzulässig/);
	}
});
