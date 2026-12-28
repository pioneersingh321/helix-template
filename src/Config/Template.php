<?php

namespace Helix\Template\Config;

use CodeIgniter\Config\BaseConfig;

class Template extends BaseConfig
{
    public const RENDERER_CI4 = 'ci4';
    public const RENDERER_NATIVE = 'native';

    /**
     * Resolve the active Template config: the app's published `Config\Template`
     * when present, otherwise this package default.
     *
     * Always asks CI4 for a fully-qualified class name. The short alias
     * `config('Template')` makes CI4 search every namespace and probe
     * `App\Config\Template`, which makes Composer include app/Config/Template.php
     * a second time ("Cannot declare class ... already in use").
     */
    public static function resolve(): self
    {
        $class = class_exists(\Config\Template::class) ? \Config\Template::class : self::class;

        return config($class);
    }

    /**
     * Determines whether Template engine integrates with CodeIgniter's view system ('ci4') or renders natively ('native').
     */
    public string $renderer = self::RENDERER_CI4;

    /**
     * Internal template engine getter.
     */
    public function getEngine(): string
    {
        return 'blade';
    }

    /**
     * Directory where compiled templates are cached.
     * Must be writable. Add writable/blade/ to .gitignore.
     */
    public string $cachePath = '';

    /**
     * When true, templates are always recompiled on every request.
     * Defaults to true outside production (safe for development).
     * Set to false in production.
     */
    public bool $forceRecompile = true;

    /**
     * When true, enforces strict sandbox compilation rules.
     */
    public bool $sandboxMode = false;

    /**
     * Security policies configuration settings.
     *
     * 'trusted_plugins': plugins outside the Helix\, App\Helix\ and App\Blade\
     * namespaces are rejected unless listed here (or '*' trusts all plugins).
     * 'sandbox': equivalent to $sandboxMode; either one enables the compiler sandbox.
     *
     * @var array<string, mixed>
     */
    public array $security = [
        'allow_php'         => false,
        'allow_raw_echo'    => true,
        'trusted_plugins'   => [],
        'strict_components' => true,
        'strict_props'      => true,
        'strict_slots'      => true,
        'strict_plugins'    => false,
        'verify_manifests'  => true,
        'sandbox'           => false,
    ];

    /**
     * Named view namespaces for modular / HMVC projects.
     *
     * @var array<string, string|list<string>>
     */
    public array $namespaces = [];

    /**
     * Component class namespace map.
     *
     * @var array<string, string>
     */
    public array $componentNamespaces = [
        '' => 'App\\Cells',
    ];

    /**
     * Data that is automatically merged into every render.
     *
     * @var array<string, mixed>
     */
    public array $sharedData = [];

    /**
     * Directories to scan for auto-discovered Blade/Template Providers.
     *
     * @var list<string>
     */
    public array $providerPaths = [];

    /**
     * When true, HTML comments like <!-- START TEMPLATE: view --> are wrapped around templates
     * in non-production environments to help debug template hierarchies.
     */
    public bool $enableDiagnostics = true;

    public function __construct()
    {
        parent::__construct();

        if ($this->cachePath === '') {
            $this->cachePath = (defined('WRITEPATH') ? WRITEPATH : sys_get_temp_dir() . DIRECTORY_SEPARATOR) . 'cache' . DIRECTORY_SEPARATOR . 'helix';
        }

        // Apply environment-aware defaults if the property was not explicitly redeclared on a subclass
        $ref = new \ReflectionClass(static::class);
        if ($ref->getProperty('forceRecompile')->getDeclaringClass()->getName() === self::class) {
            $this->forceRecompile = defined('ENVIRONMENT') ? (ENVIRONMENT !== 'production') : true;
        }
        if ($ref->getProperty('enableDiagnostics')->getDeclaringClass()->getName() === self::class) {
            $this->enableDiagnostics = defined('ENVIRONMENT') ? (ENVIRONMENT !== 'production') : true;
        }

        if (empty($this->providerPaths)) {
            $this->providerPaths = [
                (defined('APPPATH') ? APPPATH : 'app/') . 'Helix',
            ];
        }
    }

    /**
     * View name or file path patterns (glob patterns or suffixes) that should be excluded
     * from diagnostics wrapping (e.g. ['partials.api.*', '*.json']).
     *
     * @var list<string>
     */
    public array $excludeDiagnostics = [];

    /**
     * When true, beforeRender and afterRender hooks are executed recursively for `@include` views.
     */
    public bool $recursiveHooks = false;

    /**
     * When true, an HTML comment with the view name and render time is appended
     * to every response in non-production environments.
     */
    public bool $enableProfiling = true;
}
