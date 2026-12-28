<?php

namespace Helix\Template\Runtime\Contracts;

interface ViewRendererInterface
{
    /**
     * Render a view template with the provided data payload.
     *
     * @param string               $view Dot-notation view name.
     * @param array<string, mixed> $data Variables extracted into the template scope.
     *
     * @return string
     */
    public function render(string $view, array $data = []): string;

    /**
     * Determine if a given view template exists.
     *
     * @param string $view Dot-notation view name.
     *
     * @return bool
     */
    public function exists(string $view): bool;

    /**
     * Get the renderer mode identifier ('ci4' | 'native').
     *
     * @return string
     */
    public function getMode(): string;
}
