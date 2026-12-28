<?php

namespace Helix\Template\Events;

use Helix\Template\Engines\Blade\Components\ComponentDefinition;
use Helix\Template\Engines\Blade\Components\ResolvedComponent;

/**
 * ComponentEvent
 *
 * Payload object passed during component event dispatches.
 */
class ComponentEvent
{
    public function __construct(
        public string $name,
        public array $params = [],
        public ComponentDefinition|ResolvedComponent|null $definition = null,
        public ?object $instance = null,
        public ?string $output = null,
        public ?\Throwable $exception = null
    ) {}
}
