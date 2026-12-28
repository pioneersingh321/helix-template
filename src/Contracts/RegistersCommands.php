<?php

namespace Helix\Template\Contracts;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * RegistersCommands
 *
 * Implemented by plugins that register custom CLI commands.
 */
interface RegistersCommands
{
    /**
     * Register custom CLI commands on the engine/application.
     */
    public function commands(BladeEngine $engine): void;
}
