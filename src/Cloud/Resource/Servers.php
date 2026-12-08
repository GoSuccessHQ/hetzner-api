<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Cloud\Resource;

use Generator;
use GoSuccess\Hetzner\Cloud\Model\Action;
use GoSuccess\Hetzner\Cloud\Model\CreatedImage;
use GoSuccess\Hetzner\Cloud\Model\CreatedServer;
use GoSuccess\Hetzner\Cloud\Model\CreateServer;
use GoSuccess\Hetzner\Cloud\Model\Image;
use GoSuccess\Hetzner\Cloud\Model\RebuiltServer;
use GoSuccess\Hetzner\Cloud\Model\Server;
use GoSuccess\Hetzner\Exception\NotFoundException;
use GoSuccess\Hetzner\Http\Method;
use GoSuccess\Hetzner\Json;
use GoSuccess\Hetzner\Page;
use SensitiveParameter;

/**
 * The servers (`/servers`); filters `name`, `label_selector`, `status`, `sort`.
 *
 * @extends Listing<Server>
 */
final class Servers extends Listing
{
    protected const string PATH = '/servers';

    protected const string ITEMS = 'servers';

    protected const string ITEM = 'server';

    /**
     * One server; null if Hetzner does not know it.
     */
    public function get(int $id): ?Server
    {
        return $this->find($id);
    }

    /**
     * Order a server. Never retried: a repeated order would create a second
     * server. The order is kept out of stack traces: its user data may carry
     * secrets.
     */
    public function create(#[SensitiveParameter] CreateServer $request): CreatedServer
    {
        $data = $this->connection->request(Method::Post, self::PATH, body: $request->toJson());

        // Out of the answer before anything else reads it, so a frame of a failed read never holds it.
        $rootPassword = Json::nullableString($data, 'root_password', '');
        unset($data['root_password']);

        return new CreatedServer(
            Server::fromJson(Json::object($data, 'server', ''), 'server'),
            Action::fromJson(Json::object($data, 'action', ''), 'action'),
            Action::listFrom($data, 'next_actions', ''),
            $rootPassword,
        );
    }

    /**
     * Delete a server; false if it was already gone (404 `not_found`).
     */
    public function delete(int $id): bool
    {
        try {
            $this->connection->request(Method::Delete, self::PATH . "/{$id}");
        } catch (NotFoundException $e) {
            if ($e->errorCode === 'not_found') {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Replace the labels; nothing else changes.
     *
     * @param array<string, string> $labels
     */
    public function updateLabels(int $id, array $labels): Server
    {
        $data = $this->connection->request(Method::Put, self::PATH . "/{$id}", body: ['labels' => (object) $labels]);

        return Server::fromJson(Json::object($data, 'server', ''), 'server');
    }

    /**
     * Change the name; nothing else changes, the labels stay. Hetzner requires
     * a name unique in the project and a valid hostname (RFC 1123: letters,
     * digits, periods and dashes); it answers `uniqueness_error` or
     * `invalid_input` otherwise.
     */
    public function rename(int $id, string $name): Server
    {
        $data = $this->connection->request(Method::Put, self::PATH . "/{$id}", body: ['name' => $name]);

        return Server::fromJson(Json::object($data, 'server', ''), 'server');
    }

    /**
     * Turn on the daily backups (costs a surcharge, see the pricing).
     */
    public function enableBackup(int $id): Action
    {
        return $this->action($id, 'enable_backup', null);
    }

    /**
     * Turn off the daily backups; Hetzner deletes the existing backups of the
     * server with it.
     */
    public function disableBackup(int $id): Action
    {
        return $this->action($id, 'disable_backup', null);
    }

    /**
     * Protect against deletion and rebuilding, or lift it.
     */
    public function changeProtection(int $id, bool $delete, bool $rebuild): Action
    {
        return $this->action($id, 'change_protection', ['delete' => $delete, 'rebuild' => $rebuild]);
    }

    /**
     * Ask the operating system to shut down (ACPI). The server may ignore it;
     * use powerOff() after a timeout.
     */
    public function shutdown(int $id): Action
    {
        return $this->action($id, 'shutdown', null);
    }

    /**
     * Cut the power, like pulling the plug. Data not yet written may be lost.
     */
    public function powerOff(int $id): Action
    {
        return $this->action($id, 'poweroff', null);
    }

    /**
     * Hard reset, like pressing the reset button. Data not yet written may be
     * lost; use it when the operating system no longer answers.
     */
    public function reset(int $id): Action
    {
        return $this->action($id, 'reset', null);
    }

    /**
     * Start a stopped server.
     */
    public function powerOn(int $id): Action
    {
        return $this->action($id, 'poweron', null);
    }

    /**
     * Change the server type (cores, memory, disk). The server must be off.
     * Only to types with the same storage type and an equal or bigger disk;
     * with $upgradeDisk false the disk stays, so a later downgrade remains
     * possible.
     */
    public function changeType(int $id, string $serverType, bool $upgradeDisk): Action
    {
        return $this->action($id, 'change_type', ['server_type' => $serverType, 'upgrade_disk' => $upgradeDisk]);
    }

    /**
     * Take a snapshot of the server's disk. It is independent of the server,
     * survives its deletion and is billed per GB. The server should be off
     * (status `off`, not just a sent shutdown), or the disk may be inconsistent
     * and the image unreadable. Never retried: a repeated request would create
     * a second snapshot.
     *
     * @param string|null           $description Generated by Hetzner when null.
     * @param array<string, string> $labels
     */
    public function createSnapshot(int $id, ?string $description = null, array $labels = []): CreatedImage
    {
        $body = ['type' => 'snapshot', 'labels' => (object) $labels];

        if ($description !== null) {
            $body['description'] = $description;
        }

        $data = $this->connection->request(Method::Post, self::PATH . "/{$id}/actions/create_image", body: $body);

        return new CreatedImage(
            Image::fromJson(Json::object($data, 'image', ''), 'image'),
            Action::fromJson(Json::object($data, 'action', ''), 'action'),
        );
    }

    /**
     * Rebuild the server from an image (its ID or name, e.g. a snapshot or
     * `ubuntu-24.04`): every byte on its disk is overwritten. Hetzner powers
     * the server off first; the previous user data is used again.
     */
    public function rebuild(int $id, int|string $image): RebuiltServer
    {
        $data = $this->connection->request(Method::Post, self::PATH . "/{$id}/actions/rebuild", body: ['image' => (string) $image]);

        // Out of the answer before anything else reads it, so a frame of a failed read never holds it.
        $rootPassword = Json::nullableString($data, 'root_password', '');
        unset($data['root_password']);

        return new RebuiltServer(Action::fromJson(Json::object($data, 'action', ''), 'action'), $rootPassword);
    }

    /**
     * One page of the server's actions; filters `status` and `sort` (e.g.
     * `['status' => 'running', 'sort' => 'id:desc']`). When the answer to a
     * request is lost, look here before sending it again.
     *
     * @param int                                    $perPage At most 50.
     * @param array<string, string|int|list<string>> $filters
     *
     * @return Page<Action>
     */
    public function listActions(int $id, int $page = 1, int $perPage = 25, array $filters = []): Page
    {
        return $this->connection->page(self::PATH . "/{$id}/actions", 'actions', [...$filters, 'page' => $page, 'per_page' => $perPage], Action::fromJson(...));
    }

    /**
     * Every action of the server, page by page; filters as in listActions().
     *
     * @param array<string, string|int|list<string>> $filters
     *
     * @return Generator<int, Action>
     */
    public function allActions(int $id, array $filters = []): Generator
    {
        return $this->connection->pages(self::PATH . "/{$id}/actions", 'actions', $filters, Action::fromJson(...));
    }

    protected function map(array $data, string $path): Server
    {
        return Server::fromJson($data, $path);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function action(int $id, string $name, ?array $body): Action
    {
        $data = $this->connection->request(Method::Post, self::PATH . "/{$id}/actions/{$name}", body: $body);

        return Action::fromJson(Json::object($data, 'action', ''), 'action');
    }
}
