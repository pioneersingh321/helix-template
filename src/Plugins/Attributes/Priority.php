<?php

namespace Helix\Template\Plugins\Attributes;

use Attribute;

/**
 * Priority attribute
 *
 * Annotates Blade provider classes to define registration and boot order.
 * Larger priority values are registered first.
 */
#[Attribute(Attribute::TARGET_CLASS)]
class Priority
{
    public function __construct(public int $value)
    {
    }
}
