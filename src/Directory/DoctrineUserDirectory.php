<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/** Default read-only adapter for a single Doctrine ORM entity. */
final readonly class DoctrineUserDirectory implements DirectorySummaryInterface, BatchUserDirectoryInterface, KeysetDirectoryInterface
{
    /** @param class-string $userClass */
    public function __construct(
        private ManagerRegistry $registry,
        private string $userClass,
        private DirectoryConfiguration $configuration,
    ) {
    }

    public function accountSummary(): array
    {
        [$builder, , $identifier] = $this->createBuilder();
        $builder->select('COUNT(u.'.$identifier.') AS uc_total');
        $column = $this->configuration->statusColumn;
        if (null !== $column) {
            $field = 'u.'.$this->configuration->columns[$column]->field;
            $builder->addSelect('SUM(CASE WHEN '.$field.' = true THEN 1 ELSE 0 END) AS uc_active')
                ->addSelect('SUM(CASE WHEN '.$field.' = false THEN 1 ELSE 0 END) AS uc_disabled');
        }
        $row = $builder->getQuery()->getSingleResult(\Doctrine\ORM\AbstractQuery::HYDRATE_ARRAY);

        return [
            'total' => (int) $row['uc_total'],
            'active' => null === $column ? null : (int) $row['uc_active'],
            'disabled' => null === $column ? null : (int) $row['uc_disabled'],
        ];
    }

    public function search(DirectoryQuery $query): DirectoryPage
    {
        if ($query->invalidSearch) {
            return new DirectoryPage([], 0, 1, $query->pageSize);
        }
        [$builder, , $identifier, $unicodeSearch] = $this->filteredBuilder($query);
        $count = clone $builder;
        $count->select('COUNT(u.'.$identifier.')');
        // A first-page search can prove its own total with one lookahead row.
        // Later pages need the count first to clamp an out-of-range request.
        $probe = 1 === $query->page && '' !== $query->search;
        $total = $probe ? null : (int) $this->searchQuery($count, $unicodeSearch)->getSingleScalarResult();
        if (0 === $total) {
            return new DirectoryPage([], 0, 1, $query->pageSize);
        }
        $page = null === $total ? 1 : min($query->page, DirectoryPage::pageCountFor($total, $query->pageSize));
        if (null !== $query->sort) {
            $column = $this->configuration->columns[$query->sort];
            $builder->addOrderBy('u.'.$column->field, 'desc' === $query->direction ? 'DESC' : 'ASC');
        }
        if (null === $query->sort || $this->configuration->columns[$query->sort]->field !== $identifier) {
            $builder->addOrderBy('u.'.$identifier, 'ASC');
        }
        $builder->setFirstResult(($page - 1) * $query->pageSize)->setMaxResults($query->pageSize + (int) $probe);
        $rows = $this->searchQuery($builder, $unicodeSearch)->getArrayResult();
        if (null === $total) {
            $total = count($rows);
            if ($total > $query->pageSize) {
                array_pop($rows);
                $total = (int) $this->searchQuery($count, $unicodeSearch)->getSingleScalarResult();
            }
        }

        return new DirectoryPage(array_map($this->record(...), $rows), $total, $page, $query->pageSize);
    }

    public function slice(DirectoryQuery $query, ?string $after = null, ?string $before = null): ?DirectorySlice
    {
        if ($query->invalidSearch || null !== $query->sort || (null !== $after && null !== $before)) {
            return null;
        }
        [$builder, $metadata, $identifier, $unicodeSearch] = $this->filteredBuilder($query);
        $backwards = null !== $before;
        $cursor = $before ?? $after;
        if (null !== $cursor) {
            $parameter = $this->identifierParameter($cursor, $builder, $metadata, $identifier);
            if (null === $parameter) {
                return null;
            }
            $builder->andWhere('u.'.$identifier.($backwards ? ' < ' : ' > ').':uc_cursor')
                ->setParameter('uc_cursor', $parameter, $metadata->getTypeOfField($identifier));
        }
        $builder->orderBy('u.'.$identifier, $backwards ? 'DESC' : 'ASC')->setMaxResults($query->pageSize + 1);
        $rows = $this->searchQuery($builder, $unicodeSearch)->getArrayResult();
        $more = count($rows) > $query->pageSize;
        if ($more) {
            array_pop($rows);
        }
        $items = array_map($this->record(...), $backwards ? array_reverse($rows) : $rows);
        if ([] === $items) {
            return new DirectorySlice([], null, null);
        }

        return new DirectorySlice(
            $items,
            ($backwards ? $more : null !== $after) ? $items[0]->id : null,
            ($backwards || $more) ? $items[array_key_last($items)]->id : null,
        );
    }

    /** @return array{QueryBuilder, ClassMetadata<object>, string, bool} */
    private function filteredBuilder(DirectoryQuery $query): array
    {
        [$builder, $metadata, $identifier] = $this->createBuilder();
        $unicodeSearch = false;
        if ('' !== $query->search) {
            $conditions = $builder->expr()->orX();
            foreach ($this->configuration->columns as $column) {
                if ($column->searchable) {
                    $field = 'u.'.$column->field;
                    // DBAL guid is a native UUID on PostgreSQL. Convert it to
                    // text via portable DQL concatenation before applying LOWER.
                    if ('guid' === $metadata->getTypeOfField($column->field)) {
                        $field = sprintf("CONCAT('', %s)", $field);
                    }
                    $conditions->add(sprintf("LOWER(%s) LIKE LOWER(:uc_search) ESCAPE '!'", $field));
                }
            }
            if ($conditions->count() > 0) {
                $builder->andWhere($conditions)->setParameter('uc_search', $query->searchPattern());
                $unicodeSearch = SqliteUnicodeSearch::prepare($builder->getEntityManager()->getConnection());
            }
        }
        if (null !== $query->enabled && null !== $this->configuration->statusColumn) {
            $column = $this->configuration->columns[$this->configuration->statusColumn];
            $builder->andWhere('u.'.$column->field.' = :uc_enabled')->setParameter('uc_enabled', $query->enabled, 'boolean');
        }

        return [$builder, $metadata, $identifier, $unicodeSearch];
    }

    private function searchQuery(QueryBuilder $builder, bool $unicodeSearch): Query
    {
        $query = $builder->getQuery();
        if ($unicodeSearch) {
            SqliteUnicodeSearch::apply($query);
        }

        return $query;
    }

    public function find(string $id): ?UserRecord
    {
        [$builder, $metadata, $identifier] = $this->createBuilder();
        $type = $metadata->getTypeOfField($identifier);
        $parameter = $this->identifierParameter($id, $builder, $metadata, $identifier);
        if (null === $parameter) {
            return null;
        }
        $row = $builder->andWhere('u.'.$identifier.' = :uc_id')
            ->setParameter('uc_id', $parameter, $type)
            ->setMaxResults(1)->getQuery()->getOneOrNullResult(\Doctrine\ORM\AbstractQuery::HYDRATE_ARRAY);

        if (null === $row) {
            return null;
        }
        $record = $this->record($row);

        // Database collations (and native UUID casts) may match aliases.
        // Stable directory IDs are exact, not locale-dependent search terms.
        return $record->id === $id ? $record : null;
    }

    public function visibleIds(array $ids): array
    {
        if (count($ids) > 100) {
            throw new \InvalidArgumentException('Directory visibility batches are limited to 100 IDs.');
        }
        if ([] === $ids) {
            return [];
        }
        [$builder, $metadata, $identifier] = $this->createBuilder();
        $type = $metadata->getTypeOfField($identifier);
        $placeholders = [];
        foreach (array_unique($ids) as $id) {
            $parameter = $this->identifierParameter($id, $builder, $metadata, $identifier);
            if (null === $parameter) {
                continue;
            }
            $name = 'uc_id_'.count($placeholders);
            $placeholders[] = ':'.$name;
            $builder->setParameter($name, $parameter, $type);
        }
        if ([] === $placeholders) {
            return [];
        }

        // Preserve ORM filters and DBAL field types, including unsigned BIGINT.
        $rows = $builder->select('u.'.$identifier.' AS uc_id')
            ->andWhere('u.'.$identifier.' IN ('.implode(', ', $placeholders).')')
            ->getQuery()->getArrayResult();
        $visible = [];
        foreach ($rows as $row) {
            $canonical = (string) $row['uc_id'];
            if (in_array($canonical, $ids, true)) {
                $visible[] = $canonical;
            }
        }

        return $visible;
    }

    /** @param ClassMetadata<object> $metadata */
    private function identifierParameter(string $id, QueryBuilder $builder, ClassMetadata $metadata, string $identifier): int|string|null
    {
        if ('' === $id || strlen($id) > 256 || !preg_match('//u', $id) || str_contains($id, "\0")) {
            return null;
        }
        $type = $metadata->getTypeOfField($identifier);
        $parameter = $id;
        if (in_array($type, ['integer', 'smallint', 'bigint'], true)) {
            $unsigned = ($metadata->getFieldMapping($identifier)->options['unsigned'] ?? false)
                && $builder->getEntityManager()->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform;
            if ($unsigned && 'bigint' === $type) {
                // DBAL binds BIGINT as a string. Never round through a PHP int or float.
                if (!preg_match('/\A(?:0|[1-9][0-9]{0,19})\z/', $id)
                    || (20 === strlen($id) && strcmp($id, '18446744073709551615') > 0)) {
                    return null;
                }
            } else {
                $bounds = match ($type) {
                    'smallint' => $unsigned ? [0, 65535] : [-32768, 32767],
                    'integer' => $unsigned ? [0, 4294967295] : [-2147483648, 2147483647],
                    default => [PHP_INT_MIN, PHP_INT_MAX],
                };
                $parameter = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => $bounds[0], 'max_range' => $bounds[1]]]);
                if (false === $parameter || (string) $parameter !== $id) {
                    return null;
                }
            }
        }
        if ('guid' === $type && !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $id)) {
            return null;
        }

        return $parameter;
    }

    /** @return array{QueryBuilder, ClassMetadata<object>, string} */
    private function createBuilder(): array
    {
        $manager = $this->registry->getManagerForClass($this->userClass);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('user_class must be mapped by Doctrine ORM.');
        }
        $metadata = $manager->getClassMetadata($this->userClass);
        $identifiers = $metadata->getIdentifierFieldNames();
        if (1 !== count($identifiers) || !$metadata->hasField($identifiers[0])) {
            throw new \LogicException('Use a custom directory adapter for composite or association identifiers.');
        }
        $identifier = $identifiers[0];
        if (!in_array($metadata->getTypeOfField($identifier), ['integer', 'smallint', 'bigint', 'string', 'ascii_string', 'guid'], true)) {
            throw new \LogicException('Use a custom directory adapter for non-standard identifier types.');
        }
        $builder = $manager->createQueryBuilder()->select('u.'.$identifier.' AS uc_id')->from($this->userClass, 'u');
        foreach (array_values($this->configuration->columns) as $index => $column) {
            if (!$metadata->hasField($column->field)) {
                throw new \LogicException(sprintf('Directory field "%s" is not a mapped scalar field.', $column->field));
            }
            $type = $metadata->getTypeOfField($column->field);
            if ($column->searchable && !in_array($type, ['string', 'text', 'ascii_string', 'guid'], true)) {
                throw new \LogicException('Search is supported on mapped textual fields only.');
            }
            if ('boolean' === $column->type && 'boolean' !== $type) {
                throw new \LogicException('Boolean columns require a Doctrine boolean field.');
            }
            if ($column->sortable && in_array($type, ['json', 'jsonb', 'array', 'simple_array', 'blob', 'binary'], true)) {
                throw new \LogicException('Non-scalar database fields cannot be sorted.');
            }
            $builder->addSelect(sprintf('u.%s AS uc_%d', $column->field, $index));
        }

        return [$builder, $metadata, $identifier];
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): UserRecord
    {
        $values = [];
        foreach (array_values($this->configuration->columns) as $index => $column) {
            $value = $row['uc_'.$index] ?? null;
            if ($value instanceof \BackedEnum) {
                $value = $value->value;
            }
            if ($value instanceof \Stringable && !$value instanceof \DateTimeInterface) {
                $value = (string) $value;
            }
            if ('list' === $column->type && null !== $value && !is_array($value)) {
                throw new \LogicException('List columns require a list of strings.');
            }
            if ('datetime' === $column->type && null !== $value && !$value instanceof \DateTimeInterface) {
                throw new \LogicException('Date columns require a DateTimeInterface value.');
            }
            if ('text' === $column->type && null !== $value && !is_scalar($value)) {
                throw new \LogicException('Text columns require scalar values.');
            }
            $values[$column->key] = $value;
        }

        return new UserRecord((string) $row['uc_id'], $values);
    }
}
