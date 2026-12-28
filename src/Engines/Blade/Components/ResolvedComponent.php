<?php

namespace Helix\Template\Engines\Blade\Components;

class ResolvedComponent
{
    public function __construct(
        protected string $type,
        protected string $target
    ) {}

    public function getType(): string
    {
        return $this->type;
    }

    public function getTarget(): string
    {
        return $this->target;
    }

    public function isClass(): bool
    {
        return $this->type === 'class';
    }

    public function isView(): bool
    {
        return $this->type === 'view';
    }

    public function isFallback(): bool
    {
        return $this->type === 'fallback';
    }

    /**
     * Convert to a ComponentDefinition value object.
     */
    public function toDefinition(string $name): ComponentDefinition
    {
        return new ComponentDefinition(
            name:        $name,
            type:        $this->type,
            target:      $this->target,
            isAnonymous: $this->type === 'view',
        );
    }
}
