<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Directory;

/** An explicitly projected view, never an entity or a serialized UserInterface. */
final readonly class UserRecord
{
    /** @var array<string, string|int|float|bool|\DateTimeInterface|list<string>|null> */
    public array $values;

    /** @param array<array-key, mixed> $values */
    public function __construct(public string $id, array $values)
    {
        if ('' === $id || strlen($id) > 256 || !preg_match('//u', $id)) {
            throw new \InvalidArgumentException('The user identifier must be a non-empty UTF-8 string of at most 256 bytes.');
        }
        $validated = [];
        foreach ($values as $key => $value) {
            if (!is_string($key) || (!is_scalar($value) && null !== $value && !$value instanceof \DateTimeInterface && !is_array($value))) {
                throw new \InvalidArgumentException('Directory values must be safe display values.');
            }
            if (is_array($value)) {
                if (!array_is_list($value)) {
                    throw new \InvalidArgumentException('Directory lists must be lists of strings.');
                }
                foreach ($value as $element) {
                    if (!is_string($element)) {
                        throw new \InvalidArgumentException('Directory lists must contain strings only.');
                    }
                }
            }
            /** @var string|int|float|bool|\DateTimeInterface|list<string>|null $value */
            $validated[$key] = $value;
        }
        $this->values = $validated;
    }
}
