<?php

declare(strict_types=1);

namespace AiAccess\Tools;

use AiAccess\Done;
use AiAccess\Facts;
use AiAccess\No;
use AiAccess\Say;
use AiAccess\Tool;
use AiAccess\Work;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;

/** The panel itself. Only for administrators, only behind its own switch. Passwords, tokens of nodes and rights of administrators never pass here. */
final class Panel
{
    /** What of each thing a program sees. Everything else stays away, also what the panel adds in a later version. */
    private const array SHOWN = [
        'servers' => ['id', 'uuid', 'uuid_short', 'identifier', 'external_id', 'name', 'description', 'status', 'is_suspended', 'suspended', 'limits', 'feature_limits', 'memory', 'swap', 'disk', 'io', 'cpu', 'threads', 'database_limit', 'allocation_limit', 'backup_limit', 'owner_id', 'user_id', 'node_id', 'allocation_id', 'egg_id', 'image', 'docker_image', 'startup', 'created_at'],
        'users' => ['id', 'uuid', 'external_id', 'username', 'root_admin', 'servers_count', 'created_at'],
        'nodes' => ['id', 'uuid', 'name', 'description', 'public', 'location_id', 'fqdn', 'scheme', 'behind_proxy', 'maintenance_mode', 'memory', 'memory_overallocate', 'disk', 'disk_overallocate', 'upload_size', 'daemon_listen', 'daemon_sftp', 'daemonListen', 'daemonSFTP', 'servers_count', 'allocated_resources', 'created_at'],
        'eggs' => ['id', 'uuid', 'name', 'author', 'description', 'docker_images', 'startup', 'features', 'servers_count', 'created_at'],
        'ports' => ['id', 'ip', 'ip_alias', 'alias', 'port', 'notes', 'server_id', 'assigned'],
        'locations' => ['id', 'short', 'long', 'nodes_count'],
        'variables' => ['id', 'name', 'description', 'env_variable', 'default_value', 'user_viewable', 'user_editable', 'rules'],
    ];

    private const array NUMBER = ['type' => 'integer', 'minimum' => 0, 'maximum' => 1_000_000_000];

    /** @return list<Tool> */
    public static function all(): array
    {
        $limits = ['memory' => self::NUMBER, 'swap' => ['type' => 'integer', 'minimum' => -1, 'maximum' => 1_000_000_000], 'disk' => self::NUMBER, 'io' => self::NUMBER, 'cpu' => self::NUMBER, 'databases' => self::NUMBER, 'ports' => self::NUMBER, 'backups' => self::NUMBER];

        return [
            new Tool('panel_look', 'panel', 'panel_servers', 'For administrators: lists servers, users, nodes, eggs (games), locations, or the ports of a node, twenty-five a page, or shows one of them. Passwords and tokens are never in it.',
                ['what' => ['type' => 'string', 'enum' => ['servers', 'users', 'nodes', 'eggs', 'locations', 'ports', 'variables']], 'id' => self::NUMBER + ['description' => 'Shows this one. For ports: the node. For variables: the egg.'], 'search' => ['type' => 'string', 'maxLength' => 100, 'description' => 'A part of the name.'], 'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10_000]],
                ['what'], self::look(...), server: false, reads: true, says: fn (Work $at): string => $at->text('what').' '.$at->text('search').$at->text('id')),
            new Tool('panel_server', 'panel', 'panel_servers', 'For administrators: makes a server, changes its owner or name, its limits, its start command and game, suspends or unsuspends it, or deletes it. Every change waits for a press of the person. Look up ids with panel_look first.',
                ['action' => ['type' => 'string', 'enum' => ['make', 'details', 'limits', 'startup', 'suspend', 'unsuspend', 'delete']], 'id' => self::NUMBER, 'name' => ['type' => 'string', 'maxLength' => 191], 'description' => ['type' => 'string', 'maxLength' => 1000], 'owner' => self::NUMBER + ['description' => 'The id of a user.'], 'egg' => self::NUMBER, 'image' => ['type' => 'string', 'maxLength' => 300], 'startup' => ['type' => 'string', 'maxLength' => 5000], 'environment' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 2000], 'description' => 'Variables of the egg by their env_variable.'], 'allocation' => self::NUMBER + ['description' => 'The id of a free port, from panel_look with ports.'], 'start' => ['type' => 'boolean', 'description' => 'For make: start it when it is installed.']] + $limits,
                ['action'], self::server(...), server: false, says: fn (Work $at): string => self::about($at, 'panel_server', 'name')),
            new Tool('panel_user', 'panel', 'panel_users', 'For administrators: makes a user (they choose their password through the e-mail the panel sends), changes the name of one, or deletes one. Administrators, e-mail addresses and passwords cannot be changed here. Every change waits for a press of the person.',
                ['action' => ['type' => 'string', 'enum' => ['make', 'change', 'delete']], 'id' => self::NUMBER, 'email' => ['type' => 'string', 'maxLength' => 191, 'description' => 'For make.'], 'username' => ['type' => 'string', 'maxLength' => 191], 'first_name' => ['type' => 'string', 'maxLength' => 191], 'last_name' => ['type' => 'string', 'maxLength' => 191]],
                ['action'], self::user(...), server: false, says: fn (Work $at): string => self::about($at, 'panel_user', 'username')),
            new Tool('panel_node', 'panel', 'panel_nodes', 'For administrators: switches maintenance of a node on or off, changes its name or limits, adds ports to it or takes one away, or deletes a node. New nodes are made in the panel, because their token is shown there. Every change waits for a press of the person.',
                ['action' => ['type' => 'string', 'enum' => ['change', 'add_ports', 'remove_port', 'delete']], 'id' => self::NUMBER + ['description' => 'The node.'], 'name' => ['type' => 'string', 'maxLength' => 100], 'maintenance' => ['type' => 'boolean'], 'memory' => self::NUMBER, 'disk' => self::NUMBER, 'ip' => ['type' => 'string', 'maxLength' => 45], 'ports' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 11], 'description' => 'Such as "25565" or "25570-25580".'], 'allocation' => self::NUMBER],
                ['action', 'id'], self::node(...), server: false, says: fn (Work $at): string => self::about($at, 'panel_node', '')),
            new Tool('panel_egg', 'panel', 'panel_eggs', 'For administrators: searches the catalog of games of the panel, adds a game from it, changes the name, description, start command or images of an egg, or deletes one. Everything but searching waits for a press of the person.',
                ['action' => ['type' => 'string', 'enum' => ['search', 'add', 'change', 'delete']], 'search' => ['type' => 'string', 'maxLength' => 100], 'catalog_id' => ['type' => 'string', 'maxLength' => 255], 'id' => self::NUMBER, 'name' => ['type' => 'string', 'maxLength' => 191], 'description' => ['type' => 'string', 'maxLength' => 2000], 'startup' => ['type' => 'string', 'maxLength' => 5000], 'images' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 300], 'description' => 'Name to image.']],
                ['action'], self::egg(...), server: false, says: fn (Work $at): string => self::about($at, 'panel_egg', 'catalog_id')),
        ];
    }

    /** @param array<string, mixed> $one @return array<string, mixed> */
    private static function only(string $what, array $one): array
    {
        $one = $one['attributes'] ?? $one;
        $all = array_intersect_key($one, array_flip(self::SHOWN[$what]));
        foreach (['limits', 'feature_limits', 'allocated_resources'] as $group) {
            isset($all[$group]) && $all[$group] = array_filter((array) $all[$group], is_scalar(...));
        }
        if ($what === 'servers') {
            $all += array_filter(['owner' => $one['user'] ?? null, 'node' => $one['node'] ?? null, 'egg' => $one['egg'] ?? null, 'startup' => $one['container']['startup_command'] ?? null, 'image' => $one['container']['image'] ?? null], is_scalar(...));
        }

        return $all;
    }

    /** What a person reads first. For something that is there it is the name the panel knows, never one the program sent along. */
    private static function about(Work $at, string $tool, string $new): string
    {
        $id = $at->get('id');
        $name = $id === null ? ($new === '' ? '' : $at->text($new)) : (Facts::of($tool, ['id' => $id], null, null)['id'] ?? '').' #'.$id;

        return trim($at->text('action').' '.$name);
    }

    private static function id(Work $at, string $field = 'id'): int
    {
        return (int) ($at->get($field) ?? throw new No("The field \"$field\" is missing."));
    }

    private static function look(Work $at): Done
    {
        $what = $at->text('what');
        $id = $at->get('id');
        if ($what === 'ports' || $what === 'variables') {
            $path = $what === 'ports' ? '/nodes/'.self::id($at).'/allocations' : '/eggs/'.self::id($at).'/variables';
            $id = null;
        } else {
            $path = "/$what".($id === null ? '' : ($what === 'servers' ? '/'.self::handle($at) : "/$id"));
        }
        $need = ['servers' => 'panel_servers', 'users' => 'panel_users', 'nodes' => 'panel_nodes', 'ports' => 'panel_nodes', 'locations' => 'panel_nodes', 'eggs' => 'panel_eggs', 'variables' => 'panel_eggs'][$what];
        if (! $at->gate->open('panel', $need)) {
            throw new No('This kind of step is switched off for this connection.');
        }
        $query = $id !== null ? [] : ['page' => (int) $at->get('page', 1), 'per_page' => 25] + ($at->text('search') === '' || in_array($what, ['ports', 'variables'], true) ? [] : ['filter' => [$what === 'users' ? 'username' : ($what === 'locations' ? 'short' : 'name') => $at->text('search')]]);
        $said = $at->inside->admin('GET', $path, query: $query);
        if ($id !== null) {
            return new Done(Say::others('data of this panel', $at->clean(Say::json(self::only($what, $said)))));
        }
        $meta = $said['meta']['pagination'] ?? [];

        return new Done(Say::others('data of this panel', $at->clean(Say::json([$what => array_map(fn (array $one): array => self::only($what, $one), $said['data'] ?? []), 'page' => $meta['current_page'] ?? 1, 'pages' => $meta['total_pages'] ?? 1, 'total' => $meta['total'] ?? null]))));
    }

    /** The administration knows servers by several names; the number is turned into the one its addresses take. */
    private static function handle(Work $at): string
    {
        $server = Server::query()->find(self::id($at)) ?? throw new No('This is not there.');

        return (string) $server->uuid;
    }

    private static function server(Work $at): Done
    {
        $action = $at->text('action');
        if ($action === 'make') {
            $egg = $at->inside->admin('GET', '/eggs/'.self::id($at, 'egg'));
            $egg = $egg['attributes'] ?? $egg;
            $variables = array_map(fn (array $one): array => $one['attributes'] ?? $one, $at->inside->admin('GET', '/eggs/'.self::id($at, 'egg').'/variables', query: ['per_page' => 100])['data'] ?? []);
            $environment = array_map(strval(...), array_column($variables, 'default_value', 'env_variable'));
            $said = $at->inside->admin('POST', '/servers', [
                'name' => $at->text('name'), 'description' => $at->text('description'), 'owner_id' => self::id($at, 'owner'), 'egg_id' => self::id($at, 'egg'),
                'docker_image' => $at->text('image') ?: (string) (array_values((array) ($egg['docker_images'] ?? []))[0] ?? ''), 'startup' => $at->text('startup') ?: (string) ($egg['startup'] ?? ''),
                'environment' => array_replace($environment, (array) $at->get('environment', [])) ?: (object) [], 'skip_scripts' => false,
                'memory' => self::id($at, 'memory'), 'swap' => (int) $at->get('swap', 0), 'disk' => self::id($at, 'disk'), 'io' => (int) $at->get('io', 500), 'cpu' => (int) $at->get('cpu', 0), 'threads' => null,
                'database_limit' => (int) $at->get('databases', 0), 'allocation_limit' => (int) $at->get('ports', 0), 'backup_limit' => (int) $at->get('backups', 0),
                'primary_allocation_id' => self::id($at, 'allocation'), 'start_on_completion' => (bool) $at->get('start', false),
            ]);

            return new Done('The server is made and is being installed: '.Say::json(self::only('servers', $said)));
        }
        $server = Server::query()->find(self::id($at)) ?? throw new No('This is not there.');
        $path = '/servers/'.$server->uuid;
        switch ($action) {
            case 'details':
                $body = fn (string $name, int $owner, ?string $about): array => ['name' => $name, 'owner_id' => $owner, 'description' => $about, 'external_id' => $server->external_id];
                $before = $body($server->name, $server->owner_id, $server->description);
                $at->inside->admin('PUT', "$path/details", $body($at->text('name', $server->name), (int) $at->get('owner', $server->owner_id), $at->text('description', (string) $server->description)));

                return new Done('Changed.', ['do' => 'admin', 'method' => 'PUT', 'path' => "$path/details", 'body' => $before]);
            case 'limits':
                $before = ['allocation_id' => $server->allocation_id, 'oom_disabled' => $server->oom_disabled, 'memory' => $server->memory, 'swap' => $server->swap, 'io' => $server->io, 'cpu' => $server->cpu, 'threads' => $server->threads, 'disk' => $server->disk, 'database_limit' => $server->database_limit, 'allocation_limit' => $server->allocation_limit, 'backup_limit' => $server->backup_limit];
                $new = array_filter(['memory' => $at->get('memory'), 'swap' => $at->get('swap'), 'disk' => $at->get('disk'), 'io' => $at->get('io'), 'cpu' => $at->get('cpu'), 'database_limit' => $at->get('databases'), 'allocation_limit' => $at->get('ports'), 'backup_limit' => $at->get('backups')], fn (mixed $one): bool => $one !== null);
                if ($new === []) {
                    throw new No('There is no limit to change.');
                }
                $at->inside->admin('PUT', "$path/build", array_replace($before, $new));

                return new Done('Changed.', ['do' => 'admin', 'method' => 'PUT', 'path' => "$path/build", 'body' => $before]);
            case 'startup':
                $now = $server->variables()->get()->mapWithKeys(fn ($one): array => [$one->env_variable => (string) ($one->server_value ?? $one->default_value)])->all();
                $before = ['startup' => $server->startup, 'egg_id' => $server->egg_id, 'docker_image' => $server->image, 'environment' => $now ?: (object) [], 'skip_scripts' => $server->skip_scripts];
                $at->inside->admin('PUT', "$path/startup", ['startup' => $at->text('startup', $server->startup), 'egg_id' => (int) $at->get('egg', $server->egg_id), 'docker_image' => $at->text('image', $server->image), 'environment' => array_replace($now, (array) $at->get('environment', [])) ?: (object) [], 'skip_scripts' => $server->skip_scripts]);

                return new Done('Changed. It counts after the next start.', ['do' => 'admin', 'method' => 'PUT', 'path' => "$path/startup", 'body' => $before]);
            case 'suspend': case 'unsuspend':
                if ($server->isSuspended() === ($action === 'suspend')) {
                    throw new No('It is like that already.');
                }
                $at->inside->admin('POST', "$path/suspension", ['suspended' => $action === 'suspend']);

                return new Done($action === 'suspend' ? 'The server is suspended.' : 'The server is open again.', ['do' => 'admin', 'method' => 'POST', 'path' => "$path/suspension", 'body' => ['suspended' => $action !== 'suspend']]);
            default:
                $at->inside->admin('DELETE', $path);

                return new Done('The server is deleted.');
        }
    }

    private static function user(Work $at): Done
    {
        $action = $at->text('action');
        if ($action === 'make') {
            $said = $at->inside->admin('POST', '/users', ['email' => $at->text('email'), 'username' => $at->text('username'), 'name_first' => $at->text('first_name'), 'name_last' => $at->text('last_name'), 'root_admin' => false, 'password' => null, 'external_id' => null]);

            return new Done('The user is made: '.Say::json(self::only('users', $said)));
        }
        $user = \Pterodactyl\Models\User::query()->find(self::id($at)) ?? throw new No('This is not there.');
        if ($user->root_admin) {
            throw new No('Administrators are changed in the panel only.');
        }
        if ($action === 'delete') {
            $at->inside->admin('DELETE', "/users/$user->id");

            return new Done('The user is deleted.');
        }
        $body = fn (string $username, string $first, string $last): array => ['email' => $user->email, 'username' => $username, 'name_first' => $first, 'name_last' => $last, 'external_id' => $user->external_id, 'root_admin' => false];
        $before = $body($user->username, (string) $user->name_first, (string) $user->name_last);
        $at->inside->admin('PUT', "/users/$user->id", $body($at->text('username', $user->username), $at->text('first_name', (string) $user->name_first), $at->text('last_name', (string) $user->name_last)));

        return new Done('Changed.', ['do' => 'admin', 'method' => 'PUT', 'path' => "/users/$user->id", 'body' => $before]);
    }

    private static function node(Work $at): Done
    {
        $id = self::id($at);
        switch ($at->text('action')) {
            case 'add_ports':
                $at->inside->admin('POST', "/nodes/$id/allocations", ['ip' => $at->text('ip'), 'ports' => array_values((array) $at->get('ports', []))]);

                return new Done('The ports are added.');
            case 'remove_port':
                $at->inside->admin('DELETE', "/nodes/$id/allocations/".self::id($at, 'allocation'));

                return new Done('The port is taken away.');
            case 'delete':
                $at->inside->admin('DELETE', "/nodes/$id");

                return new Done('The node is deleted.');
            default:
                $node = \Pterodactyl\Models\Node::query()->find($id) ?? throw new No('This is not there.');
                $before = ['name' => $node->name, 'description' => $node->description, 'location_id' => $node->location_id, 'fqdn' => $node->fqdn, 'scheme' => $node->scheme, 'behind_proxy' => $node->behind_proxy, 'public' => $node->public, 'memory' => $node->memory, 'memory_overallocate' => $node->memory_overallocate, 'disk' => $node->disk, 'disk_overallocate' => $node->disk_overallocate, 'daemon_base' => $node->daemonBase, 'daemon_listen' => $node->daemonListen, 'daemon_sftp' => $node->daemonSFTP, 'upload_size' => $node->upload_size, 'maintenance_mode' => $node->maintenance_mode];
                $new = array_filter(['name' => $at->get('name'), 'maintenance_mode' => $at->get('maintenance'), 'memory' => $at->get('memory'), 'disk' => $at->get('disk')], fn (mixed $one): bool => $one !== null);
                if ($new === []) {
                    throw new No('There is nothing to change.');
                }
                $at->inside->admin('PUT', "/nodes/$id", array_replace($before, $new));

                return new Done('Changed.', ['do' => 'admin', 'method' => 'PUT', 'path' => "/nodes/$id", 'body' => $before]);
        }
    }

    private static function egg(Work $at): Done
    {
        switch ($at->text('action')) {
            case 'search':
                $said = $at->inside->admin('GET', '/eggs/catalog');
                $search = $at->text('search');
                $found = [];
                foreach ($said['data'] ?? $said as $one) {
                    $one = is_array($one) ? ($one['attributes'] ?? $one) : [];
                    if (isset($one['id'], $one['name']) && ($search === '' || mb_stripos($one['name'].' '.($one['description'] ?? ''), $search) !== false)) {
                        $found[] = ['catalog_id' => $one['id'], 'name' => $one['name'], 'about' => Say::name((string) ($one['description'] ?? ''), 160)];
                    }
                }

                return new Done(Say::others('the catalog of games', Say::json(['games' => array_slice($found, 0, 40), 'total' => count($found)])));
            case 'add':
                $said = $at->inside->admin('POST', '/eggs/catalog/import', ['catalog_id' => $at->text('catalog_id')]);

                return new Done('The game is added: '.Say::json(self::only('eggs', $said)));
            case 'delete':
                $at->inside->admin('DELETE', '/eggs/'.self::id($at));

                return new Done('The egg is deleted.');
            default:
                $id = self::id($at);
                $egg = Egg::query()->find($id) ?? throw new No('This is not there.');
                $images = fn (array $all): string => implode("\n", array_map(fn (string $name, string $image): string => "$name|$image", array_map(strval(...), array_keys($all)), array_values($all)));
                $new = array_filter(['name' => $at->get('name'), 'description' => $at->get('description'), 'startup' => $at->get('startup'), 'docker_images' => $at->get('images') === null ? null : $images((array) $at->get('images'))], fn (mixed $one): bool => $one !== null);
                if ($new === []) {
                    throw new No('There is nothing to change.');
                }
                $before = ['name' => $egg->name, 'description' => $egg->description, 'docker_images' => $images($egg->docker_images), 'startup' => $egg->startup, 'force_outgoing_ip' => $egg->force_outgoing_ip, 'file_denylist' => (array) $egg->file_denylist, 'features' => (array) $egg->features,
                    'config_from' => $egg->config_from, 'config_stop' => $egg->config_stop, 'config_startup' => $egg->config_startup, 'config_logs' => $egg->config_logs, 'config_files' => $egg->config_files];
                $at->inside->admin('PUT', "/eggs/$id", array_replace($before, $new));

                return new Done('Changed.', ['do' => 'admin', 'method' => 'PUT', 'path' => "/eggs/$id", 'body' => $before]);
        }
    }
}
