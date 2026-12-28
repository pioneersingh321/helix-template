<?php

namespace Helix\Template\Contracts;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * TemplatePlugin Interface
 *
 * Primary capability interface for all auto-discovered Helix Template plugins.
 */
interface TemplatePlugin
{
    /**
     * Return the unique identifier name of the plugin.
     */
    public function name(): string;

    /**
     * Return the semver version string of the plugin.
     */
    public function version(): string;

    /**
     * Return a short description of what the plugin provides.
     */
    public function description(): string;

    /**
     * Return the author/maintainer string.
     */
    public function author(): string;

    /**
     * Return an array of required plugin names.
     *
     * @return list<string>
     */
    public function dependsOn(): array;

    /**
     * Bootstrap and register directives, hooks, or components into the engine.
     */
    public function register(BladeEngine $engine): void;
}
