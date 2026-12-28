<?php

namespace Helix\Template\Plugins;

use Helix\Template\Engines\Blade\BladeEngine;

use Helix\Template\Contracts\TemplatePlugin;
use Helix\Template\Contracts\MergesConfig;
use Helix\Template\Contracts\RegistersViews;
use Helix\Template\Contracts\RegistersCommands;
use Helix\Template\Contracts\PublishesAssets;

/**
 * PluginManager
 *
 * Handles discovery, dependency checks, and lifecycle bootstrapping for plugins.
 */
class PluginManager
{
    /**
     * Built-in framework plugins/hooks explicitly registered without filesystem scanning.
     *
     * @var list<class-string<TemplatePlugin>>
     */
    protected array $builtinPlugins = [
        \Helix\Template\Hooks\ProfilingHook::class,
    ];

    /** @var list<\Helix\Template\Contracts\TemplatePlugin> */
    private array $loadedPlugins = [];

    public function __construct(private readonly BladeEngine $engine) {}

    /**
     * @return list<\Helix\Template\Contracts\TemplatePlugin>
     */
    public function getPlugins(): array
    {
        return $this->loadedPlugins;
    }

    /**
     * Clear cached plugin discovery.
     */
    public function clearCache(): void
    {
        $cacheFile = $this->engine->getConfig()->cachePath . DIRECTORY_SEPARATOR . 'plugins.cache.php';
        if (is_file($cacheFile)) {
            @unlink($cacheFile);
        }
    }

    /**
     * Discover, validate dependencies, and bootstrap all Blade plugins.
     */
    public function load(): void
    {
        $config = $this->engine->getConfig();
        $cacheFile = $config->cachePath . DIRECTORY_SEPARATOR . 'plugins.cache.php';
        $paths = $config->providerPaths ?? [];
        $plugins = [];
        $loadedFromCache = false;

        $basePath = $this->getBasePath();

        if (is_file($cacheFile)) {
            $cached = include $cacheFile;
            if (is_array($cached) && isset($cached['plugins']) && isset($cached['mtimes'])) {
                $cacheMtime = filemtime($cacheFile);
                $isStale = false;
                foreach ($paths as $dir) {
                    $absDir = $this->toAbsolutePath($dir, $basePath);
                    if (! is_dir($absDir)) {
                        continue;
                    }
                    foreach ($this->getAllDirectories($absDir) as $subDir) {
                        if (filemtime($subDir) > $cacheMtime) {
                            $isStale = true;
                            break 2;
                        }
                    }
                }
                if (! $isStale) {
                    foreach ($cached['mtimes'] as $filePath => $mtime) {
                        $absFile = $this->toAbsolutePath($filePath, $basePath);
                        if (! is_file($absFile) || filemtime($absFile) !== $mtime) {
                            $isStale = true;
                            break;
                        }
                    }
                }
                if (! $isStale) {
                    $plugins = $cached['plugins'];
                    $classFiles = $cached['files'] ?? [];
                    $loadedFromCache = true;
                }
            }
        }

        if (! $loadedFromCache) {
            $mtimes = [];
            $classFiles = [];
            $discoveredClasses = [];

            // 1. Register built-in plugins
            foreach ($this->builtinPlugins as $builtinClass) {
                if (class_exists($builtinClass)) {
                    $priority = 100;
                    $ref = new \ReflectionClass($builtinClass);
                    $attributes = $ref->getAttributes(\Helix\Template\Plugins\Attributes\Priority::class);
                    if (! empty($attributes)) {
                        $priority = $attributes[0]->newInstance()->value;
                    } elseif ($ref->hasConstant('PRIORITY')) {
                        $priority = (int) $ref->getConstant('PRIORITY');
                    }
                    $plugins[] = [
                        'class'    => $builtinClass,
                        'priority' => $priority,
                    ];
                    $discoveredClasses[$builtinClass] = true;
                }
            }

            // 2. Discover user/app plugins from provider paths
            foreach ($paths as $dir) {
                $absDir = $this->toAbsolutePath($dir, $basePath);
                if (! is_dir($absDir)) {
                    continue;
                }

                $directoryIterator = new \RecursiveDirectoryIterator($absDir);
                $iterator          = new \RecursiveIteratorIterator($directoryIterator);

                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $filePath = $file->getPathname();
                        $class = $this->fileToClass($filePath);

                        if ($class && ! isset($discoveredClasses[$class])) {
                            if (! class_exists($class, false) && is_file($filePath)) {
                                require_once $filePath;
                            }
                            if (class_exists($class)) {
                                $implements = class_implements($class);
                                if ($implements && in_array(\Helix\Template\Contracts\TemplatePlugin::class, $implements, true)) {
                                    $ref = new \ReflectionClass($class);
                                    if (! $ref->isAbstract() && ! $ref->isInterface()) {
                                        $priority = 100;
                                        $attributes = $ref->getAttributes(\Helix\Template\Plugins\Attributes\Priority::class);
                                        if (! empty($attributes)) {
                                            $priority = $attributes[0]->newInstance()->value;
                                        } elseif ($ref->hasConstant('PRIORITY')) {
                                            $priority = (int) $ref->getConstant('PRIORITY');
                                        }
                                        $plugins[] = [
                                            'class'    => $class,
                                            'priority' => $priority,
                                        ];
                                        $discoveredClasses[$class] = true;
                                        $relPath = $this->toRelativePath($filePath, $basePath);
                                        $classFiles[$class] = $relPath;
                                        $mtimes[$relPath] = filemtime($filePath);
                                    }
                                }
                            }
                        }
                    }
                }
            }

            usort($plugins, function ($a, $b) {
                if ($a['priority'] !== $b['priority']) {
                    return $b['priority'] <=> $a['priority'];
                }
                return strcmp($a['class'], $b['class']);
            });

            if (is_dir($config->cachePath)) {
                $cacheData = [
                    'plugins' => $plugins,
                    'mtimes'  => $mtimes,
                    'files'   => $classFiles,
                ];
                $tmp = $cacheFile . '.tmp.' . bin2hex(random_bytes(4));
                $content = '<?php return ' . var_export($cacheData, true) . ';';
                if (file_put_contents($tmp, $content, LOCK_EX) !== false) {
                    if (str_starts_with(PHP_OS, 'WIN') && is_file($cacheFile)) {
                        @unlink($cacheFile);
                    }
                    @rename($tmp, $cacheFile);
                }
            }
        }

        $loadedPlugins = [];
        $classToInstance = [];
        foreach ($plugins as $item) {
            $class = $item['class'];
            $this->engine->getSecurityManager()->validatePluginTrust($class);
            if (! class_exists($class, false) && isset($classFiles[$class])) {
                $abs = $this->toAbsolutePath($classFiles[$class], $basePath);
                if (is_file($abs)) {
                    require_once $abs;
                }
            }
            $plugin = new $class();
            $loadedPlugins[] = $plugin;
            $classToInstance[$class] = $plugin;
        }

        // Dependency Validation
        foreach ($loadedPlugins as $plugin) {
            foreach ($plugin->requires() as $requiredClass) {
                if (! isset($classToInstance[$requiredClass])) {
                    throw new \RuntimeException(
                        "Plugin '" . $plugin->name() . "' requires dependency '{$requiredClass}', which is not loaded."
                    );
                }
            }
        }

        // Dependency Resolution & Execution Order (Topological Sort)
        $loadedPlugins = $this->sortPluginsByDependencies($loadedPlugins);

        // 1. Register Phase
        foreach ($loadedPlugins as $plugin) {
            $plugin->register($this->engine);
        }

        // 2. Config Phase
        foreach ($loadedPlugins as $plugin) {
            if ($plugin instanceof MergesConfig) {
                $plugin->config($this->engine);
            }
        }

        // 3. Views Phase
        foreach ($loadedPlugins as $plugin) {
            if ($plugin instanceof RegistersViews) {
                $plugin->views($this->engine);
            }
        }

        // 4. Commands Phase
        foreach ($loadedPlugins as $plugin) {
            if ($plugin instanceof RegistersCommands) {
                $plugin->commands($this->engine);
            }
        }

        // 5. Publish Phase
        foreach ($loadedPlugins as $plugin) {
            if ($plugin instanceof PublishesAssets) {
                $plugin->publish($this->engine);
            }
        }

        // 6. Boot Phase
        foreach ($loadedPlugins as $plugin) {
            $plugin->boot($this->engine);
        }

        $this->loadedPlugins = $loadedPlugins;
    }

    /**
     * Recursively collect all directories and subdirectories under root.
     *
     * @return list<string>
     */
    protected function getAllDirectories(string $root): array
    {
        if (! is_dir($root)) {
            return [];
        }
        $dirs = [$root];
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    $dirs[] = $item->getPathname();
                }
            }
        } catch (\Throwable) {
        }
        return $dirs;
    }

    /**
     * Topologically sort plugins by dependency requirements, respecting priority.
     *
     * @param list<TemplatePlugin> $plugins
     * @return list<TemplatePlugin>
     */
    protected function sortPluginsByDependencies(array $plugins): array
    {
        // Map of className => plugin
        $pluginMap = [];
        $priorities = [];
        foreach ($plugins as $plugin) {
            $class = get_class($plugin);
            $pluginMap[$class] = $plugin;
            $priorities[$class] = $this->getPluginPriority($plugin);
        }

        // Adjacency graph: dep -> list of dependents (who need dep)
        // In-degree: number of unsatisfied dependencies for each plugin
        $inDegree = [];
        $dependents = [];
        foreach ($plugins as $plugin) {
            $class = get_class($plugin);
            $deps = $plugin->requires();
            $inDegree[$class] = count($deps);
            foreach ($deps as $dep) {
                $dependents[$dep][] = $class;
            }
        }

        // Queue with all plugins that have 0 unsatisfied dependencies
        $ready = [];
        foreach ($plugins as $plugin) {
            $class = get_class($plugin);
            if ($inDegree[$class] === 0) {
                $ready[] = $class;
            }
        }

        $sorted = [];

        while (! empty($ready)) {
            // Sort ready queue by priority DESC, then class name ASC
            usort($ready, function ($a, $b) use ($priorities) {
                if ($priorities[$a] !== $priorities[$b]) {
                    return $priorities[$b] <=> $priorities[$a];
                }
                return strcmp($a, $b);
            });

            $currentClass = array_shift($ready);
            $sorted[] = $pluginMap[$currentClass];

            if (isset($dependents[$currentClass])) {
                foreach ($dependents[$currentClass] as $dependentClass) {
                    $inDegree[$dependentClass]--;
                    if ($inDegree[$dependentClass] === 0) {
                        $ready[] = $dependentClass;
                    }
                }
            }
        }

        if (count($sorted) < count($plugins)) {
            $unresolved = array_keys(array_filter($inDegree, fn($d) => $d > 0));
            throw new \RuntimeException(
                'Circular plugin dependency detected involving: ' . implode(', ', $unresolved)
            );
        }

        return $sorted;
    }

    /**
     * Resolve priority value for a plugin instance.
     */
    protected function getPluginPriority(object $plugin): int
    {
        if (method_exists($plugin, 'priority')) {
            return (int) $plugin->priority();
        }
        $ref = new \ReflectionClass($plugin);
        $attributes = $ref->getAttributes(\Helix\Template\Plugins\Attributes\Priority::class);
        if (! empty($attributes)) {
            return $attributes[0]->newInstance()->value;
        }
        if ($ref->hasConstant('PRIORITY')) {
            return (int) $ref->getConstant('PRIORITY');
        }
        return 100;
    }

    /**
     * Get root path of current application/project.
     */
    private function getBasePath(): string
    {
        if (defined('ROOTPATH')) {
            return rtrim(str_replace('\\', '/', ROOTPATH), '/');
        }
        if (defined('APPPATH')) {
            return rtrim(str_replace('\\', '/', dirname(APPPATH)), '/');
        }
        return rtrim(str_replace('\\', '/', getcwd() ?: '.'), '/');
    }

    /**
     * Convert path to project-relative path (with forward slashes).
     */
    private function toRelativePath(string $path, string $basePath): string
    {
        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedBase = rtrim(str_replace('\\', '/', $basePath), '/');

        if (str_starts_with($normalizedPath, $normalizedBase . '/')) {
            return substr($normalizedPath, strlen($normalizedBase) + 1);
        }

        return $normalizedPath;
    }

    /**
     * Convert relative path back to absolute path for current environment.
     */
    private function toAbsolutePath(string $path, string $basePath): string
    {
        $normalized = str_replace('\\', '/', $path);
        if (preg_match('#^([a-zA-Z]:|/)#', $normalized)) {
            return $path;
        }
        return rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * Map filesystem path to fully-qualified class namespace.
     */
    private function fileToClass(string $path): ?string
    {
        $real = realpath($path) ?: $path;
        $appPath = defined('APPPATH') ? realpath(APPPATH) : null;
        $pkgPath = realpath(dirname(__DIR__));

        if ($appPath && str_starts_with($real, $appPath)) {
            $relative = substr($real, strlen($appPath));
            $relative = trim(str_replace(DIRECTORY_SEPARATOR, '/', $relative), '/');
            $parts    = explode('/', $relative);

            if (!empty($parts)) {
                $className = 'App';
                foreach ($parts as $part) {
                    $className .= '\\' . basename($part, '.php');
                }

                if (class_exists($className)) {
                    return $className;
                }
            }
        }

        if ($pkgPath && str_starts_with($real, $pkgPath)) {
            $relative = substr($real, strlen($pkgPath));
            $relative = trim(str_replace(DIRECTORY_SEPARATOR, '/', $relative), '/');
            $parts    = explode('/', $relative);

            if (!empty($parts)) {
                $className = 'Helix\\Template';
                foreach ($parts as $part) {
                    $className .= '\\' . basename($part, '.php');
                }

                if (class_exists($className)) {
                    return $className;
                }
            }
        }

        return $this->extractClassFromFile($path);
    }

    /**
     * Extract fully-qualified class name from PHP file tokens.
     */
    private function extractClassFromFile(string $filePath): ?string
    {
        $contents = @file_get_contents($filePath);
        if ($contents === false) {
            return null;
        }

        $tokens = @token_get_all($contents);
        $count  = count($tokens);
        $namespace = '';
        $class     = '';

        for ($i = 0; $i < $count; $i++) {
            if (is_array($tokens[$i]) && $tokens[$i][0] === T_NAMESPACE) {
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] === '{' || $tokens[$j] === ';') {
                        break;
                    }
                    if (is_array($tokens[$j])) {
                        $namespace .= $tokens[$j][1];
                    }
                }
            }

            if (is_array($tokens[$i]) && $tokens[$i][0] === T_CLASS) {
                if ($i > 0 && is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_DOUBLE_COLON) {
                    continue;
                }
                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] === '{' || (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE)) {
                        if (!empty($class)) {
                            break;
                        }
                        continue;
                    }
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $class = $tokens[$j][1];
                        break;
                    }
                }
            }
        }

        if ($class !== '') {
            $fullClass = trim($namespace) !== '' ? trim($namespace) . '\\' . $class : $class;
            return ltrim($fullClass, '\\');
        }

        return null;
    }
}
