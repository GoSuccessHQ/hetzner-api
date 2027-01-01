# Cloud API

`GoSuccess\Hetzner\Cloud\HetznerCloud` talks to `https://api.hetzner.cloud/v1`
with one project's API token (Hetzner Console → Security → API tokens).

```php
$cloud = new HetznerCloud($token);
```

## Resources

| Method | Operations |
|---|---|
| `locations()` | `list_locations`, `get_location` |
| `serverTypes()` | `list_server_types` |
| `images()` | `list_images`, `get_image`, `delete_image` |
| `networks()` | `list_networks` |
| `placementGroups()` | `list_placement_groups` |
| `sshKeys()` | `list_ssh_keys` |
| `pricing()` | `get_pricing` |
| `servers()` | `list_servers`, `get_server`, `create_server`, `update_server` (name, labels), `delete_server`, `enable_server_backup`, `disable_server_backup`, `change_server_protection`, `shutdown_server`, `poweroff_server`, `poweron_server`, `reset_server`, `change_server_type`, `create_server_image` (snapshots), `rebuild_server`, `list_server_actions` |
| `firewalls()` | `list_firewalls`, `get_firewall`, `create_firewall`, `set_firewall_rules`, `apply_firewall_to_resources`, `remove_firewall_from_resources`, `delete_firewall` |
| `actions()` | `get_action`, and `wait()` |

## Lists

Every list resource has `list(page, perPage, filters)` for one page (a `Page`
with `items` and `pagination`) and `all(filters)`, a generator over every page
with 50 entries each. Filters are the operation's query parameters; a list value
is sent as repeated keys (`['sort' => ['name', 'id']]` → `sort=name&sort=id`).

```php
foreach ($cloud->servers()->all(['label_selector' => 'managed-by=gosuccess-control']) as $server) {
    echo "{$server->name} {$server->ipv4}\n";
}
```

The walk ends when `next_page` is null or does not grow, so a server that
repeats a page cannot loop it; one that keeps announcing new pages raises
`SerializationException` after `ClientOptions::$maxPages` pages (100, i.e.
5,000 entries).

## Single reads and deletes

`get($id)` returns null only when Hetzner answers 404 with the code `not_found`.
A 404 without it (a proxy's page) or with another code (e.g.
`firewall_resource_not_found` when removing a firewall from a server that is
gone) raises `NotFoundException`: it is no proof that the resource is gone.
`delete($id)` returns false in the same case and true otherwise.

## Names and labels

`servers()->rename($id, $name)` sends only the name and `updateLabels($id,
$labels)` only the labels (replacing all of them); each leaves the other as it
is and returns the updated server. A name must be unique in the project and a
valid hostname (RFC 1123); otherwise Hetzner answers `uniqueness_error` (409,
`ConflictException`) or `invalid_input` (422, `ValidationException`).

## Actions

Most changes return actions that finish later. `wait()` polls until the action
is no longer running and returns it, `success` or `error` alike; Hetzner's code
and message are in `$action->error`. The limit is wall time, the polling
requests with their retries and rate limit waits included: no poll starts at or
after it, a poll still running then is given up, and `ActionTimeoutException`
(with the last state in `$action`) comes instead, also a little earlier when
no further poll or retry fits. A failure before the limit
that the retries do not solve is raised as usual.

```php
$action = $cloud->actions()->wait($cloud->servers()->enableBackup($id), timeout: 120.0);
```

Server actions: `enableBackup`, `disableBackup` (Hetzner deletes the
existing backups with it), `changeProtection`, `shutdown` (ACPI, the system
may ignore it), `powerOff`, `powerOn`, `reset` (hard reset, for a system that
no longer answers) and `changeType($id, $type, $upgradeDisk)`. A type change needs a stopped server and a type with the same
`storage_type` and an equal or bigger disk; with `$upgradeDisk` false the disk
keeps its size, so the type can be downgraded later.

`servers()->listActions($id, $page, $perPage, $filters)` and
`servers()->allActions($id, $filters)` list a server's actions, filtered by
`status` and sorted by `sort`. Since a `POST` is never retried, a request whose
answer was lost may or may not have reached Hetzner; look at the server's
actions before sending it again.

```php
$running = iterator_to_array($cloud->servers()->allActions($id, ['status' => 'running']), false);

foreach ($running as $action) {
    if ($action->command === 'rebuild_server') {
        $cloud->actions()->wait($action, timeout: 1800.0);
    }
}
```

## Snapshots and rebuilds

`createSnapshot($id, $description, $labels)` copies the server's disk into an
image of type `snapshot`. It is independent of the server, survives its
deletion and is billed per GB (`$image->imageSize`). The server should be off
first, or the disk may be inconsistent and the image unreadable; the action of
`shutdown` only says that the request was sent, so wait for the status `off`
and fall back to `powerOff`. Wait for the snapshot's action before relying on
the image. `rebuild($id, $image)` overwrites the disk
with an image (its ID or name); Hetzner powers the server off first, and
`rootPassword` is set only when no SSH keys are used.

```php
$cloud->servers()->shutdown($id);

for ($tries = 0; $cloud->servers()->get($id)?->status !== 'off' && $tries < 30; $tries++) {
    sleep(2);
}

if ($cloud->servers()->get($id)?->status !== 'off') {
    $cloud->actions()->wait($cloud->servers()->powerOff($id), timeout: 120.0);
}

$snapshot = $cloud->servers()->createSnapshot($id, 'before upgrade', ['purpose' => 'rollback']);
$cloud->actions()->wait($snapshot->action, timeout: 1800.0);

// Roll back.
$cloud->actions()->wait($cloud->servers()->rebuild($id, $snapshot->image->id)->action, timeout: 1800.0);

// Clean up: collect first, since deleting while paging would skip entries.
$snapshots = iterator_to_array($cloud->images()->all(['type' => 'snapshot', 'label_selector' => 'purpose=rollback']), false);

foreach ($snapshots as $image) {
    $cloud->images()->delete($image->id);
}
```

`images()->get($id)` returns null and `images()->delete($id)` false only when
Hetzner answers 404 with `not_found`; only snapshots and backups can be deleted.

## Errors

Every exception implements `GoSuccess\Hetzner\Exception\HetznerException`.
Errors keep Hetzner's `error.code` in `errorCode` (`not_found`,
`uniqueness_error`, `invalid_input`, `locked`, `protected`, `resource_in_use`,
`resource_unavailable`, …), and `invalid_input` the messages per field in
`fields`. The class follows the status (`AuthenticationException` 401,
`ForbiddenException` 403, `NotFoundException` 404, `ConflictException` 409,
`ValidationException` 422, `RateLimitException` 429, `ServerException` 5xx);
a redirect is an error too, since the client never follows one. An answer
outside the specification raises `SerializationException` with the path of the
field (`servers[3].server_type.name`), never its value.

## Retries and the rate limit

Network failures and 5xx are retried with backoff for `GET`, `PUT` and
`DELETE`, never for `POST`: a repeated `POST /servers` would order a second
server. For the same reason the built-in transport sends every `POST` over a new
connection: on a reused one, libcurl may send it again by itself. A `429` is
retried for every method (Hetzner did not run the request)
after waiting for `RateLimit-Reset`, at least `retryBaseDelay` and at most
`maxRetryDelay`; with `ClientOptions(retryOnRateLimit: false)` it throws at once.
`$cloud->rateLimit()` returns what the last response reported: requests per
hour (3600 by default, per project), what is left, and when it is full again.

## Secrets

The token, a server's user data (which may carry a bootstrap token) and a root
password are masked in `print_r`/`var_dump` and kept out of exception messages
and of the arguments in stack traces (`#[SensitiveParameter]`).
