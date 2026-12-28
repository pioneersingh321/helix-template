<?php

namespace Helix\Template\Engines\Blade;

use Helix\Template\Engines\Blade\BladeCompiler;
use Helix\Template\Engines\Blade\BladeViewFinder;

use CodeIgniter\View\RendererInterface;
use Helix\Template\Cache\TemplateCache;
use Helix\Template\Plugins\PluginManager;
use Helix\Template\Runtime\BladeContext;
use Helix\Template\Events\EventDispatcher;
use Helix\Template\Contracts\EventDispatcherInterface;
use Helix\Template\Engines\Blade\Directives\Directive;

class BladeEngine implements RendererInterface
{
    public const VERSION = '1.0.0';

    // ── Compiler & Core Components ────────────────────────────────────────
    private readonly BladeCompiler $compiler;
    private readonly BladeViewFinder $finder;
    private readonly TemplateCache $cache;
    private readonly PluginManager $pluginManager;
    private readonly EventDispatcher $eventDispatcher;

    /** @var array<string, Directive> */
    private array $directives = [];

    /**
     * Absolute path to the root views directory for plain (non-namespaced) views.
     */
    private readonly string $viewsPath;

    // ── CI4-style accumulated view data ───────────────────────────────────
    private array $data = [];
    private array $sharedData = [];

    /** @var list<BladeContext> */
    private array $contextStack = [];

    /** @var list<string> */
    private array $stackNames = [];

    public function getActiveContext(): ?BladeContext
    {
        if (empty($this->contextStack)) {
            return null;
        }
        return $this->contextStack[count($this->contextStack) - 1];
    }

    public function getViewsPath(): string
    {
        return $this->viewsPath;
    }

    private $errorHandler = null;
    private $canHandler = null;
    private $injectResolver = null;
    private $escaper = 'esc';
    /** @var callable|null User-supplied instantiation override */
    private $componentFactory = null;
    /** @var \Helix\Template\Engines\Blade\Components\ComponentFactory|null Lazy-built factory singleton */
    private ?\Helix\Template\Engines\Blade\Components\ComponentFactory $componentFactoryInstance = null;
    /** @var \Helix\Template\Engines\Blade\Components\ComponentManager|null Lazy-built component manager facade */
    private ?\Helix\Template\Engines\Blade\Components\ComponentManager $componentManagerInstance = null;
    /** @var \Helix\Template\Performance\PerformanceManager|null Lazy-built performance manager facade */
    private ?\Helix\Template\Performance\PerformanceManager $performanceManagerInstance = null;
    /** @var \Helix\Template\Diagnostics\DiagnosticEngine|null Lazy-built diagnostic engine */
    private ?\Helix\Template\Diagnostics\DiagnosticEngine $diagnosticEngineInstance = null;
    /** @var \Helix\Template\Diagnostics\BladeProfiler Profiler started in constructor */
    private \Helix\Template\Diagnostics\BladeProfiler $profiler;

    // ── Extension hooks ───────────────────────────────────────────────────
    private array $loadedPlugins = [];
    private array $validEvents = [
        'beforeCompile',
        'afterCompile',
        'beforeRender',
        'afterRender',
        'beforeResolveView',
        'afterResolveView',
        'beforeCacheWrite',
        'afterCacheWrite',
        'beforeEvaluate',
        'afterEvaluate',
        'beforeInclude',
        'afterInclude',
        'beforeLayout',
        'afterLayout',
        \Helix\Template\Events\ComponentEvents::BEFORE_RESOLVE,
        \Helix\Template\Events\ComponentEvents::AFTER_RESOLVE,
        \Helix\Template\Events\ComponentEvents::BEFORE_RENDER,
        \Helix\Template\Events\ComponentEvents::AFTER_RENDER,
        \Helix\Template\Events\ComponentEvents::ERROR,
    ];

    public function getEventDispatcher(): \Helix\Template\Events\EventDispatcher
    {
        return $this->eventDispatcher;
    }

    // ── Performance ───────────────────────────────────────────────────────
    private float $renderStartTime = 0.0;
    private int $renderDepth = 0;

    private const MAX_LAYOUT_DEPTH = 10;

    /**
     * One entry per rendered view (including nested @includes and layouts),
     * accumulated during the current render() call. Reset at the start of
     * every top-level render().
     *
     * @var list<array{view: string, start: float, end: float}>
     */
    private array $performanceData = [];

    // ═════════════════════════════════════════════════════════════════════

    public function __construct(private readonly mixed $config, string $viewsPath = '')
    {
        $this->eventDispatcher = new EventDispatcher();
        $this->viewsPath = $viewsPath !== ''
            ? rtrim($viewsPath, '\/')
            : (defined('APPPATH') ? rtrim(APPPATH . 'Views', '\/') : '');

        $this->finder = new BladeViewFinder($config, $this->viewsPath);
        $this->cache = new TemplateCache($config, $this->finder, fn() => $this->getComponentManager()->getResolver());
        $this->compiler = new BladeCompiler();

        if (! is_dir($config->cachePath)) {
            mkdir($config->cachePath, 0755, true);
        }

        \Helix\Template\Engines\Blade\Components\ComponentRegistry::initCache($config->cachePath);

        // Register component namespace map from config
        if (! empty($config->componentNamespaces)) {
            \Helix\Template\Engines\Blade\Components\ComponentRegistry::setComponentNamespaces($config->componentNamespaces);
        }

        $this->pluginManager = new PluginManager($this);
        $this->profiler      = new \Helix\Template\Diagnostics\BladeProfiler();
        $this->profiler->start();
        $this->pluginManager->load();
    }

    public function getProfiler(): \Helix\Template\Diagnostics\BladeProfiler
    {
        return $this->profiler;
    }

    public function getDiagnosticEngine(): \Helix\Template\Diagnostics\DiagnosticEngine
    {
        if ($this->diagnosticEngineInstance === null) {
            $engine = new \Helix\Template\Diagnostics\DiagnosticEngine();
            $ruleConfig = $this->config->security['rule_config'] ?? [];
            if (! empty($ruleConfig)) {
                $engine->setPolicy($ruleConfig);
            }
            // Register linter as the default source
            $linter = new \Helix\Template\Diagnostics\Linter\BladeLinter($ruleConfig);
            $engine->addSource(new \Helix\Template\Diagnostics\Sources\LinterDiagnosticSource($linter));
            $this->diagnosticEngineInstance = $engine;
        }
        return $this->diagnosticEngineInstance;
    }

    // ══ CI4 RendererInterface surface ════════════════════════════════════

    public function render(string $view, ?array $options = null, bool $saveData = false): string
    {
        $this->renderStartTime = microtime(true);
        $this->performanceData = [];

        $transientData = [];
        if ($options !== null) {
            if (isset($options['saveData'])) {
                $saveData = (bool) $options['saveData'];
                unset($options['saveData']);
            }
            $transientData = $options;
        }

        $data = array_merge($this->sharedData, $this->data, $transientData);

        try {
            $data = $this->fireBeforeRender($view, $data);

            $ctx    = $this->getActiveContext() ?? new BladeContext($this);
            $output = $this->renderWith($view, $data, $ctx);

            $output = $this->fireAfterRender($view, $output, $data);

            return $output;
        } finally {
            if ($this->renderDepth === 0) {
                if (! $saveData) {
                    $this->data = [];
                }
                $this->contextStack = [];
                $this->stackNames = [];
                BladeContext::resetOnce();
                \Helix\Template\Engines\Blade\Components\ComponentRegistry::saveCache();
            }
        }
    }

    /**
     * Determine if a given view template exists.
     */
    public function exists(string $view): bool
    {
        return $this->finder->exists($view);
    }

    /**
     * Render a view and return only the named @fragment, e.g. for HTMX or other
     * partial-page responses. The whole view still executes (so data, layouts
     * and hooks behave as in render()); only the fragment's output is returned.
     *
     * @throws \RuntimeException If the view does not define that fragment.
     */
    public function renderFragment(string $view, string $fragment, ?array $options = null): string
    {
        $data = array_merge($this->sharedData, $this->data, $options ?? []);

        // A fresh context keeps the fragment lookup isolated from any render in flight.
        $ctx = new BladeContext($this);

        try {
            $data = $this->fireBeforeRender($view, $data);
            $this->renderWith($view, $data, $ctx);
        } finally {
            if ($this->renderDepth === 0) {
                $this->data         = [];
                $this->contextStack = [];
                $this->stackNames   = [];
                BladeContext::resetOnce();
            }
        }

        $content = $ctx->getFragment($fragment);

        if ($content === null) {
            throw new \RuntimeException("Fragment '{$fragment}' was not found in view '{$view}'.");
        }

        return $content;
    }

    public function renderString(string $template, ?array $options = null, bool $saveData = false): string
    {
        $this->renderStartTime = microtime(true);
        $this->performanceData = [];

        if (isset($options['saveData'])) {
            $saveData = (bool) $options['saveData'];
        }

        $data = array_merge($this->sharedData, $this->data, $options ?? []);

        try {
            $data = $this->fireBeforeRender('[string]', $data);

            $hash       = 'string_' . md5($template);
            $cachedPath = $this->config->cachePath . DIRECTORY_SEPARATOR . $hash . '.php';

            if ($this->config->forceRecompile || ! is_file($cachedPath)) {
                $src      = $this->fireBeforeCompile($template, '[string]');
                $compiled = $this->fireAfterCompile($this->compiler->compile($src, new CompilerContext('[string]', $this)), '[string]');
                file_put_contents($cachedPath, $compiled, LOCK_EX);
            }

            $ctx    = $this->getActiveContext() ?? new BladeContext($this);
            $this->contextStack[] = $ctx;

            try {
                $output = $this->evaluate($cachedPath, $data, $ctx);

                if ($ctx->hasLayout()) {
                    $layout = $ctx->consumeLayout();
                    $output = $this->renderWith($layout, $data, $ctx, true, ['[string]', $layout]);
                }
            } finally {
                array_pop($this->contextStack);
            }

            $output = $this->fireAfterRender('[string]', $output, $data);

            return $output;
        } finally {
            if (! $saveData) {
                $this->data = [];
            }
            BladeContext::resetOnce();
            \Helix\Template\Engines\Blade\Components\ComponentRegistry::saveCache();
        }
    }

    public function excerpt(string $string, int $length = 20): string
    {
        return mb_strimwidth($string, 0, $length, '…');
    }

    public function setData(array $data = [], ?string $context = null): static
    {
        $this->data = array_merge($this->data, $data);
        return $this;
    }

    public function setVar(string $name, mixed $value = null, ?string $context = null): static
    {
        $this->data[$name] = $value;
        return $this;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public function resetData(): static
    {
        $this->data = [];
        return $this;
    }

    /**
     * Resets request-specific states (e.g. data array and @once state).
     * Call this at the start/end of request cycle when running in persistent workers.
     */
    public function reset(): void
    {
        $this->data = [];
        $this->contextStack = [];
        $this->stackNames = [];
        BladeContext::resetOnce();
    }

    public function setContentType(string $mime, string $charset = 'UTF-8'): static
    {
        return $this;
    }

    /**
     * Returns one entry per rendered view (including nested @includes and
     * layout extension) from the most recent top-level render() call.
     *
     * Matches the shape CI4's native View class and Debug Toolbar Views
     * collector expect: array<int, array{view: string, start: float, end: float}>
     */
    public function getPerformanceData(): array
    {
        return $this->performanceData;
    }

    // ══ BladeOne-inspired extras ══════════════════════════════════════════

    public function share(array $data): static
    {
        $this->sharedData = array_merge($this->sharedData, $data);
        return $this;
    }

    public function addNamespace(string $name, string|array $paths): static
    {
        $this->finder->addNamespace($name, $paths);
        return $this;
    }

    public function prependNamespace(string $name, string|array $paths): static
    {
        $this->finder->prependNamespace($name, $paths);
        return $this;
    }

    public function directive(string|Directive $name, ?callable $handler = null): static
    {
        if ($name instanceof Directive) {
            $directive = $name;
            $name = $directive->name();
            $handler = $directive->handler();
        } else {
            $directive = new Directive($name, $handler);
        }

        $this->directives[$name] = $directive;
        $this->compiler->addDirective($name, $handler);
        return $this;
    }

    public function addCompilerPass(\Helix\Template\Contracts\CompilerPass $pass, int $priority = 100): static
    {
        $this->compiler->addCompilerPass($pass, $priority);
        return $this;
    }

    public function getFinder(): BladeViewFinder
    {
        return $this->finder;
    }

    public function getViewFinder(): BladeViewFinder
    {
        return $this->finder;
    }

    public function getCache(): TemplateCache
    {
        return $this->cache;
    }

    public function getCompiler(): BladeCompiler
    {
        return $this->compiler;
    }

    public function getConfig(): mixed
    {
        return $this->config;
    }

    public function getDirectives(): array
    {
        return $this->directives;
    }

    public function setErrorHandler(callable $fn): static
    {
        $this->errorHandler = $fn;
        return $this;
    }

    public function setEscaper(callable|string $escaper): static
    {
        $this->escaper = $escaper;
        return $this;
    }

    public function getEscaper(): callable|string
    {
        return $this->escaper;
    }

    public function setCanHandler(callable $fn): static
    {
        $this->canHandler = $fn;
        return $this;
    }

    public function setInjectResolver(callable $fn): static
    {
        $this->injectResolver = $fn;
        return $this;
    }

    public function setComponentFactory(?callable $factory): static
    {
        $this->componentFactory = $factory;
        // Forward to existing ComponentFactory / ComponentManager instance if already built
        if ($this->componentFactoryInstance !== null) {
            $this->componentFactoryInstance->setCustomFactory($factory);
        }
        if ($this->componentManagerInstance !== null) {
            $this->componentManagerInstance->setCustomFactory($factory);
        }
        return $this;
    }

    public function getComponentFactory(): ?callable
    {
        return $this->componentFactory;
    }

    /**
     * Get (or lazily create) the ComponentManager facade instance.
     */
    public function getComponentManager(): \Helix\Template\Engines\Blade\Components\ComponentManager
    {
        if ($this->componentManagerInstance === null) {
            $this->componentManagerInstance = new \Helix\Template\Engines\Blade\Components\ComponentManager($this);
            if ($this->componentFactory !== null) {
                $this->componentManagerInstance->setCustomFactory($this->componentFactory);
            }
        }
        return $this->componentManagerInstance;
    }

    /**
     * Get (or lazily create) the ComponentFactory instance.
     */
    public function getOrCreateComponentFactory(): \Helix\Template\Engines\Blade\Components\ComponentFactory
    {
        return $this->getComponentManager()->getFactory();
    }

    /**
     * Get (or lazily create) the central PerformanceManager facade instance.
     */
    public function getPerformanceManager(): \Helix\Template\Performance\PerformanceManager
    {
        if ($this->performanceManagerInstance === null) {
            $this->performanceManagerInstance = new \Helix\Template\Performance\PerformanceManager($this);
        }
        return $this->performanceManagerInstance;
    }

    private ?\Helix\Template\Security\SecurityManager $securityManagerInstance = null;

    public function getSecurityManager(): \Helix\Template\Security\SecurityManager
    {
        if ($this->securityManagerInstance === null) {
            $this->securityManagerInstance = new \Helix\Template\Security\SecurityManager($this);
        }
        return $this->securityManagerInstance;
    }

    public function getPluginManager(): \Helix\Template\Plugins\PluginManager
    {
        return $this->pluginManager;
    }

    // ══ Extension event hooks ════════════════════════════════════════════

    public function on(string $event, callable $handler): static
    {
        if (! in_array($event, $this->validEvents, true)) {
            throw new \InvalidArgumentException(
                "Unknown Blade event '{$event}'. Valid events: "
                . implode(', ', $this->validEvents) . '.'
            );
        }
        $this->eventDispatcher->addListener($event, $handler);
        return $this;
    }

    public function beforeCompile(callable $handler): static
    {
        return $this->on('beforeCompile', $handler);
    }

    public function afterCompile(callable $handler): static
    {
        return $this->on('afterCompile', $handler);
    }

    public function beforeRender(callable $handler): static
    {
        return $this->on('beforeRender', $handler);
    }

    public function afterRender(callable $handler): static
    {
        return $this->on('afterRender', $handler);
    }

    public function getHooks(string $event): array
    {
        return $this->eventDispatcher->getListeners($event);
    }

    public function getPlugins(): array
    {
        return $this->pluginManager->getPlugins();
    }

    public function dispatch(string $event, object $eventObject): void
    {
        $this->eventDispatcher->dispatch($event, $eventObject);
    }

    public function beforeResolveView(callable $handler): static
    {
        return $this->on('beforeResolveView', $handler);
    }

    public function afterResolveView(callable $handler): static
    {
        return $this->on('afterResolveView', $handler);
    }

    public function beforeCacheWrite(callable $handler): static
    {
        return $this->on('beforeCacheWrite', $handler);
    }

    public function afterCacheWrite(callable $handler): static
    {
        return $this->on('afterCacheWrite', $handler);
    }

    public function beforeEvaluate(callable $handler): static
    {
        return $this->on('beforeEvaluate', $handler);
    }

    public function afterEvaluate(callable $handler): static
    {
        return $this->on('afterEvaluate', $handler);
    }

    public function beforeInclude(callable $handler): static
    {
        return $this->on('beforeInclude', $handler);
    }

    public function afterInclude(callable $handler): static
    {
        return $this->on('afterInclude', $handler);
    }

    public function beforeLayout(callable $handler): static
    {
        return $this->on('beforeLayout', $handler);
    }

    public function afterLayout(callable $handler): static
    {
        return $this->on('afterLayout', $handler);
    }

    /** @internal Used by BladeContext */
    public function resolveError(string $field): ?string
    {
        if ($this->errorHandler === null) {
            return null;
        }
        $result = ($this->errorHandler)($field);
        return ($result !== null && $result !== false && $result !== '') ? (string) $result : null;
    }

    /** @internal Used by BladeContext */
    public function resolveCanPermission(string $permission): bool
    {
        if ($this->canHandler === null) {
            return false;
        }
        return (bool) ($this->canHandler)($permission);
    }

    /** @internal Used by BladeContext */
    public function resolveInject(string $class, string $varName): object
    {
        if ($this->injectResolver !== null) {
            return ($this->injectResolver)($class, $varName);
        }
        return new $class();
    }

    // ══ Hook dispatchers (private) ════════════════════════════════════════

    private function fireBeforeCompile(string $source, string $path): string
    {
        $event = new \Helix\Template\Events\CompileEvent($source, $path);
        $this->dispatch('beforeCompile', $event);
        return $event->getContent();
    }

    private function fireAfterCompile(string $compiled, string $path): string
    {
        $event = new \Helix\Template\Events\CompileEvent($compiled, $path);
        $this->dispatch('afterCompile', $event);
        return $event->getContent();
    }

    private function fireBeforeRender(string $view, array $data): array
    {
        $event = new \Helix\Template\Events\TemplateEvent($view, $data);
        $this->dispatch('beforeRender', $event);
        return $event->getData();
    }

    private function fireAfterRender(string $view, string $output, array $data): string
    {
        $event = new \Helix\Template\Events\TemplateEvent($view, $data, $output);
        $this->dispatch('afterRender', $event);
        return $event->getOutput() ?? $output;
    }

    // ══ Native CI4 Layout, Section & Stack Compatibility ═════════════════

    /**
     * Specifies that the current view should extend an existing layout.
     * Compatible with standard CI4 view syntax: $this->extend('panel/layouts/app')
     */
    public function extend(string $layout): static
    {
        $this->getActiveContext()?->extend($layout);
        return $this;
    }

    /**
     * Starts holding content for a section within the layout.
     * Compatible with standard CI4 view syntax: $this->section('content')
     */
    public function section(string $name): static
    {
        $this->getActiveContext()?->startSection($name);
        ob_start();
        return $this;
    }

    /**
     * Captures and ends the current section.
     * Compatible with standard CI4 view syntax: $this->endSection()
     */
    public function endSection(): static
    {
        $content = ob_get_clean();
        $this->getActiveContext()?->stopSection($content !== false ? $content : '');
        return $this;
    }

    /**
     * Renders a section's contents within a layout.
     * Compatible with standard CI4 view syntax: $this->renderSection('content')
     */
    public function renderSection(string $sectionName, bool $saveData = false): string
    {
        return $this->getActiveContext()?->yieldSection($sectionName) ?? '';
    }

    /**
     * Used within layout views to include additional views.
     * Compatible with standard CI4 view syntax: $this->include('view_name', ['data' => $val])
     */
    public function include(string $view, ?array $options = null, bool $saveData = true): string
    {
        $ctx = $this->getActiveContext();
        $data = array_merge($this->sharedData, $this->data, $options ?? []);

        if ($ctx !== null) {
            return $ctx->includeView($data, $view);
        }

        if (is_array($options)) {
            $this->addData($options);
        }

        return $this->render($view, null, $saveData);
    }

    /**
     * Includes a view if it exists, otherwise returns an empty string.
     * Compatible with native CI4 syntax: $this->includeIf('panel/inc/header', ['data' => $val])
     */
    public function includeIf(string $view, ?array $options = null, bool $saveData = true): string
    {
        $ctx = $this->getActiveContext();
        $data = array_merge($this->sharedData, $this->data, $options ?? []);

        if ($ctx !== null) {
            return $ctx->includeViewIf($data, $view);
        }

        try {
            if (is_array($options)) {
                $this->addData($options);
            }
            return $this->render($view, null, $saveData);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Renders pushed stack contents (e.g. 'style', 'script').
     * Appends seamlessly with Blade @push and @stack.
     * Compatible with native CI4 syntax: $this->renderPush('style') or $this->renderPush('script')
     */
    public function renderPush(string $stack): string
    {
        return $this->getActiveContext()?->renderStack($stack) ?? '';
    }

    /**
     * Alias for renderPush.
     * Compatible with native CI4 syntax: $this->renderStack('style')
     */
    public function renderStack(string $stack): string
    {
        return $this->renderPush($stack);
    }

    /**
     * Starts pushing content onto a stack.
     * Appends seamlessly with Blade @push.
     * Compatible with native CI4 syntax: $this->push('script')
     */
    public function push(string $stack): static
    {
        $this->stackNames[] = $stack;
        ob_start();
        return $this;
    }

    /**
     * Captures and ends the current stack push.
     * Compatible with native CI4 syntax: $this->endPush()
     */
    public function endPush(): static
    {
        $stack = array_pop($this->stackNames);
        $content = ob_get_clean();
        if ($stack !== null && $content !== false) {
            $this->getActiveContext()?->push($stack, $content);
        }
        return $this;
    }

    /**
     * Starts prepending content onto a stack.
     * Compatible with native CI4 syntax: $this->prepend('script')
     */
    public function prepend(string $stack): static
    {
        $this->stackNames[] = $stack;
        ob_start();
        return $this;
    }

    /**
     * Captures and ends the current stack prepend.
     * Compatible with native CI4 syntax: $this->endPrepend()
     */
    public function endPrepend(): static
    {
        $stack = array_pop($this->stackNames);
        $content = ob_get_clean();
        if ($stack !== null && $content !== false) {
            $this->getActiveContext()?->push($stack, $content, true);
        }
        return $this;
    }

    public function __call(string $method, array $arguments): mixed
    {
        $ctx = $this->getActiveContext();
        if ($ctx !== null && method_exists($ctx, $method)) {
            return $ctx->{$method}(...$arguments);
        }

        throw new \BadMethodCallException(sprintf('Method %s::%s() does not exist.', static::class, $method));
    }

    public function __toString(): string
    {
        return '';
    }

    // ══ Core pipeline ═════════════════════════════════════════════════════

    /**
     * @internal Public only so BladeContext can call it.
     */
    public function renderWith(string $view, array $data, BladeContext $ctx, bool $isLayout = false, array $layoutChain = []): string
    {
        $this->contextStack[] = $ctx;

        try {
            $this->renderDepth++;
            $isTopLevel = ($this->renderDepth === 1);

            $shouldRunHooks = $this->config->recursiveHooks || $isTopLevel;

            if ($shouldRunHooks && ! $isTopLevel) {
                $data = $this->fireBeforeRender($view, $data);
            }

            // ── Timer + per-view performance tracking ──────────────────────────
            // Unique benchmark name per call so repeated views (e.g. a partial
            // rendered inside a loop) don't collide on the same Timer key.
            $benchmarkName = 'blade_view_' . $this->renderDepth . '_' . str_replace(['.', '::', '/'], '_', $view);
            $timer = \Config\Services::timer();
            $trackPerformance = defined('ENVIRONMENT') ? (ENVIRONMENT !== 'production') : true;

            if ($trackPerformance) {
                $timer->start($benchmarkName);
            }
            $viewStart = microtime(true);

            $path     = $this->resolve($view);
            $compiled = $this->getCompiled($path);
            $output   = $this->evaluate($compiled, $data, $ctx);

            if (($isTopLevel || $isLayout) && $ctx->hasLayout()) {
                $layout      = $ctx->consumeLayout();
                $layoutChain = $layoutChain === [] ? [$view] : $layoutChain;

                if (in_array($layout, $layoutChain, true)) {
                    throw new \RuntimeException('Circular layout extension: ' . implode(' -> ', [...$layoutChain, $layout]));
                }

                if (count($layoutChain) >= self::MAX_LAYOUT_DEPTH) {
                    throw new \RuntimeException('Layout nesting exceeds ' . self::MAX_LAYOUT_DEPTH . ' levels: ' . implode(' -> ', $layoutChain));
                }

                $layoutChain[] = $layout;

                foreach ($this->eventDispatcher->getListeners('beforeLayout') as $hook) {
                    $result = $hook($layout, $data);
                    if (is_array($result)) {
                        $data = $result;
                    }
                }

                $output = $this->renderWith($layout, $data, $ctx, true, $layoutChain);

                foreach ($this->eventDispatcher->getListeners('afterLayout') as $hook) {
                    $result = $hook($layout, $output, $data);
                    if (is_string($result)) {
                        $output = $result;
                    }
                }
            }

            $viewEnd = microtime(true);
            if ($trackPerformance) {
                $timer->stop($benchmarkName);
            }

            $this->performanceData[] = [
                'view'  => $view,
                'start' => $viewStart,
                'end'   => $viewEnd,
            ];
            // ─────────────────────────────────────────────────────────────────

            // Diagnostics HTML comments wrapping (disabled in production)
            $shouldDiagnose = $this->config->enableDiagnostics && str_ends_with($path, '.blade.php');

            if ($shouldDiagnose) {
                if (
                    str_ends_with($view, '.json') ||
                    str_ends_with($view, '.js') ||
                    str_ends_with($view, '_json') ||
                    str_ends_with($view, '_js') ||
                    str_contains($view, '.json.') ||
                    str_contains($view, '.js.')
                ) {
                    $shouldDiagnose = false;
                } else {
                    foreach ($this->config->excludeDiagnostics ?? [] as $pattern) {
                        if (fnmatch($pattern, $view) || fnmatch($pattern, $path)) {
                            $shouldDiagnose = false;
                            break;
                        }
                    }
                }
            }

            if ($shouldDiagnose) {
                $output = "\n<!-- START BLADE: {$view} ({$path}) -->\n"
                        . $output
                        . "\n<!-- END BLADE: {$view} -->\n";
            }

            if ($shouldRunHooks && ! $isTopLevel) {
                $output = $this->fireAfterRender($view, $output, $data);
            }

            return $output;
        } finally {
            $this->renderDepth--;
            array_pop($this->contextStack);
        }
    }

    // ══ File resolution ═══════════════════════════════════════════════════

    public function resolve(string $view): string
    {
        foreach ($this->eventDispatcher->getListeners('beforeResolveView') as $hook) {
            $result = $hook($view);
            if (is_string($result)) {
                $view = $result;
            }
        }

        $path = $this->finder->find($view);

        foreach ($this->eventDispatcher->getListeners('afterResolveView') as $hook) {
            $result = $hook($view, $path);
            if (is_string($result)) {
                $path = $result;
            }
        }

        return $path;
    }

    // ══ Compile / cache ═══════════════════════════════════════════════════

    public function getCompiled(string $sourcePath): string
    {
        $cachedPath = $this->cache->getCompiledPath($sourcePath, function (string $rawSource, string $path) use (&$sourcePath): string {
            $source   = $this->fireBeforeCompile($rawSource, $path);
            $compiled = $this->fireAfterCompile($this->compiler->compile($source, new CompilerContext($path, $this)), $path);

            foreach ($this->eventDispatcher->getListeners('beforeCacheWrite') as $hook) {
                $result = $hook($sourcePath, $compiled);
                if (is_string($result)) {
                    $compiled = $result;
                }
            }

            return $compiled;
        });

        foreach ($this->eventDispatcher->getListeners('afterCacheWrite') as $hook) {
            $hook($sourcePath, $cachedPath);
        }

        return $cachedPath;
    }

    public function getDependencies(string $sourcePath): array
    {
        return $this->cache->getDependencies($sourcePath);
    }

    // ══ CLI / discovery helpers ════════════════════════════════════════════

    public function discoverViews(): array
    {
        $roots = [$this->viewsPath];

        foreach ($this->config->namespaces as $nsPaths) {
            foreach ((array) $nsPaths as $p) {
                if ($p !== '' && is_dir($p)) {
                    $roots[] = rtrim($p, DIRECTORY_SEPARATOR);
                }
            }
        }

        $files = [];
        foreach (array_unique($roots) as $root) {
            $files = array_merge($files, $this->globRecursive($root, '*.blade.php'));
        }

        return array_values(array_unique($files));
    }

    public function pathToViewName(string $absolutePath): string
    {
        return $this->finder->pathToViewName($absolutePath);
    }

    private function globRecursive(string $directory, string $pattern): array
    {
        $files = glob($directory . DIRECTORY_SEPARATOR . $pattern) ?: [];

        foreach (glob($directory . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR | GLOB_NOSORT) ?: [] as $sub) {
            $files = array_merge($files, $this->globRecursive($sub, $pattern));
        }

        return $files;
    }

    public function evaluate(string $compiledPath, array $data, BladeContext $ctx): string
    {
        foreach ($this->eventDispatcher->getListeners('beforeEvaluate') as $hook) {
            $result = $hook($compiledPath, $data);
            if (is_array($result)) {
                $data = $result;
            }
        }

        $__blade      = $ctx;
        $__data       = $data;
        $__stackNames = [];

        extract($data, EXTR_SKIP);

        ob_start();
        try {
            include $compiledPath;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $this->translateException($e, $compiledPath);
        }

        $output = (string) ob_get_clean();

        foreach ($this->eventDispatcher->getListeners('afterEvaluate') as $hook) {
            $result = $hook($compiledPath, $output, $data);
            if (is_string($result)) {
                $output = $result;
            }
        }

        return $output;
    }

    public function renderComponentTag(string $name, array $params = [], int $ttl = 0): string
    {
        return $this->getComponentManager()->render($name, $params, $ttl);
    }

    private function renderClassComponent(string $className, array $params): string
    {
        $ref = new \ReflectionClass($className);
        $constructor = $ref->getConstructor();
        $constructorArgs = [];

        if ($constructor !== null) {
            $constructorArgs = $this->resolveConstructorArgs($constructor, $params, $className);
        }

        if ($this->componentFactory !== null) {
            $instance = ($this->componentFactory)($className, $params, $constructorArgs);
        } else {
            $instance = $ref->newInstanceArgs($constructorArgs);
        }

        $consumed = [];
        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $param) {
                $consumed[$param->getName()] = true;
            }
        }

        foreach ($params as $key => $value) {
            if (isset($consumed[$key])) {
                continue;
            }
            if ($ref->hasProperty($key)) {
                $prop = $ref->getProperty($key);
                if ($prop->isPublic()) {
                    $prop->setValue($instance, $this->castValue($value, $prop->getType()));
                }
            }
        }

        // Invoke mounted lifecycle hook
        if (method_exists($instance, 'mounted')) {
            $instance->mounted();
        }

        $renderResult = null;
        if (method_exists($instance, 'render')) {
            $renderResult = $instance->render($params);
        } elseif ($ref->hasProperty('view')) {
            $viewProp = $ref->getProperty('view');
            $viewProp->setAccessible(true);
            $renderResult = $viewProp->getValue($instance);
        }

        $output = '';

        if (is_string($renderResult) || $renderResult instanceof \CodeIgniter\View\View) {
            $renderStr = (string)$renderResult;

            // Check if renderStr is a view path
            $viewsPath = $this->viewsPath;
            $testPath1 = $viewsPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $renderStr) . '.blade.php';
            $testPath2 = $viewsPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $renderStr) . '.php';

            if (is_file($testPath1) || is_file($testPath2)) {
                $viewData = [];
                foreach ($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $publicProp) {
                    if (!$publicProp->isStatic()) {
                        $viewData[$publicProp->getName()] = $publicProp->getValue($instance);
                    }
                }
                $componentParams = array_merge($this->sharedData, $this->data, $viewData, $params);
                $componentParams['attributes'] = new \Helix\Template\Runtime\AttributeBag(array_diff_key($params, ['slot' => 1]));
                $output = $this->renderWith($renderStr, $componentParams, $this->getActiveContext() ?? new BladeContext($this));
            } else {
                $output = $renderStr;
            }
        }

        // Invoke rendered lifecycle hook
        if (method_exists($instance, 'rendered')) {
            $hookResult = $instance->rendered($output);
            if (is_string($hookResult)) {
                $output = $hookResult;
            }
        }

        return $output;
    }

    private function resolveConstructorArgs(\ReflectionMethod $constructor, array $params, string $className): array
    {
        $constructorArgs = [];
        foreach ($constructor->getParameters() as $param) {
            $paramName = $param->getName();

            if (array_key_exists($paramName, $params)) {
                $constructorArgs[] = $this->castValue($params[$paramName], $param->getType());
            } elseif ($param->isDefaultValueAvailable()) {
                $constructorArgs[] = $param->getDefaultValue();
            } else {
                $type = $param->getType();
                if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                    $depClass = $type->getName();
                    $constructorArgs[] = $this->instantiateClassWithDI($depClass);
                } else {
                    throw new \RuntimeException("Cannot resolve constructor parameter '{$paramName}' for component class '{$className}'.");
                }
            }
        }
        return $constructorArgs;
    }

    private function instantiateClassWithDI(string $className): object
    {
        $ref = new \ReflectionClass($className);
        $constructor = $ref->getConstructor();
        if ($constructor === null) {
            return new $className();
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $paramName = $param->getName();
            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } else {
                $type = $param->getType();
                if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                    $args[] = $this->instantiateClassWithDI($type->getName());
                } else {
                    throw new \RuntimeException("Cannot resolve constructor parameter '{$paramName}' for DI class '{$className}'.");
                }
            }
        }
        return $ref->newInstanceArgs($args);
    }

    private function castValue(mixed $value, ?\ReflectionType $type): mixed
    {
        if ($type === null || !$type instanceof \ReflectionNamedType) {
            return $value;
        }

        $typeName = $type->getName();
        if ($typeName === 'int' && is_numeric($value)) {
            return (int) $value;
        }
        if ($typeName === 'float' && is_numeric($value)) {
            return (float) $value;
        }
        if ($typeName === 'bool') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }
        if ($typeName === 'string') {
            return (string) $value;
        }
        if ($typeName === 'array' && is_string($value)) {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded;
            }
        }

        return $value;
    }

    private function translateException(\Throwable $e, string $compiledPath): \Throwable
    {
        $file = $e->getFile();
        $line = $e->getLine();

        if (realpath($file) === realpath($compiledPath)) {
            $originalFile = $this->compiler->getCurrentPath();
            if (empty($originalFile)) {
                $originalFile = $compiledPath;
            }

            $bladeLine = \Helix\Template\Diagnostics\SourceMap::resolveBladeLine($compiledPath, $line);

            if ($bladeLine !== null) {
                $snippet = \Helix\Template\Diagnostics\SourceMap::getSnippet($originalFile, $bladeLine);
                return new \Helix\Template\Exceptions\BladeCompilerException(
                    $e->getMessage(),
                    $originalFile,
                    $bladeLine,
                    null,       // column (unknown at runtime)
                    $snippet,
                    null,       // suggestion
                    $e->getCode(),
                    $e
                );
            }
        }

        return $e;
    }
}
