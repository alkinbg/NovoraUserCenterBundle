<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\SecurityCenter;

final readonly class SecurityCenterFilter
{
    private function __construct(
        public string $period,
        public string $severity,
        public ?string $subjectId,
    ) {
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input): self
    {
        $period = $input['period'] ?? '24h';
        $severity = $input['severity'] ?? 'all';
        $id = $input['id'] ?? null;
        if (array_diff(array_keys($input), ['period', 'severity', 'id'])
            || !is_string($period) || !in_array($period, ['24h', '7d', '30d'], true)
            || !is_string($severity) || !in_array($severity, ['all', 'high', 'medium', 'low'], true)
            || (null !== $id && (!is_string($id) || '' === $id || strlen($id) > 256 || !preg_match('//u', $id) || preg_match('/[\x00-\x1f\x7f]/', $id)))) {
            throw new \InvalidArgumentException('Invalid security center filter.');
        }

        return new self($period, $severity, $id);
    }

    public function since(int $now): int
    {
        return $now - match ($this->period) {
            '7d' => 604800,
            '30d' => 2592000,
            default => 86400,
        };
    }

    /** @return array{int, int} */
    public function scoreRange(): array
    {
        return match ($this->severity) {
            'high' => [70, 100],
            'medium' => [40, 69],
            'low' => [1, 39],
            default => [1, 100],
        };
    }

    public static function severityFor(int $score): string
    {
        return match (true) {
            $score >= 70 => 'high',
            $score >= 40 => 'medium',
            default => 'low',
        };
    }
}
