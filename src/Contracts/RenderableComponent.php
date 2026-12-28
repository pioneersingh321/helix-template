<?php

namespace Helix\Template\Contracts;

/**
 * RenderableComponent
 *
 * Interface for components that explicitly declare a render method.
 */
interface RenderableComponent
{
    /**
     * Render the component's template or markup.
     */
    public function render(): string|\Stringable;
}
