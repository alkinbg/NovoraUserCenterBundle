<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

final readonly class DirectoryConfiguration
{
    /** @var array<string, Column> */
    public array $columns;

    /** @param array<string, array{field?: ?string, label: string, type?: string, searchable?: bool, sortable?: bool, template?: ?string}> $columns */
    public function __construct(
        public string $accessRole,
        array $columns,
        public int $pageSize = 25,
        public ?string $statusColumn = null,
        public string $layout = '@NovoraUserCenter/layout.html.twig',
        public string $theme = 'auto',
        public string $title = 'directory.title',
        public bool $keysetPagination = false,
    ) {
        if (!preg_match('/^ROLE_[A-Z0-9_]+$/D', $accessRole) || 'ROLE_USER' === $accessRole) {
            throw new \InvalidArgumentException('Use a dedicated privileged access role, not ROLE_USER.');
        }
        if ($pageSize < 1 || $pageSize > 100 || !in_array($theme, ['auto', 'light', 'dark'], true)) {
            throw new \InvalidArgumentException('Invalid directory page size or theme.');
        }
        $mapped = [];
        foreach ($columns as $key => $definition) {
            $mapped[$key] = new Column(
                $key,
                $definition['field'] ?? $key,
                $definition['label'],
                $definition['type'] ?? 'text',
                $definition['searchable'] ?? false,
                $definition['sortable'] ?? false,
                $definition['template'] ?? null,
            );
        }
        if ([] === $mapped) {
            throw new \InvalidArgumentException('Configure at least one explicitly allowed column.');
        }
        if (null !== $statusColumn && 'boolean' !== ($mapped[$statusColumn]->type ?? null)) {
            throw new \InvalidArgumentException('status_column must refer to a boolean column.');
        }
        $this->columns = $mapped;
    }

    public function isSearchEnabled(): bool
    {
        foreach ($this->columns as $column) {
            if ($column->searchable) {
                return true;
            }
        }

        return false;
    }
}
