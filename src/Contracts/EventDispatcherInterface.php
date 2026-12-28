<?php

namespace Helix\Template\Contracts;

/**
 * EventDispatcherInterface
 *
 * Interface for the centralized event dispatcher.
 */
interface EventDispatcherInterface
{
    /**
     * Register an event listener.
     */
    public function addListener(string $event, callable $listener, int $priority = 0): self;

    /**
     * Dispatch an event to all registered listeners.
     */
    public function dispatch(string $event, object $eventObject): void;

    /**
     * Get all listeners registered for an event.
     *
     * @return array<callable>
     */
    public function getListeners(string $event): array;

    /**
     * Remove a specific listener or all listeners for an event.
     */
    public function removeListener(string $event, ?callable $listener = null): self;
}
