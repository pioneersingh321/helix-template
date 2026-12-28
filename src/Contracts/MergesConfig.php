<?php

namespace Helix\Template\Contracts;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * MergesConfig
 *
 * Implemented by plugins that merge custom configuration settings.
 */
interface MergesConfig
{
    /**
     * Merge or register configuration details with the engine context.
     */
    public function config(BladeEngine $engine): void;
}
