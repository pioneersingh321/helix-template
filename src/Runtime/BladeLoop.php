<?php

namespace Helix\Template\Runtime;

/**
 * BladeLoop
 *
 * Read-only value object exposed as `$loop` inside every @foreach and @forelse.
 * Requires PHP 8.1+ (readonly properties).
 */
final class BladeLoop
{
    /** 0-based position */
    public readonly int $index;

    /** 1-based position */
    public readonly int $iteration;

    /** Total number of items in the loop */
    public readonly int $count;

    /** Number of items remaining after the current one */
    public readonly int $remaining;

    /** True on the first iteration */
    public readonly bool $first;

    /** True on the last iteration */
    public readonly bool $last;

    /** True on iterations 1, 3, 5 … (odd iteration numbers) */
    public readonly bool $odd;

    /** True on iterations 2, 4, 6 … (even iteration numbers) */
    public readonly bool $even;

    /** Nesting depth; 1 = outermost loop */
    public readonly int $depth;

    public function __construct(int $index, int $count, int $depth)
    {
        $this->index     = $index;
        $this->iteration = $index + 1;
        $this->count     = $count;
        $this->remaining = $count - $index - 1;
        $this->first     = $index === 0;
        $this->last      = $index === ($count - 1);
        $this->odd       = ($index % 2) === 0;
        $this->even      = ($index % 2) !== 0;
        $this->depth     = $depth;
    }
}
