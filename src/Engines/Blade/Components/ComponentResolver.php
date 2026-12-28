<?php

namespace Helix\Template\Engines\Blade\Components;

use Helix\Template\Events\ComponentEvent;
use Helix\Template\Events\ComponentEvents;
use Helix\Template\Events\EventDispatcher;

class ComponentResolver
{
    public function __construct(
        protected ComponentRegistry $registry,
        protected ?EventDispatcher $dispatcher = null
    ) {}

    public function setEventDispatcher(?EventDispatcher $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * Resolves a component tag name into a ResolvedComponent value object.
     */
    public function resolve(string $name): ResolvedComponent
    {
        if ($this->dispatcher !== null) {
            $this->dispatcher->dispatch(ComponentEvents::BEFORE_RESOLVE, new ComponentEvent($name));
        }

        // 1. Resolve Class Component (Cell)
        $class = $this->registry->resolveCellClass($name);
        if ($class !== null) {
            $resolved = new ResolvedComponent('class', $class);
            if ($this->dispatcher !== null) {
                $this->dispatcher->dispatch(ComponentEvents::AFTER_RESOLVE, new ComponentEvent($name, [], $resolved));
            }
            return $resolved;
        }

        // 2. Resolve Anonymous View Component
        $view = $this->registry->resolveAnonymousView($name);
        if ($view !== null) {
            $resolved = new ResolvedComponent('view', $view);
            if ($this->dispatcher !== null) {
                $this->dispatcher->dispatch(ComponentEvents::AFTER_RESOLVE, new ComponentEvent($name, [], $resolved));
            }
            return $resolved;
        }

        // 3. Fallback to default class structure (to allow normal CI4 error reporting)
        $fallbackClass = 'App\\Cells\\' . str_replace(' ', '', ucwords(str_replace('-', ' ', $name))) . 'Cell';
        $resolved = new ResolvedComponent('fallback', $fallbackClass);

        if ($this->dispatcher !== null) {
            $this->dispatcher->dispatch(ComponentEvents::AFTER_RESOLVE, new ComponentEvent($name, [], $resolved));
        }

        return $resolved;
    }

    /**
     * Resolves a component tag name directly into a ComponentDefinition value object.
     */
    public function resolveDefinition(string $name): ComponentDefinition
    {
        return $this->resolve($name)->toDefinition($name);
    }
}
