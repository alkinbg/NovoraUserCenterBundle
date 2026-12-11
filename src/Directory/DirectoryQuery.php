<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

final readonly class DirectoryQuery
{
    private function __construct(
        public string $search,
        public ?string $sort,
        public string $direction,
        public ?bool $enabled,
        public int $page,
        public int $pageSize,
    ) {
    }

    /** @param array<string, mixed> $input */
    public static function fromInput(array $input, DirectoryConfiguration $configuration): self
    {
        $search = is_string($input['q'] ?? null) ? trim($input['q']) : '';
        if (!$configuration->isSearchEnabled() || strlen($search) > 200 || !preg_match('//u', $search) || str_contains($search, "\0")) {
            $search = '';
        }
        $requestedSort = is_string($input['sort'] ?? null) ? $input['sort'] : '';
        $sort = ($configuration->columns[$requestedSort]->sortable ?? false) ? $requestedSort : null;
        $direction = 'desc' === ($input['direction'] ?? null) ? 'desc' : 'asc';
        $enabled = null === $configuration->statusColumn ? null : match ($input['status'] ?? null) {
            'active' => true,
            'disabled' => false,
            default => null,
        };
        $page = $input['page'] ?? 1;
        $validatedPage = is_scalar($page) ? filter_var($page, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]) : false;

        return new self($search, $sort, $direction, $enabled, false === $validatedPage ? 1 : $validatedPage, $configuration->pageSize);
    }

    /** @return array<string, int|string> */
    public function parameters(): array
    {
        $parameters = [];
        if ('' !== $this->search) {
            $parameters['q'] = $this->search;
        }
        if (null !== $this->sort) {
            $parameters['sort'] = $this->sort;
            $parameters['direction'] = $this->direction;
        }
        if (null !== $this->enabled) {
            $parameters['status'] = $this->enabled ? 'active' : 'disabled';
        }
        $parameters['page'] = $this->page;

        return $parameters;
    }

    public function searchPattern(): string
    {
        return '%'.strtr($this->search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
