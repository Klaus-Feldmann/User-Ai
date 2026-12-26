import { fromJsonSchema, McpServer } from '@modelcontextprotocol/server';
export const serverInfo = { name: 'uai-catalog-adapter', version: '0.5.0' };

export async function connectToWiki(client, { expectedActorId, allowWrites = false } = {}) {
	const catalog = await client.loadCatalog();
	const tools = catalog.tools;
	const context = await client.context();
	if (!Number.isSafeInteger(context?.actorId) || context.actorId !== expectedActorId ||
		context.catalogVersion !== catalog.version) throw new Error('Unconfirmed wiki identity or catalog');
	const definitions = tools.filter(entry => entry.annotations?.readOnlyHint === true || allowWrites)
		.map(({name,description,inputSchema,annotations}) => ({
			name, description, inputSchema, annotations,
			invoke: args => client.invoke(catalog,name,args),
		}));
	return {definitions,context};
}

const response = data => ({ structuredContent: typeof data === 'object' && data !== null && !Array.isArray(data) ? data : {data},
	content:[{type:'text',text:JSON.stringify(data)}] });
const failure = error => ({isError:true,content:[{type:'text',text:error?.message ?? 'UAI transport error'}]});

/** Transport bootstrap only. All wiki tools and their descriptions come from the wiki catalog. */
export function createSessionServer({wiki,reconnect,verifyConnection}) {
	const server = new McpServer(serverInfo,{capabilities:{tools:{listChanged:true}}});
	const tools = new Map();
	const registrations = [];
	let busy = false;
	async function forward(name,args) {
		if (!(await verifyConnection())) throw new Error('Reconnect to UAI.');
		const tool = tools.get(name);
		if (!tool) throw new Error('Tool is not present in the authenticated catalog.');
		const validation = await tool.validator['~standard'].validate(args);
		if (validation.issues) throw new Error('Arguments do not match tool schema.');
		const data = await tool.invoke(validation.value);
		if (Buffer.byteLength(JSON.stringify(data),'utf8') > 2000000) throw new Error('Response exceeds the transport limit; request a smaller batch.');
		return response(data);
	}
	function publish(definitions) {
		for (const r of registrations.splice(0)) r.remove();
		tools.clear();
		for (const definition of definitions) {
			const {name,description,annotations,inputSchema} = definition;
			const validator = fromJsonSchema(inputSchema);
			tools.set(name,{...definition,validator});
			registrations.push(server.registerTool(name,{description,annotations,inputSchema:validator},async args => {
				try { return await forward(name,args); } catch(error) { return failure(error); }
			}));
		}
	}
	// The two bootstrap operations are protocol controls, not Wiki tools.
	server.registerTool('uai-connect',{
		description:'Connect to the configured UAI wiki and load its authenticated tool catalog. Reuse approval unless fresh is explicitly requested. If pending, display the approval link and code once, then poll without fresh.',
		annotations:{readOnlyHint:true},
		inputSchema:fromJsonSchema({type:'object',additionalProperties:false,properties:{fresh:{type:'boolean'},waitSeconds:{type:'integer',minimum:0,maximum:25},locale:{type:'string',maxLength:64}}})
	},async ({fresh=false,waitSeconds=0,locale},context)=>{
		if (busy) return failure(new Error('Connection request already running.'));
		busy=true;
		try {
			const result=await reconnect({fresh,waitSeconds,locale,ask:params=>context.mcpReq.elicitInput(params),signal:context.mcpReq.signal});
			if (result.definitions) publish(result.definitions);
			const {definitions,proof,...publicResult}=result;
			return response({...publicResult,connected:result.status==='active',wiki,serverVersion:serverInfo.version,toolCount:tools.size});
		} catch(error){return failure(error)} finally{busy=false}
	});
	server.registerTool('uai-call',{
		description:'List the authenticated catalog or invoke one catalog tool by its exact name and arguments. Connect first.',
		annotations:{readOnlyHint:false},
		inputSchema:fromJsonSchema({type:'object',additionalProperties:false,properties:{tool:{type:'string'},arguments:{type:'object',additionalProperties:true}}})
	},async ({tool,arguments:args={}})=>{
		try {
			if (!(await verifyConnection())) throw new Error('Reconnect to UAI.');
			if (!tool) return response({tools:[...tools.values()].map(({name,description,inputSchema,annotations})=>({name,description,inputSchema,annotations}))});
			return await forward(tool,args);
		} catch(error){return failure(error)}
	});
	return server;
}
