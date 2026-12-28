<?php

namespace Helix\Template\Runtime;

use Stringable;

/**
 * SlotBag
 *
 * Holds all slot contents for a component — default slot and named slots.
 * Injected as `$slots` into every component view template.
 */
class SlotBag implements Stringable
{
    protected array $slots = [];

    public function __construct(array $slots = [])
    {
        $this->slots = $slots;
    }

    public function has(string $name): bool
    {
        return isset($this->slots[$name]) && $this->slots[$name] !== '';
    }

    public function get(string $name, $default = null)
    {
        return $this->slots[$name] ?? $default;
    }

    /**
     * Set a slot value.
     */
    public function set(string $name, string $content): void
    {
        $this->slots[$name] = $content;
    }

    /**
     * Set a slot value (alias for set).
     */
    public function put(string $name, string $content): void
    {
        $this->set($name, $content);
    }

    /**
     * Check whether a slot is empty or not set.
     */
    public function isEmpty(string $name = 'slot'): bool
    {
        return ! $this->has($name);
    }

    /**
     * Get a slot, or return the given fallback string.
     */
    public function default(string $fallback = '', string $name = 'slot'): string
    {
        return (string) ($this->slots[$name] ?? $fallback);
    }

    /**
     * Return all slot contents as an array.
     */
    public function all(): array
    {
        return $this->slots;
    }

    public function __get(string $name)
    {
        return $this->get($name);
    }

    public function __toString(): string
    {
        return (string) ($this->slots['slot'] ?? '');
    }
}

