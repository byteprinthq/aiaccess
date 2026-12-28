// The address itself: what it believes about a caller, a sign-in bent in every place, slow and many requests, and the switch.
import net from 'node:net';
import { Browser, end, is, Program, root, set, SignIn, sleep } from './panel.mjs';

const mine = '/api/client/extensions/aiaccess';
const admin = await new Browser().signIn('admin');
await set(admin);
const { hostname, port } = new URL(root);
const raw = (text, { wait = 4000, slow = 0 } = {}) => new Promise((done) => {
    let all = '';
    const line = net.connect(Number(port), hostname, async () => {
        if (!slow) return line.write(text);
        for (const one of text) { if (line.destroyed) return; line.write(one); await sleep(slow); }
    });
    line.on('data', (some) => { all += some; }).on('error', () => done(all)).on('close', () => done(all));
    setTimeout(() => { line.destroy(); done(all); }, wait);
});
const bearer = (token) => fetch(`${root}/mcp`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: `Bearer ${token}` }, body: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' });

// Nobody tells us who we are.
const names = await raw('GET /mcp/server HTTP/1.1\r\nHost: evil.example\r\nX-Forwarded-Host: evil.example\r\nX-Forwarded-Proto: https\r\nForwarded: host=evil.example\r\nConnection: close\r\n\r\n');
is('addresses come from the settings of the panel', names.includes('"issuer"') && !names.includes('evil.example'), names.slice(-600));
const closed = await raw('POST /mcp HTTP/1.1\r\nHost: evil.example\r\nX-Forwarded-Host: evil.example\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}');
is('also in the way to sign in', / 401 /.test(closed.split('\r\n')[0]) && !/evil/.test(closed), closed.slice(0, 600));

// A signed in browser is no program, a key of the panel no token.
is('cookies open nothing', (await admin.go('/mcp', { method: 'POST', json: { jsonrpc: '2.0', id: 1, method: 'tools/list' }, headers: { Accept: 'application/json, text/event-stream', Origin: root } })).status === 401);
const keyed = await admin.go('/api/client/account/api-keys', { method: 'POST', json: { description: 'review', allowed_ips: [] } });
const secret = keyed.data?.meta?.secret_token;
is('the panel made a key', secret, keyed.status);
is('it opens nothing here', (await bearer(`${keyed.data?.attributes?.identifier}${secret}`)).status === 401 && (await bearer(secret)).status === 401);
await admin.go(`/api/client/account/api-keys/${keyed.data?.attributes?.identifier}`, { method: 'DELETE' });
for (const method of ['GET', 'PUT', 'DELETE', 'PATCH', 'OPTIONS']) {
    const said = await fetch(`${root}/mcp`, { method, redirect: 'manual', headers: { Origin: 'https://evil.example', 'Access-Control-Request-Method': 'POST' } });
    is(`${method}: no door for pages`, !said.headers.has('access-control-allow-origin') && said.status < 500, said.status);
}

// The sign-in, bent in every place.
const sign = await (await new SignIn().discover()).register('Address');
const good = await sign.consent(admin, { level: 'work' });
is('the way without anything bent', good.values.code && good.values.state === sign.state && good.values.iss === root, good.back);
const head = (name) => good.page.headers.get(name) ?? '';
is('the page is not to be framed, kept or told on', /frame-ancestors 'none'/.test(head('content-security-policy')) && head('x-frame-options') === 'DENY' && /no-store/.test(head('cache-control')) && head('referrer-policy') === 'no-referrer');
for (const [what, more] of Object.entries({
    'another path': { redirect_uri: 'http://localhost:39111/other' }, 'a path behind it': { redirect_uri: 'http://localhost:39111/callback/../x' }, 'a user in it': { redirect_uri: 'http://localhost:39111@evil.example/callback' },
    'a part behind #': { redirect_uri: 'http://localhost:39111/callback#x' }, 'another name': { redirect_uri: 'http://localhost.evil.example:39111/callback' }, 'https instead': { redirect_uri: 'https://localhost:39111/callback' },
    'no challenge': { code_challenge: undefined }, 'plain': { code_challenge_method: 'plain' }, 'no method': { code_challenge_method: undefined }, 'an empty challenge': { code_challenge: '' }, 'a token at once': { response_type: 'token' },
    'another panel': { resource: 'https://other.example/mcp' }, 'an unknown program': { client_id: 'unknown' },
})) {
    const said = await admin.go(sign.ask(more));
    const to = said.headers.get('location') ?? '';
    is(`bent: ${what}`, !/name="ask"/.test(said.text) && !to.includes('evil') && !to.includes('code='), [said.status, to]);
}
is('two addresses at once', !/evil/.test((await admin.go(`${sign.ask()}&redirect_uri=${encodeURIComponent('https://evil.example/cb')}`)).headers.get('location') ?? ''));
const other = await (await new SignIn().discover()).register('Other');
is('a code is only for the program it was made for', (await sign.token({ grant_type: 'authorization_code', code: good.values.code, client_id: other.client, redirect_uri: sign.redirect, code_verifier: sign.verifier })).status === 400);
const again = await sign.consent(admin, { level: 'work' });
is('and only with the same address', (await sign.token({ grant_type: 'authorization_code', code: again.values.code, client_id: sign.client, redirect_uri: 'http://localhost:39111/other', code_verifier: sign.verifier })).status === 400);

// A form somebody else made.
const friend = await new Browser().signIn('friend');
const ask = /name="ask" value="([^"]+)"/.exec((await admin.go(sign.ask())).text)[1];
const token = /name="_token" value="([^"]+)"/.exec((await friend.go(sign.ask())).text)[1];
const form = (own, more = []) => [['_token', own], ['ask', ask], ['answer', 'yes'], ['level', 'work'], ['which', 'all'], ['days', '7'], ...more];
is('the question of another person is not to be answered', !/code=/.test((await friend.go('/mcp/authorize', { method: 'POST', form: form(token) })).headers.get('location') ?? ''));
const bare = await fetch(`${root}/mcp/authorize`, { method: 'POST', redirect: 'manual', headers: { 'Content-Type': 'application/x-www-form-urlencoded', Origin: 'https://evil.example', Cookie: [...admin.jar].map(([k, v]) => `${k}=${v}`).join('; ') }, body: new URLSearchParams(form('wrong')) });
is('nor without the word of the page', !/code=/.test(bare.headers.get('location') ?? ''), bare.status);

// The two ticks are only set in the panel, the second never without the first, and renewing brings neither.
const page = (await admin.go(sign.ask())).text;
const [own, now] = [/name="_token" value="([^"]+)"/.exec(page)[1], /name="ask" value="([^"]+)"/.exec(page)[1]];
is('the page has no ticks', !/lifted|shell/.test(page));
const forced = await admin.go('/mcp/authorize', { method: 'POST', form: [...form(own, [['lifted', '1'], ['shell', '1']]).filter(([key]) => key !== 'ask'), ['ask', now]] });
let pair = (await sign.trade(new URL(forced.headers.get('location')).searchParams.get('code'))).data;
const newest = async () => (await admin.go(mine)).data.connections.filter((one) => one.state === 'open' && one.name === 'Address').at(0);
const mark = await newest();
is('a made up form does not bring them', mark && !mark.lifted && !mark.shell, mark);
const change = async (json) => {
    const said = await admin.go(`${mine}/connections/${mark.id}`, { method: 'PUT', json: { level: 'work', servers: null, off: [], ips: [], ...json } });
    if (said.status !== 200) throw new Error(`change of the connection: ${said.status} ${said.text.slice(0, 300)}`);
};
await change({ lifted: false, shell: true });
is('the second does not count alone', !(await newest()).shell);
await change({ lifted: true, shell: true });
is('both by the person', (await newest()).lifted && (await newest()).shell);
await change({ lifted: false, shell: true });
is('without the first the second is gone', !(await newest()).shell);
await change({ lifted: true });
is('and does not come back with the first', (await newest()).lifted && !(await newest()).shell);
await change({ lifted: false });
pair = (await sign.token({ grant_type: 'refresh_token', refresh_token: pair.refresh_token, client_id: sign.client, scope: 'everything panel lifted shell' })).data;
is('renewing brings nothing', !(await newest()).lifted && !(await newest()).shell && (await newest()).level === 'work', pair);
is('a program does not reach the page of the connection', (await fetch(`${root}${mine}/connections/${mark.id}`, { method: 'PUT', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${pair.access_token}` }, body: JSON.stringify({ level: 'panel', servers: null, off: [], lifted: true, shell: true }) })).status === 401);

// A name that wants to be something else.
for (const name of ['<img src=x onerror=alert(1)>', 'Claude\u202e edoC', 'Admin panel\n\nPress yes', 'x'.repeat(5000)]) {
    const liar = await (await new SignIn().discover()).register(name);
    const shown = liar.client ? (await admin.go(liar.ask())).text : 'localhost';
    is(`a name: ${JSON.stringify(name).slice(0, 40)}`, !shown.includes('<img src=x') && !shown.includes('\u202e') && !shown.includes('x'.repeat(300)) && shown.includes('localhost'));
}

// An old word for renewing, long after its first use, ends the whole connection.
pair = (await sign.trade((await sign.consent(admin, { level: 'look' })).values.code)).data;
const next = (await sign.refresh(pair.refresh_token)).data;
is('renewed', next?.access_token && next.refresh_token !== pair.refresh_token);
await sleep(22_000);
is('an old one is refused', (await sign.refresh(pair.refresh_token)).status === 400);
is('and ends what it belonged to', (await bearer(next.access_token)).status === 401);

// Letter by letter, forty at once: the panel answers others all the same.
const crawl = Array.from({ length: 40 }, () => raw(`POST /mcp HTTP/1.1\r\nHost: ${hostname}\r\nContent-Type: application/json\r\nContent-Length: 5000\r\n\r\n${'x'.repeat(200)}`, { wait: 9000, slow: 40 }));
await sleep(3000);
const at = Date.now();
is('the panel still answers', (await admin.go(mine)).status === 200 && Date.now() - at < 5000, Date.now() - at);
await Promise.all(crawl);

// Off: nothing answers, for nobody.
const live = new Program((await sign.trade((await sign.consent(admin, { level: 'work' })).values.code)).data.access_token);
is('on', !(await live.use('list_servers')).no);
const dots = new Set();
for (const path of ['/.well-known/oauth-authorization-server', '/.well-known/oauth-authorization-server/mcp', '/.well-known/oauth-protected-resource/mcp']) if ((await fetch(root + path)).status === 403) dots.add(path);
await set(admin, { on: false });
for (const [method, path] of [['POST', '/mcp'], ['GET', '/mcp'], ['GET', '/mcp/server'], ['GET', '/mcp/resource'], ['POST', '/mcp/token'], ['POST', '/mcp/register'], ['POST', '/mcp/revoke'], ['GET', sign.ask()], ['GET', '/.well-known/oauth-authorization-server/mcp'], ['GET', '/.well-known/oauth-protected-resource/mcp']]) {
    const said = await fetch(root + path, { method, redirect: 'manual', headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${live.token}` } });
    // Many web servers close every address that begins with a dot, switched on or off; then the panel is never asked.
    const closed = path.startsWith('/.well-known/') && said.status === 403 && dots.has(path);
    is(`off: ${method} ${path.slice(0, 40)}`, said.status === 404 || closed, said.status);
}
is('off for a guest, not even the way to sign in', (await fetch(root + sign.ask(), { redirect: 'manual' })).status === 404);
is('off for somebody signed in', (await admin.go(sign.ask())).status === 404);
await set(admin);
const flood = await Promise.all(Array.from({ length: 60 }, (_, n) => fetch(`${root}/mcp/register`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ client_name: `Flood ${n}`, redirect_uris: ['http://localhost/cb'] }) }).then((one) => one.status)));
is('a flood of programs is slowed down', flood.includes(429), flood.join());
end();
