<?php

namespace Helix\Template\Middleware;

/**
 * ComponentPipeline
 *
 * Onion-layer pipeline executing a stack of ComponentMiddlewareInterface instances.
 */
class ComponentPipeline
{
    /** @var list<ComponentMiddlewareInterface|\Closure> */
    private array $middleware = [];

    public function pipe(ComponentMiddlewareInterface|\Closure $middleware): self
    {
        $this->middleware[] = $middleware;
        return $this;
    }

    public function process(ComponentContext $context, \Closure $core): string
    {
        $pipeline = array_reduce(
            array_reverse($this->middleware),
            function (\Closure $next, ComponentMiddlewareInterface|\Closure $mw) {
                return function (ComponentContext $ctx) use ($mw, $next) {
                    if ($mw instanceof ComponentMiddlewareInterface) {
                        return $mw->handle($ctx, $next);
                    }
                    return $mw($ctx, $next);
                };
            },
            $core
        );

        return $pipeline($context);
    }
}
