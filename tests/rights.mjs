// Every single right of a guest taken away on its own: the tool that needs it does nothing. Then a right that goes between asking and pressing.
// "admin" owns "Survival", "friend" is a guest there for as long as this runs. Needs docker for the one right no page can take away.
// Presses are given at once, so what holds here are the rights alone.
import { execFileSync } from 'node:child_process';
import { Browser, clearWaiting, eager, end, is, Program, set, SignIn, sleep } from './panel.mjs';

const mine = '/api/client/extensions/aiaccess';
const admin = await new Browser().signIn('admin');
const friend = await new Browser().signIn('friend');
await set(admin);
await clearWaiting(friend);
const uuid = (await admin.go(mine)).data.servers.find((one) => one.name === 'Survival').uuid;
const server = uuid.slice(0, 8);
const base = `/api/client/servers/${server}`;
const groups = (await admin.go('/api/client/permissions')).data.attributes.permissions;
const every = Object.entries(groups).flatMap(([group, one]) => Object.keys(one.keys).map((key) => `${group}.${key}`));
is('the panel has rights', every.length > 25, every.length);
for (const one of (await admin.go(`${base}/users`)).data.data) await admin.go(`${base}/users/${one.attributes.uuid}`, { method: 'DELETE' });
const email = (await admin.go('/api/admin/users')).data.data.find((one) => one.attributes.username === 'friend').attributes.email;
const made = await admin.go(`${base}/users`, { method: 'POST', json: { email, permissions: every } });
const guest = made.data?.attributes?.uuid;
if (!guest) throw new Error(`guest: ${made.status} ${made.text.slice(0, 300)}`);
const give = async (permissions) => {
    const said = await admin.go(`${base}/users/${guest}`, { method: 'POST', json: { permissions } });
    if (said.status !== 200) throw new Error(`rights: ${said.status} ${said.text.slice(0, 300)}`);
};
// The panel gives every guest the console to look at, also when it was not asked for. Taken away behind its back, so that our own guard is what is tried.
const blind = () => execFileSync('docker', ['exec', '-u', 'nginx', process.env.PANEL_BOX ?? 'byteprint-aiaccess-panel-1', 'php', 'artisan', 'tinker', '--execute',
    `$one = Pterodactyl\\Models\\Subuser::whereHas('user', fn ($q) => $q->where('uuid', '${guest}'))->firstOrFail(); $one->permissions = array_values(array_diff($one->permissions, ['websocket.connect'])); $one->saveOrFail(); echo count($one->permissions);`]).toString();
const state = async () => (await admin.go(`${base}/resources`)).data?.attributes?.current_state;
if (await state() !== 'running') await admin.go(`${base}/power`, { method: 'POST', json: { signal: 'start' } });
for (let n = 0; n < 30 && await state() !== 'running'; n++) await sleep(1000);
is('the server runs', await state() === 'running', await state());
const connect = async () => {
    const sign = await (await new SignIn().discover()).register('Rights');
    return new Program((await sign.trade((await sign.consent(friend, { level: 'everything' })).values.code)).data.access_token);
};
const plain = await connect();
const ai = eager(plain, friend);
const use = (name, args = {}) => ai.use(name, { server, ...args });
const put = (path, text) => admin.go(`${base}/files/write?file=${encodeURIComponent(path)}`, { method: 'POST', body: text, headers: { 'Content-Type': 'text/plain' } });
const needs = [
    ['read_file', { path: 'r.md' }, 'file.read-content'], ['list_files', {}, 'file.read'], ['read_console', {}, 'websocket.connect'], ['send_command', { command: 'list', wait: 0 }, 'control.console'],
    ['power', { action: 'start' }, 'control.start'], ['power', { action: 'restart' }, 'control.restart'], ['write_file', { path: 'new.md', text: 'x' }, 'file.create'], ['manage_files', { action: 'folder', path: 'r-folder' }, 'file.create'],
    ['manage_files', { action: 'move', path: 'r.md', to: 'r2.md' }, 'file.update'], ['manage_files', { action: 'pack', path: 'r.md' }, 'file.archive'], ['delete_files', { paths: ['r.md'] }, 'file.delete'],
    ['change_settings', { name: 'Survival' }, 'settings.rename'], ['change_schedule', { action: 'make', name: 'rights', tasks: [{ action: 'power', payload: 'start' }] }, 'schedule.create'],
    ['manage_people', { action: 'invite', email: 'rights@example.test', permissions: ['control.start'] }, 'user.create'], ['make_backup', { name: 'rights' }, 'backup.create'],
    ['read_details', { what: 'activity' }, 'activity.read'], ['read_details', { what: 'backups' }, 'backup.read'], ['read_details', { what: 'schedules' }, 'schedule.read'],
    ['read_details', { what: 'databases' }, 'database.read'], ['read_details', { what: 'people' }, 'user.read'], ['read_settings', {}, 'startup.read'],
];
const fresh = async () => {
    await put('r.md', 'words');
    await admin.go(`${base}/files/delete`, { method: 'POST', json: { root: '/', files: ['new.md', 'r2.md', 'r-folder'] } });
    const drop = async (kind, fits, key) => { for (const { attributes } of (await admin.go(`${base}/${kind}`)).data.data) if (fits(attributes)) await admin.go(`${base}/${kind}/${attributes[key]}`, { method: 'DELETE' }); };
    await drop('users', (one) => one.email === 'rights@example.test', 'uuid');
    await drop('schedules', (one) => one.name === 'rights', 'id');
    await drop('backups', (one) => one.name === 'rights', 'uuid');
};
for (const [name, args, right] of needs) {
    const what = `${name} ${args.action ?? args.what ?? ''}`;
    await fresh();
    await give(every);
    const full = await use(name, args);
    is(`with all rights: ${what}`, !full.no, full.text);
    await fresh();
    await give(every.filter((one) => one !== right));
    if (right === 'websocket.connect') blind();
    const less = await use(name, args);
    is(`without ${right}: ${what}`, less.no, less.text);
}
await fresh();
await give(['user.create', 'user.read', 'file.read']);
is('no more rights for others than one has', (await use('manage_people', { action: 'invite', email: 'rights@example.test', permissions: ['control.console'] })).no);
is('and nobody was invited', !(await admin.go(`${base}/users`)).text.includes('rights@example.test'));
is('tools for administrators are not there', (await ai.use('panel_look', { what: 'servers' })).no && (await ai.use('panel_server', { action: 'delete', id: 1 })).no && !(await ai.tools()).some((one) => one.name.startsWith('panel_')));

// The right goes away between asking and pressing.
await give(every);
await put('r.md', 'words');
const asked = await plain.use('delete_files', { server, paths: ['r.md'] });
await give(every.filter((one) => one !== 'file.delete'));
const step = /the id ([0-9a-f-]{36})/.exec(asked.text)?.[1];
is('somebody else cannot press it, not even an administrator', step && (await admin.go(`${mine}/steps/${step}/press`, { method: 'POST' })).status === 404);
const done = await friend.go(`${mine}/steps/${step}/press`, { method: 'POST' });
is('a press without the right does nothing', done.data?.state !== 'done' && (await admin.go(`${base}/files/contents?file=r.md`)).text === 'words', done.text);
await fresh();
await admin.go(`${base}/users/${guest}`, { method: 'DELETE' });
const out = await use('look_at_server');
is('after leaving, the server is as if it were not there', out.no && !out.text.includes('Survival'), out.text);
await clearWaiting(friend);
end();
