<?php

namespace Helix\Template\Contracts;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * RegistersViews
 *
 * Implemented by plugins that register template view namespaces.
 */
interface RegistersViews
{
    /**
     * Register namespaces and template view paths on the engine.
     */
    public function views(BladeEngine $engine): void;
}
