<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Lifecycle;

/** A rejected write; the caller must not have committed the operation. */
final class LifecycleConflictException extends \RuntimeException
{
}
