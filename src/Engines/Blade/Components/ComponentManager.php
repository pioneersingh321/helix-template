<?php

namespace Helix\Template\Engines\Blade\Components;

use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Events\EventDispatcher;
use Helix\Template\Middleware\ComponentMiddlewareInterface;
use Helix\Template\Middleware\ComponentPipeline;

/**
 * ComponentManager
 *
 * Facade coordinating ComponentRegistry, ComponentResolver, ComponentFactory,
 * ComponentMetadata, ComponentPipeline, and ComponentEvents into a unified component subsystem interface.
 */
class ComponentManager
{
    private ComponentRegistry $registry;
    private ComponentResolver $resolver;
    private ComponentFactory  $factory;
    private ComponentPipeline $pipeline;
    private ?EventDispatcher  $dispatcher = null;

    public function __construct(
        BladeEngine $engine,
        ?ComponentRegistry $registry = null,
        ?ComponentResolver $resolver = null,
        ?ComponentFactory $factory = null,
        ?ComponentPipeline $pipeline = null,
        ?EventDispatcher $dispatcher = null
    ) {
        $this->registry   = $registry   ?? new ComponentRegistry();
        $this->resolver   = $resolver   ?? new ComponentResolver($this->registry);
        $this->factory    = $factory    ?? new ComponentFactory($this->resolver, $engine);
        $this->pipeline   = $pipeline   ?? new ComponentPipeline();
        $this->dispatcher = $dispatcher ?? $engine->getEventDispatcher();

        $this->factory->setPipeline($this->pipeline);
        if ($this->dispatcher !== null) {
            $this->factory->setEventDispatcher($this->dispatcher);
            $this->resolver->setEventDispatcher($this->dispatcher);
        }
    }

    /**
     * Render a component by name with parameters.
     */
    public function render(string $name, array $params = [], int $ttl = 0): string
    {
        return $this->factory->make($name, $params, $ttl);
    }

    /**
     * Add a middleware step to the component execution pipeline.
     */
    public function middleware(ComponentMiddlewareInterface|\Closure $middleware): static
    {
        $this->pipeline->pipe($middleware);
        return $this;
    }

    /**
     * Get the ComponentPipeline instance.
     */
    public function getPipeline(): ComponentPipeline
    {
        return $this->pipeline;
    }

    /**
     * Set an EventDispatcher instance.
     */
    public function setEventDispatcher(?EventDispatcher $dispatcher): static
    {
        $this->dispatcher = $dispatcher;
        $this->factory->setEventDispatcher($dispatcher);
        $this->resolver->setEventDispatcher($dispatcher);
        return $this;
    }

    /**
     * Get the EventDispatcher instance.
     */
    public function getEventDispatcher(): ?EventDispatcher
    {
        return $this->dispatcher;
    }

    /**
     * Get the underlying ComponentRegistry.
     */
    public function getRegistry(): ComponentRegistry
    {
        return $this->registry;
    }

    /**
     * Get the underlying ComponentResolver.
     */
    public function getResolver(): ComponentResolver
    {
        return $this->resolver;
    }

    /**
     * Get the underlying ComponentFactory.
     */
    public function getFactory(): ComponentFactory
    {
        return $this->factory;
    }

    /**
     * Register a class-based component mapping.
     */
    public function registerComponent(string $name, string $className): static
    {
        $this->registry->registerComponent($name, $className);
        return $this;
    }

    /**
     * Register an anonymous view component mapping.
     */
    public function registerAnonymousComponent(string $name, string $viewPath): static
    {
        $this->registry->registerAnonymousComponent($name, $viewPath);
        return $this;
    }

    /**
     * Register a component namespace prefix mapping.
     */
    public function registerNamespace(string $prefix, string $namespace): static
    {
        ComponentRegistry::setComponentNamespaces([$prefix => $namespace]);
        return $this;
    }

    /**
     * Retrieve metadata for a component.
     */
    public function getMetadata(string $name): ?ComponentMetadata
    {
        return $this->factory->getMetadata($name);
    }

    /**
     * Set a custom component factory creation hook callback.
     */
    public function setCustomFactory(?callable $callback): static
    {
        $this->factory->setCustomFactory($callback);
        return $this;
    }
}
