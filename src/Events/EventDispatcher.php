<?php

namespace Helix\Template\Events;

use Helix\Template\Contracts\EventDispatcherInterface;

/**
 * EventDispatcher
 *
 * Centralized event dispatcher class.
 */
class EventDispatcher implements EventDispatcherInterface
{
    /** @var array<string, array<int, list<callable>>> */
    private array $listeners = [];

    /** @var array<string, list<callable>> */
    private array $sorted = [];

    /**
     * Register an event listener.
     */
    public function addListener(string $event, callable $listener, int $priority = 0): self
    {
        $this->listeners[$event][$priority][] = $listener;
        unset($this->sorted[$event]);

        return $this;
    }

    /**
     * Dispatch an event to all registered listeners.
     */
    public function dispatch(string $event, object $eventObject): void
    {
        foreach ($this->getListeners($event) as $listener) {
            $listener($eventObject);
        }
    }

    /**
     * Get all listeners registered for an event, ordered by priority.
     *
     * @return array<callable>
     */
    public function getListeners(string $event): array
    {
        if (isset($this->sorted[$event])) {
            return $this->sorted[$event];
        }

        if (empty($this->listeners[$event])) {
            return [];
        }

        $eventListeners = $this->listeners[$event];
        krsort($eventListeners); // Sort by priority desc

        $sorted = [];
        foreach ($eventListeners as $priority => $list) {
            foreach ($list as $listener) {
                $sorted[] = $listener;
            }
        }

        $this->sorted[$event] = $sorted;

        return $sorted;
    }

    /**
     * Remove a specific listener or all listeners for an event.
     */
    public function removeListener(string $event, ?callable $listener = null): self
    {
        if (!isset($this->listeners[$event])) {
            return $this;
        }

        if ($listener === null) {
            unset($this->listeners[$event]);
            unset($this->sorted[$event]);
            return $this;
        }

        foreach ($this->listeners[$event] as $priority => $list) {
            foreach ($list as $key => $registeredListener) {
                if ($registeredListener === $listener) {
                    unset($this->listeners[$event][$priority][$key]);
                    if (empty($this->listeners[$event][$priority])) {
                        unset($this->listeners[$event][$priority]);
                    }
                    unset($this->sorted[$event]);
                }
            }
        }

        return $this;
    }
}
