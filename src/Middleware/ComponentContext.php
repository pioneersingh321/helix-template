<?php

namespace Helix\Template\Middleware;

use Helix\Template\Engines\Blade\Components\ComponentDefinition;
use Helix\Template\Engines\Blade\Components\ResolvedComponent;

/**
 * ComponentContext
 *
 * Immutable context value object passed down the component middleware pipeline.
 */
class ComponentContext
{
    public function __construct(
        public readonly string $name,
        public readonly array $params,
        public readonly ComponentDefinition|ResolvedComponent|null $definition = null,
        public readonly ?object $instance = null,
        public readonly array $attributes = []
    ) {}

    /**
     * Return a new instance with modified parameters.
     */
    public function withParams(array $params): self
    {
        return new self($this->name, $params, $this->definition, $this->instance, $this->attributes);
    }

    /**
     * Return a new instance with added attributes.
     */
    public function withAttribute(string $key, mixed $value): self
    {
        $attrs       = $this->attributes;
        $attrs[$key] = $value;
        return new self($this->name, $this->params, $this->definition, $this->instance, $attrs);
    }
}
