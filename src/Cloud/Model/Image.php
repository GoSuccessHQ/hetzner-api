<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Cloud\Model;

use DateTimeImmutable;
use GoSuccess\Hetzner\Json;

/**
 * An image: a system image (`ubuntu-24.04`), an app, a snapshot or a backup.
 */
final readonly class Image
{
    /**
     * @param string                $type      `system`, `app`, `snapshot` or `backup`.
     * @param string                $status    `available`, `creating` or `unavailable`.
     * @param string|null           $name      Null for snapshots and backups.
     * @param string                $osFlavor  `ubuntu`, `debian`, … or `unknown`.
     * @param array<string, string> $labels
     * @param float|null            $imageSize Size of the image file in GB, what a snapshot is billed by;
     *                                         null when Hetzner does not state it.
     * @param float                 $diskSize  Size of the disk in the image in GB.
     */
    public function __construct(
        public int $id,
        public string $type,
        public string $status,
        public ?string $name,
        public string $description,
        public string $osFlavor,
        public ?string $osVersion,
        public string $architecture,
        public ?Deprecation $deprecation,
        public array $labels,
        public DateTimeImmutable $created,
        public ?float $imageSize,
        public float $diskSize,
    ) {}

    /**
     * @internal
     *
     * @param array<string, mixed> $data
     */
    public static function fromJson(array $data, string $path): self
    {
        return new self(
            Json::int($data, 'id', $path),
            Json::string($data, 'type', $path),
            Json::string($data, 'status', $path),
            Json::nullableString($data, 'name', $path),
            Json::string($data, 'description', $path),
            Json::string($data, 'os_flavor', $path),
            Json::nullableString($data, 'os_version', $path),
            Json::string($data, 'architecture', $path),
            Deprecation::fromNullable($data, 'deprecation', $path),
            Json::labels($data, 'labels', $path),
            Json::time($data, 'created', $path),
            Json::nullableFloat($data, 'image_size', $path),
            Json::float($data, 'disk_size', $path),
        );
    }
}
