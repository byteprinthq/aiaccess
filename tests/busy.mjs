// A program that never rests must not lock its person out of the panel: "Stop now" has to work. Needs the panel's usual limit of requests.
import { Browser, clearWaiting, end, is, Program, set, SignIn } from './panel.mjs';

const admin = await new Browser().signIn('admin');
await set(admin, { per_minute: 600 });
await clearWaiting(admin);
const sign = await (await new SignIn().discover()).register('Busy');
const said = await sign.consent(admin, { level: 'look' });
const ai = new Program((await sign.trade(said.values.code)).data.access_token);
const server = JSON.parse((await ai.use('list_servers')).text).servers[0].id;
let full = 0;
for (let n = 0; n < 90 && full < 3; n++) for (const one of await Promise.all([1, 2, 3].map(() => ai.use('look_at_server', { server })))) full += /Too many steps/.test(one.text) ? 1 : 0;
is('the program reaches its end', full >= 3, full);
const page = await admin.go('/api/client/extensions/aiaccess');
is('the page still opens', page.status === 200, page.status);
const one = page.data?.connections.find((other) => other.name === 'Busy' && other.state === 'open');
is('and stops it', (await admin.go(`/api/client/extensions/aiaccess/connections/${one?.id}`, { method: 'DELETE' })).status === 200);
is('it is stopped', (await ai.ask('tools/list')).status === 401);
end();
