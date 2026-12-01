<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Cloud\Model;

/**
 * A new image of a server and the action that creates it; wait for the action
 * before relying on the image.
 */
final readonly class CreatedImage
{
    public function __construct(
        public Image $image,
        public Action $action,
    ) {}
}
