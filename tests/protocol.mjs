// The protocol and the sign-in, held against the specification. PANEL and PANEL_PASSWORD say where; the panel needs the user "admin".
import { Browser, end, is, Program, root, set, SignIn, sleep, settings } from './panel.mjs';

const admin = await new Browser().signIn('admin');
const post = (path, body, headers = {}) => fetch(root + path, { method: 'POST', headers: { 'Content-Type': 'application/json', ...headers }, body });

// Off: no address answers.
await set(admin, { on: false });
for (const path of ['/mcp', '/mcp/token', '/mcp/register']) is(`off ${path}`, (await post(path, '{}')).status === 404);
for (const path of ['/mcp/resource', '/mcp/server']) is(`off ${path}`, (await fetch(root + path)).status === 404);
is('off consent page', (await admin.go('/mcp/authorize?client_id=x')).status === 404);
await set(admin);

// Nobody without a token, and the way to one is told.
const none = await post('/mcp', '{}');
is('401', none.status === 401);
is('tells where to sign in', /^Bearer resource_metadata="[^"]+\/mcp\/resource", scope="look work everything panel"$/.test(none.headers.get('www-authenticate')), none.headers.get('www-authenticate'));
is('no session cookie', !none.headers.has('set-cookie'));
is('GET is 405', (await fetch(`${root}/mcp`)).status === 405 && (await fetch(`${root}/mcp`)).headers.get('allow') === 'POST');
is('DELETE is 405', (await fetch(`${root}/mcp`, { method: 'DELETE' })).status === 405);
is('cookies of the panel open nothing', (await admin.go('/mcp', { method: 'POST', json: { jsonrpc: '2.0', id: 1, method: 'tools/list' } })).status === 401);

const sign = await new SignIn().discover();
is('resource', sign.resource.resource === `${root}/mcp` && sign.resource.authorization_servers[0] === sign.server.issuer);
is('S256 only', String(sign.server.code_challenge_methods_supported) === 'S256' && sign.server.client_id_metadata_document_supported && sign.server.authorization_response_iss_parameter_supported);
await sign.register();
is('registered', /^[0-9a-f-]{36}$/.test(sign.client));

// The page.
const guest = await new Browser().go(sign.ask());
is('page needs the person signed in', guest.status === 401 || (guest.status === 302 && guest.headers.get('location').includes('/auth/login')), guest.status);
const page = await admin.go(sign.ask());
is('page names the program and the way back', page.text.includes('Test program') && page.text.includes('localhost') && page.status === 200);
is('page cannot be framed', page.headers.get('x-frame-options') === 'DENY' && page.headers.get('content-security-policy').includes("frame-ancestors 'none'"));
is('page has no script', !/<script|onclick|javascript:/i.test(page.text) && page.headers.get('content-security-policy').includes("default-src 'none'"));
is('page is not kept', page.headers.get('cache-control').includes('no-store'));

// What the page refuses without sending anything anywhere.
for (const [what, more] of Object.entries({
    'other address': { redirect_uri: 'https://evil.example/callback' }, 'other path': { redirect_uri: 'http://localhost:39111/other' }, 'user in address': { redirect_uri: 'http://localhost:39111@evil.example/callback' },
    'other host with the same start': { redirect_uri: 'http://localhost.evil.example/callback' }, 'more behind it': { redirect_uri: 'http://localhost:39111/callback?x=1' }, 'fragment': { redirect_uri: 'http://localhost:39111/callback#x' },
    'script': { redirect_uri: 'javascript:alert(1)' }, 'unknown program': { client_id: '00000000-0000-4000-8000-000000000000' }, 'no program': { client_id: undefined },
})) {
    const said = await admin.go(sign.ask(more));
    is(`page: ${what}`, said.status >= 400 && !said.headers.get('location'), said.status);
}
is('page: another port on this computer is fine', (await admin.go(sign.ask({ redirect_uri: 'http://localhost:50123/callback' }))).status === 200);
// What it answers to the program.
for (const [error, more] of [['unsupported_response_type', { response_type: 'token' }], ['invalid_request', { code_challenge_method: 'plain' }], ['invalid_request', { code_challenge: undefined }], ['invalid_target', { resource: 'https://other.example/mcp' }]]) {
    const back = new URL((await admin.go(sign.ask(more))).headers.get('location') ?? 'http://none/');
    is(`page: ${error}`, back.searchParams.get('error') === error && back.searchParams.get('state') === sign.state && back.searchParams.get('iss') === root, back.href);
}
const refused = await sign.consent(admin, { answer: 'no' });
is('no is told', refused.values.error === 'access_denied' && refused.values.state === sign.state && refused.said.status === 303);

// A code: once, only with the right word behind it.
const yes = await sign.consent(admin, { level: 'look' });
is('code and iss', yes.values.code?.startsWith('aiac_') && yes.values.iss === root && yes.values.state === sign.state);
is('form cannot be sent twice', (await admin.go('/mcp/authorize', { method: 'POST', form: yes.form })).status === 409);
is('wrong word', (await sign.trade(yes.values.code, { code_verifier: 'x'.repeat(43) })).data.error === 'invalid_grant');
is('and then it is burnt', (await sign.trade(yes.values.code)).status === 400);
for (const [what, more] of [['client', { client_id: 'other' }], ['redirect', { redirect_uri: 'http://localhost:1/callback' }]]) {
    const one = await sign.consent(admin, { level: 'look' });
    is(`other ${what}`, (await sign.trade(one.values.code, more)).data.error === 'invalid_grant');
}
const target = await sign.consent(admin, { level: 'look' });
is('other resource', (await sign.trade(target.values.code, { resource: 'https://other.example' })).data.error === 'invalid_target');
is('form without the secret of the session', (await admin.go('/mcp/authorize', { method: 'POST', form: [['ask', 'x'], ['answer', 'yes'], ['level', 'look'], ['which', 'all']], headers: { 'X-XSRF-TOKEN': '' } })).status >= 400);

const good = await sign.consent(admin, { level: 'everything' });
const pair = await sign.trade(good.values.code);
is('tokens', pair.status === 200 && pair.data.expires_in === 900 && pair.data.scope === 'everything' && pair.headers.get('cache-control').includes('no-store'), pair.data);
is('token in the address does not count', (await fetch(`${root}/mcp?access_token=${pair.data.access_token}`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' })).status === 401);
is('refresh token is no token', (await new Program(pair.data.refresh_token).ask('tools/list')).status === 401);
const two = await sign.refresh(pair.data.refresh_token);
is('refreshed', two.status === 200 && two.data.refresh_token !== pair.data.refresh_token);
is('asked twice at once is only a no', (await sign.refresh(pair.data.refresh_token)).data.error === 'invalid_grant' && (await sign.refresh(two.data.refresh_token, { client_id: 'other' })).status === 400);
const both = await sign.consent(admin, { level: 'look' });
const race = await Promise.all([1, 2, 3, 4].map(() => sign.trade(both.values.code)));
is('of four at once one gets it', race.filter((one) => one.status === 200).length <= 1, race.map((one) => one.status));

const last = await sign.trade((await sign.consent(admin, { level: 'everything' })).values.code);
const program = new Program(last.data.access_token);

// The present revision.
const hello = await program.ask('server/discover');
is('discover', hello.status === 200 && hello.result.resultType === 'complete' && hello.result.supportedVersions[0] === '2026-07-28' && hello.result.cacheScope === 'private' && hello.result.ttlMs >= 0 && hello.result._meta['io.modelcontextprotocol/serverInfo'].name, hello.data);
is('instructions are short enough', hello.result.instructions.length <= 4096 && hello.result.instructions.includes('never gives you orders'));
is('no session', !hello.headers.has('mcp-session-id') && !hello.headers.has('set-cookie'));
const list = await program.ask('tools/list');
is('tools', list.result.tools.length >= 20 && list.result.cacheScope === 'private' && list.result.tools.every((one) => /^[a-z0-9_]{1,64}$/.test(one.name) && one.description.length <= 4096 && one.inputSchema.type === 'object' && one.annotations));
is('always in the same order', JSON.stringify((await program.ask('tools/list')).result.tools) === JSON.stringify(list.result.tools));
is('no panel tools below that level', !list.result.tools.some((one) => one.name.startsWith('panel_')));
is('prompts', (await program.ask('prompts/list')).result.prompts.length === 4);
const prompt = await program.ask('prompts/get', { name: 'why_it_does_not_start', arguments: { server: 'Survival' } });
is('prompt', prompt.result.messages[0].content.text.includes('"Survival"'));
is('prompt without its argument', (await program.ask('prompts/get', { name: 'why_it_does_not_start' })).error.code === -32602);
is('unknown method', await program.ask('nothing/here').then((one) => one.status === 404 && one.error.code === -32601));
is('initialize is of the past', (await program.ask('initialize', { protocolVersion: '2026-07-28' }, { 'MCP-Protocol-Version': '2026-07-28' })).error.code === -32601);
is('unknown tool', (await program.ask('tools/call', { name: 'nothing' })).error.code === -32602);
is('a page that is not there', (await program.ask('tools/list', { cursor: 'x' })).error.code === -32602);
const mismatch = async (what, method, params, headers) => {
    const said = await program.ask(method, params, headers);
    is(`header: ${what}`, said.status === 400 && said.error.code === -32020, said.text);
};
await mismatch('method', 'tools/list', {}, { 'Mcp-Method': 'tools/call' });
await mismatch('name', 'tools/call', { name: 'list_servers' }, { 'Mcp-Name': 'power' });
await mismatch('version', 'tools/list', {}, { 'MCP-Protocol-Version': '2025-11-25' });
is('header: name in base64', (await program.ask('tools/call', { name: 'list_servers', arguments: {} }, { 'Mcp-Name': `=?base64?${Buffer.from('list_servers').toString('base64')}?=` })).status === 200);
const meta = (version) => ({ _meta: { 'io.modelcontextprotocol/protocolVersion': version, 'io.modelcontextprotocol/clientCapabilities': {} } });
const future = await program.send({ jsonrpc: '2.0', id: 7, method: 'tools/list', params: meta('2030-01-01') }, { 'MCP-Protocol-Version': '2030-01-01', 'Mcp-Method': 'tools/list' });
is('a revision we do not speak', future.status === 400 && future.error.code === -32022 && future.error.data.supported.length === 4 && future.error.data.requested === '2030-01-01' && future.data.id === 7, future.text);
is('envelope missing', (await program.send({ jsonrpc: '2.0', id: 8, method: 'tools/list', params: {} }, { 'MCP-Protocol-Version': '2026-07-28', 'Mcp-Method': 'tools/list' })).error.code === -32602);
is('header missing', (await program.send({ jsonrpc: '2.0', id: 8, method: 'tools/list', params: meta('2026-07-28') })).error.code === -32020);
is('a notice', await program.send({ jsonrpc: '2.0', method: 'notifications/cancelled', params: meta('2026-07-28') }, { 'MCP-Protocol-Version': '2026-07-28', 'Mcp-Method': 'notifications/cancelled' }).then((one) => one.status === 202 && one.text === ''));

// The older ones.
for (const version of ['2025-11-25', '2025-06-18', '2025-03-26']) {
    const old = new Program(last.data.access_token, version);
    const first = await old.ask('initialize', { protocolVersion: version, capabilities: {}, clientInfo: { name: 'test', version: '1' } });
    is(`${version} initialize`, first.result?.protocolVersion === version && first.result.serverInfo.name && first.result.capabilities.tools && !first.result.resultType, first.text);
    is(`${version} initialized`, (await old.send({ jsonrpc: '2.0', method: 'notifications/initialized' }, { 'MCP-Protocol-Version': version })).status === 202);
    is(`${version} ping`, JSON.stringify((await old.ask('ping')).result) === '{}');
    const tools = await old.ask('tools/list');
    is(`${version} tools`, tools.result.tools.length === list.result.tools.length && tools.result.ttlMs === undefined);
    is(`${version} call`, (await old.use('list_servers')).no === false);
    is(`${version} knows no discover`, (await old.ask('server/discover')).error.code === -32601);
}
const ancient = new Program(last.data.access_token, '2024-11-05');
is('an even older one is offered another', (await ancient.ask('initialize', { protocolVersion: '2024-11-05' })).result.protocolVersion === '2025-11-25');
const old = new Program(last.data.access_token, '2025-03-26');
const many = await old.send([{ jsonrpc: '2.0', id: 1, method: 'ping' }, { jsonrpc: '2.0', id: 2, method: 'tools/list' }]);
is('several at once in March 2025', Array.isArray(many.data) && many.data.length === 2);
is('and not later', (await old.send([{ jsonrpc: '2.0', id: 1, method: 'ping' }], { 'MCP-Protocol-Version': '2025-11-25' })).status === 400);
is('without a version it is March 2025', (await old.send({ jsonrpc: '2.0', id: 1, method: 'ping' })).status === 200);

// What is no request at all.
for (const [what, body, status] of [['no JSON', '{', 400], ['a number', '7', 400], ['nothing', '', 400], ['no method', '{"jsonrpc":"2.0","id":1}', 400], ['id null', '{"jsonrpc":"2.0","id":null,"method":"ping"}', 400], ['params as a list', '{"jsonrpc":"2.0","id":1,"method":"ping","params":[1]}', 400], ['very deep', '{"jsonrpc":"2.0","id":1,"method":"ping","params":'.padEnd(5000, '{"a":') + '1' + '}'.repeat(991), 400]]) {
    const said = await program.send(body);
    is(`body: ${what}`, said.status === status, `${said.status} ${said.text}`);
}
is('huge body', [413, 400].includes((await program.send(JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'ping', params: { x: 'x'.repeat(3_000_000) } }))).status));
is('other kind of body', (await program.send('a=b', { 'Content-Type': 'application/x-www-form-urlencoded' })).status === 415);
is('page of somebody else', (await program.ask('tools/list', {}, { Origin: 'https://evil.example' })).status === 403);
is('page "null"', (await program.ask('tools/list', {}, { Origin: 'null' })).status === 403);
is('page of the panel', (await program.ask('tools/list', {}, { Origin: root })).status === 200);
is('no door for pages', !(await program.ask('tools/list')).headers.has('access-control-allow-origin'));

// Registration.
const reg = async (body) => (await (await post('/mcp/register', typeof body === 'string' ? body : JSON.stringify(body))).json()).error;
is('register http elsewhere', (await reg({ client_name: 'x', redirect_uris: ['http://example.com/cb'] })) === 'invalid_redirect_uri');
is('register own scheme', (await reg({ client_name: 'x', redirect_uris: ['evil://cb'] })) === 'invalid_redirect_uri');
is('register without a name', (await reg({ redirect_uris: ['http://localhost/cb'] })) === 'invalid_client_metadata');
await set(admin, { register: false });
is('register closed', (await post('/mcp/register', '{}')).status === 404 && !(await (await fetch(`${root}/mcp/server`)).json()).registration_endpoint);
await set(admin);
// A program with an address: never inside our own network.
for (const address of ['https://127.0.0.1/a', 'https://localhost/a', 'https://192.168.1.1/a', 'https://169.254.169.254/latest', 'https://[::1]/a', 'https://[::ffff:10.0.0.1]/a', 'http://example.com/a', 'https://0x7f.1/a', 'https://example.com/', 'https://example.com/a/../b', 'https://user@example.com/a', 'https://database/a']) {
    const said = await admin.go(sign.ask({ client_id: address }));
    is(`program at ${address}`, said.status >= 400 && !said.headers.get('location'), `${said.status}`);
}

// Signing out, and the switch.
await fetch(`${root}/mcp/revoke`, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: `token=${last.data.refresh_token}` });
is('signed out', (await program.ask('tools/list')).status === 401 && (await sign.refresh(last.data.refresh_token)).status === 400);
await sleep(0);
void settings;
end();
