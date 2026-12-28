<?php

namespace Helix\Template\Events;

/**
 * ResolveEvent
 *
 * Dispatched before and after view resolution stages.
 */
class ResolveEvent
{
    public function __construct(
        private string $view,
        private ?string $path = null
    ) {}

    public function getView(): string
    {
        return $this->view;
    }

    public function setView(string $view): void
    {
        $this->view = $view;
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    public function setPath(?string $path): void
    {
        $this->path = $path;
    }
}
