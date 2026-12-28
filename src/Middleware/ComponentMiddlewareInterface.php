<?php

namespace Helix\Template\Middleware;

/**
 * ComponentMiddlewareInterface
 *
 * Interface for middleware intercepting component resolution and rendering.
 */
interface ComponentMiddlewareInterface
{
    /**
     * Process a component execution step.
     */
    public function handle(ComponentContext $context, \Closure $next): string;
}
