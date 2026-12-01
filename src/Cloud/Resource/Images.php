<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Cloud\Resource;

use GoSuccess\Hetzner\Cloud\Model\Image;
use GoSuccess\Hetzner\Exception\NotFoundException;
use GoSuccess\Hetzner\Http\Method;

/**
 * The images (`/images`); filters `type`, `status`, `name`, `label_selector`, `architecture`, `include_deprecated`, `sort`.
 *
 * @extends Listing<Image>
 */
final class Images extends Listing
{
    protected const string PATH = '/images';

    protected const string ITEMS = 'images';

    protected const string ITEM = 'image';

    /**
     * One image; null if Hetzner does not know it.
     */
    public function get(int $id): ?Image
    {
        return $this->find($id);
    }

    /**
     * Delete an image (a snapshot or backup); false if it was already gone
     * (404 `not_found`).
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

    protected function map(array $data, string $path): Image
    {
        return Image::fromJson($data, $path);
    }
}
