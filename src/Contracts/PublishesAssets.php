<?php

namespace Helix\Template\Contracts;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * PublishesAssets
 *
 * Implemented by plugins that publish configurations, templates, or assets.
 */
interface PublishesAssets
{
    /**
     * Publish default templates or asset directories into application paths.
     */
    public function publish(BladeEngine $engine): void;
}
