<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * One option value of a variant, or one buyer selection: `{name, label, id?}`.
 */
final readonly class SelectedOption
{
    public function __construct(
        public string $name,
        public string $label,
        public ?string $id = null,
    ) {}

    /**
     * Whether both name the same value: by `id` when both carry one, else
     * by label.
     */
    public function sameValueAs(self $other): bool
    {
        if ($this->id !== null && $other->id !== null) {
            return $this->id === $other->id;
        }

        return $this->label === $other->label;
    }

    /**
     * @return array{name: string, label: string, id?: string}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'label' => $this->label, ...($this->id === null ? [] : ['id' => $this->id])];
    }
}
