<?php

namespace Helix\Template\Contracts;

/**
 * CacheableComponent
 *
 * Interface for components that declare custom caching rules.
 */
interface CacheableComponent
{
    /**
     * Return the TTL (time-to-live in seconds) for this component's rendered output.
     */
    public function cacheTtl(): int;

    /**
     * Optional custom cache key for this component instance.
     */
    public function cacheKey(): string;
}
