<?php

declare(strict_types=1);

namespace AiAccess;

/** Ready tasks a person can pick in their program. They name the way, not the outcome. */
final class Prompts
{
    private const array ALL = [
        'why_it_does_not_start' => ['Find out why a server does not start', 'look', 'Finds the reason and repairs it, one careful step at a time.', [],
            'The game server {server} does not start. Find out why and repair it.
1. look_at_server and read_console. If the console is not enough, read logs/latest.log or the newest log with read_file. If a tool logs_check is there, use it first.
2. Say in one or two sentences what is wrong and how you know.
3. Change only what is needed. Prefer changes that can be taken back. If a plugin or mod is the reason, move its file to a folder beside it instead of deleting it.
4. Start the server with power and read the console again. If it still does not start, take back what did not help and look further. After three tries stop and tell me what you know.
5. At the end say what you changed and how I can take it back.'],
        'new_minecraft_server' => ['Set up a Minecraft server', 'work', 'Brings a fresh Minecraft server into the state you want.', ['wish' => 'What it should be, for example: survival for ten friends, with homes and protection'],
            'Set up the Minecraft server {server} for me. What I want: {wish}
1. look_at_server, list_files and read_settings to see what is there. If there is a world or plugins that somebody made, ask me before you touch them.
2. Ask me what you need to know and cannot see: version, difficulty, who may join, how many players. Not more than one round of questions.
3. If the tools of the extensions Versions and Market are there, use them for the software and the plugins. Take well-known plugins that fit the version, and only as many as my wish needs.
4. The rules of Mojang (EULA) have to be accepted by me. If eula.txt says false, tell me where I can read them and let me decide; do not accept them for me.
5. Change server.properties and the settings of the plugins with edit_file, start the server and read the console for errors.
6. At the end say what you did, in short, and what I should do next.'],
        'make_it_faster' => ['Make a server faster', 'work', 'Measures first, then changes what slows it down.', [],
            'The game server {server} is slow. Make it faster.
1. Measure first: look_at_server for memory and processor against the limits, read_console for warnings such as "Can\'t keep up", and the log for what repeats.
2. For Minecraft look at view-distance and simulation-distance in server.properties, at the settings of the server software, and at which plugins are there. Do not send commands that change the world.
3. Tell me what you found and what you would change, with the price of each change for the players. Wait for my yes.
4. Change one thing at a time, restart only when I say that nobody is playing, and measure again.
5. At the end say what became better, in numbers, and what a larger server would bring if the limits are the reason.'],
        'update_everything' => ['Update everything safely', 'work', 'Backup first, then updates, then a check that all still works.', [],
            'Update the game server {server} safely.
1. Look at what is there: software, version, plugins or mods. Use the tools of the extensions Market and Versions if they are there; without them tell me what is out of date and where I find it.
2. make_backup and wait until it is there. If no backup can be made, ask me before you go on.
3. Update plugins and mods that fit the version the server has now. Do not change to a newer version of the game without asking me: worlds cannot go back.
4. Restart when I say that nobody is playing, and read the console for errors.
5. If something does not work any more, take back that one update. At the end say what is new and what stayed old, and why.'],
    ];

    /** @return list<array<string, mixed>> */
    public static function all(Gate $gate): array
    {
        $all = [];
        foreach (self::ALL as $name => [$title, $level, $about, $asks]) {
            if (Level::has($gate->level(), $level)) {
                $all[] = ['name' => $name, 'title' => $title, 'description' => $about, 'arguments' => [['name' => 'server', 'description' => 'The id or the name of the server.', 'required' => true],
                    ...array_map(fn (string $ask, string $what): array => ['name' => $ask, 'description' => $what, 'required' => true], array_keys($asks), array_values($asks))]];
            }
        }

        return $all;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|Wrong
     */
    public static function get(Gate $gate, array $params): array|Wrong
    {
        $one = is_string($params['name'] ?? null) ? (self::ALL[$params['name']] ?? null) : null;
        if ($one === null || ! Level::has($gate->level(), $one[1])) {
            return new Wrong(-32602, 'There is no prompt with this name.');
        }
        $given = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $text = $one[4];
        foreach (['server', ...array_keys($one[3])] as $ask) {
            $word = is_string($given[$ask] ?? null) ? Say::name($given[$ask], 500) : '';
            if ($word === '') {
                return new Wrong(-32602, "The argument \"$ask\" is missing.");
            }
            $text = str_replace('{'.$ask.'}', '"'.$word.'"', $text);
        }

        return ['description' => $one[2], 'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]]];
    }
}
