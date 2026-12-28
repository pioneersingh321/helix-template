<?php

namespace Helix\Template\Engines\Blade\Components;

use Helix\Template\Runtime\BladeContext;

use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Runtime\AttributeBag;
use Helix\Template\Runtime\SlotBag;

/**
 * ComponentFactory
 *
 * Central factory that owns the full component instantiation pipeline:
 *   static boot()
 *     ↓ new Instance (DI)
 *     ↓ prop assignment
 *     ↓ mount($props) / mounted()
 *     ↓ render() / $view property
 *     ↓ rendered($output)
 *     ↓ destroy()
 *     ↓ return $output
 */
class ComponentFactory
{
    /** @var array<string, ComponentMetadata> In-request metadata cache keyed by class FQN */
    private static array $metadataCache = [];

    /** @var array<string, \ReflectionClass> In-request ReflectionClass cache keyed by class FQN */
    private static array $reflectionCache = [];

    public static function clearReflectionCache(): void
    {
        self::$reflectionCache = [];
        self::$metadataCache   = [];
    }

    /** @var callable|null Custom instantiation callback */
    private $customFactory = null;

    private ?\Helix\Template\Middleware\ComponentPipeline $pipeline = null;
    private ?\Helix\Template\Events\EventDispatcher $dispatcher = null;

    public function __construct(
        private readonly ComponentResolver $resolver,
        private readonly BladeEngine $engine,
    ) {}

    public function setPipeline(?\Helix\Template\Middleware\ComponentPipeline $pipeline): void
    {
        $this->pipeline = $pipeline;
    }

    public function setEventDispatcher(?\Helix\Template\Events\EventDispatcher $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    public function setCustomFactory(?callable $factory): void
    {
        $this->customFactory = $factory;
    }

    public function make(string $name, array $params = [], int $ttl = 0): string
    {
        $definition = $this->resolver->resolveDefinition($name);
        $context    = new \Helix\Template\Middleware\ComponentContext($name, $params, $definition);

        if ($this->pipeline !== null) {
            return $this->pipeline->process($context, function (\Helix\Template\Middleware\ComponentContext $ctx) use ($ttl) {
                return $this->executeCoreMake($ctx->name, $ctx->params, $ctx->definition, $ttl);
            });
        }

        return $this->executeCoreMake($name, $params, $definition, $ttl);
    }

    private function executeCoreMake(string $name, array $params, ComponentDefinition $definition, int $ttl): string
    {
        if ($this->dispatcher !== null) {
            $this->dispatcher->dispatch(
                \Helix\Template\Events\ComponentEvents::BEFORE_RENDER,
                new \Helix\Template\Events\ComponentEvent($name, $params, $definition)
            );
        }

        try {
            // Enforce runtime strict props and slots validation
            $policies = $this->engine->getSecurityManager()->getPolicies();
            $strictProps = (bool) ($policies['strict_props'] ?? true);
            $strictSlots = (bool) ($policies['strict_slots'] ?? true);

            if ($strictProps || $strictSlots) {
                $metadata = $this->getMetadata($name);
                \Helix\Template\Security\RuntimeValidation::validateProps($metadata, $params, $strictProps);
                if ($strictSlots && ! empty($metadata->slots)) {
                    $slotBag = $this->buildSlotBag($params);
                    \Helix\Template\Security\RuntimeValidation::validateSlots($slotBag->all(), $metadata->slots, $strictSlots);
                }
            }

            $cacheKey = 'blade_comp_' . md5($name . serialize($params));
            $effectiveTtl = $ttl;
            $isAlreadyCached = false;

            // Pre-check for explicitly passed TTL if not class-dependent
            if ($effectiveTtl > 0 && ! ($definition->isClass() || $definition->isFallback())) {
                $cachedOutput = \Config\Services::cache()->get($cacheKey);
                if ($cachedOutput !== null) {
                    if ($this->dispatcher !== null) {
                        $this->dispatcher->dispatch(
                            \Helix\Template\Events\ComponentEvents::AFTER_RENDER,
                            new \Helix\Template\Events\ComponentEvent($name, $params, $definition, null, (string) $cachedOutput)
                        );
                    }
                    return (string) $cachedOutput;
                }
            }

            $output = '';
            if ($definition->isClass() || $definition->isFallback()) {
                $output = $this->makeClassComponent($definition, $params, $effectiveTtl, $cacheKey, $isAlreadyCached);
            } elseif ($definition->isView()) {
                $output = $this->makeViewComponent($definition, $params);
            }

            if ($effectiveTtl > 0 && $cacheKey !== null && ! $isAlreadyCached) {
                \Config\Services::cache()->save($cacheKey, $output, $effectiveTtl);
            }

            if ($this->dispatcher !== null) {
                $this->dispatcher->dispatch(
                    \Helix\Template\Events\ComponentEvents::AFTER_RENDER,
                    new \Helix\Template\Events\ComponentEvent($name, $params, $definition, null, $output)
                );
            }

            return $output;
        } catch (\Throwable $e) {
            if ($this->dispatcher !== null) {
                $this->dispatcher->dispatch(
                    \Helix\Template\Events\ComponentEvents::ERROR,
                    new \Helix\Template\Events\ComponentEvent($name, $params, $definition, null, null, $e)
                );
            }
            throw $e;
        }
    }

    /**
     * Retrieve (or build) ComponentMetadata for a given component name.
     * Checks the in-request cache, then the persisted registry cache, then builds via reflection.
     */
    public function getMetadata(string $name): ComponentMetadata
    {
        $definition = $this->resolver->resolveDefinition($name);

        if ($definition->isClass() || $definition->isFallback()) {
            $cacheKey = $definition->target;

            // 1. In-request cache
            if (isset(self::$metadataCache[$cacheKey])) {
                return self::$metadataCache[$cacheKey];
            }

            // 2. Persisted registry cache
            $persisted = ComponentRegistry::getPersistedMetadata();
            if (isset($persisted[$cacheKey])) {
                $meta = ComponentMetadata::fromArray($name, $persisted[$cacheKey]);
                self::$metadataCache[$cacheKey] = $meta;
                return $meta;
            }

            // 3. Build via reflection and persist
            $meta = ComponentMetadata::fromClass($name, $definition->target);
            self::$metadataCache[$cacheKey] = $meta;
            ComponentRegistry::setPersistedMetadata($cacheKey, $meta->toArray());
            return $meta;
        }

        $cacheKey = 'view:' . $definition->target;

        // 1. In-request cache
        if (isset(self::$metadataCache[$cacheKey])) {
            return self::$metadataCache[$cacheKey];
        }

        // 2. Persisted registry cache
        $persisted = ComponentRegistry::getPersistedMetadata();
        if (isset($persisted[$cacheKey])) {
            $meta = ComponentMetadata::fromArray($name, $persisted[$cacheKey]);
            self::$metadataCache[$cacheKey] = $meta;
            return $meta;
        }

        // 3. Build from view template content
        $viewContent = null;
        try {
            $filePath = $this->engine->getViewFinder()->find($definition->target);
            if (is_file($filePath)) {
                $viewContent = (string) file_get_contents($filePath);
            }
        } catch (\Throwable) {
        }

        $meta = ComponentMetadata::fromView($name, $definition->target, $viewContent);
        self::$metadataCache[$cacheKey] = $meta;
        ComponentRegistry::setPersistedMetadata($cacheKey, $meta->toArray());
        return $meta;
    }

    // ── Private: class component ──────────────────────────────────────────

    private function makeClassComponent(
        ComponentDefinition $definition,
        array $params,
        int &$ttl = 0,
        ?string &$cacheKey = null,
        bool &$isAlreadyCached = false
    ): string
    {
        $className = $definition->target;

        if (! class_exists($className)) {
            throw new \RuntimeException("Component class '{$className}' does not exist.");
        }

        $ref         = $this->getReflectionClass($className);
        $constructor = $ref->getConstructor();

        // Phase 2.6: static boot()
        if ($ref->hasMethod('boot') && $ref->getMethod('boot')->isStatic()) {
            $className::boot();
        }

        // Resolve constructor args (DI)
        $constructorArgs = [];
        if ($constructor !== null) {
            $constructorArgs = $this->resolveConstructorArgs($constructor, $params, $className);
        }

        // Instantiate — custom factory or reflection
        if ($this->customFactory !== null) {
            $instance = ($this->customFactory)($className, $params, $constructorArgs);
        } else {
            $instance = $ref->newInstanceArgs($constructorArgs);
        }

        // Track constructor-consumed param names
        $consumed = [];
        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $param) {
                $consumed[$param->getName()] = true;
            }
        }

        // Assign public props (cast to typed)
        foreach ($params as $key => $value) {
            if (isset($consumed[$key])) {
                continue;
            }
            if ($ref->hasProperty($key)) {
                $prop = $ref->getProperty($key);
                if ($prop->isPublic() && ! $prop->isStatic()) {
                    $prop->setValue($instance, $this->castValue($value, $prop->getType(), $key));
                }
            }
        }

        // Phase 2.6: mount($props) or mount(type $arg1, ...)
        if ($ref->hasMethod('mount')) {
            $mountMethod = $ref->getMethod('mount');
            $mountParams = $mountMethod->getParameters();
            if (count($mountParams) === 1 && ($mountParams[0]->getType() === null || $mountParams[0]->getType()->getName() === 'array' || in_array($mountParams[0]->getName(), ['props', 'params'], true))) {
                $instance->mount($params);
            } else {
                $mountArgs = $this->resolveConstructorArgs($mountMethod, $params, $className);
                $instance->mount(...$mountArgs);
            }
        } elseif (method_exists($instance, 'mounted')) {
            $instance->mounted();
        }

        // Contract: SlotAwareComponent
        if ($instance instanceof \Helix\Template\Contracts\SlotAwareComponent) {
            $slotBag = new \Helix\Template\Runtime\SlotBag();
            foreach ($params as $k => $v) {
                if (str_starts_with($k, '__slot_')) {
                    $slotBag->put(substr($k, 7), (string) $v);
                }
            }
            if (isset($params['slot'])) {
                $slotBag->put('slot', (string) $params['slot']);
            }
            $instance->setSlots($slotBag);
        }

        // Contract: CacheableComponent
        if ($instance instanceof \Helix\Template\Contracts\CacheableComponent) {
            $compTtl = $instance->cacheTtl();
            if ($ttl <= 0) {
                $ttl = $compTtl;
            }
            $customKey = $instance->cacheKey();
            if ($customKey !== '') {
                $cacheKey = $customKey;
            }
        }

        // Check cache with fully resolved cacheKey
        if ($ttl > 0 && $cacheKey !== null) {
            $cachedOutput = \Config\Services::cache()->get($cacheKey);
            if ($cachedOutput !== null) {
                $isAlreadyCached = true;
                return (string) $cachedOutput;
            }
        }

        // Render — Contract: RenderableComponent or convention
        $renderResult = null;
        if ($instance instanceof \Helix\Template\Contracts\RenderableComponent) {
            $renderResult = $instance->render();
        } elseif (method_exists($instance, 'render')) {
            $renderResult = $instance->render($params);
        } elseif ($ref->hasProperty('view')) {
            $viewProp = $ref->getProperty('view');
            $viewProp->setAccessible(true);
            if ($viewProp->isInitialized($instance)) {
                $renderResult = $viewProp->getValue($instance);
            }
        }

        $output = $this->resolveRenderResult($renderResult, $ref, $instance, $params);

        // Phase 2.6: rendered()
        if (method_exists($instance, 'rendered')) {
            $hookResult = $instance->rendered($output);
            if (is_string($hookResult)) {
                $output = $hookResult;
            }
        }

        // Phase 2.6: destroy()
        if (method_exists($instance, 'destroy')) {
            $instance->destroy();
        }

        return $output;
    }

    private function resolveRenderResult(mixed $renderResult, \ReflectionClass $ref, object $instance, array $params): string
    {
        if (! (is_string($renderResult) || $renderResult instanceof \CodeIgniter\View\View)) {
            return '';
        }

        $renderStr = (string) $renderResult;
        $viewsPath = $this->engine->getViewsPath();
        $testPath1 = $viewsPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $renderStr) . '.blade.php';
        $testPath2 = $viewsPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $renderStr) . '.php';

        if (is_file($testPath1) || is_file($testPath2)) {
            // Collect public props for view data
            $viewData = [];
            foreach ($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $publicProp) {
                if (! $publicProp->isStatic() && $publicProp->isInitialized($instance)) {
                    $viewData[$publicProp->getName()] = $publicProp->getValue($instance);
                }
            }
            $componentParams = array_merge($viewData, $params);
            $componentParams['attributes'] = new AttributeBag(array_diff_key($params, ['slot' => 1]));
            $componentParams['slots']      = $this->buildSlotBag($params);

            return $this->renderComponentView($renderStr, $componentParams, $params);
        }

        return $renderStr;
    }

    // ── Private: anonymous view component ─────────────────────────────────

    private function makeViewComponent(ComponentDefinition $definition, array $params): string
    {
        $componentParams = array_merge($params);

        $slotBag = $this->buildSlotBag($params);
        $componentParams['attributes'] = new AttributeBag(array_diff_key(
            $params,
            ['slot' => 1] + array_fill_keys(array_filter(array_keys($params), fn($k) => str_starts_with($k, '__slot_')), 1)
        ));
        $componentParams['slots'] = $slotBag;

        // Back-compat: expose each named slot as an individual variable too
        // so templates can use both {{ $slots->get('title') }} and {{ $title }}
        foreach ($slotBag->all() as $slotName => $slotContent) {
            $componentParams[$slotName] = $slotContent;
        }

        return $this->renderComponentView($definition->target, $componentParams, $params);
    }

    /**
     * Render a component's view with its tag data published for @aware, so
     * components used inside this view can read it. The frame id is exposed to
     * the view so the component's own @aware does not treat itself as a parent.
     *
     * @param array<string, mixed> $viewData
     * @param array<string, mixed> $tagParams
     */
    private function renderComponentView(string $view, array $viewData, array $tagParams): string
    {
        $ctx = $this->engine->getActiveContext() ?? new BladeContext($this->engine);

        $viewData['__component_frame'] = $ctx->pushComponentData($tagParams);

        try {
            return $this->engine->renderWith($view, $viewData, $ctx);
        } finally {
            $ctx->popComponentData();
        }
    }

    // ── Private: helpers ──────────────────────────────────────────────────

    private function buildSlotBag(array $params): SlotBag
    {
        $slots = [];

        // Collect the default slot
        if (array_key_exists('slot', $params)) {
            $slots['slot'] = $params['slot'];
        }

        // Collect named slots — passed as '__slot_{name}' keys from code generator
        foreach ($params as $key => $value) {
            if (str_starts_with($key, '__slot_')) {
                $slotName        = substr($key, 7); // strip '__slot_'
                $slots[$slotName] = $value;
            }
        }

        return new SlotBag($slots);
    }

    private function resolveConstructorArgs(\ReflectionMethod $constructor, array $params, string $className): array
    {
        $constructorArgs = [];
        foreach ($constructor->getParameters() as $param) {
            $paramName = $param->getName();

            if (array_key_exists($paramName, $params)) {
                $constructorArgs[] = $this->castValue($params[$paramName], $param->getType(), $paramName);
            } elseif ($param->isDefaultValueAvailable()) {
                $constructorArgs[] = $param->getDefaultValue();
            } else {
                $type = $param->getType();
                if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin()) {
                    $constructorArgs[] = $this->instantiateClassWithDI($type->getName());
                } else {
                    throw new \RuntimeException(
                        "Cannot resolve constructor parameter '{$paramName}' for component '{$className}'."
                    );
                }
            }
        }
        return $constructorArgs;
    }

    private function instantiateClassWithDI(string $className): object
    {
        $ref         = self::getReflectionClass($className);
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
                if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin()) {
                    $args[] = $this->instantiateClassWithDI($type->getName());
                } else {
                    throw new \RuntimeException(
                        "Cannot resolve parameter '{$paramName}' for DI class '{$className}'."
                    );
                }
            }
        }

        return $ref->newInstanceArgs($args);
    }

    private function castValue(mixed $value, ?\ReflectionType $type, ?string $paramName = null): mixed
    {
        if ($type === null || ! $type instanceof \ReflectionNamedType) {
            return $value;
        }

        return match ($type->getName()) {
            'int'   => (int)   $value,
            'float' => (float) $value,
            'bool'  => $this->castBoolean($value, $paramName),
            'array' => is_array($value) ? $value : (array) $value,
            default => $value,
        };
    }

    private function castBoolean(mixed $value, ?string $paramName = null): bool
    {
        if ($value === true || $value === 1 || $value === '1' || $value === 'true' || $value === '') {
            return true;
        }
        if ($value === false || $value === 0 || $value === '0' || $value === 'false') {
            return false;
        }
        if ($paramName !== null && is_string($value) && strcasecmp($value, $paramName) === 0) {
            return true;
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** Flush the static metadata and reflection caches (useful in tests). */
    public static function clearMetadataCache(): void
    {
        self::$metadataCache   = [];
        self::$reflectionCache = [];
    }

    /**
     * Get (or build) a ReflectionClass, reusing the same instance per FQN per request.
     */
    private static function getReflectionClass(string $fqn): \ReflectionClass
    {
        if (! isset(self::$reflectionCache[$fqn])) {
            self::$reflectionCache[$fqn] = new \ReflectionClass($fqn);
        }
        return self::$reflectionCache[$fqn];
    }
}
