<?php

namespace Helix\Template\Events;

/**
 * ComponentEvents
 *
 * Defines the standard component lifecycle event keys.
 */
final class ComponentEvents
{
    public const BEFORE_RESOLVE = 'component:beforeResolve';
    public const AFTER_RESOLVE  = 'component:afterResolve';
    public const BEFORE_RENDER   = 'component:beforeRender';
    public const AFTER_RENDER    = 'component:afterRender';
    public const ERROR           = 'component:error';
}
