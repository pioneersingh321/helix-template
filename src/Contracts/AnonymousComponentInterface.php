<?php

namespace Helix\Template\Contracts;

/**
 * AnonymousComponentInterface
 *
 * Interface identifying classless view-based components.
 */
interface AnonymousComponentInterface
{
    /**
     * Get the view template path for this anonymous component.
     */
    public function getViewPath(): string;
}
