<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Psr\Log\AbstractLogger;

/** Count executed statements without retaining SQL, bindings or user data. */
final class DatabaseQueryCounter extends AbstractLogger
{
    public int $queries = 0;
    public bool $enabled = false;

    public function log($level, $message, array $context = []): void
    {
        if ($this->enabled && isset($context['sql']) && str_starts_with((string) $message, 'Executing ')) {
            ++$this->queries;
        }
    }

    public function reset(): void
    {
        $this->queries = 0;
        $this->enabled = true;
    }
}
