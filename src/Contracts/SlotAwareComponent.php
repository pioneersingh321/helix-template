<?php

namespace Helix\Template\Contracts;

use Helix\Template\Runtime\SlotBag;

/**
 * SlotAwareComponent
 *
 * Interface for components that accept a SlotBag instance explicitly.
 */
interface SlotAwareComponent
{
    /**
     * Set the slot bag instance for this component.
     */
    public function setSlots(SlotBag $slots): void;
}
