<?php

namespace Helix\Template\Rendering;

use Helix\Template\Config\Template as TemplateConfig;
use Helix\Template\Runtime\Contracts\ViewRendererInterface;

/**
 * RendererResolver
 *
 * Pure decision-maker for resolving the configured ViewRendererInterface class.
 */
class RendererResolver
{
    public function __construct(
        private readonly mixed $config
    ) {}

    /**
     * Resolve configured renderer class name.
     *
     * @return class-string<ViewRendererInterface>
     */
    public function resolveRendererClass(): string
    {
        $rendererMode = $this->config->renderer ?? TemplateConfig::RENDERER_CI4;

        return match ($rendererMode) {
            TemplateConfig::RENDERER_NATIVE => NativeRenderer::class,
            default                          => CI4Renderer::class,
        };
    }
}
