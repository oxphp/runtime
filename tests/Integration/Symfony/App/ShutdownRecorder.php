<?php

declare(strict_types=1);

namespace OxPHP\Runtime\Tests\Integration\Symfony\App;

use Symfony\Contracts\Service\ResetInterface;

/**
 * A `kernel.reset` service tagged `on_shutdown: flag`, which records the flag of every reset.
 *
 * From Symfony 8.2 `ServicesResetter` calls it with `true` when the container shuts
 * down; older versions ignore the attribute and always call it without one.
 */
final class ShutdownRecorder implements ResetInterface
{
    /** @var list<bool> */
    public array $resets = [];

    public function reset(bool $shutdown = false): void
    {
        $this->resets[] = $shutdown;
    }
}
