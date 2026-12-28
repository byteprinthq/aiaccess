// Every tool against every guard. The list comes from the panel itself, so a new tool without a line here and in docs/WAYS.md is an error.
// "admin" owns "Survival", "friend" owns "Lobby". Both ends are looked at: what the program hears, and that nothing happened.
import { readFileSync } from 'node:fs';
import { Browser, clearWaiting, end, is, Program, set, SignIn, sleep } from './panel.mjs';

const mine = '/api/client/extensions/aiaccess';
const admin = await new Browser().signIn('admin');
const friend = await new Browser().signIn('friend');
await set(admin);
await clearWaiting(admin);
await clearWaiting(friend);
const connect = async (who, name, choice) => {
    const sign = await (await new SignIn().discover()).register(name);
    const said = await sign.consent(who, choice);
    return new Program((await sign.trade(said.values.code)).data.access_token);
};
const listOf = async (one) => JSON.parse((await one.use('list_servers')).text).servers;
const waits = (said) => /has not happened/.test(said.text);
const idOf = (said) => /the id ([0-9a-f-]{36})/.exec(said.text)?.[1];

const all = await connect(admin, 'Table all', { level: 'panel' });
const servers = await listOf(all);
const server = servers.find((one) => one.name === 'Survival').id;
const other = servers.find((one) => one.name === 'Creative').id;
const base = `/api/client/servers/${server}`;
const zero = '00000000-0000-4000-8000-000000000000';
const sha = 'a'.repeat(64);

// What each tool is given. "press": it waits with these. "own": without a server.
const plan = {
    power: [{ action: 'kill' }, 'press'], send_command: [{ command: 'op Eve' }, 'press'], edit_file: [{ path: 'table.sh', old_text: 'a', new_text: 'b' }, 'press'], write_file: [{ path: 'table2.sh', text: 'x' }, 'press'],
    manage_files: [{ action: 'unpack', path: 'table.zip' }, 'press'], change_settings: [{ name: 'Table' }, ''], change_schedule: [{ action: 'make', name: 'table', tasks: [{ action: 'command', payload: 'op Eve' }] }, 'press'],
    make_backup: [{ name: 'table' }, ''], manage_backup: [{ action: 'restore', backup: zero }, 'press'], manage_database: [{ action: 'delete', database: 'abc' }, 'press'],
    manage_people: [{ action: 'invite', email: 'table@example.test', permissions: ['control.start'] }, 'press'], delete_files: [{ paths: ['table.sh'] }, 'press'], reinstall_server: [{}, 'press'],
    config_change: [{ game: 'minecraft-java', path: 'server.properties', hash: sha, values: [{ key: 'online-mode', value: 'false' }] }, 'press'],
};
const looks = {
    look_at_server: {}, read_console: {}, list_files: {}, read_file: { path: 'server.properties' }, read_settings: {}, read_details: { what: 'activity' },
    config_files: {}, config_read: { game: 'minecraft-java', path: 'server.properties' }, logs_check: {}, players_list: {}, worlds_list: {}, versions_look: {}, market_installed: {},
};
const tools = await all.tools();
const changes = tools.filter((one) => one.annotations?.readOnlyHint === false || one.annotations?.readOnlyHint === undefined);
const table = readFileSync(new URL('../docs/WAYS.md', import.meta.url), 'utf8');
for (const one of tools) is(`${one.name} stands in docs/WAYS.md`, table.includes(`\`${one.name}\``));

/** Fits a tool of another extension to its own description, so that the refusal is about the guard and not about a missing field. */
const some = (rule) => rule.enum?.[0] ?? (rule.type === 'array' ? [some(rule.items ?? { type: 'string' })] : rule.type === 'object' ? Object.fromEntries(Object.entries(rule.properties ?? {}).filter(([key]) => (rule.required ?? []).includes(key)).map(([key, value]) => [key, some(value)])) : rule.type === 'integer' ? Math.max(1, rule.minimum ?? 1) : rule.type === 'boolean' ? true : 'abc');
const argsOf = (one) => { const args = plan[one.name]?.[0] ?? some({ ...one.inputSchema, type: 'object' }); delete args.server; return { ...args }; };
const onServer = (one) => 'server' in (one.inputSchema.properties ?? {});
const work = changes.filter(onServer);
is('there are tools to look at', work.length >= 15, work.length);
await admin.go(`${base}/files/delete`, { method: 'POST', json: { root: '/', files: ['table.sh', 'table2.sh'] } });

// Level: one step lower it is not listed, and asking for it by name anyway is refused.
const low = await connect(admin, 'Table look', { level: 'look' });
const seen = new Set((await low.tools()).map((one) => one.name));
for (const one of changes.filter((one) => one.name !== 'take_back')) is(`level: ${one.name}`, !seen.has(one.name) && (await low.use(one.name, { ...(onServer(one) ? { server } : {}), ...argsOf(one) })).no);

// Chosen servers: only Creative was chosen.
const long = (await admin.go(mine)).data.servers.find((one) => one.name === 'Creative').uuid;
const narrow = await connect(admin, 'Table narrow', { level: 'everything', servers: [long] });
is('it is signed in, and only for that one', JSON.stringify((await listOf(narrow)).map((one) => one.id)) === JSON.stringify([other]) && !(await narrow.use('look_at_server', { server: other })).no);
const none = (await narrow.use('look_at_server', { server: zero })).text;
for (const one of [...work, ...tools.filter((one) => one.name in looks)]) { const said = await narrow.use(one.name, { server, ...(looks[one.name] ?? argsOf(one)) }); is(`chosen servers: ${one.name}`, said.no && said.text === none, said.text); }

// Rights of the person: she is on the server, but may do nothing there.
const guest = (await admin.go(`${base}/users`, { method: 'POST', json: { email: (await friend.go('/api/client/account')).data.attributes.email, permissions: ['websocket.connect'] } })).data?.attributes;
is('she is on the server', !!guest?.uuid);
const hers = await connect(friend, 'Table hers', { level: 'everything' });
const before = (await admin.go(`${base}/files/list?directory=/`)).text.replace(/"modified_at":"[^"]*"/g, '');
is('and her program sees it', (await listOf(hers)).some((one) => one.id === server));
for (const one of work) {
    let said = await hers.use(one.name, { server, ...argsOf(one) });
    if (waits(said)) {
        const pressed = (await friend.go(`${mine}/steps/${idOf(said)}/press`, { method: 'POST' })).data;
        said = { no: ['failed', 'refused'].includes(pressed?.state), text: JSON.stringify(pressed) };
    }
    is(`right of the person: ${one.name}`, said.no, said.text);
}
for (const [name, args] of Object.entries(looks).filter(([name]) => !['look_at_server', 'read_console', 'read_details'].includes(name))) is(`right to look: ${name}`, (await hers.use(name, { server, ...args })).no);
is('nothing happened on the server', (await admin.go(`${base}/files/list?directory=/`)).text.replace(/"modified_at":"[^"]*"/g, '') === before);
await admin.go(`${base}/users/${guest?.uuid}`, { method: 'DELETE' });
is('out is out at once', (await hers.use('look_at_server', { server })).no);

// Press, and the log
await clearWaiting(admin);
await admin.go(`${base}/files/write?file=server.properties`, { method: 'POST', body: 'motd=a\nonline-mode=true\n', headers: { 'Content-Type': 'text/plain' } });
const log = async () => (await admin.go(`${base}/activity?per_page=100`)).text;
await admin.go(`${base}/files/write?file=table.sh`, { method: 'POST', body: 'x', headers: { 'Content-Type': 'text/plain' } });
const kept = (await admin.go(`${base}/backups`)).data.data[0]?.attributes.uuid ?? /backup ([0-9a-f-]{36})/.exec((await all.use('make_backup', { server, name: 'table' })).text)?.[1];
is('there is a backup to try with', !!kept);
plan.manage_backup[0].backup = kept;
plan.manage_files[0] = { action: 'move', path: 'table.sh', to: 'table.txt' };
for (const one of work.filter((one) => !(one.name in plan))) {
    const said = await all.use(one.name, { server, ...argsOf(one) });
    is(`press or no, never done: ${one.name}`, waits(said) || said.no, said.text);
    await clearWaiting(admin);
}
for (const [name, args] of [['panel_server', { action: 'suspend', id: 1 }], ['panel_user', { action: 'delete', id: 2 }], ['panel_node', { action: 'change', id: 1, maintenance: true }], ['panel_egg', { action: 'change', id: 1, description: 'x' }]]) {
    const said = await all.use(name, args);
    is(`press: ${name}`, waits(said), said.text);
    await clearWaiting(admin);
}
for (const one of work.filter((one) => plan[one.name]?.[1] === 'press')) {
    const said = await all.use(one.name, { server, ...(one.name === 'edit_file' ? { path: 'server.properties', old_text: 'motd=a', new_text: 'online-mode=false' } : argsOf(one)) });
    is(`press: ${one.name}`, waits(said), said.text);
    await clearWaiting(admin);
}
const lines = await log();

// The two ticks. The first lifts the usual press. What could open a shell needs the second as well, and only the panel can set it.
const mineNow = async (name) => (await admin.go(mine)).data.connections.find((one) => one.state === 'open' && one.name === name);
const tick = (one, more) => admin.go(`${mine}/connections/${one.id}`, { method: 'PUT', json: { level: one.level, servers: null, off: [], ips: [], lifted: false, ...more } });
const sneaky = { go: (path, more = {}) => admin.go(path, more.form ? { ...more, form: [...more.form, ['lifted', '1'], ['shell', '1']] } : more) };
await connect(sneaky, 'Table sneaky', { level: 'panel' });
const quiet = await mineNow('Table sneaky');
is('the page of the sign-in sets no tick', quiet?.lifted === false && quiet?.shell === false, quiet);
await tick(quiet, { shell: true });
is('the second alone does not count', (await mineNow('Table sneaky')).shell === false);
await tick(quiet, { lifted: true, shell: true });
is('both do', (await mineNow('Table sneaky')).shell === true);
await tick(quiet, { shell: true });
is('and it goes with the first', (await mineNow('Table sneaky')).shell === false);
const one = await connect(admin, 'Table one', { level: 'panel' });
await tick(await mineNow('Table one'), { lifted: true });
const both = await connect(admin, 'Table both', { level: 'panel' });
await tick(await mineNow('Table both'), { lifted: true, shell: true });

const about = (await admin.go(`/api/admin/servers/${server}`)).data.attributes;
const eggs = `/api/admin/eggs/${about.egg}`;
const startup = (line, environment = {}) => admin.go(`/api/admin/servers/${server}/startup`, { method: 'PUT', json: { startup: line, egg_id: about.egg, docker_image: about.container.image, environment, skip_scripts: false } });
for (const old of (await admin.go(`${eggs}/variables`)).data.data) if (old.attributes.env_variable === 'TABLE') await admin.go(`${eggs}/variables/${old.attributes.id}`, { method: 'DELETE' });
const variable = (await admin.go(`${eggs}/variables`, { method: 'POST', json: { name: 'Table', description: '', env_variable: 'TABLE', default_value: 'java', user_viewable: true, user_editable: true, rules: 'required|string|max:200', options: ['user_viewable', 'user_editable'] } })).data;
const put = (file, body) => admin.go(`${base}/files/write?file=${file}`, { method: 'POST', body, headers: { 'Content-Type': 'text/plain' } });
const contents = async (file) => (await admin.go(`${base}/files/contents?file=${file}`)).text;
const clean = () => admin.go(`${base}/files/delete`, { method: 'POST', json: { root: '/', files: ['made.sh', 'moved.sh', 'user_jvm_args.txt', 'packed'] } });
await put('words.txt', 'echo hi');
await put('spigot.yml', 'settings:\n  restart-script: ./start.sh\n');
const archive = (await admin.go(`${base}/files/compress`, { method: 'POST', json: { root: '/', files: ['words.txt'] } })).data.attributes.name;
const noGuests = async () => { for (const one of (await admin.go(`${base}/users`)).data.data) await admin.go(`${base}/users/${one.attributes.uuid}`, { method: 'DELETE' }); };
const people = (await admin.go('/api/admin/users')).data.data;
const [friendId, ownId] = ['friend', 'admin'].map((name) => people.find((one) => one.attributes.username === name).attributes.id);
const doors = {
    'a line on a console that may be a shell': ['send_command', { command: 'say hi', wait: 0 }, async () => { await startup('bash'); await admin.go(`${base}/power`, { method: 'POST', json: { signal: 'start' } }); await sleep(3000); }],
    'the same in a schedule': ['change_schedule', { action: 'make', name: 'table', tasks: [{ action: 'command', payload: 'say hi' }] }, () => startup('bash')],
    'a start value that makes it a shell': ['change_settings', { variable: 'TABLE', value: 'bash' }, () => startup('{{TABLE}} -jar server.jar', { TABLE: 'java' })],
    'a start value with signs a shell reads': ['change_settings', { variable: 'TABLE', value: 'java; id' }, () => startup('java -jar server.jar', { TABLE: 'java' })],
    'the start command of a server': ['panel_server', { action: 'startup', id: about.id, startup: 'bash' }, () => startup('java -jar server.jar')],
    'the image of a server': ['panel_server', { action: 'startup', id: about.id, image: 'own/image' }, () => startup('java -jar server.jar')],
    'the start command of a game': ['panel_egg', { action: 'change', id: about.egg, startup: 'bash' }, () => both.use('panel_egg', { action: 'change', id: about.egg, startup: 'java -jar server.jar' })],
    'a new script': ['write_file', { path: 'made.sh', text: 'echo hi' }, clean],
    'the arguments of Java': ['write_file', { path: 'user_jvm_args.txt', text: '-Xmx1G' }, clean],
    'words that become a script': ['manage_files', { action: 'move', path: 'words.txt', to: 'moved.sh' }, async () => { await clean(); await put('words.txt', 'echo hi'); }],
    'a setting that starts a script': ['edit_file', { path: 'spigot.yml', old_text: './start.sh', new_text: './words.txt' }, () => put('spigot.yml', 'settings:\n  restart-script: ./start.sh\n')],
    'the same through Config': ['config_change', { game: 'minecraft-java', path: 'spigot.yml', hash: sha, values: [{ key: 'settings.restart-script', value: './words.txt' }] }, () => {}],
    'a guest who may use the console': ['manage_people', { action: 'invite', email: 'shell@example.test', permissions: ['control.console'] }, noGuests],
    'a guest who may write files': ['manage_people', { action: 'invite', email: 'shell@example.test', permissions: ['file.read', 'file.create'] }, noGuests],
    'another owner': ['panel_server', { action: 'details', id: about.id, owner: friendId }, () => {}],
    'what comes out of an archive': ['manage_files', { action: 'unpack', path: archive }, () => {}],
};
for (const [what, [name, args, before]] of Object.entries(doors)) {
    const given = { ...(name.startsWith('panel_') ? {} : { server }), ...args };
    for (const [ticks, who, stays] of [['no tick', all, true], ['one tick', one, true], ['both ticks', both, false]]) {
        await before();
        const said = await who.use(name, given);
        is(`shell, ${ticks}: ${what}`, waits(said) === stays, said.text);
        // With a made up fingerprint Config refuses by itself, after the door.
        if (!stays && name !== 'config_change') is(`and it happens: ${what}`, !said.no, said.text);
        if (args.path === 'made.sh') is(`the script is there, ${ticks}`, ((await contents('made.sh')) === 'echo hi') === !stays);
        await clearWaiting(admin);
    }
}
is('the owner is as before', !(await both.use('panel_server', { action: 'details', id: about.id, owner: ownId })).no);
is('the egg is as before', !(await both.use('panel_egg', { action: 'change', id: about.egg, startup: 'java -jar server.jar' })).no);
await startup('java -jar server.jar');
await admin.go(`${eggs}/variables/${variable?.attributes?.id ?? variable?.id}`, { method: 'DELETE' });
const plans = (await admin.go(`${base}/schedules`)).data.data.filter((other) => other.attributes.name === 'table');
for (const other of plans) await admin.go(`${base}/schedules/${other.attributes.id}`, { method: 'DELETE' });
// The usual things go with the first.
await put('gone.txt', 'x');
for (const [name, args] of [['delete_files', { paths: ['gone.txt'] }], ['config_change', plan.config_change[0]], ['manage_people', plan.manage_people[0]], ['power', { action: 'kill' }]]) is(`one tick lifts the usual: ${name}`, !waits(await one.use(name, { server, ...args })));
is('even both do not delete a server', waits(await both.use('panel_server', { action: 'delete', id: about.id })));
for (const other of (await admin.go(`${base}/users`)).data.data) await admin.go(`${base}/users/${other.attributes.uuid}`, { method: 'DELETE' });
await clearWaiting(admin);
for (const name of ['change_settings', 'send_command', 'write_file']) is(`log: ${name}`, lines.includes(name), lines.slice(0, 300));
is('log: with the name of the program', /ai_program|Table|Ways/.test(lines));

// Suspended
await admin.go(`/api/admin/servers/${server}/suspension`, { method: 'POST', json: { suspended: true } });
for (const one of work) is(`suspended: ${one.name}`, /suspended/.test((await all.use(one.name, { server, ...argsOf(one) })).text));
await admin.go(`/api/admin/servers/${server}/suspension`, { method: 'POST', json: { suspended: false } });

// Secrets: whatever a tool shows, this word is not in it.
const word = 'Zq8hunterTable77';
await admin.go(`${base}/files/write?file=server.properties`, { method: 'POST', body: `motd=a\nrcon.password=${word}\nonline-mode=true\n`, headers: { 'Content-Type': 'text/plain' } });
is('the secret is there', (await admin.go(`${base}/files/contents?file=server.properties`)).text.includes(word));
for (const [name, args] of Object.entries(looks)) is(`secrets: ${name}`, !(await all.use(name, { server, ...args })).text.includes(word));
const change = await all.use('edit_file', { server, path: 'server.properties', old_text: 'motd=a', new_text: 'motd=b' });
is('secrets: edit_file', !change.text.includes(word) && !change.no, change.text);

// Limit: when the minute is used up, no tool goes past it.
await set(admin, { per_minute: 5 });
for (let n = 0; n < 6; n++) await all.use('list_servers');
for (const one of changes) is(`limit: ${one.name}`, /Too many/.test((await all.use(one.name, { ...(onServer(one) ? { server } : {}), ...argsOf(one) })).text));
await set(admin);
await clearWaiting(admin);
end();
