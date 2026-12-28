<?php

namespace Helix\Template\Contracts;

/**
 * CompilerPass
 *
 * Contract for custom compiler pass extensions that mutate source templates.
 */
interface CompilerPass
{
    /**
     * Parse and compile custom source markup, returning the compiled content.
     */
    public function compile(string $source, \Helix\Template\CompilerContext $context): string;
}
