<?php

/* Parts that need no server: php /app/extensions/aiaccess/tests/unit.php inside a panel with the extension installed. */
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use AiAccess\Rules;
use AiAccess\Cleaner;
use AiAccess\Console;
use AiAccess\Door;
use AiAccess\Facts;
use AiAccess\Harmless;
use AiAccess\Verdict;
use AiAccess\Files;
use AiAccess\Gate;
use AiAccess\Inside;
use AiAccess\No;
use AiAccess\Program;
use AiAccess\Tools;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

$bad = $good = 0;
$is = function (string $what, mixed $wanted, mixed $got) use (&$bad, &$good): void {
    $wanted === $got ? $good++ : ($bad++ || true) && print("NOT $what\n  wanted ".json_encode($wanted, JSON_UNESCAPED_UNICODE)."\n  got    ".json_encode($got, JSON_UNESCAPED_UNICODE)."\n");
};
$no = function (callable $do): bool {
    try {
        $do();

        return false;
    } catch (No) {
        return true;
    }
};

// The one door. What is not on its lists never goes out, and what is not known waits.
$server = Server::query()->where('name', 'Survival')->firstOrFail();
$on = "/api/client/servers/$server->uuid";
$inside = new Inside((new ReflectionClass(Gate::class))->newInstanceWithoutConstructor());
$door = fn (string $method, string $path, array|string|null $body = [], array $query = []): string => Door::decide($inside, $method, $path, $body, $query)->name;
foreach ([
    ['POST', '/api/client/account/api-keys'], ['POST', '/api/client/account/ssh-keys'], ['PUT', '/api/client/account/password'], ['PUT', '/api/client/account/email'],
    ['POST', '/api/client/account/two-factor'], ['PUT', '/api/client/extensions/aiaccess/connections/1'], ['POST', "$on/extensions/aiaccess/anything"], ['POST', "$on/files/pull"], ['POST', "$on/files/chmod"],
    ['POST', "$on/databases/1/rotate-password"], ['PATCH', "$on/files/write"], ['POST', "$on/../account/api-keys"], ['PUT', '/api/admin/settings'], ['POST', '/api/admin/api-keys'], ['PUT', '/api/admin/extensions/aiaccess'],
    ['POST', '/api/admin/nodes'], ['POST', '/api/admin/eggs/1/variables'], ['PUT', '/api/admin/eggs/1/script'], ['POST', '/auth/login'], ['POST', "$on/power\n"], ['POST', '/api/client/servers/00000000-0000-4000-8000-000000000000/power'],
] as [$method, $path]) {
    $is("never: $method $path", 'NeverHere', $door($method, $path));
}
foreach ([
    ['POST', "$on/files/delete", ['files' => ['a']]], ['POST', "$on/settings/reinstall"], ['POST', "$on/power", ['signal' => 'kill']], ['POST', "$on/power", []], ['POST', "$on/users", ['email' => 'a']],
    ['DELETE', "$on/schedules/1"], ['DELETE', "$on/databases/a"], ['POST', "$on/schedules/1/tasks", ['action' => 'something new']], ['POST', "$on/extensions/market/install"],
    ['DELETE', '/api/admin/nodes/3'], ['PUT', '/api/admin/nodes/3'], ['POST', '/api/admin/users'], ['PUT', "/api/admin/servers/$server->uuid/details", ['owner_id' => $server->owner_id]],
] as $one) {
    $is("waits: $one[0] $one[1]", 'Press', $door($one[0], $one[1], $one[2] ?? []));
}
foreach ([
    ['POST', "$on/files/decompress"], ['PUT', "$on/startup/variable", ['key' => 'A', 'value' => 'a; sh']], ['PUT', "$on/startup/variable", ['key' => 'A', 'value' => '$(sh)']], ['PUT', "/api/admin/servers/$server->uuid/startup", ['startup' => 'bash', 'egg_id' => $server->egg_id, 'docker_image' => $server->image]],
    ['PUT', "/api/admin/servers/$server->uuid/startup", ['startup' => 'java -jar server.jar', 'egg_id' => $server->egg_id, 'docker_image' => 'own/image']], ['POST', '/api/admin/servers', ['startup' => 'bash', 'egg_id' => $server->egg_id, 'docker_image' => $server->image]],
    ['PUT', "/api/admin/eggs/$server->egg_id", ['startup' => 'sh', 'docker_images' => 'Test|~byteprint-game:1']], ['PUT', "/api/admin/eggs/$server->egg_id", ['startup' => 'java -jar server.jar', 'docker_images' => 'Test|own/image']],
    ['POST', "$on/extensions/config/files", ['values' => [['key' => 'settings.restart-script', 'value' => './notes.txt']]]], ['POST', "$on/extensions/other/x", ['shell' => 'sh']], ['POST', "$on/extensions/unknown/x"], ['PUT', "/api/admin/servers/$server->uuid/details", ['owner_id' => 0]], ['POST', '/api/admin/eggs/catalog/import'],
] as $one) {
    $is("could open a shell: $one[0] $one[1] ".json_encode($one[2] ?? null), 'Shell', $door($one[0], $one[1], $one[2] ?? []));
}
$is('a known game is a usual press', 'Press', $door('PUT', "/api/admin/servers/$server->uuid/startup", ['startup' => 'java -jar server.jar', 'egg_id' => $server->egg_id, 'docker_image' => $server->image]));
$is('the usual words of settings are no shell', 'Press', $door('PUT', "$on/extensions/config/file", ['values' => [['key' => 'description', 'value' => 'a'], ['key' => 'subscription', 'value' => 'b']]]));
$is('the worst of several counts', ['Shell', 'Press', 'Go'], [Verdict::worst(Verdict::Press, Verdict::Shell, Verdict::Go)->name, Verdict::worst(Verdict::Go, Verdict::Press)->name, Verdict::worst()->name]);
foreach ([['POST', "$on/power", ['signal' => 'start']], ['PUT', "$on/settings/docker-image", ['docker_image' => 'x']], ['POST', "$on/backups"], ['POST', "$on/schedules"], ['POST', "$on/files/create-folder", ['name' => 'x']]] as $one) {
    $is("goes: $one[0] $one[1]", 'Go', $door(...$one));
}
$is('a plan is only a question', ['Go', 'Shell', 'Shell'], [$door('POST', "$on/extensions/market/plan"), $door('POST', "$on/extensions/other/plan"), $door('POST', "$on/extensions/market/plan/x")]);
foreach ([['root_admin' => true], ['root_admin' => '1'], ['password' => 'x']] as $body) {
    $is('no administrators and no passwords', 'NeverPower', $door('POST', '/api/admin/users', $body));
}
foreach ([['agree' => true], ['wish' => ['accepted' => 1]], ['eula' => 'yes'], ['ACCEPT_EULA' => 'TRUE'], ['key' => 'EULA', 'value' => 'TRUE'], ['to' => 'world/eula.txt'], ['terms' => ['mojang']], ['text' => 'eula = true']] as $body) {
    $is('another extension is not told a yes: '.json_encode($body), 'NeverAgreement', $door('POST', "$on/extensions/versions/changes", $body));
}
$is('and does get a no', 'Press', $door('POST', "$on/extensions/versions/changes", ['agree' => false, 'version' => '1.21']));

// What brings in people or code the program chose needs the second tick.
$is('other extensions', ['Shell', 'Shell', 'Press', 'Press', 'Shell'], [$door('POST', "$on/extensions/other/do"), $door('POST', "$on/extensions/worlds/import", ['file' => 'a.zip']), $door('POST', "$on/extensions/market/install", ['items' => []]),
    $door('PUT', "$on/extensions/config/file", ['path' => 'server.properties']), $door('PUT', "$on/extensions/config/file", ['path' => 'spigot.yml'])]);
$is('guests', ['Press', 'Shell', 'Shell', 'Shell'], array_map(fn (array $rights): string => $door('POST', "$on/users", ['email' => 'a@example.test', 'permissions' => $rights]), [['control.start', 'file.read'], ['control.console'], ['file.read', 'file.update'], ['something.new']]));
$friend = User::query()->where('username', 'friend')->firstOrFail();
$is('nobody gets the mail of somebody else', ['Press', 'NeverPower'], array_map(fn (string $mail): string => $door('PUT', "/api/admin/users/$friend->id", ['email' => $mail, 'root_admin' => false]), [$friend->email, 'eve@example.test']));

// Moving always waits: what is harmless in one place is read as an order in another.
foreach ([['a.yml', 'b.yml', 'Press'], ['a.md', 'b.yml', 'Press'], ['a.yml', 'plugins/../spigot.yml', 'Shell'], ['run.sh', 'a.txt', 'Press'], ['a.txt', 'run.sh', 'Shell'], ['a.txt', 'ops.json', 'Press'], ['plugins/x.jar', 'plugins/x.jar.off', 'Shell'], ['folder', 'other', 'Shell'], ['a.txt', 'user_jvm_args.txt', 'Shell'], ['a.txt', 'eula.txt', 'NeverAgreement'], ['eula.txt', 'old.txt', 'Press'], ['plugins/LuckPerms/config.yml', 'a.yml', 'Press']] as [$from, $to, $wanted]) {
    $is("move $from to $to", $wanted, $door('PUT', "$on/files/rename", ['root' => '/', 'files' => [['from' => $from, 'to' => $to]]]));
}

// What goes without a press is a short list of whole lines, and nothing is guessed from words.
foreach (['list' => true, '/list' => true, 'say hi' => true, 'time set day' => true, 'weather clear 100' => true, 'save-all flush' => true, 'say hi; op Eve' => false, 'say $(id)' => false, "say hi\nop Eve" => false, 'list Eve' => false, 'stop' => false, 'op Eve' => false, 'lpv x' => false, 'rcon_password x' => false, 'minecraft:list' => false, 'weather clear @a' => false] as $line => $wanted) {
    $is('command: '.json_encode($line), $wanted, Harmless::command((string) $line));
}
$old = "motd=a\nonline-mode=true\nwhite-list=true\nmax-players=5\n";
foreach ([[str_replace('5', '9', $old), true], [str_replace("\n", "\r\n", $old), true], ["# note\n$old", true], [str_replace('mode=true', 'mode false', $old), false], [str_replace('mode=true', 'mode:false', $old), false], [str_replace('mode=true', "mode=\\\nfalse", $old), false], [str_replace('online-', 'online\u002d', $old), false],
    [str_replace("white-list=true\n", '', $old), false], ["{$old}online-mode=false", false], ["{$old} online-mode=false", false], ["online-mode=false\n$old", false], ["{$old}motd=a", false], ["{$old}rcon.password=x", false], ["{$old}something-new=1", false], ["motd=a\\\n".substr($old, 7), false]] as [$new, $wanted]) {
    $is('server.properties: '.json_encode($new), $wanted, Harmless::file('/server.properties', $old, $new));
}
$is('notes go, settings of plugins do not', [true, false, false], [Harmless::file('/a/b.md', '', 'x'), Harmless::file('/plugins/a/config.yml', '', 'x'), Harmless::file('/a.txt', '', 'x')]);
$is('start values', [true, false, false, false, false], [Harmless::variable('MAX_PLAYERS', '5'), Harmless::variable('MAX_PLAYERS', '5 +x'), Harmless::variable('MAX_PLAYERS', '-x'), Harmless::variable('DL_PATH', 'x'), Harmless::variable('RCON_PASS', 'x')]);
$is('signs that cannot be seen stand there by number', "a[U+202E]b[CR]c\n\td", Facts::visible("a\u{202e}b\rc\r\n\td"));

// The file of the agreement
foreach (["eula=false\n", "#a\r\neula=false\r\n", '', "# eula=true\neula=false"] as $text) {
    $is('a no: '.json_encode($text), true, Door::isNo($text));
}
foreach (['eula=true', 'eula true', 'eula:true', '\u0065ula=true', "eula=false\\\n", "eu\\\nla=true", "# x\reula=true", " eula=false\neula=TRUE", "! x", "\xEF\xBB\xBFeula=false"] as $text) {
    $is('not a plain no: '.json_encode($text), false, Door::isNo($text));
}
foreach (['eula.txt' => true, 'EULA.TXT' => true, 'a/b/Eula.txt' => true, 'a\\eula.txt' => true, 'eula.txt.' => true, 'eula.txt ' => true, 'my-eula.txt' => false, 'eula.txt/readme' => false] as $path => $wanted) {
    $is("the file: $path", $wanted, Door::isLicence($path));
}

// Start commands. Only those of known games are known; everything else is treated like a shell.
$forge = 'java -Xms128M -XX:MaxRAMPercentage=95.0 -Dterminal.jline=false -Dterminal.ansi=true $( [[  ! -f unix_args.txt ]] && printf %s "-jar {{JAR}}" || printf %s "@unix_args.txt" )';
foreach ([
    ['java -Xms128M -XX:MaxRAMPercentage=95.0 -jar {{JAR}}', true], [$forge, true], ['java @user_jvm_args.txt @libraries/net/neoforged/unix_args.txt nogui', true], ['./bedrock_server', true],
    ['./srcds_run -game csgo -console -port {{SERVER_PORT}} +map de_dust2', true], ['./RustDedicated -batchmode +server.hostname \\"My server\\"', true],
    ['bash', false], ['', false], ['./start.sh', false], ['python3 -i', false], ['node index.js', false], ['{{MISSING}}', false], ['java -jar {{JAR}}; bash', false], ['java -jar {{JAR}} && sh', false], ['java -jar $(sh)', false], ["java -jar a.jar\nsh", false],
    ['java -javaagent:x.jar -jar {{JAR}}', false], ['java -XX:OnOutOfMemoryError=sh -jar {{JAR}}', false], ['java -cp a.jar groovy.ui.Console', false], ['java @evil.txt -jar a.jar', false], ['LD_PRELOAD=x.so java -jar a.jar', false], ['jshell', false], ['./srcds_run | sh', false], ['java -jar {{BAD}}', false],
] as [$line, $wanted]) {
    $is("start command: $line", $wanted, Console::game($line, ['JAR' => 'server.jar', 'BAD' => 'a.jar; sh']));
}

// When the node does not answer, nobody knows what runs. That is not harmless.
$lost = clone $server;
$node = clone $server->node;
$node->forceFill(['fqdn' => '127.0.0.1', 'daemonListen' => 1]);
$lost->setRelation('node', $node);
$is('its start command is known', true, Console::game($lost->startup, Console::values($lost)));
$is('a node that does not answer: unknown', false, Console::known($lost));

// What Plans says about a server, with a Plans that only answers.
if (! class_exists(\Plans\Plans::class)) {
    eval('namespace Plans; final class Plans { public static bool $open = true; public static array $may = []; public static function open(string $id, $server): bool { return self::$open; } public static function limit(string $id, $server, string $key): mixed { return self::$may[$key] ?? null; } }');
    $repository = app(Pterodactyl\Services\Extensions\ExtensionRepository::class);
    app()->instance(Pterodactyl\Services\Extensions\ExtensionRepository::class, new class
    {
        public function enabled(): Illuminate\Support\Collection
        {
            return collect(['plans' => true]);
        }
    });
    $is('a plan that says nothing', 'everything', Rules::planned($server));
    \Plans\Plans::$may = ['everything' => false];
    $is('a plan up to work', 'work', Rules::planned($server));
    \Plans\Plans::$may = ['everything' => true, 'work' => false];
    $is('a plan up to look', 'look', Rules::planned($server));
    \Plans\Plans::$open = false;
    $is('a plan without AI access', '', Rules::planned($server));
    app()->instance(Pterodactyl\Services\Extensions\ExtensionRepository::class, $repository);
}

foreach ([[], ['state' => 'running'], ['state' => 'running', 'utilization' => ['uptime' => 0]], ['utilization' => ['uptime' => 5]], ['state' => 'starting']] as $answer) {
    Pterodactyl\Facades\Daemon::swap(new class($answer)
    {
        public function __construct(private array $answer) {}

        public function server(): self
        {
            return $this;
        }

        public function details(): array
        {
            return $this->answer;
        }
    });
    $is('an answer that says too little: '.json_encode($answer), false, Console::known($server));
}

// Redirect addresses
foreach (['http://127.0.0.1:3118/callback' => true, 'http://localhost/callback' => true, 'http://[::1]:9/x' => true, 'https://claude.ai/api/mcp/auth_callback' => true, 'http://example.org/callback' => false, 'https://a.example/x#y' => false, 'javascript:alert(1)' => false, 'data:text/html,x' => false, 'cursor://x/y' => false, 'https://a@b.example/x' => false, '' => false, "https://a.example/\nx" => false] as $address => $wanted) {
    $is("redirect: $address", $wanted, Program::isRedirect($address));
}

// Changing one place
$files = (new ReflectionClass(Files::class))->newInstanceWithoutConstructor();
$work = (new ReflectionClass(AiAccess\Work::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(AiAccess\Work::class, 'cleaner'))->setValue($work, new Cleaner);
(new ReflectionProperty(Files::class, 'work'))->setValue($files, $work);
$is('one place', "a=1\r\nb=3\r\nc=4", $files->part('b=2', 'b=3', "a=1\r\nb=2\r\nc=4"));
$is('two lines', "x\ny\nq\n", $files->part("a\nb", "x\ny", "a\nb\nq\n"));
$is('not there', true, $no(fn () => $files->part('z', 'y', 'a')));
$is('there twice', true, $no(fn () => $files->part('a', 'y', "a\na")));
$secret = "motd=a\nrcon.password=hunter2abc\nx=1\n";
$is('covered', false, str_contains($files->covered($secret), 'hunter2abc'));
$is('a line beside a secret', "motd=b\nrcon.password=hunter2abc\nx=1\n", $files->part('motd=a', 'motd=b', $secret));
$is('the secret comes back when its mark stays', $secret, $files->whole($files->covered($secret), $secret));
$is('its mark in a new file is refused', true, $no(fn () => $files->whole($files->covered($secret), null)));
$is('its mark in another line is not turned into it', true, $no(fn () => $files->whole(str_replace('motd=a', 'motd=[password 1]', $files->covered($secret)), $secret)));

// A long secret does not swallow the settings below it, but a key over several lines stays covered as a whole.
$long = 'abcDEF123456abcDEF123456abcDEF123456abcD';
$text = $files->covered("management-server-secret=$long\nmanagement-server-tls-keystore=\nmanagement-server-tls-keystore-password=\nmax-chained-neighbor-updates=1000000\nmax-players=12\nmotd=x\n");
$is('settings below a secret stay', true, str_contains($text, "max-chained-neighbor-updates=1000000\nmax-players=12\nmotd=x") && ! str_contains($text, $long));
$is('a wrapped key is covered to its end', false, (bool) preg_match('~QUJD|ZZ12|gh5=~', $files->covered("$long\nQUJDabcdefabcdefQUJDabcdefabcdef12345678\nZZ12abcdefabcdefZZ12abcdefabcdef123gh5=\n")));

// What every tool says about itself
foreach (Tools::all() as $tool) {
    $is("name of $tool->name", 1, preg_match('~^[a-z][a-z0-9_]{1,63}$~D', $tool->name));
    $shown = $tool->shown();
    $is("$tool->name is described", true, strlen($shown['description'] ?? '') > 20 && ($shown['inputSchema']['type'] ?? '') === 'object');
    $is("$tool->name refuses what it does not know", true, $no(fn () => $tool->check(['no_such_field' => 1])));
}

echo "$good good, $bad bad\n";
exit($bad > 0 ? 1 : 0);
