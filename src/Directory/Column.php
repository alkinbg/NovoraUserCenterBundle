<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

final readonly class Column
{
    private const array TYPES = ['text', 'boolean', 'datetime', 'list'];

    public function __construct(
        public string $key,
        public string $field,
        public string $label,
        public string $type = 'text',
        public bool $searchable = false,
        public bool $sortable = false,
        public ?string $template = null,
    ) {
        foreach ([$key, $field] as $name) {
            if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) {
                throw new \InvalidArgumentException('Column names must be simple identifiers.');
            }
            // A second line of defense, not a substitute for an explicit allowlist.
            if (preg_match('/password|passwd|secret|token|credential|hash|salt|apikey|api_key|totp|mfa/i', $name)) {
                throw new \InvalidArgumentException('Credential-like fields cannot be exposed.');
            }
        }
        if ('' === trim($label) || !in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('Each column requires a label and supported type.');
        }
        if (($searchable && 'text' !== $type) || ($sortable && 'list' === $type)) {
            throw new \InvalidArgumentException('Search requires a text column; lists cannot be sorted.');
        }
    }
}
