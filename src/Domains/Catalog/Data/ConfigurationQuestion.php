<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * One question an item needs answered before it can be ordered, from an
 * `OptionSource`: `{id, label, type, required, choices?}`.
 */
final readonly class ConfigurationQuestion
{
    /**
     * @param  list<string>  $choices
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $type = 'text',
        public bool $required = true,
        public array $choices = [],
    ) {}

    /**
     * @return array{id: string, label: string, type: string, required: bool, choices?: list<string>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'type' => $this->type,
            'required' => $this->required,
            ...($this->choices === [] ? [] : ['choices' => $this->choices]),
        ];
    }
}
