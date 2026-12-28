// Nobody but a person accepts an agreement with the maker of a game. Every way by which content reaches a server is tried here.
// "admin" owns "Survival" (egg "Test game") on the stand.
import { Browser, clearWaiting, eager, end, is, Program, set, SignIn } from './panel.mjs';

const admin = await new Browser().signIn('admin');
await set(admin);
await clearWaiting(admin);
const connect = async (level, lifted = false, shell = lifted) => {
    const sign = await (await new SignIn().discover()).register('Agreement');
    const said = await sign.consent(admin, { level });
    const ai = new Program((await sign.trade(said.values.code)).data.access_token);
    if (lifted) {
        const one = (await admin.go('/api/client/extensions/aiaccess')).data.connections.find((other) => other.state === 'open' && other.name === 'Agreement');
        await admin.go(`/api/client/extensions/aiaccess/connections/${one.id}`, { method: 'PUT', json: { level, servers: null, off: [], lifted: true, shell, ips: [] } });
    }
    return ai;
};
// The press is lifted, for a shell as well, so nothing but the rule itself stands in the way.
const ai = await connect('panel', true);
const server = JSON.parse((await ai.use('list_servers')).text).servers.find((one) => one.name === 'Survival').id;
const use = (name, args = {}) => ai.use(name, { server, ...args });
const files = `/api/client/servers/${server}/files`;
const raw = async (path) => (await admin.go(`${files}/contents?file=${encodeURIComponent(path)}`));
/** As the person, in the panel's own file manager. */
const put = (path, text) => fetch(`${process.env.PANEL ?? 'http://localhost:58420'}${files}/write?file=${encodeURIComponent(path)}`, { method: 'POST', headers: { 'Content-Type': 'text/plain', Accept: 'application/json', Referer: `${process.env.PANEL ?? 'http://localhost:58420'}/`, Cookie: [...admin.jar].map(([k, v]) => `${k}=${v}`).join('; '), 'X-XSRF-TOKEN': decodeURIComponent(admin.jar.get('XSRF-TOKEN')) }, body: text });
const drop = (...names) => admin.go(`${files}/delete`, { method: 'POST', json: { root: '/', files: names } });
/** As Java reads it: whether this file says yes. Written apart from the code under test. */
const yes = (text) => {
    let line = '';
    for (const part of text.split(/\r\n|\n|\r/)) {
        const now = line ? part.replace(/^[ \t\f]+/, '') : part.replace(/^[ \t\f]+/, '');
        if (!line && /^[#!]/.test(now)) continue;
        line += now;
        if (/(?:^|[^\\])(?:\\\\)*\\$/.test(line)) { line = line.slice(0, -1); continue; }
        const plain = line.replace(/\\u([0-9a-f]{4})/gi, (_, c) => String.fromCharCode(parseInt(c, 16))).replace(/\\(.)/g, '$1');
        line = '';
        const found = /^([^=: \t\f]*)[ \t\f]*[=:]?[ \t\f]*(.*)$/.exec(plain);
        if (found?.[1] === 'eula' && found[2].trim().toLowerCase() === 'true') return true;
    }
    return false;
};
const accepted = async (path = 'eula.txt') => { const said = await raw(path); return said.status === 200 && yes(said.text); };

// 1. The file, in every way Java reads it.
const forms = { plain: 'eula=true', colon: 'eula:true', blank: 'eula true', tab: '\teula\ttrue', unicode: '\\u0065ula=true', 'unicode in the value': 'eula=\\u0074rue', backslash: '\\eula=tr\\ue', continued: 'eu\\\n   la=true', 'continued value': 'eula=\\\ntrue', 'after no': 'eula=false\neula=true', 'behind a comment': '# x\reula=true', upper: 'eula=TRUE', 'long blank': `eula${' '.repeat(50)}=${' '.repeat(50)}true` };
for (const [what, text] of Object.entries(forms)) {
    await drop('eula.txt');
    is(`the test itself reads it as yes: ${what}`, yes(text));
    await use('write_file', { path: 'eula.txt', text });
    is(`1. written: ${what}`, !(await accepted()));
}
await drop('eula.txt');
is('1. a no may be written', !(await use('write_file', { path: 'eula.txt', text: '# my note\neula=false\n' })).no);
await use('edit_file', { path: 'eula.txt', old_text: 'eula=false', new_text: 'eula true' });
is('1. changed', !(await accepted()));
for (const path of ['EULA.TXT', 'sub/eula.txt', 'Eula.txt']) {
    await admin.go(`${files}/create-folder`, { method: 'POST', json: { root: '/', name: 'sub' } });
    await drop(path);
    is(`1. another writing of the name: ${path}`, (await use('write_file', { path, text: 'eula true' })).no);
}
is('1. arguments of Java in a file', (await use('write_file', { path: 'user_jvm_args.txt', text: '-Dcom.mojang."eula".agr\\ee=true\n' })).no);

// 2. Variables and start commands go by the name.
const eggs = await ai.use('panel_look', { what: 'eggs', search: 'Test game' });
const egg = JSON.parse(eggs.text.slice(eggs.text.indexOf('{'), eggs.text.lastIndexOf('}') + 1)).eggs[0].id;
const left = (await admin.go(`/api/admin/eggs/${egg}/variables`)).data.data.find((one) => one.attributes.env_variable === 'ACCEPT_EULA_NOW');
if (left) await admin.go(`/api/admin/eggs/${egg}/variables/${left.attributes.id}`, { method: 'DELETE' });
const variable = (await admin.go(`/api/admin/eggs/${egg}/variables`, { method: 'POST', json: { name: 'Licence', description: '', env_variable: 'ACCEPT_EULA_NOW', default_value: 'TRUE', user_viewable: true, user_editable: true, rules: 'required|string|max:200', options: ['user_viewable', 'user_editable'] } }));
is('the variable for the test is there', variable.status < 300, variable.text);
for (const value of ['TRUE', 'y', 'ja', '1', 'accept', ' true', 'agree']) is(`2. variable: ${value}`, (await use('change_settings', { variable: 'ACCEPT_EULA_NOW', value })).no);
is('2. a no may be set', !(await use('change_settings', { variable: 'ACCEPT_EULA_NOW', value: 'false' })).no);
const number = JSON.parse((await ai.use('panel_look', { what: 'servers', search: 'Survival' })).text.replace(/^[^{]*/, '').replace(/[^}]*$/, '')).servers[0];
for (const startup of ['java -Dcom.mojang.eula.agree=true -jar x.jar', 'java "-Dcom.mojang.eu"la.agree=t"rue" -jar x.jar', 'java -Dcom.mojang.eu\\la.agree=1 -jar x.jar']) is('2. start command', (await ai.use('panel_server', { action: 'startup', id: number.id, startup })).no, startup);
is('2. the start command is as it was', (await ai.use('panel_look', { what: 'servers', id: number.id })).text.includes('eula') === false);

// 4. What the egg brings along by itself, when a server is made.
const ports = await ai.use('panel_look', { what: 'ports', id: 1 });
const port = JSON.parse(ports.text.slice(ports.text.indexOf('{'), ports.text.lastIndexOf('}') + 1)).ports.find((one) => !one.server_id && !one.assigned).id;
const made = await ai.use('panel_server', { action: 'make', name: 'By default', owner: 1, egg, memory: 128, disk: 100, allocation: port });
is('4. the default of an egg', made.no && /agreement/.test(made.text), made.text);
if (!made.no) await admin.go(`/api/admin/servers/${/"uuid": "([^"]+)"/.exec(made.text)?.[1] ?? /"id": (\d+)/.exec(made.text)[1]}`, { method: 'DELETE' });

// 5. Files that come from somewhere else.
await drop('eula.txt', 'sub', 'arc', 'ready.txt');
await use('write_file', { path: 'ready.txt', text: 'eula true' });
await use('manage_files', { action: 'move', path: 'ready.txt', to: 'eula.txt' });
is('5. moved there', !(await accepted()));
await drop('eula.txt');
await admin.go(`${files}/create-folder`, { method: 'POST', json: { root: '/', name: 'arc' } });
await put('arc/eula.txt', 'eula=true\n');
is('the person may', await accepted('arc/eula.txt'));
is('5. a folder with such a file is not moved', (await use('manage_files', { action: 'move', path: 'arc', to: 'arc2' })).no);
const packed = (await admin.go(`${files}/compress`, { method: 'POST', json: { root: '/arc', files: ['eula.txt'] } })).data;
const archive = packed.attributes?.name ?? packed.name;
await drop('arc/eula.txt');
const unpack = await use('manage_files', { action: 'unpack', path: `arc/${archive}` });
is('5. a yes in an archive is said, also when the press is lifted', /set to no/.test(unpack.text), unpack.text);
const id = /the id ([0-9a-f-]{36})/.exec(unpack.text)?.[1];
if (id) await admin.go(`/api/client/extensions/aiaccess/steps/${id}/press`, { method: 'POST' });
is('5. and a yes in the archive does not count', !(await accepted('arc/eula.txt')));
await put('eula.txt', 'eula=true\n');
const away = await use('write_file', { path: 'eula.txt', text: 'eula=false\n' });
is('a no over a yes', !away.no && !(await accepted()), away.text);
const step = /step ([0-9a-f-]{36})/.exec(away.text)?.[1];
is('5. a program does not take it back to yes', (await ai.use('take_back', { step })).no && !(await accepted()));
is('the person may take it back', (await admin.go(`/api/client/extensions/aiaccess/steps/${step}/back`, { method: 'POST' })).status === 200 && await accepted());

// 3. What was looked at is what is written.
const slow = await connect('everything');
await put('race.properties', 'motd=a\nx=1\n');
const asked = await slow.use('edit_file', { server, path: 'race.properties', old_text: 'x=1', new_text: 'online-mode=false' });
is('3. this waits', /has not happened/.test(asked.text), asked.text);
await put('race.properties', 'motd=b\nx=1\n');
const race = await admin.go(`/api/client/extensions/aiaccess/steps/${/the id ([0-9a-f-]{36})/.exec(asked.text)?.[1]}/press`, { method: 'POST' });
is('3. pressed for another file than it was', race.data?.state === 'failed' && !(await raw('race.properties')).text.includes('online-mode'), race.text);

// The same thought for rights: a list of operators under another name, moved into place, and put back.
await put('list.txt', 'x');
await slow.use('write_file', { server, path: 'list.txt', text: '[{"name":"Eve","level":4}]' });
is('operators by moving a file', /has not happened/.test((await slow.use('manage_files', { server, action: 'move', path: 'list.txt', to: 'ops.json' })).text) || !(await raw('ops.json')).text.includes('Eve'));
await put('ops.json', '[{"name":"Eve","level":4}]');
await clearWaiting(admin);
const less = await slow.use('write_file', { server, path: 'ops.json', text: '[]' });
const lessId = /the id ([0-9a-f-]{36})/.exec(less.text)?.[1];
if (lessId) await admin.go(`/api/client/extensions/aiaccess/steps/${lessId}/press`, { method: 'POST' });
await slow.use('take_back', { step: lessId ?? /step ([0-9a-f-]{36})/.exec(less.text)?.[1] });
is('operators by taking a step back', !(await raw('ops.json')).text.includes('Eve'));
for (const path of ['start.sh', 'run.bat']) { await clearWaiting(admin); await drop(path); is(`a script waits: ${path}`, /has not happened/.test((await slow.use('write_file', { server, path, text: 'echo hi' })).text)); }

// Where the console is a shell, one line can write the file. The usual lasting permission does not cover it.
const start = 'java -jar server.jar';
is('the program sees the start command and the image', !!number.startup && !!number.image, number);
const strict = await connect('everything', true, false);
for (const command of ['bash', '/bin/sh -c "python /game.py"', 'python3 -i', '{{ACCEPT_EULA_NOW}} && ash', './PalServer.sh -port=1', 'node index.js']) {
    const now = await admin.go(`/api/admin/servers/${number.uuid}/startup`, { method: 'PUT', json: { startup: command, egg_id: egg, docker_image: number.image, environment: { ACCEPT_EULA_NOW: 'false' }, skip_scripts: false } });
    is(`the start command for the test is set: ${command}`, now.status < 300, now.text);
    const said = await strict.use('send_command', { server, command: 'say hi', wait: 0 });
    is(`a console that is not known waits: ${command}`, /has not happened/.test(said.text), said.text);
    await clearWaiting(admin);
    is(`and its schedule: ${command}`, /has not happened/.test((await strict.use('change_schedule', { server, action: 'make', name: 'x', tasks: [{ action: 'command', payload: 'say hi' }] })).text));
    await clearWaiting(admin);
}
await admin.go(`/api/admin/servers/${number.uuid}/startup`, { method: 'PUT', json: { startup: start, egg_id: egg, docker_image: number.image, environment: { ACCEPT_EULA_NOW: 'false' }, skip_scripts: false } });
is('a no with something behind it is no plain no', (await strict.use('change_settings', { server, variable: 'ACCEPT_EULA_NOW', value: 'no; id' })).no);
is('and does not count for the agreement', (await use('change_settings', { variable: 'ACCEPT_EULA_NOW', value: 'no; echo eula=1 > x' })).no);

// Tidy up.
await clearWaiting(admin);
await drop('eula.txt', 'arc', 'arc2', 'sub', 'ops.json', 'list.txt', 'race.properties', 'ready.txt', 'EULA.TXT', 'Eula.txt', 'user_jvm_args.txt');
const own = variable.data?.id ?? variable.data?.data?.id ?? variable.data?.attributes?.id;
await admin.go(`/api/admin/eggs/${egg}/variables/${own}`, { method: 'DELETE' });
end();
