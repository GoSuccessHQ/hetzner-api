<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Cloud\Model;

/**
 * The answer to a rebuild: the action and, when no SSH keys are used, the new
 * root password.
 */
final readonly class RebuiltServer
{
    /**
     * @param string|null $rootPassword Never shown in dumps.
     */
    public function __construct(
        public Action $action,
        public ?string $rootPassword,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'action' => $this->action,
            'rootPassword' => $this->rootPassword === null ? null : '********',
        ];
    }
}
