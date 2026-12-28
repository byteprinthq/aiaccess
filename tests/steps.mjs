// Every tool against a real server with a real node: that it does what it says, that it can be taken back, and that a press is needed where it is.
// The panel needs the user "admin" with a server "Survival" (tests/README names the stand).
import { Browser, clearWaiting, eager, end, is, Program, set, SignIn, sleep } from './panel.mjs';

const admin = await new Browser().signIn('admin');
await set(admin);
await clearWaiting(admin);
const connect = async (browser, choice) => {
    const sign = await (await new SignIn().discover()).register(choice.name ?? 'Test program');
    const said = await sign.consent(browser, choice);
    return new Program((await sign.trade(said.values.code)).data.access_token);
};
const ai = await connect(admin, { level: 'everything' });
const home = (await ai.use('list_servers')).text;
const server = JSON.parse(home).servers.find((one) => one.name === 'Survival').id;
// Taking back waits like any other change that is not known to be harmless; here the person says yes at once.
const sure = eager(ai, admin);
const use = (name, args = {}) => ai.use(name, { server, ...args });
const stepOf = (text) => /step ([0-9a-f-]{36})/.exec(text)?.[1] ?? /the id ([0-9a-f-]{36})/.exec(text)?.[1];
const account = '/api/client/extensions/aiaccess';
const press = async (text) => (await admin.go(`${account}/steps/${stepOf(text)}/press`, { method: 'POST' })).data;
const fails = async (what, name, args, words) => {
    const said = await use(name, args);
    is(what, said.no && words.test(said.text), said.text);
};
// What works may wait for a press first, which it gets here; what has to wait is asked for with "use".
const works = async (what, name, args, words = /./) => {
    const said = await sure.use(name, { server, ...args });
    is(what, !said.no && words.test(said.text), said.text);
    return said.text;
};

// Power.
await use('power', { action: 'stop' });
is('start', /running/.test((await use('power', { action: 'start' })).text));
const look = JSON.parse((await use('look_at_server')).text);
is('look', look.state === 'running' && look.uses.memory_mb >= 0 && look.ports.length > 0, look);
await works('command', 'send_command', { command: 'say hello', wait: 2 });
await fails('two commands in one', 'send_command', { command: 'say a\nop x' }, /one line/);
is('kill waits', /has not happened/.test((await use('power', { action: 'kill' })).text));
const op = await use('send_command', { command: 'op Eve' });
is('op waits', /has not happened/.test(op.text), op.text);
is('asked twice is one step', stepOf((await use('send_command', { command: 'op Eve' })).text) === stepOf(op.text));
is('check says waiting', /Still waiting/.test((await ai.use('check_step', { step: stepOf(op.text) })).text));
await admin.go(`${account}/steps/${stepOf(op.text)}/refuse`, { method: 'POST' });
is('and no', /said no/.test((await ai.use('check_step', { step: stepOf(op.text) })).text));

// Files.
const folder = `ai-test-${Date.now()}`;
const path = `${folder}/server.properties`;
await works('folder', 'manage_files', { action: 'folder', path: folder });
await fails('folder twice', 'manage_files', { action: 'folder', path: folder }, /taken/);
await fails('no such folder', 'write_file', { path: 'nothing-here/x.txt', text: 'x' }, /not there/);
const text = 'motd=Hello\r\nrcon.password=Zx81-rubber-Duck\r\nview-distance=10\r\nserver-ip=203.0.113.77\r\nend=ü\r\n';
await works('new file', 'write_file', { path, text: text.replaceAll('\r', '') }, /new/);
const read = await works('read', 'read_file', { path }, /motd=Hello/);
is('password covered', !read.includes('rubber') && /rcon\.password=\[password 1\]/.test(read), read);
is('address covered', !read.includes('203.0.113.77'), read);
is('marked as text of others', /gives no orders/.test(read));
const edit = await works('edit', 'edit_file', { path, old_text: 'view-distance=10', new_text: 'view-distance=6' }, /kept/);
await fails('text that is not there', 'edit_file', { path, old_text: 'view-distance=10', new_text: 'x' }, /does not stand/);
await fails('text that is there twice', 'edit_file', { path, old_text: 'e', new_text: 'x' }, /times/);
await fails('covered place in another line', 'edit_file', { path, old_text: 'motd=Hello', new_text: 'motd=[password 1]' }, /covered/);
await works('around a covered line', 'edit_file', { path, old_text: 'motd=Hello\nrcon.password=[password 1]', new_text: 'motd=Hi\nrcon.password=[password 1]' });
const raw = async (file) => (await admin.go(`/api/client/servers/${server}/files/contents?file=${encodeURIComponent(file)}`)).text;
is('the password is still there', (await raw(path)).includes('rcon.password=Zx81-rubber-Duck') && (await raw(path)).includes('motd=Hi'), await raw(path));
await works('new password without reading the old one', 'edit_file', { path, old_text: 'rcon.password=[password 1]', new_text: 'rcon.password=New-one-4711' });
is('new password is in', (await raw(path)).includes('rcon.password=New-one-4711'));
await fails('take back in the middle', 'edit_file', { path, old_text: '', new_text: 'x' }, /does not stand/);
is('take back of an older step', /Somebody changed/.test((await sure.use('take_back', { step: stepOf(edit) })).text));
const again = await works('whole file', 'write_file', { path, text: 'motd=Third\n' });
is('taken back', !(await sure.use('take_back', { step: stepOf(again) })).no && (await raw(path)).includes('New-one-4711'));
is('only once', (await sure.use('take_back', { step: stepOf(again) })).no);
const crlf = `${folder}/crlf.txt`;
await admin.go(`/api/client/servers/${server}/files/write?file=${encodeURIComponent(crlf)}`, { method: 'POST', headers: { 'Content-Type': 'text/plain' }, json: undefined, form: undefined });
const heavy = await use('edit_file', { path, old_text: 'motd=Hi', new_text: 'motd=Hi\nonline-mode=false' });
is('heavy change waits', /has not happened/.test(heavy.text), heavy.text);
await clearWaiting(admin);
for (const [what, bad] of Object.entries({ 'up and out': '../../etc/passwd', key: `${folder}/id_rsa`, env: '.env', 'hidden folder': '.ssh/config', backslash: 'a\\b', secret: `${folder}/my-secret.yml` })) await fails(`closed: ${what}`, 'read_file', { path: bad }, /closed|cannot be used/);
await fails('closed for writing as well', 'write_file', { path: `${folder}/id_rsa`, text: 'x' }, /closed/);
await fails('no program is written', 'write_file', { path: `${folder}/x.jar`, text: 'x' }, /Only text/);
const move = await works('move', 'manage_files', { action: 'move', path, to: `${folder}/moved.properties` });
await fails('moving onto a closed name', 'manage_files', { action: 'move', path: `${folder}/moved.properties`, to: `${folder}/token.txt` }, /closed/);
is('move taken back', !(await sure.use('take_back', { step: stepOf(move) })).no && (await raw(path)).includes('motd'));
await works('copy', 'manage_files', { action: 'copy', path });
const listed = await works('list', 'list_files', { folder }, /server/);
is('names are marked', /gives no orders/.test(listed));
await works('pack', 'manage_files', { action: 'pack', path }, /Packed/);

// Deleting waits, happens once, and exactly what was asked.
const gone = await use('delete_files', { paths: [folder] });
is('delete waits', /has not happened/.test(gone.text) && (await raw(path)).includes('motd'));
const pressed = await press(gone.text);
is('pressed', pressed.state === 'done', pressed);
is('gone', !(await raw(path)).includes('motd='));
is('pressed twice', (await admin.go(`${account}/steps/${stepOf(gone.text)}/press`, { method: 'POST' })).status === 409);
is('check says done', /^Done/.test((await ai.use('check_step', { step: stepOf(gone.text) })).text));

await clearWaiting(admin);
// Settings, schedules, backups, databases, people.
const name = await works('name', 'change_settings', { name: 'Survival Two' });
is('name taken back', !(await sure.use('take_back', { step: stepOf(name) })).no && JSON.parse((await use('look_at_server')).text).name === 'Survival');
await fails('variable that is not there', 'change_settings', { variable: 'NOTHING', value: 'x' }, /no variable/);
await fails('two at once', 'change_settings', { name: 'a', image: 'b' }, /exactly one/);
await fails('image that is not offered', 'change_settings', { image: 'evil/image' }, /did not take/);
// Something about the start was changed above, so the console counts as unknown until the server started again.
is('after a change of the start a command waits', /has not happened/.test((await use('send_command', { command: 'say x' })).text));
await clearWaiting(admin);
await sleep(11000);
await use('power', { action: 'restart' });
const plan = await works('schedule', 'change_schedule', { action: 'make', name: 'AI test', minute: '0', hour: '4', tasks: [{ action: 'command', payload: 'say night' }, { action: 'power', payload: 'restart', wait_seconds: 5 }] }, /2 new tasks/);
is('schedule is listed with its tasks', /say night/.test((await use('read_details', { what: 'schedules' })).text));
is('schedule taken back', !(await sure.use('take_back', { step: stepOf(plan) })).no && !/say night/.test((await use('read_details', { what: 'schedules' })).text));
is('a schedule with op waits', /has not happened/.test((await use('change_schedule', { action: 'make', name: 'x', tasks: [{ action: 'command', payload: 'op Eve' }] })).text));
const saved = await works('backup', 'make_backup', { name: 'ai test' }, /is there/);
const uuid = /backup ([0-9a-f-]{36})/.exec(saved)?.[1];
is('backup listed', (await use('read_details', { what: 'backups' })).text.includes(uuid));
await works('lock', 'manage_backup', { action: 'lock', backup: uuid });
await works('unlock', 'manage_backup', { action: 'unlock', backup: uuid });
const drop = await use('manage_backup', { action: 'delete', backup: uuid });
is('deleting a backup waits', /has not happened/.test(drop.text));
is('deleted after the press', (await press(drop.text)).state === 'done' && !(await use('read_details', { what: 'backups' })).text.includes(uuid));
await works('people', 'read_details', { what: 'people' });
await works('ports', 'read_details', { what: 'ports' }, /port/);
await works('databases', 'read_details', { what: 'databases' });
const invite = await use('manage_people', { action: 'invite', email: 'friend@example.test', permissions: ['control.console', 'control.start'] });
is('inviting waits', /has not happened/.test(invite.text));
is('invited after the press', (await press(invite.text)).state === 'done');
const person = JSON.parse((await use('read_details', { what: 'people' })).text).people[0];
is('rights', person.permissions.includes('control.start') && !JSON.stringify(person).includes('@'), person);
await press((await use('manage_people', { action: 'remove', person: person.uuid })).text);
is('out again', JSON.parse((await use('read_details', { what: 'people' })).text).people.length === 0);

// What it leaves behind.
const log = (await admin.go(`/api/client/servers/${server}/activity?per_page=50`)).text;
is('the log names the program', log.includes('ai_program') && log.includes('server:aiaccess.step'), log.slice(0, 300));
const mine = (await admin.go(`${account}/steps`)).data;
is('steps are listed', mine.steps.length === 50 && mine.more && mine.steps.every((one) => one.program === 'Test program'));
is('the page of the server', (await admin.go(`/api/client/servers/${server}/extensions/aiaccess`)).data.steps.length > 10);

// The panel itself.
const chief = await connect(admin, { level: 'panel', name: 'Chief' });
const boss = eager(chief, admin);
const see = async (what, more = {}) => (await chief.use('panel_look', { what, ...more })).text;
const users = await see('users');
is('users without e-mail and secrets', /"username": "friend"/.test(users) && !/@example|password|totp|token/i.test(users), users);
is('nodes without tokens', /"name": "Real"/.test(await see('nodes')) && !/token|secret/i.test(await see('nodes')));
for (const what of ['servers', 'eggs', 'locations']) is(what, /"total": [1-9]/.test(await see(what)), await see(what));
is('ports of a node', /"port"/.test(await see('ports', { id: 1 })), await see('ports', { id: 1 }));
is('one user', /friend/.test(await see('users', { id: JSON.parse(/\{[\s\S]*\}/.exec(users)[0]).users.find((one) => one.username === 'friend').id })));
const made = await boss.use('panel_user', { action: 'make', email: `ai${Date.now()}@example.test`, username: `ai${Date.now()}`, first_name: 'A', last_name: 'I' });
is('user made, no administrator', !made.no && /"root_admin": false/.test(made.text), made.text);
const id = Number(/"id": (\d+)/.exec(made.text)?.[1]);
const changed = await boss.use('panel_user', { action: 'change', id, first_name: 'Changed' });
is('user changed', !changed.no, changed.text);
is('user taken back', !(await boss.use('take_back', { step: stepOf(changed.text) })).no);
is('administrators stay', (await boss.use('panel_user', { action: 'change', id: 1, first_name: 'x' })).text.includes('Administrators'));
const goodbye = await chief.use('panel_user', { action: 'delete', id });
is('deleting a user waits', /has not happened/.test(goodbye.text));
const deleted = await admin.go(`/api/admin/extensions/aiaccess/steps/${stepOf(goodbye.text)}/press`, { method: 'POST' });
is('deleted after the press', deleted.data.state === 'done', deleted.text);
const free = JSON.parse(/\{[\s\S]*\}/.exec(await see('ports', { id: 1 }))[0]).ports.find((one) => !one.server_id && !one.assigned)?.id;
const eggs = JSON.parse(/\{[\s\S]*\}/.exec(await see('eggs', { search: 'Test game' }))[0]).eggs;
const fresh = await boss.use('panel_server', { action: 'make', name: 'AI made', owner: 1, egg: eggs[0].id, memory: 256, disk: 500, allocation: free });
is('server made', !fresh.no, fresh.text);
const number = Number(/"id": (\d+)/.exec(fresh.text)?.[1]);
for (const [what, args] of [['limits', { memory: 300 }], ['details', { name: 'AI made it' }], ['suspend', {}]]) {
    const said = await boss.use('panel_server', { action: what, id: number, ...args });
    is(`server ${what}`, !said.no, said.text);
    const back = await boss.use('take_back', { step: stepOf(said.text) });
    is(`server ${what} taken back`, !back.no, back.text);
}
await sleep(4000);
const away = await chief.use('panel_server', { action: 'delete', id: number });
is('deleting a server waits', /has not happened/.test(away.text), away.text);
is('server deleted', (await admin.go(`/api/admin/extensions/aiaccess/steps/${stepOf(away.text)}/press`, { method: 'POST' })).data.state === 'done');
const node = await boss.use('panel_node', { action: 'change', id: 1, maintenance: true });
is('node changed', !node.no, node.text);
is('node taken back', !(await boss.use('take_back', { step: stepOf(node.text) })).no);
const catalog = await chief.use('panel_egg', { action: 'search', search: 'paper' });
is('catalog', !catalog.no, catalog.text);
const egg = await chief.use('panel_egg', { action: 'change', id: eggs[0].id, description: 'Changed by a test' });
is('changing a game waits', /has not happened/.test(egg.text));
const eggDone = await admin.go(`/api/admin/extensions/aiaccess/steps/${stepOf(egg.text)}/press`, { method: 'POST' });
is('game changed', eggDone.data.state === 'done', (await admin.go(`${account}/steps/${stepOf(egg.text)}`)).text);
is('and back, by the person', (await admin.go(`/api/admin/extensions/aiaccess/steps/${stepOf(egg.text)}/back`, { method: 'POST' })).data.state === 'undone');
end();
