<?php

declare(strict_types=1);

namespace GoSuccess\Hetzner\Http;

use RuntimeException;

/**
 * A request found no answer before the deadline its caller set. Never leaves
 * the package.
 *
 * @internal
 */
final class DeadlineException extends RuntimeException {}
