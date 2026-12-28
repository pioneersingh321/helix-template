<?php

namespace Helix\Template\Events;

/**
 * CompileEvent
 *
 * Dispatched during template compilation and cache write stages.
 */
class CompileEvent
{
    public function __construct(
        private string $content,
        private readonly string $path
    ) {}

    public function getContent(): string
    {
        return $this->content;
    }

    public function setContent(string $content): void
    {
        $this->content = $content;
    }

    public function getPath(): string
    {
        return $this->path;
    }
}
