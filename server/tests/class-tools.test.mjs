import { test } from 'node:test';
import assert from 'node:assert/strict';
import { discoverClassTools } from '../src/class-tools.mjs';
const modules = ['classassignments', 'classhierarchy', 'classmembers'].map(name => ({ name, parameters: [{ name: 'structured' }] }));
function fixture({ installed = true, available = modules, response = {} } = {}) {
	const requests = [];
	const action = async args => {
		requests.push(args);
		if (args.meta === 'siteinfo') return { query: { extensions: installed ? [{ name: 'Class' }] : [] } };
		if (args.action === 'paraminfo') return { paraminfo: { modules: available } };
		if (args.action === 'query') return { query: { pages: [{ pageid: 42, title: args.titles }] } };
		return response;
	};
	return { requests, tools: discoverClassTools(action) };
}
test('Class tools appear only when installed and matching API capability is available', async () => {
	assert.equal((await fixture({ installed: false }).tools).length, 0);
	assert.equal((await fixture({ available: [{ name: 'classhierarchy', parameters: [] }] }).tools).length, 0);
	const tools = await fixture().tools;
	assert.deepEqual(tools.map(t => t.name), ['class-read-assignments','class-read-hierarchy','class-read-members']);
	assert(tools.every(t => t.annotations.readOnlyHint && t.provider === 'mediawiki'));
});
test('direct assignments returns indexed list and continuation; title uses actual page ID', async () => {
	const f = fixture({ response: { classassignments: { version: 1, pageId: 42, assignments: [{ title: 'Einordnung:Test', pageId: 0 }], nextOffset: 1 } } });
	const tool = (await f.tools)[0];
	assert.equal((await tool.invoke({title:'Test', limit:1})).nextOffset, 1);
	assert.deepEqual(f.requests.at(-1), {action:'classassignments', pageid:42, offset:0, limit:1});
	await assert.rejects(tool.invoke({title:'A|B'}), /Invalid page title/);
	await assert.rejects(tool.invoke({title:'Test',pageId:42}), /exactly one/);
});
test('hierarchy preserves shared/cyclic edges and exact supplements; HTML opt-in', async () => {
	const nodes = [{key:'a',pageId:42,title:'A',parents:['b'],supplements:[]},
		{key:'b',pageId:43,title:'Einordnung:B',parents:['a'],supplements:[{text:'lat.-ahd.',url:'/wiki/B'}]}];
	const f=fixture({response:{classhierarchy:{version:1,root:'a',nodes,complete:true,graphComplete:true,supplementFailed:false,html:'<ul>test</ul>'}}});
	const tool=(await f.tools)[1];
	const result=await tool.invoke({pageId:42,type:'category'});
	assert.equal(result.html,undefined); assert.deepEqual(result.nodes,nodes);
	assert.equal((await tool.invoke({pageId:42,includeHtml:true})).html,'<ul>test</ul>');
	assert.equal(f.requests.at(-1).structured,1);
	await assert.rejects(tool.invoke({pageId:44}), /Unconfirmed/);
});
test('members forwards group and cursor and rejects ambiguous paging', async () => {
	const groups=[{group:'pages',members:[{pageId:43,title:'Test',supplements:[]}],next:43,previous:0}];
	const f=fixture({response:{classmembers:{version:1,pageId:42,supplementFailed:false,supplements:[],groups,html:'',rootSupplement:''}}});
	const tool=(await f.tools)[2];
	assert.deepEqual((await tool.invoke({pageId:42,group:'pages',cursor:43})).groups,groups);
	assert.deepEqual(f.requests.at(-1),{action:'classmembers',pageid:42,group:'pages',cursor:43,structured:1});
	await assert.rejects(tool.invoke({pageId:42,cursor:43}),/specific member group/);
});
test('new Class API exposes category branches and verifies readable counts and supplements', async () => {
	const available = modules.map(entry => entry.name === 'classmembers' ? {...entry, parameters:[...entry.parameters,{name:'type',type:['class','category']}]} : entry);
	const memberCounts={subassignments:1,pages:0,files:0};
	const groups=[{group:'subassignments',members:[{pageId:43,title:'Kategorie:B',supplements:[{text:'lat.-ahd.',url:'/wiki/B'}],memberCounts:null}],next:0,previous:0}];
	const f=fixture({available,response:{classmembers:{version:1,type:'category',pageId:42,supplementFailed:false,supplements:[],groups,memberCounts}}});
	const tool=(await f.tools)[2];
	assert.deepEqual(tool.inputSchema.properties.type.enum,['class','category']);
	const result=await tool.invoke({pageId:42,type:'category',group:'subassignments'});
	assert.deepEqual(result.memberCounts,memberCounts);
	assert.deepEqual(result.groups,groups);
	assert.equal(f.requests.at(-1).type,'category');
	await assert.rejects(tool.invoke({pageId:42,type:'category',includeHtml:true}),/Native category HTML/);
	const old=(await fixture().tools)[2];
	assert.equal(old.inputSchema.properties.type,undefined);
	await assert.rejects(old.invoke({pageId:42,type:'category'}),/require Class/);
});
