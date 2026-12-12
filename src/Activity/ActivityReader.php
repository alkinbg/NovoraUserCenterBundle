<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Activity;

use Novora\UserCenterBundle\Directory\BatchUserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Psr\Log\LoggerInterface;

final readonly class ActivityReader
{
    public function __construct(
        private ActivityStore $store,
        private ActivityConfiguration $configuration,
        private UserDirectoryInterface $directory,
        private ?LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<UserRecord> $records
     *
     * @return array<array-key, array{status: string, last_seen: ?int}>|null null means unavailable
     */
    public function presence(array $records, int $now): ?array
    {
        try {
            $seen = $this->store->lastSeen(array_map(static fn (UserRecord $record): string => $record->id, $records), $now);
            $result = [];
            foreach ($records as $record) {
                $lastSeen = $seen[ActivityIdentity::key($record->id)] ?? null;
                $result[$record->id] = [
                    'status' => null === $lastSeen || $lastSeen > $now ? 'unknown' : ($lastSeen >= $now - $this->configuration->onlineWindow ? 'online' : 'offline'),
                    'last_seen' => $lastSeen,
                ];
            }

            return $result;
        } catch (\Exception $exception) {
            $this->logger?->warning('Novora activity read unavailable.', ['exception_type' => $exception::class]);

            return null;
        }
    }

    /** @return list<array{type: string, occurred_at: int, actor_id: ?string}>|null */
    public function history(string $id, int $now): ?array
    {
        try {
            $history = $this->store->history($id, $now);
            $actors = array_values(array_unique(array_filter(array_column($history, 'actor_id'), static fn (?string $actor): bool => null !== $actor)));
            $visible = $this->visibleActors($actors);
            foreach ($history as &$event) {
                if (!in_array($event['actor_id'], $visible, true)) {
                    $event['actor_id'] = null;
                }
            }
            unset($event);

            return $history;
        } catch (\Exception $exception) {
            $this->logger?->warning('Novora activity read unavailable.', ['exception_type' => $exception::class]);

            return null;
        }
    }

    /**
     * @param list<string> $actors
     *
     * @return list<string>
     */
    private function visibleActors(array $actors): array
    {
        if ([] === $actors) {
            return [];
        }
        if (!$this->directory instanceof BatchUserDirectoryInterface) {
            return array_values(array_filter($actors, $this->canSeeActor(...)));
        }

        try {
            return $this->directory->visibleIds($actors);
        } catch (\Exception $exception) {
            $this->logger?->warning('Novora activity actor visibility unavailable.', ['exception_type' => $exception::class]);

            return [];
        }
    }

    private function canSeeActor(string $id): bool
    {
        try {
            return $this->directory->find($id)?->id === $id;
        } catch (\Exception $exception) {
            $this->logger?->warning('Novora activity actor visibility unavailable.', ['exception_type' => $exception::class]);

            return false;
        }
    }

    /** @return array{last_changed: ?int, reset_requests: int, reset_issued: int, reset_completed: int}|null */
    public function passwordSummary(string $id, int $now): ?array
    {
        try {
            return $this->store->passwordSummary($id, $now);
        } catch (\Exception $exception) {
            $this->logger?->warning('Novora activity read unavailable.', ['exception_type' => $exception::class]);

            return null;
        }
    }
}
