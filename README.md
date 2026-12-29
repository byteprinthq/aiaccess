# AI access

Claude Code or another AI program works on your servers: it finds out why one does not start, installs a plugin, changes settings. You choose what it may
do, see every step, and what is not known to be harmless waits for your press.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The page AI access in the account: a line to copy, a step that waits and the connected programs](art/page.webp)

- **Your own AI program.** There is no AI in here and no key of ours. The program you use already connects to your panel through MCP, the usual way for AI programs to use other things.
- **Never more than you.** Every step runs with your rights at that moment, through the panel's own checks. A right that is taken from you is gone for the program too.
- **You choose how far.** Look, work, everything, and for administrators the panel. For all your servers or some, for a time you choose.
- **It waits for you.** Deleting, giving rights, installing, taking back, and everything nobody can judge from outside happens only when you press in the panel.
- **Private things are covered.** Passwords, tokens, keys, IP and e-mail addresses are replaced before anything goes to the program. It can write a new password without reading the old one.
- **Off until the owner wants it.** After the installation no address answers.

## Every feature in pictures

### Connect Claude Code with one line

Open **AI access** in your account, copy the line, run it in a terminal and type `/mcp` in Claude Code. Your browser opens. The picture at the top shows the page.

For other programs there is an address to enter, and for programs without a browser a key. You see it once; it ends by itself and can be tied to IP addresses.

### Decide what it may do

The panel shows who asks and where the program comes from. You choose the servers, the level, the time and the kinds of steps.

![The page where you choose servers and level for a program](art/consent.webp)

### Press, or say no

![A step that waits: a folder is to be deleted](art/waiting.webp)

A press counts once, for exactly this step, for ten minutes. If the file changed in the meantime, it does not count.

### See every step on a server, and take it back

![The list of steps on a server](art/server.webp)

### Decide for the whole panel, as its owner

Who may use it, the highest level, keys, limits, files that stay closed, and one button that ends every connection.

![The settings of the owner](art/owner.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="AI access in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="AI access on a phone">

## Install

You need Pterodactyl v2 with PHP 8.4, and a panel address that begins with `https`.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/aiaccess/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/aiaccess

Then open **Admin > AI access** and switch it on.

**Web server.** Many panels hide every address that begins with a dot, and with it the place where programs look for the sign-in. The page of the owner notices that and
shows the lines to add for nginx. Claude Code works without them with the line from the account. Other programs can use a key.

## Levels

| Level | What it may do |
|---|---|
| Look | State, console, files, settings, backups, schedules. Nothing changes |
| Work | Also start and stop, commands, files, start settings, schedules, backups, and the tools of other extensions |
| Everything | Also bring back or delete backups, databases, people with access, deleting files, reinstalling |
| Panel | Only administrators, and only when the owner allows it: servers, users, nodes and games of the whole panel |

These happen without a press: starting, stopping and restarting; a few commands that only ask or talk (`list`, `say`, `tps`, `save-all`, the time and the
weather) on a console known to be that of a game; a few settings in `server.properties` such as `motd`, `max-players` and `view-distance`; notes that end with `.md`; new folders, copies,
archives, backups, databases; the name, an image the egg offers, and the version or the number of players in the start settings.
**Everything else waits.** Two switches in the settings of a connection lift that. They are off, and you find them only in the panel, never on the page where a program signs in:

- **Do not ask me first.** Steps that cannot be undone, that give somebody power in the game or that go through another of our extensions happen at once.
  That includes plugins and mods from the catalogues of Market. A plugin is a program, and somebody can publish a bad one.
- **Not for a shell either.** The program can then run any command on this server. It covers consoles that are not known to be those of a game, start commands and start values
  that could open a shell, scripts, archives and `.jar` files, guests who may do more than look and start, a new owner, a new game for the panel, and extensions that are not ours. Without this switch all of that keeps waiting, also when the first is on.

Deleting servers, users, nodes and games waits even with both.

**Never through AI access:** agreements with the maker of a game such as Mojang's, passwords, second factors, API and SSH keys, making administrators, settings of the panel and of
AI access, new connections.

## With other extensions

When they are installed, the program gets their tools too: Logs, Market, Versions, Worlds, Players, Config and Backups Plus. What changes something waits for your press, unless you switched on "Do not ask me first".

Your own extension can bring tools: put a file `ai.json` beside its `extension.json`.

```json
{
  "tools": [
    {
      "name": "myextension_list",
      "title": { "en": "List my things" },
      "description": "What it does and when to use it, for the program.",
      "level": "look",
      "method": "GET",
      "path": "/things",
      "input": { "search": { "type": "string", "description": "A part of the name.", "maxLength": 60 } }
    }
  ]
}
```

The name begins with the id of the extension. `path` is an address of its own under a server. The file cannot say that a change is harmless: every change waits.

## What it protects against, and what not

**It protects against**

- a program that wants more than you gave it: the level, the servers and your rights are checked at every step, also when it asks by hand,
- orders hidden in the console, in names or in files: they are marked as text of others, and what they ask for goes through the same door as everything else,
- a stolen sign-in: tokens last a short time, work only at this panel, are stored only as fingerprints, and using one twice ends the connection,
- foreign pages and programs: the sign-in goes back only to the exact address of the program, and a browser that is signed in opens nothing at the address for programs,
- somebody else pressing: only you can, signed in to the panel.

**It does not protect against**

- **what the program does with what it reads.** What you let it see goes to the maker of your AI program or its model. Covering finds the usual shapes of passwords and keys, not every secret. Close files with secrets, or do not connect that server,
- **a press you did not read.** A command on a console that is a shell can do everything the server can, accepting an agreement included. The same holds for everything when you switch on "Not for a shell either",
- **a plugin that is bad itself**, or a changed `server.jar`. Market checks where a file comes from, not what it does,
- **"Do not ask me first".** From then on the program may give anybody power in your game, by a command or by the settings of a plugin. Nobody looks at each step any more,
- **bad advice.** An AI can be wrong. Let it make a backup first,
- **somebody who has your account** or the key you made.

For whoever wants to check it: [every way in and every guard](docs/WAYS.md), with the tests.

## What was not tried

- Work by a real AI. The program Claude Code 2.1.325 itself signs in, connects and finds the tools, but no AI has worked through it yet: the three real tasks were done by a test program with the same tools.
- The line with `add-json` for panels that hide the sign-in, up to the end. Claude Code accepts it, but only for `https`, and the test panel had none.
- The tools of Backups Plus.
- Programs that want to be called back at an address of their own kind, such as `cursor://`. They are refused, because anybody can claim such an address. Use a key there.

## What leaves your panel

As long as it is off: nothing. When it is on, a connected program gets the answers to what it asks. The panel itself calls out only to read the public description of a program that
shows one, such as Claude Code: over `https`, never into your own network. No statistics, nothing to us.

## Settings

| Setting | At first | What it does |
|---|---|---|
| AI access | **off** | Off: no address answers and running steps end |
| Highest level | Everything | Nobody can give a program more |
| Who may use it | everybody | Or only administrators, or only some users |
| Panel level for administrators | off | See above |
| Allow keys | on | Off: only sign-in through the browser |
| Allow unknown programs | on | Off: only programs that show where they come from |
| Limits | 60 steps a minute, 2 at once for a person, 6 for the panel, 10 connections, 90 days | |
| Days the list of steps is kept | 30 | |
| Close these files too | empty | Names or paths, one in each line |

Pages and sign-in are in English, Arabic, German, French, Spanish, Russian and Chinese. The panel's own activity page shows its sentences only in English; for any other language
it needs the extension [Languages](https://github.com/bloxent/languages).

With [Plans](https://github.com/bloxent/plans) you decide for each server whether AI programs may work there, and how far.

## Remove

    blx remove aiaccess   # also ends every connection and deletes the settings and the list of steps

## License

See [LICENSE](LICENSE).

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
