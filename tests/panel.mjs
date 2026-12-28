// What a browser and a program do with a panel, without any library. Used by the other tests.
import { createHash, randomBytes } from 'node:crypto';

export const root = process.env.PANEL ?? 'http://localhost:58420';
export const word = process.env.PANEL_PASSWORD ?? '';

let count = 0;
let wrong = 0;
export const is = (what, good, seen = '') => {
    count++;
    if (!good) {
        wrong++;
        console.log(`WRONG  ${what}  ${typeof seen === 'string' ? seen : JSON.stringify(seen)}`.slice(0, 900));
    }
};
export const end = () => {
    console.log(`${count} checks, ${wrong} wrong`);
    process.exitCode = wrong ? 1 : 0;
};

/** One browser with its cookies. */
export class Browser {
    jar = new Map();
    async go(path, { method = 'GET', json, form, body: text0, headers = {} } = {}) {
        const all = { Accept: 'application/json', Cookie: [...this.jar].map(([k, v]) => `${k}=${v}`).join('; '), Referer: `${root}/`, ...headers };
        if (this.jar.has('XSRF-TOKEN')) all['X-XSRF-TOKEN'] = decodeURIComponent(this.jar.get('XSRF-TOKEN'));
        let body = text0;
        if (json !== undefined) { all['Content-Type'] = 'application/json'; body = JSON.stringify(json); }
        if (form) { all['Content-Type'] = 'application/x-www-form-urlencoded'; body = new URLSearchParams(form).toString(); }
        const said = await fetch(path.startsWith('http') ? path : root + path, { method, headers: all, body, redirect: 'manual' });
        for (const one of said.headers.getSetCookie()) {
            const [, k, v] = /^([^=]+)=([^;]*)/.exec(one);
            this.jar.set(k, v);
        }
        const text = await said.text();
        let data = null;
        try { data = JSON.parse(text); } catch {}
        return { status: said.status, headers: said.headers, text, data };
    }
    async signIn(user) {
        await this.go('/sanctum/csrf-cookie');
        const said = await this.go('/auth/login', { method: 'POST', json: { user, password: word } });
        if (said.status !== 200) throw new Error(`sign-in: ${said.status} ${said.text.slice(0, 300)}`);
        return this;
    }
}

const from64 = (bytes) => bytes.toString('base64url');

/** The part of a program that signs in: metadata, registration, PKCE, code, tokens. */
export class SignIn {
    redirect = 'http://localhost:39111/callback';
    verifier = from64(randomBytes(32));
    state = from64(randomBytes(12));
    async discover() {
        const first = await fetch(`${root}/mcp`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
        const at = /resource_metadata="([^"]+)"/.exec(first.headers.get('www-authenticate') ?? '')?.[1];
        this.resource = await (await fetch(at)).json();
        this.server = await (await fetch(`${root}/mcp/server`)).json();
        return this;
    }
    async register(name = 'Test program', redirects = [this.redirect]) {
        const said = await fetch(this.server.registration_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ client_name: name, redirect_uris: redirects, token_endpoint_auth_method: 'none' }) });
        this.client = (await said.json()).client_id;
        return this;
    }
    ask(more = {}) {
        const all = { response_type: 'code', client_id: this.client, redirect_uri: this.redirect, code_challenge: from64(createHash('sha256').update(this.verifier).digest()), code_challenge_method: 'S256', state: this.state, scope: 'work', resource: `${root}/mcp`, ...more };
        return `/mcp/authorize?${new URLSearchParams(Object.entries(all).filter(([, v]) => v !== undefined))}`;
    }
    /** The person reads the page and presses. */
    async consent(browser, choice = {}, more = {}) {
        const page = await browser.go(this.ask(more));
        const ask = /name="ask" value="([^"]+)"/.exec(page.text)?.[1];
        if (!ask) return { page };
        const form = [['_token', /name="_token" value="([^"]+)"/.exec(page.text)[1]], ['ask', ask], ['answer', choice.answer ?? 'yes'], ['level', choice.level ?? 'work'], ['which', choice.servers ? 'some' : 'all'], ['days', '7'],
            ...(choice.servers ?? []).map((one) => ['servers[]', one]), ...[...page.text.matchAll(/name="kinds\[\]" value="([^"]+)"/g)].map((m) => m[1]).filter((one) => !(choice.off ?? []).includes(one)).map((one) => ['kinds[]', one])];
        const said = await browser.go('/mcp/authorize', { method: 'POST', form });
        const back = said.headers.get('location');
        return { page, form, said, back, values: back ? Object.fromEntries(new URL(back).searchParams) : {} };
    }
    async token(fields) {
        const said = await fetch(`${root}/mcp/token`, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(fields) });
        return { status: said.status, data: await said.json().catch(() => null), headers: said.headers };
    }
    trade(code, more = {}) {
        return this.token({ grant_type: 'authorization_code', code, client_id: this.client, redirect_uri: this.redirect, code_verifier: this.verifier, resource: `${root}/mcp`, ...more });
    }
    refresh(token, more = {}) {
        return this.token({ grant_type: 'refresh_token', refresh_token: token, client_id: this.client, resource: `${root}/mcp`, ...more });
    }
}

const NOW = '2026-07-28';

/** A program that speaks the protocol. `version` picks the revision. */
export class Program {
    id = 0;
    constructor(token, version = NOW) {
        // Without this, a sign-in that failed looks like a guard that holds.
        if (!token) throw new Error('this program is not signed in');
        this.token = token;
        this.version = version;
    }
    async send(body, headers = {}) {
        const said = await fetch(`${root}/mcp`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...(this.token ? { Authorization: `Bearer ${this.token}` } : {}), ...headers }, body: typeof body === 'string' ? body : JSON.stringify(body) });
        const text = await said.text();
        let data = null;
        try { data = JSON.parse(text); } catch {}
        return { status: said.status, headers: said.headers, text, data, result: data?.result, error: data?.error };
    }
    ask(method, params = {}, headers = {}) {
        const modern = this.version === NOW;
        const name = params.name ?? params.uri;
        return this.send({ jsonrpc: '2.0', id: ++this.id, method, params: modern ? { ...params, _meta: { 'io.modelcontextprotocol/protocolVersion': NOW, 'io.modelcontextprotocol/clientCapabilities': {}, 'io.modelcontextprotocol/clientInfo': { name: 'test', version: '1' } } } : params },
            { ...(method === 'initialize' ? {} : { 'MCP-Protocol-Version': this.version }), ...(modern ? { 'Mcp-Method': method, ...(name ? { 'Mcp-Name': name } : {}) } : {}), ...headers });
    }
    async tools() {
        return (await this.ask('tools/list')).result.tools;
    }
    /** A tool: its text, and whether it said no. */
    async use(name, args = {}) {
        const said = await this.ask('tools/call', { name, arguments: args });
        // Not signed in any more is not the same as refused. Who tests that has to say so.
        if (said.status === 401) throw new Error(`signed out: ${name}`);
        return { text: said.result?.content?.[0]?.text ?? JSON.stringify(said.error ?? said.text), no: said.result ? said.result.isError : true, status: said.status };
    }
}

export const settings = { on: true, panel: true, keys: true, register: true, level: 'everything', who: 'all', people: [], patterns: [], per_minute: 600, at_once: 5, whole: 10, connections: 50, days: 90, keep: 30 };
export const set = async (admin, more = {}) => {
    const said = await admin.go('/api/admin/extensions/aiaccess', { method: 'PUT', json: { ...settings, ...more } });
    if (said.status !== 200) throw new Error(`settings: ${said.status} ${said.text.slice(0, 400)}`);
    return said.data;
};
export const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
/** Says no to everything that still waits, so that one test does not stand in the way of the next. */
export const clearWaiting = async (browser) => {
    for (const one of (await browser.go('/api/client/extensions/aiaccess')).data.waiting) await browser.go(`/api/client/extensions/aiaccess/steps/${one.id}/refuse`, { method: 'POST' });
};

/** Whether a step waits for the person, and the press itself, as the page does it. */
export const waits = (said) => /has not happened/.test(said.text);
export const press = async (browser, said) => {
    const id = /the id ([0-9a-f-]{36})/.exec(said.text)?.[1];
    return id ? (await browser.go(`/api/client/extensions/aiaccess/steps/${id}/press`, { method: 'POST' })).data : null;
};
/** A program whose person presses for everything it asks: what comes back is what came out. */
export const eager = (ai, browser) => ({
    tools: () => ai.tools(),
    use: async (name, args) => {
        const said = await ai.use(name, args);
        if (!waits(said)) return said;
        const done = await press(browser, said);
        const step = await ai.use('check_step', { step: done?.id });
        return { no: done?.state !== 'done', text: `${step.text}\nstep ${done?.id}` };
    },
});
