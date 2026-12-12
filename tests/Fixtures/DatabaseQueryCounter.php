<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests\Fixtures;

use Psr\Log\AbstractLogger;

/** Count executed statements without retaining SQL, bindings or user data. */
final class DatabaseQueryCounter extends AbstractLogger
{
    public int $queries = 0;
    public int $deletes = 0;
    public ?\Closure $beforeDelete = null;
    public ?\Closure $beforeLease = null;
    public bool $enabled = false;

    public function log($level, $message, array $context = []): void
    {
        if ($this->enabled && isset($context['sql']) && str_starts_with((string) $message, 'Executing ')) {
            ++$this->queries;
            if (str_contains($context['sql'], 'SET attempts = attempts + 1')) {
                $callback = $this->beforeLease;
                $this->beforeLease = null;
                $callback?->__invoke();
            }
            if (str_starts_with($context['sql'], 'DELETE FROM ')) {
                ++$this->deletes;
                $callback = $this->beforeDelete;
                $this->beforeDelete = null;
                $callback?->__invoke();
            }
        }
    }

    public function reset(): void
    {
        $this->queries = 0;
        $this->deletes = 0;
        $this->enabled = true;
    }
}
