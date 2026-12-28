<?php

namespace Helix\Template\Rendering;

use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Config\Template as TemplateConfig;
use Helix\Template\Runtime\Contracts\ViewRendererInterface;

/**
 * CI4Renderer
 *
 * CI4 compatibility adapter. Delegates statelessly to BladeEngine
 * while preserving CI4 view system conventions.
 */
class CI4Renderer implements ViewRendererInterface
{
    public function __construct(
        private readonly BladeEngine $engine
    ) {}

    public function render(string $view, array $data = []): string
    {
        return $this->engine->render($view, $data);
    }

    public function exists(string $view): bool
    {
        return $this->engine->exists($view);
    }

    public function getMode(): string
    {
        return TemplateConfig::RENDERER_CI4;
    }
}
