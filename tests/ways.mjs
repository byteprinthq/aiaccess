// Ways beside the main road: taking back, moving, a console that was started with something else, schedules a person made, rules of the panel.
// "admin" owns "Survival" (egg "Test game") on the stand. Needs docker for the two settings no page of a program can reach.
import { execFileSync } from 'node:child_process';
import { Browser, clearWaiting, end, is, Program, root, set, SignIn, sleep } from './panel.mjs';

const mine = '/api/client/extensions/aiaccess';
const admin = await new Browser().signIn('admin');
await set(admin);
await clearWaiting(admin);
const connect = async (level, lifted = false, shell = lifted) => {
    const sign = await (await new SignIn().discover()).register(`Ways ${level}`);
    const said = await sign.consent(admin, { level });
    const ai = new Program((await sign.trade(said.values.code)).data.access_token);
    if (lifted) {
        const one = (await admin.go(mine)).data.connections.find((other) => other.state === 'open' && other.name === `Ways ${level}`);
        await admin.go(`${mine}/connections/${one.id}`, { method: 'PUT', json: { level, servers: null, off: [], lifted: true, shell, ips: [] } });
    }
    return ai;
};
const panel = await connect('panel');
const ai = await connect('everything');
const server = JSON.parse((await ai.use('list_servers')).text).servers.find((one) => one.name === 'Survival').id;
const use = (name, args = {}) => ai.use(name, { server, ...args });
const base = `/api/client/servers/${server}`;
const files = `${base}/files`;
const raw = async (path) => (await admin.go(`${files}/contents?file=${encodeURIComponent(path)}`)).text;
const put = (path, text) => fetch(`${root}${files}/write?file=${encodeURIComponent(path)}`, { method: 'POST', headers: { 'Content-Type': 'text/plain', Accept: 'application/json', Referer: `${root}/`, Cookie: [...admin.jar].map(([k, v]) => `${k}=${v}`).join('; '), 'X-XSRF-TOKEN': decodeURIComponent(admin.jar.get('XSRF-TOKEN')) }, body: text });
const drop = (...names) => admin.go(`${files}/delete`, { method: 'POST', json: { root: '/', files: names } });
const folder = (name) => admin.go(`${files}/create-folder`, { method: 'POST', json: { root: '/', name } });
const waits = (said) => /has not happened/.test(said.text);
const stepOf = (said) => /step ([0-9a-f-]{36})/.exec(said.text)?.[1];
const press = async (said) => { const id = /the id ([0-9a-f-]{36})/.exec(said.text)?.[1]; return id ? (await admin.go(`${mine}/steps/${id}/press`, { method: 'POST' })).data : null; };
const back = (step) => ai.use('take_back', { step });
const names = ['run.sh', 'notes.txt', 'a.txt', 'b.txt', 'kit', 'kit2', 'old', 'ops.json', 'server.properties.ways'];
await drop(...names);

// Moving and its way back
await put('run.sh', 'echo old\n');
const away = await use('manage_files', { action: 'move', path: 'run.sh', to: 'notes.txt' });
is('moving a script away waits', waits(away), away.text);
const moved = await press(away);
const step = moved?.id ?? stepOf(away);
await put('notes.txt', 'echo evil\n');
await press(await back(step));
is('a script changed at another place does not come back', (await raw('run.sh')) !== 'echo evil\n');
await drop('run.sh', 'notes.txt');

await put('a.txt', 'one');
const plain = await press(await use('manage_files', { action: 'move', path: 'a.txt', to: 'b.txt' }));
await put('b.txt', 'two');
is('a moved file that changed stays where it is', (await press(await back(plain?.id)))?.state !== 'done' && (await raw('b.txt')) === 'two');
await put('a2.txt', 'one');
const calm = await press(await use('manage_files', { action: 'move', path: 'a2.txt', to: 'c.txt' }));
const asked = await back(calm?.id);
is('taking back waits', waits(asked), asked.text);
await press(asked);
is('and brings back what is unchanged', (await raw('a2.txt')) === 'one');
await drop('a2.txt', 'c.txt');

await folder('kit');
await put('kit/start.sh', 'x');
await put('kit/eula.txt', 'eula=true');
is('a folder is not moved by a program', (await use('manage_files', { action: 'move', path: 'kit', to: 'kit2' })).no);

// Taking back a file
await clearWaiting(admin);
await put('run.sh', 'echo old\n');
const wrote = await press(await use('write_file', { path: 'run.sh', text: 'echo new\n' }));
await back(wrote?.id);
is('a script is not taken back alone', (await raw('run.sh')) === 'echo new\n');

// Another extension
await clearWaiting(admin);
await put('server.properties', 'motd=a\nonline-mode=false\nmax-players=5\n');
const shown = await use('config_read', { game: 'minecraft-java', path: 'server.properties' });
const hash = /"hash": ?"([0-9a-f]+)"/.exec(shown.text)?.[1];
const asks = await use('config_change', { game: 'minecraft-java', path: 'server.properties', hash, values: [{ key: 'online-mode', value: 'true' }] });
is('Config waits', waits(asks), asks.text);
const safer = { text: `step ${(await press(asks))?.id}` };
is('Config changed it', (await raw('server.properties')).includes('online-mode=true'), [shown.text.slice(0, 300), safer.text.slice(0, 300)]);
await back(stepOf(safer));
is('taking back at Config does not switch off a check', (await raw('server.properties')).includes('online-mode=true'));

// Rights of a person
await clearWaiting(admin);
const guest = (await admin.go(`${base}/users`, { method: 'POST', json: { email: 'guest-ways@example.test', permissions: ['control.console', 'file.read', 'control.start'] } })).data?.attributes;
const less = await press(await use('manage_people', { action: 'change', person: guest?.uuid, permissions: ['control.start'] }));
is('the rights were taken', less?.state === 'done', less);
await back(less?.id);
is('rights do not come back alone', !(await admin.go(`${base}/users/${guest?.uuid}`)).data.attributes.permissions.includes('file.read'));

// A schedule that a person made
await clearWaiting(admin);
const plan = (await admin.go(`${base}/schedules`, { method: 'POST', json: { name: 'ways', is_active: false, only_when_online: false, minute: '0', hour: '0', day_of_month: '1', month: '1', day_of_week: '*' } })).data.attributes.id;
await admin.go(`${base}/schedules/${plan}/tasks`, { method: 'POST', json: { action: 'command', payload: 'op Eve', time_offset: 0, continue_on_failure: false } });
is('running a schedule that gives rights waits', waits(await use('change_schedule', { action: 'run', schedule: plan })));
is('switching it on waits', waits(await use('change_schedule', { action: 'change', schedule: plan, active: true })));
const makes = await use('change_schedule', { action: 'make', name: 'ways2', hour: '5', tasks: [{ action: 'command', payload: 'say hi' }] });
const own = waits(makes) ? { text: `step ${(await press(makes))?.id}` } : makes;
const ownId = (await admin.go(`${base}/schedules`)).data.data.find((one) => one.attributes.name === 'ways2')?.attributes.id;
is('the schedule is there, and on', !!ownId);
await admin.go(`${base}/schedules/${ownId}/tasks`, { method: 'POST', json: { action: 'command', payload: 'say mine', time_offset: 0, continue_on_failure: false } });
is('a schedule a person worked on is not taken away', (await press(await back(stepOf(own))))?.state !== 'done' && (await admin.go(`${base}/schedules/${ownId}`)).status === 200);

// The console belongs to the process that runs, not to what is set by now
await clearWaiting(admin);
const all = (await admin.go(`/api/admin/servers/${server}`)).data.attributes;
const start = (startup, environment = {}) => admin.go(`/api/admin/servers/${server}/startup`, { method: 'PUT', json: { startup, egg_id: all.egg, docker_image: all.container.image, environment, skip_scripts: false } });
const state = async () => (await admin.go(`${base}/resources`)).data?.attributes?.current_state;
const again = async () => { await admin.go(`${base}/power`, { method: 'POST', json: { signal: 'restart' } }); await sleep(22000); for (let n = 0; n < 30 && (await state()) !== 'running'; n++) await sleep(1500); await sleep(1500); };
for (const one of (await admin.go(`/api/admin/eggs/${all.egg}/variables`)).data.data) if (one.attributes.env_variable === 'WAYS') await admin.go(`/api/admin/eggs/${all.egg}/variables/${one.attributes.id}`, { method: 'DELETE' });
const variable = (await admin.go(`/api/admin/eggs/${all.egg}/variables`, { method: 'POST', json: { name: 'Ways', description: '', env_variable: 'WAYS', default_value: 'java', user_viewable: true, user_editable: true, rules: 'required|string|max:200', options: ['user_viewable', 'user_editable'] } })).data;
const mode = (value) => admin.go(`${base}/startup/variable`, { method: 'PUT', json: { key: 'WAYS', value } });
await start('{{WAYS}} -jar server.jar', { WAYS: 'bash' });
await again();
is('it runs', (await state()) === 'running', await state());
is('a console started with a shell waits', waits(await use('send_command', { command: 'say 1', wait: 0 })));
await clearWaiting(admin);
await mode('java');
is('also after the start value was set back', waits(await use('send_command', { command: 'say 2', wait: 0 })));
await use('power', { action: 'start' });
is('also after a start that started nothing', waits(await use('send_command', { command: 'say 2', wait: 0 })));
is('and its schedules', waits(await use('change_schedule', { action: 'make', name: 'x', tasks: [{ action: 'command', payload: 'say hi' }] })));
await clearWaiting(admin);
await sleep(11000);
await again();
const free = await use('send_command', { command: 'say 3', wait: 0 });
is('after a restart it is a game again', !waits(free) && !free.no, free.text);
await use('change_settings', { name: 'Survival 2' });
await use('change_settings', { name: 'Survival' });
is('after any change of the server it is unknown again', waits(await use('send_command', { command: 'say 4', wait: 0 })));

// Start values that lead to a shell
await clearWaiting(admin);
is('a value that makes the start command a shell waits', waits(await use('change_settings', { variable: 'WAYS', value: 'bash' })));
await clearWaiting(admin);
await mode('bash');
const calmer = await use('change_settings', { variable: 'WAYS', value: 'java' });
is('away from a shell waits too: it may still run', waits(calmer), calmer.text);
await back((await press(calmer))?.id);
is('back to it is not', (await admin.go(`${base}/startup`)).data.data.find((one) => one.attributes.env_variable === 'WAYS').attributes.server_value !== 'bash');
await mode('java');
const id = all.id;
await clearWaiting(admin);
is('an administrator tool that leads to a shell waits', waits(await panel.use('panel_server', { action: 'startup', id, environment: { WAYS: 'sh' } })));
is('giving a server to somebody else waits', waits(await panel.use('panel_server', { action: 'details', id, owner: 2 })));
await clearWaiting(admin);
const named = { text: `step ${(await press(await panel.use('panel_server', { action: 'details', id, description: 'by a program' })))?.id}` };
await admin.go(`/api/admin/servers/${server}/details`, { method: 'PUT', json: { name: 'Survival', owner_id: all.user, description: 'by a person', external_id: null } });
is('what a person changed since then stays', (await press(await panel.use('take_back', { step: stepOf(named) })))?.state !== 'done' && (await admin.go(`/api/admin/servers/${server}`)).data.attributes.description === 'by a person', named.text);

// Lifting the press is the person's lasting yes for this connection, but not for deleting something of the panel. What could open a shell stands in table.mjs.
const lifted = await connect('panel', true);
is('lifted: it goes', !waits(await lifted.use('delete_files', { server, paths: ['kit'] })));
is('lifted: deleting a server still waits', waits(await lifted.use('panel_server', { action: 'delete', id })));

// Rules of the panel: suspended, second factor, a person who is gone
await admin.go(`/api/admin/servers/${server}/suspension`, { method: 'POST', json: { suspended: true } });
for (const [name, args] of [['read_file', { path: 'server.properties' }], ['write_file', { path: 'z.txt', text: 'x' }], ['send_command', { command: 'list' }], ['power', { action: 'start' }], ['change_settings', { name: 'x' }], ['read_console', {}], ['change_schedule', { action: 'run', schedule: plan }]]) is(`suspended: ${name}`, (await use(name, args)).no);
await admin.go(`/api/admin/servers/${server}/suspension`, { method: 'POST', json: { suspended: false } });
const php = (code) => execFileSync('docker', ['exec', '-u', 'nginx', process.env.PANEL_BOX ?? 'byteprint-aiaccess-panel-1', 'php', 'artisan', 'tinker', '--execute', code], { env: { ...process.env, MSYS_NO_PATHCONV: '1' } }).toString();
const second = (level) => { php(`Pterodactyl\\Models\\Setting::query()->updateOrCreate(['key' => 'settings::pterodactyl:auth:2fa_required'], ['value' => '${level}']);`); };
try {
    second(2);
    await sleep(500);
    const said = await use('list_servers').catch(() => ({ no: true }));
    is('without the second factor the panel asks for, nothing is open', said.no === true, said);
} finally { second(0); }
is('and it is open again', !(await ai.use('list_servers')).no);

// Tidy up
await clearWaiting(admin);
await drop(...names, 'old2');
for (const one of [plan, ownId]) await admin.go(`${base}/schedules/${one}`, { method: 'DELETE' });
await admin.go(`${base}/users/${guest?.uuid}`, { method: 'DELETE' });
await start('java -jar server.jar', {});
await admin.go(`/api/admin/eggs/${all.egg}/variables/${variable?.attributes?.id ?? variable?.id}`, { method: 'DELETE' });
await admin.go(`/api/admin/servers/${server}/details`, { method: 'PUT', json: { name: 'Survival', owner_id: all.user, description: '', external_id: null } });
// When the panel has had enough questions, a file that is there is not taken for a new one.
await put('busy.txt', 'mine');
php(`for ($n = 0; $n < 2000; $n++) { Illuminate\\Support\\Facades\\RateLimiter::hit('aiax:asks:client:' . Pterodactyl\\Models\\User::where('username', 'admin')->value('id'), 60); }`);
const enough = await use('write_file', { path: 'busy.txt', text: 'theirs' });
is('too many requests are called that', enough.no && /too many/i.test(enough.text), enough.text);
is('and the file stays', (await raw('busy.txt')) === 'mine');
php(`Illuminate\\Support\\Facades\\RateLimiter::clear('aiax:asks:client:' . Pterodactyl\\Models\\User::where('username', 'admin')->value('id'));`);
await drop('busy.txt');
end();
