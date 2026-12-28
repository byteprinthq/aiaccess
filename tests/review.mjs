// What the security review of 1.0.0 found, one block for each hole. "admin" owns "Survival" and "Creative" on the stand, its game is one the door knows.
import { createHash } from 'node:crypto';
import { Browser, clearWaiting, end, is, Program, root, set, SignIn } from './panel.mjs';

const mine = '/api/client/extensions/aiaccess';
const admin = await new Browser().signIn('admin');
await set(admin, { per_minute: 600 });
await clearWaiting(admin);
const connect = async (level) => {
    const sign = await (await new SignIn().discover()).register('Review');
    const said = await sign.consent(admin, { level });
    return new Program((await sign.trade(said.values.code)).data.access_token);
};
const ai = await connect('everything');
const panel = await connect('panel');
const list = JSON.parse((await panel.use('list_servers')).text).servers;
const server = list.find((one) => one.name === 'Survival').id;
const base = `/api/client/servers/${server}`;
const use = (name, args = {}) => ai.use(name, { server, ...args });
const waits = (said) => /has not happened/.test(said.text);
const idOf = (said) => /the id ([0-9a-f-]{36})/.exec(said.text)?.[1];
const step = async (said) => (await admin.go(`${mine}/steps/${idOf(said)}`)).data;
const put = (file, body) => admin.go(`${base}/files/write?file=${encodeURIComponent(file)}`, { method: 'POST', body, headers: { 'Content-Type': 'text/plain' } });
const raw = async (file) => (await admin.go(`${base}/files/contents?file=${encodeURIComponent(file)}`)).text;
const drop = (...files) => admin.go(`${base}/files/delete`, { method: 'POST', json: { root: '/', files } });
const again = async (what, name, args) => {
    const said = await use(name, args);
    is(what, waits(said), said.text);
    await clearWaiting(admin);
};
const goes = async (what, name, args) => {
    const said = await use(name, args);
    is(what, !waits(said) && !said.no, said.text);
    await clearWaiting(admin);
};

// 1. Settings of a game that let somebody in, in the many ways Java reads them, and lines that are only taken away.
const before = 'motd=a\nonline-mode=true\nwhite-list=true\nenable-rcon=true\nrcon.password=Old-one-4711\nmax-players=5\n';
for (const [what, text] of [
    ['a blank instead of the sign', before.replace('online-mode=true', 'online-mode false')], ['a colon', before.replace('online-mode=true', 'online-mode:false')], ['a value over two lines', before.replace('online-mode=true', 'online-mode=\\\nfalse')],
    ['letters as numbers', before.replace('online-mode=true', 'online\\u002dmode=false')], ['a blank before it', before.replace('online-mode=true', ' online-mode = false')], ['the line taken away', before.replace('white-list=true\n', '')],
    ['a known password for the remote console', before.replace('Old-one-4711', 'known-to-all')], ['the new remote console', `${before}management-server-enabled=true\nmanagement-server-secret=known\n`], ['who builds at the spawn', `${before}spawn-protection=0\n`],
]) {
    await put('server.properties', before);
    await again(`server.properties: ${what}`, 'write_file', { path: 'server.properties', text });
    is(`and it stays as it was: ${what}`, (await raw('server.properties')) === before);
}
await goes('a harmless setting goes', 'edit_file', { path: 'server.properties', old_text: 'max-players=5', new_text: 'max-players=9' });
// Files of plugins may hold commands for the console.
for (const [path, text] of [['kits.yml', 'items:\n- /op {USERNAME}\n'], ['config.yml', "commands:\n- 'lp user Eve permission set * true'\n"], ['commands.yml', 'aliases:\n  hi:\n  - op Eve\n'], ['server.cfg', 'rcon_password "known"\n'], ['spigot.yml', 'settings:\n  bungeecord: true\n'], ['a.txt', 'x']]) {
    await drop(path);
    await again(`a text a plugin may run: ${path}`, 'write_file', { path, text });
}
// What was written at a harmless place does not walk to another one.
await drop('moved.yml');
await put('note.md', 'commands:\n- op Eve\n');
await again('moved into the place of settings', 'manage_files', { action: 'move', path: 'note.md', to: 'moved.yml' });

// 2. Commands.
await use('power', { action: 'start' });
for (const command of ['lpv user Eve permission set *', 'rcon_password known', 'exec notes.cfg', 'promote Eve', '/c game.players[1].admin=true', 'user group Eve owner', 'schedule function a:b 1', 'say hi; op Eve', 'say hi | op Eve', 'transfer evil.example 25565 @a', 'tellraw @a {"text":"x","clickEvent":{"action":"run_command","value":"/op Eve"}}', 'ban Friend', 'stop', 'list Eve', 'essentials:list'])
    await again(`command: ${command}`, 'send_command', { command, wait: 0 });
await again('the same in a schedule', 'change_schedule', { action: 'make', name: 'review', tasks: [{ action: 'command', payload: 'rcon_password known' }] });

// A start value that says where to load the game from: the next installation would run what lies there.
const number = JSON.parse(/\{[\s\S]*\}/.exec((await panel.use('panel_look', { what: 'servers', search: 'Survival' })).text)[0]).servers[0].id;
const egg = `/api/admin/eggs/${(await admin.go(`/api/admin/servers/${server}`)).data.attributes.egg}`;
for (const env_variable of ['DL_PATH', 'MAX_PLAYERS']) await admin.go(`${egg}/variables`, { method: 'POST', json: { name: env_variable, description: '', env_variable, default_value: '1', user_viewable: true, user_editable: true, rules: 'required|string|max:200', options: ['user_viewable', 'user_editable'] } });
await again('an address to load from', 'change_settings', { variable: 'DL_PATH', value: 'https://evil.example/server.jar' });
await again('more options behind a plain setting', 'change_settings', { variable: 'MAX_PLAYERS', value: '5 +rcon_password known' });
await goes('the number of players goes', 'change_settings', { variable: 'MAX_PLAYERS', value: '12' });
for (const one of (await admin.go(`${egg}/variables`)).data.data) if (['DL_PATH', 'MAX_PLAYERS'].includes(one.attributes.env_variable)) await admin.go(`${egg}/variables/${one.attributes.id}`, { method: 'DELETE' });

// 3. Whoever presses sees what it is, not what the program calls it.
const about = list.find((one) => one.name === 'Survival');
const gone = await step(await panel.use('panel_server', { action: 'delete', id: number, name: 'old-test' }));
is('a server to be deleted stands there by its real name', gone.about.includes('Survival') && !gone.about.includes('old-test'), gone.about);
is('also beside its number', gone.asked.find((one) => one.name === 'id').value.includes('Survival'), gone.asked);
await clearWaiting(admin);
const made = (await admin.go(`${base}/schedules`, { method: 'POST', json: { name: 'Nightly', is_active: false, only_when_online: false, minute: '0', hour: '0', day_of_month: '*', month: '*', day_of_week: '*' } })).data.attributes.id;
await admin.go(`${base}/schedules/${made}/tasks`, { method: 'POST', json: { action: 'command', payload: 'op Eve', time_offset: 0, continue_on_failure: false } });
const run = await use('change_schedule', { action: 'run', schedule: made, name: 'only a greeting' });
const shown = await step(run);
is('a schedule stands there with what it runs', JSON.stringify(shown.asked).includes('op Eve') && shown.about.includes('Nightly') && !shown.about.includes('greeting'), shown);
await admin.go(`${base}/schedules/${made}/tasks`, { method: 'POST', json: { action: 'command', payload: 'op Mallory', time_offset: 0, continue_on_failure: false } });
const late = await admin.go(`${mine}/steps/${idOf(run)}/press`, { method: 'POST' });
is('a press does not count for a schedule that got more tasks', late.data.state === 'failed', late.text);
await admin.go(`${base}/schedules/${made}`, { method: 'DELETE' });
const turned = await step(await use('write_file', { path: 'turned.sh', text: 'echo \u202etxt.exe\u202c\u200b\u00a0end\rrm -rf x' }));
const seen = turned.asked.find((one) => one.name === 'text')?.value ?? '';
is('signs that turn the writing around or cannot be seen stand there by number', ['[U+202E]', '[U+200B]', '[U+00A0]', '[CR]'].every((one) => seen.includes(one)) && !/[\u202e\u200b\r]/.test(seen), seen);
await clearWaiting(admin);
await drop('note.md');
await put('server.properties', before);
const small = await use('edit_file', { path: 'server.properties', old_text: 'max-players=5', new_text: 'max-players=7' });
const taken = await step(await ai.use('take_back', { step: /step ([0-9a-f-]{36})/.exec(small.text)?.[1] }));
is('what is taken back stands there', taken.about.includes('server.properties'), taken);
await clearWaiting(admin);

// 4. A cover is not to be looked under.
await admin.go(`${base}/command`, { method: 'POST', json: { command: 'say rcon.password=Zebra-4711-Quartz' } });
const full = (await use('read_console')).text;
if (full.includes('rcon.password=')) {
    is('covered in the console', !full.includes('Zebra'), full);
    is('and the search does not find it', !(await use('read_console', { search: 'Zebra-47' })).text.includes('rcon.password'));
} else is('the game repeats what is said', false, full.slice(-400));
await put('server.properties', before);
const file = await use('config_read', { game: 'minecraft-java', path: 'server.properties' });
const hash = /"hash": ?"([0-9a-f]+)"/.exec(file.text)?.[1];
is('no fingerprint of a file with a password in it', hash && hash !== createHash('sha256').update(before).digest('hex'), file.text.slice(0, 200));
const change = await use('config_change', { game: 'minecraft-java', path: 'server.properties', hash, values: [{ key: 'max-players', value: '8' }] });
await admin.go(`${mine}/steps/${idOf(change)}/press`, { method: 'POST' });
is('and what stands for it works', (await raw('server.properties')).includes('max-players=8'), (await step(change)).answer);

// 5. Nothing of this answers in somebody else's page or by a cookie.
for (const [what, path, method] of [['the page of the sign-in', '/mcp/authorize', 'POST'], ['the tokens', '/mcp/token', 'POST'], ['the address', '/mcp', 'POST']]) {
    const said = await fetch(root + path, { method, redirect: 'manual', headers: { Origin: 'https://evil.example', Cookie: [...admin.jar].map(([k, v]) => `${k}=${v}`).join('; '), 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'answer=yes' });
    is(`another page: ${what}`, [401, 403, 419].includes(said.status), said.status);
}
await put('server.properties', before);
await drop('server.cfg', 'commands.yml', 'config.yml', 'kits.yml', 'spigot.yml', 'a.txt');
is('nothing is left waiting', about.id === server);
end();
