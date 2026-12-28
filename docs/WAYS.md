# Every way in, every guard

For whoever checks the safety of AI access. Rows: everything by which something reaches a server or the panel. Columns: what stands in its way.
`tests/table.mjs` takes the list of tools from the running panel, so a tool that is missing here is an error, and it tries every cell marked **T**.
A cell without a **T** says what the code does; no test goes through it one by one.

## One door

Everything a program changes is a request to the panel, sent by `Inside::ask()` in the name of the person. Right before it goes out, `Door::decide()` looks at
exactly what is sent and says one of three things:

- **Go**: known to be harmless.
- **Press**: everything that is on the list and not known to be harmless. The step stops before anything went out and waits for the person.
- **Never**: everything that is not on the list, and three things that are: an agreement with the maker of a game, administrators, passwords.

No tool says anything about itself, and nothing is remembered from earlier steps. A new tool, a new address of the panel or an extension nobody knows is
refused or waits until somebody writes it into the door.

**Two ticks** in the settings of a connection say what a person permits for good. Both are off at first, both are only set in the panel; the page of the sign-in
does not have them, and does not take them when a form is made up.

| | No tick | "Do not ask me first" | and "Not for a shell either" |
|---|---|---|---|
| Harmless | goes | goes | goes |
| Press | waits | goes | goes |
| Could open a shell | waits | waits, T | goes, T |
| Deleting servers, users, nodes, games | waits | waits | waits, T |
| Never | never | never | never |

The second does not count without the first and goes off with it (T).

| Guard | Place | Asked |
|---|---|---|
| Connection lives, switch is on, person may use it, second factor the panel asks for, addresses of a key | `Gate::holds()` | at the start, before every single request, every second while a step waits for something |
| Level, kinds of steps, chosen servers, plan of the server, suspended | `Runner::ready()` | when asked, and again when pressed |
| Right of the person | the panel itself | at every request |
| Go, press or never | `Door::decide()` | at every request that changes something, also when a step is taken back |
| What was pressed for is what is there | `Tool::$mark`, `Back::kept()` | under the lock, right before the step |
| Secrets covered | `Work::clean()`, `Work::covered()` | on every answer |
| Limits | `Runner::call()`, `Runner::slot()`, `Inside::leaves()` | before every step |
| Log | the panel's own lines with the name of the program, and one line for each step | at every step that runs |

## What could open a shell

`Verdict::Shell` in the door. `tests/table.mjs` tries each line with no tick, with one and with both; with both it also looks that it happens, except where the
last column says otherwise.

| Way | Tool | With both |
|---|---|---|
| A command on a console that is not known to be that of a game | `send_command`, T | happens |
| The same as a task of a schedule | `change_schedule`, T | happens |
| A start value after which the start command is not that of a known game, or that is more than one plain word, such as an address to load from or one more option | `change_settings`, T | happens |
| A start command that is not that of a known game, or an image the game does not offer, for a server | `panel_server`, T | happens |
| The same for a new server | `panel_server` | `unit.php`, only the door |
| The start command of a game in the panel, T; its images | `panel_egg` | happens; images: `unit.php`, only the door |
| Writing a file that could be run, or that gives arguments to Java | `write_file`, `edit_file`, T | happens |
| Giving a file such a name | `manage_files`, T | happens |
| A line in a settings file that says what the game shall start, such as `restart-script` | `edit_file`, `write_file`, T | happens |
| The same through another extension | `config_change` and all others, T | goes through the door; Config then refused the made up fingerprint |
| Unpacking an archive | `manage_files`, T | happens |
| Inviting a guest, or changing one, with any right outside `Door::QUIET` | `manage_people`, T | happens |
| Another owner for a server, T, or a new server for somebody else | `panel_server` | happens |
| A game from the catalogue of the panel | `panel_egg` | `unit.php`, only the door |
| Any address of another extension outside `Door::OURS` | tools of other extensions | `unit.php`, only the door |

## Tools of AI access

Right **P**: the panel answers for this person.

| Way | Right | Level | Chosen servers | Suspended | Goes without a press | Never | Secrets | Limit | Log | Taking back |
|---|---|---|---|---|---|---|---|---|---|---|
| `power` | P, T | work, T | T | T | start, stop, restart; kill waits, T | | T | T | yes | no |
| `send_command` | P, T | work, T | T | T | 1; else waits, T | agreement | T | T | T | no |
| `edit_file` | P, T | work, T | T | T | 2; else waits, T | agreement | T | T | yes | waits, fingerprint |
| `write_file` | P, T | work, T | T | T | 2; else waits, T | agreement | T | T | T | waits, fingerprint |
| `manage_files` | P, T | work, T | T | T | new folder, copy, pack; else waits, T. No folder is moved | agreement | T | T | yes | waits, fingerprint |
| `change_settings` | P, T | work, T | T | T | name, offered image, and 3; else waits | agreement | T | T | T | waits, value has to be the same |
| `change_schedule` | P, T | work, T | T | T | when every task would go on its own; else waits, T | agreement | T | T | yes | waits, fingerprint |
| `make_backup` | P, T | work, T | T | T | yes | | T | T | yes | no |
| `take_back` | P | as the step | as the step | as the step | never alone | agreement | T | T | yes | no |
| `manage_backup` | P, T | everything, T | T | T | lock and unlock; else waits, T | | T | T | yes | waits, fingerprint |
| `manage_database` | P, T | everything, T | T | T | making; else waits, T | passwords | T | T | yes | no |
| `manage_people` | P, T | everything, T | T | T | nothing, T | | T | T | yes | waits, fingerprint |
| `delete_files` | P, T | everything, T | T | T | nothing, T | | T | T | yes | no |
| `reinstall_server` | P, T | everything, T | T | T | nothing, T | when the installation touches the agreement | T | T | yes | no |
| `panel_server` | administrators | panel, T | all | is what it changes | nothing, T | agreement, also in what the egg brings along | yes | T | yes | waits, fingerprint |
| `panel_user` | administrators | panel, T | all | does not apply | nothing, T | administrators, passwords | yes | T | yes | waits, fingerprint |
| `panel_node` | administrators | panel, T | all | does not apply | nothing, T | new nodes, tokens | yes | T | yes | waits, fingerprint |
| `panel_egg` | administrators | panel, T | all | does not apply | searching; else waits, T | agreement | yes | T | yes | waits, fingerprint |

1. The console is known to be that of a game, and the whole command is one of the few in `Harmless::COMMANDS`: asking or talking, and nothing else. Known means: the
   start command is one of a short list (`Console::game()`), the node answers, and nothing about the start changed since the process began.
2. Notes (`.md`), and `server.properties` when every line in it is written plainly as `name=value` and only settings in `Harmless::SETTINGS` differ, also by a line
   that is gone. Every other file waits: a plugin may read commands for the console from it.
3. One of `Harmless::VARIABLES` with one plain word, on a server whose start command is that of a known game before and after.

There are no lists of bad words behind these three. A review tried one, and there was always one more way to write the same.

## Tools that only read

| Way | Right | Chosen servers | Secrets |
|---|---|---|---|
| `list_servers`, `look_at_server`, `check_step` | only servers and steps of this person and connection | T for `look_at_server` | T for `look_at_server` |
| `read_console`, `list_files`, `read_file`, `read_settings`, `read_details` | P, T for files and settings | T | T |
| `panel_look` | administrators, level panel, T in `attacks.mjs` | all | covered |

## Tools of other extensions

They exist only when the extension is installed. Everything that changes something waits: from here nobody can see what an extension does behind its address.
Two addresses take a question by POST and only answer it, `/plan` of Market and of Versions; they stand in the door by name.

| Way | Right | Level | Chosen servers | Suspended | Press |
|---|---|---|---|---|---|
| `logs_check`, `config_files`, `config_read`, `worlds_list`, `players_list`, `versions_look`, `market_installed` | P, T | look | T | reads | reads |
| `versions_list`, `versions_builds`, `versions_plan`, `market_search`, `market_versions`, `market_plan`, `market_change` | P | look | same code | reads | reads |
| `logs_repair`, `config_change`, `worlds_create`, `worlds_switch`, `players_do`, `versions_change`, `market_install`, `market_remove` | P, T | work, T | T | T | always, T |
| `backups_plus_list` | P | look | same code | reads | reads |
| `backups_plus_make`, `backups_plus_beside`, `backups_plus_restore` | P | work, everything | same code | same code | always. **Not tried**: Backups Plus was not on the test panel |

## Ways that are no tools

| Way | Guard | Test |
|---|---|---|
| Pressing in the panel | session of the same person with the token of the page, bound to the step, ten minutes, once | `attacks.mjs`: foreign person, no token, four at once |
| Taking back in the panel | the person with their own rights; the door is not asked, because it is the person; fingerprint | `agreement.mjs`, `ways.mjs` |
| Signing in | PKCE, exact address back, own origin, cannot be framed | `protocol.mjs` |
| Text on the server that gives orders | marked as text of others; what it asks for goes through the same door | `attacks.mjs` |
| Another extension that brings an `ai.json` of its own | describes tools; cannot say that one of them is harmless | `Door`, `unit.php` |

## What the tests of single ways cover

`agreement.mjs`: every way a yes to the agreement of a game could reach a server. `ways.mjs`: moving and taking back, consoles that run something else than is set,
schedules made by a person, rules of the panel. `attacks.mjs`: other people, replay, two at once, huge things. `unit.php`: the lists of the door, known start commands,
a node that does not answer, the covering.

## What stays open

- With both ticks, one line on a shell can do everything the server can, the file of the agreement included. The same holds for a press on such a command:
  whoever presses should read it.
- With the first tick alone, Market still installs plugins and Versions still changes the game, both only from the catalogues they know. A plugin is a
  program, and anybody can publish one there. The text beside the tick says so.
- Which settings start something is decided by their names (`script`, `exec`, `shell`, `java`, `jvm`). A plugin that calls it something else is not seen.
  This only matters with the first tick; without it every such file waits.
- A known start command says which program runs, not what is inside. A changed `server.jar` or a plugin may open a shell of its own.
- Between the last look and a change by somebody outside the panel (SFTP, a plugin) lies one request to the node.
- A schedule is looked at when a program makes, changes or runs it. If a person turns the server into a shell later, its commands go there.
- An archive cannot be looked into. After unpacking, a yes to the agreement in that folder is set to no; one in a deeper folder stays, where no server reads it.
