<?php

namespace Helix\Template\Engines\Blade\Components;

/**
 * ComponentDefinition
 *
 * Immutable value object that describes a component statically —
 * its name, type, and target (class FQN or view path).
 * Separates the definition from the runtime instance.
 */
class ComponentDefinition
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,      // 'class' | 'view' | 'fallback'
        public readonly string $target,    // FQN or view path
        public readonly bool   $isAnonymous = false,
    ) {}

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

    public function isAnonymous(): bool
    {
        return $this->isAnonymous;
    }
}
