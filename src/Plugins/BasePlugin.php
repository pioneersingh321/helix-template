<?php

namespace Helix\Template\Plugins;

use Helix\Template\Engines\Blade\BladeEngine;

use Helix\Template\Contracts\TemplatePlugin;

/**
 * BasePlugin
 *
 * Base abstract class providing default metadata implementation for Template plugins.
 */
abstract class BasePlugin implements TemplatePlugin
{
    public function register(BladeEngine $engine): void
    {
        // Optional
    }

    public function boot(BladeEngine $engine): void
    {
        // Optional
    }

    public function name(): string
    {
        $parts = explode('\\', static::class);
        return end($parts);
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return '';
    }

    public function author(): string
    {
        return '';
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function requires(): array
    {
        return $this->dependsOn();
    }

    public function priority(): int
    {
        return 100;
    }

    /**
     * Return additional linter rules this plugin contributes.
     *
     * @return \Helix\Template\Diagnostics\Linter\Contracts\LinterRuleInterface[]
     */
    public function registerRules(): array
    {
        return [];
    }
}
