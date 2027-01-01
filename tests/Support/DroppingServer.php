<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Tests\Support;

use RuntimeException;

/**
 * Starts tests/Support/dropping-server.php: it keeps connections alive after a
 * `GET`, which it answers with the number of other requests it has received, and
 * drops the connection of every other request without an answer.
 */
final class DroppingServer
{
    /** @var resource|null */
    private mixed $process;

    /** @var non-empty-string */
    public readonly string $baseUri;

    public function __construct()
    {
        $process = proc_open(
            [\PHP_BINARY, __DIR__ . '/dropping-server.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('Unable to start the dropping test server.');
        }

        $this->process = $process;
        // Blocks until the server listens, or ends when it could not start.
        $port = (int) fgets($pipes[1]);

        if ($port === 0) {
            throw new RuntimeException('The dropping test server did not start.');
        }

        $this->baseUri = "http://127.0.0.1:{$port}";
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
