// Three real tasks on a real Minecraft server (Paper), only with the tools an AI program has: why it does not start, a plugin through
// Market, settings with the way back. Logs, Market and Config have to be installed. It downloads Paper and one plugin.
// Mojang's licence is accepted by whoever runs this test, for this test server; AI access itself refuses to do it.
import { Browser, clearWaiting, eager, end, is, Program, set, SignIn, sleep } from './panel.mjs';

const admin = await new Browser().signIn('admin');
await set(admin);
await clearWaiting(admin);
const sign = await (await new SignIn().discover()).register('Real tasks');
const said = await sign.consent(admin, { level: 'panel' });
const program = new Program((await sign.trade(said.values.code)).data.access_token);
// The person sits at the panel and presses for what the program asks. What had to wait is counted.
let pressed = 0;
const person = eager(program, { go: (...all) => { pressed += /press$/.test(all[0]) ? 1 : 0; return admin.go(...all); } });
const ai = person;
const inside = (text) => JSON.parse(text.slice(text.indexOf('{'), text.lastIndexOf('}') + 1));
const step = (text) => /step ([0-9a-f-]{36})/.exec(text)?.[1];
const tell = (what, text) => console.log(`-- ${what}: ${text.replace(/\s+/g, ' ').slice(0, 330)}`);
const until = async (what, look, seconds) => {
    for (let n = 0; n < seconds / 3; n++) {
        if (await look()) return true;
        await sleep(3000);
    }
    is(what, false, 'too long');
    return false;
};

let server = JSON.parse((await ai.use('list_servers')).text).servers.find((one) => one.name === 'Real Paper')?.id;
if (!server) {
    const egg = inside((await ai.use('panel_look', { what: 'eggs', search: 'Paper' })).text).eggs.find((one) => one.name === 'Paper');
    const port = inside((await ai.use('panel_look', { what: 'ports', id: 1 })).text).ports.find((one) => !one.server_id && !one.assigned);
    const made = await ai.use('panel_server', { action: 'make', name: 'Real Paper', owner: 1, egg: egg.id, memory: 2048, disk: 3000, allocation: port.id, backups: 2 });
    is('made by the program', !made.no, made.text);
    await until('installed', async () => (server = JSON.parse((await ai.use('list_servers')).text).servers.find((one) => one.name === 'Real Paper')?.id) && !(await ai.use('list_files', { server, folder: '' })).no && (await ai.use('list_files', { server, folder: '' })).text.includes('server.jar'), 240);
}
const use = (name, args = {}) => ai.use(name, { server, ...args });
const state = async () => JSON.parse((await use('look_at_server')).text).state;
const settings = inside((await use('read_settings')).text);
tell('images', JSON.stringify(settings.images ?? settings).slice(0, 600));

// What went wrong here: somebody chose an old Java. The licence is the tester's own yes.
await admin.go(`/api/client/servers/${server}/files/write?file=eula.txt`, { method: 'POST', headers: { 'Content-Type': 'text/plain' }, form: { eula: 'true' } });
const images = Object.values(settings.images ?? {}).map((one) => (typeof one === 'string' ? one : one.image)).filter(Boolean);
const old = images.find((one) => /java_?(8|11)\b/.test(one)) ?? images.at(-1);
await use('power', { action: 'stop' });
await use('change_settings', { image: old });

// 1. Why does it not start?
const first = await use('power', { action: 'start' });
tell('start', first.text);
await sleep(12000);
is('1. it does not run', (await state()) !== 'running', await state());
const found = await use('logs_check');
const console_ = await use('read_console');
tell('logs_check', found.text.slice(200));
tell('console', console_.text.slice(-700));
const need = /class file version (\d+)|Java (\d+)/i.exec(console_.text);
const java = need?.[1] ? Number(need[1]) - 44 : Number(need?.[2] ?? 0);
is('1. the console names the reason', java >= 17, console_.text.slice(-500));
const right = images.find((one) => new RegExp(`java_?${java}\\b`).test(one)) ?? images.find((one) => /java_?(21|25)\b/.test(one));
const change = await use('change_settings', { image: right });
is('1. repaired', !change.no, change.text);
await use('power', { action: 'start' });
await until('1. runs', async () => /Done \(/.test((await use('read_console')).text), 240);
is('1. runs now', (await state()) === 'running');

// 2. A plugin through Market. One left over from a run that broke off goes first.
const left = (await admin.go(`/api/client/servers/${server}/files/list?directory=/plugins`)).data?.data?.map((one) => one.attributes.name).filter((one) => /^chunky.*\.jar$/i.test(one)) ?? [];
if (left.length) await admin.go(`/api/client/servers/${server}/files/delete`, { method: 'POST', json: { root: '/plugins', files: left } });
const list = inside((await use('market_search', { source: 'modrinth', type: 'plugin', q: 'chunky' })).text);
tell('search', JSON.stringify(list));
const hit = (list.results ?? list.projects ?? list.found ?? Object.values(list).find(Array.isArray))[0];
const items = [{ source: 'modrinth', project: hit.id ?? hit.project, type: 'plugin' }];
const plan = await use('market_plan', { items });
tell('plan', plan.text.slice(200));
const key = /"key": "([0-9a-zA-Z]{64})"/.exec(plan.text)?.[1];
is('2. planned', !!key, plan.text.slice(0, 600));
const install = await use('market_install', { items, key });
is('2. begun', !install.no, install.text);
const change2 = /"id": "([0-9a-f-]{36})"/.exec(install.text)?.[1];
let last = '';
await until('2. through', async () => /"status": "(done|failed|waits|undone)"/.test((last = (await use('market_change', { change: change2 })).text)), 90);
is('2. installed', /"status": "done"/.test(last), last.slice(0, 500));
await use('power', { action: 'restart' });
await sleep(6000);
await until('2. up again', async () => (await state()) === 'running' && /Done \(/.test((await use('read_console')).text.split('Starting minecraft server').at(-1)), 200);
const plugins = await use('send_command', { command: 'plugins', wait: 4 });
is('2. the game has loaded it', /chunky/i.test(plugins.text), plugins.text);

// 3. Settings by name, and the way back.
const read = inside((await use('config_read', { game: 'minecraft-java', path: 'server.properties' })).text);
const file = async () => (await use('read_file', { path: 'server.properties' })).text;
const before = await file();
const far = /view-distance=6/.test(before) ? '7' : '6', many = /max-players=12/.test(before) ? '14' : '12';
const set3 = await use('config_change', { game: 'minecraft-java', path: 'server.properties', hash: read.hash, values: [{ key: 'view-distance', value: far }, { key: 'max-players', value: many }] });
is('3. changed', !set3.no && (await file()).includes(`view-distance=${far}`) && (await file()).includes(`max-players=${many}`), set3.text);
const back = await ai.use('take_back', { step: step(set3.text) });
is('3. taken back after the press', (await file()).replace(/marked \w+|--- \w+ /g, '') === before.replace(/marked \w+|--- \w+ /g, ''), back.text);
const risky = await program.use('config_change', { server, game: 'minecraft-java', path: 'server.properties', hash: read.hash, values: [{ key: 'online-mode', value: 'false' }] });
is('3. switching off the check of the players waits', /has not happened/.test(risky.text), risky.text);
const gone = await ai.use('take_back', { step: step(install.text) });
is('2. the plugin taken back after the press', !gone.no, gone.text);
tell('presses of the person', String(pressed));
await use('power', { action: 'stop' });
is('stopped', (await state()) !== 'running');
end();
