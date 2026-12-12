<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\SecurityCenter;

use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\DirectorySummaryInterface;
use Novora\UserCenterBundle\Directory\UserDirectoryInterface;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Risk\RiskStore;
use Novora\UserCenterBundle\Session\SessionStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class SecurityCenterReader
{
    public function __construct(
        private DirectoryConfiguration $configuration,
        private UserDirectoryInterface $directory,
        private SecurityCenterAccess $access,
        private ?ActivityStore $activity,
        private ?RiskStore $risk,
        private ?SessionStore $sessions,
        private int $limit,
        private ?LoggerInterface $logger,
    ) {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Security center lists must be bounded to 100 rows.');
        }
    }

    /**
     * A disabled or unauthorized section is omitted. An unavailable authorized
     * section is explicitly marked, never represented as a successful zero count.
     *
     * @return array<string, mixed>
     */
    public function read(SecurityCenterFilter $filter, ?UserRecord $target, int $now): array
    {
        if (!$this->access->canView()) {
            throw new AccessDeniedException();
        }
        if ($filter->subjectId !== $target?->id) {
            throw new \LogicException('The security center target must match the resolved directory record.');
        }
        $id = $target?->id;
        $since = $filter->since($now);
        $sections = [
            'accounts' => $this->readSection('directory', fn (): array => $this->accountSummary($target)),
            'activity' => null,
            'risk' => null,
            'sessions' => null,
        ];

        $activity = $this->activity;
        if (null !== $activity && $this->access->canViewActivity()) {
            $sections['activity'] = $this->readSection('activity', fn (): array => $activity->overview($now, $since, $this->limit, $id));
        }
        if (null !== $this->risk && $this->access->canViewRisk()) {
            $sections['risk'] = $this->readSection('risk', fn (): array => $this->riskSummary($filter, $now, $since, $id));
        }
        $sessions = $this->sessions;
        if (null !== $sessions && $this->access->canViewSessions($target)) {
            $sections['sessions'] = $this->readSection('sessions', fn (): array => $sessions->overview($now, $id));
        }

        return $sections;
    }

    /** @return array{total: int, active: ?int, disabled: ?int} */
    private function accountSummary(?UserRecord $target): array
    {
        $column = $this->configuration->statusColumn;
        if (null !== $target) {
            $status = null === $column ? null : ($target->values[$column] ?? null);

            return [
                'total' => 1,
                'active' => is_bool($status) ? (int) $status : null,
                'disabled' => is_bool($status) ? (int) !$status : null,
            ];
        }

        if ($this->directory instanceof DirectorySummaryInterface) {
            return $this->directory->accountSummary();
        }

        return [
            'total' => $this->directory->search(DirectoryQuery::fromInput([], $this->configuration))->total,
            'active' => null === $column ? null : $this->directory->search(DirectoryQuery::fromInput(['status' => 'active'], $this->configuration))->total,
            'disabled' => null === $column ? null : $this->directory->search(DirectoryQuery::fromInput(['status' => 'disabled'], $this->configuration))->total,
        ];
    }

    /** @return array<string, mixed> */
    private function riskSummary(SecurityCenterFilter $filter, int $now, int $since, ?string $id): array
    {
        if (null === $this->risk) {
            throw new \LogicException('Risk monitoring is disabled.');
        }
        [$minimum, $maximum] = $filter->scoreRange();
        $alerts = [];
        foreach ($this->risk->recentAlerts($now, $this->limit, $id, $since, $minimum, $maximum) as $alert) {
            // Do not hand correlation keys to Twig or infer account identities
            // from enumerable hashes. Account drill-down starts at the directory.
            $alerts[] = [
                'detector' => $alert['detector'],
                'score' => $alert['score'],
                'severity' => SecurityCenterFilter::severityFor($alert['score']),
                'account_linked' => null !== $alert['subject_key'],
                'occurred_at' => $alert['occurred_at'],
                'observed' => $alert['observed'],
                'threshold' => $alert['threshold'],
                'country' => $alert['country'],
                'previous_country' => $alert['previous_country'],
            ];
        }

        return $this->risk->overview($now, $since, $id) + ['alerts' => $alerts];
    }

    /**
     * @param \Closure(): array<string, mixed> $read
     *
     * @return array{available: bool, data: array<string, mixed>}
     */
    private function readSection(string $section, \Closure $read): array
    {
        try {
            return ['available' => true, 'data' => $read()];
        } catch (\Exception $exception) {
            $this->logger?->warning('Novora security center section unavailable.', ['section' => $section, 'exception_type' => $exception::class]);

            return ['available' => false, 'data' => []];
        }
    }
}
