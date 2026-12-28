<?php

namespace Helix\Template\Engines\Blade\Components;

class ComponentRegistry
{
    /** @var array<string, string> Cache of resolved tag-to-cell class mappings */
    protected static array $resolvedClasses = [];

    /** @var array<string, string> Cache of resolved tag-to-view template mappings */
    protected static array $resolvedViews = [];

    /** @var array<string, list<string>> Cache of subfolders under app/Cells */
    protected static ?array $cellSubfolders = null;

    /** @var array<string, bool> Cache of view existence checks */
    protected static array $viewExists = [];

    /**
     * Component namespace map: tag-prefix => PHP namespace.
     * Empty-string key means the default (no prefix).
     * @var array<string, string>
     */
    protected static array $componentNamespaces = [];

    /** @var array<string, array> Persisted metadata array (plain-array serializable) */
    protected static array $persistedMetadata = [];

    protected static ?string $customViewsPath = null;
    protected static ?string $cacheFile = null;
    protected static bool $cacheModified = false;

    public static function getComponentNamespaces(): array
    {
        return self::$componentNamespaces;
    }

    /**
     * Set the namespace map used for class-based component discovery.
     * Merges with (does not replace) the existing map.
     *
     * @param array<string, string> $map  e.g. ['' => 'App\View\Components', 'ui' => 'Modules\UI\Components']
     */
    public static function setComponentNamespaces(array $map): void
    {
        foreach ($map as $prefix => $namespace) {
            self::$componentNamespaces[$prefix] = rtrim($namespace, '\\');
        }
        // Any already-resolved classes might now be stale
        self::$resolvedClasses = [];
        self::$cacheModified   = true;
    }

    /**
     * Explicitly map a component tag name to a PHP class FQN.
     */
    public static function registerComponent(string $name, string $className): void
    {
        self::$resolvedClasses[$name] = $className;
        self::$cacheModified = true;
    }

    /**
     * Explicitly map a component tag name to a view path.
     */
    public static function registerAnonymousComponent(string $name, string $viewPath): void
    {
        self::$resolvedViews[$name] = $viewPath;
        self::$cacheModified = true;
    }

    /**
     * Return a serializable snapshot of the persisted metadata store.
     * @return array<string, array>
     */
    public static function getPersistedMetadata(): array
    {
        return self::$persistedMetadata;
    }

    /**
     * Merge (or overwrite) one entry in the persisted metadata store.
     */
    public static function setPersistedMetadata(string $key, array $data): void
    {
        self::$persistedMetadata[$key] = $data;
        self::$cacheModified = true;
    }

    public static function setViewsPath(?string $path): void
    {
        self::$customViewsPath = $path;
        self::$resolvedViews = []; // Clear resolved views cache when path changes
        self::$viewExists = [];    // Clear view existence cache when path changes
        self::$cacheModified = true;
    }

    public static function initCache(string $cachePath): void
    {
        self::$cacheFile = $cachePath . DIRECTORY_SEPARATOR . 'components.cache.php';
        if (is_file(self::$cacheFile)) {
            try {
                $cached = include self::$cacheFile;
                if (is_array($cached)) {
                    self::$resolvedClasses   = $cached['resolvedClasses']  ?? [];
                    self::$resolvedViews     = $cached['resolvedViews']    ?? [];
                    self::$viewExists        = $cached['viewExists']       ?? [];
                    self::$cellSubfolders    = $cached['cellSubfolders']   ?? null;
                    self::$persistedMetadata = $cached['metadata']         ?? [];
                }
            } catch (\Throwable) {
                // Ignore corrupt cache reads
            }
        }
        self::$cacheModified = false;
    }

    public static function saveCache(): void
    {
        if (self::$cacheModified && self::$cacheFile !== null && is_dir(dirname(self::$cacheFile))) {
            $dir = dirname(self::$cacheFile);
            $cacheData = [
                'resolvedClasses' => self::$resolvedClasses,
                'resolvedViews'   => self::$resolvedViews,
                'viewExists'      => self::$viewExists,
                'cellSubfolders'  => self::$cellSubfolders,
                'metadata'        => self::$persistedMetadata,
            ];
            self::writeAtomicFile(self::$cacheFile, '<?php return ' . var_export($cacheData, true) . ';');

            $mapFile = $dir . DIRECTORY_SEPARATOR . 'components.map.php';
            $mapData = [];
            foreach (self::$resolvedClasses as $name => $cls) {
                $mapData[$name] = ['type' => 'class', 'target' => $cls];
            }
            foreach (self::$resolvedViews as $name => $v) {
                $mapData[$name] = ['type' => 'view', 'target' => $v];
            }
            self::writeAtomicFile($mapFile, '<?php return ' . var_export($mapData, true) . ';');

            self::$cacheModified = false;
        }
    }

    private static function writeAtomicFile(string $filePath, string $content): void
    {
        $tmp = $filePath . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) !== false) {
            if (str_starts_with(PHP_OS, 'WIN') && is_file($filePath)) {
                @unlink($filePath);
            }
            @rename($tmp, $filePath);
        }
    }

    public static function clearCache(): void
    {
        if (self::$cacheFile !== null) {
            if (is_file(self::$cacheFile)) {
                @unlink(self::$cacheFile);
            }
            $mapFile = dirname(self::$cacheFile) . DIRECTORY_SEPARATOR . 'components.map.php';
            if (is_file($mapFile)) {
                @unlink($mapFile);
            }
        }
        self::$resolvedClasses   = [];
        self::$resolvedViews     = [];
        self::$viewExists        = [];
        self::$cellSubfolders    = null;
        self::$persistedMetadata = [];
        self::$cacheModified     = true;
    }

    /**
     * Resolves the cell class name for a given component short name.
     *
     * Resolution order:
     *   1. App\Cells\{PascalCase}Cell (direct)
     *   2. App\Cells\{Subfolder}\{PascalCase}Cell
     *   3. Namespace-mapped classes ($componentNamespaces)
     *      e.g. '' => 'App\View\Components' → App\View\Components\Alert
     *      e.g. 'forms' => 'App\View\Components\Forms' → x-forms.input → Forms\Input
     */
    public function resolveCellClass(string $shortName): ?string
    {
        if (isset(self::$resolvedClasses[$shortName])) {
            return self::$resolvedClasses[$shortName] ?: null;
        }

        $baseName = str_replace(' ', '', ucwords(str_replace('-', ' ', $shortName))) . 'Cell';

        // 1. Direct App\Cells\BaseName check
        $className = 'App\\Cells\\' . $baseName;
        if (class_exists($className)) {
            self::$resolvedClasses[$shortName] = $className;
            self::$cacheModified = true;
            return $className;
        }

        // 2. Scan subfolders under app/Cells/
        if (self::$cellSubfolders === null) {
            self::$cellSubfolders = [];
            $cellsPath = defined('APPPATH') ? APPPATH . 'Cells' : '';
            if ($cellsPath !== '' && is_dir($cellsPath)) {
                $dirs = glob($cellsPath . '/*', GLOB_ONLYDIR);
                if ($dirs) {
                    foreach ($dirs as $dir) {
                        self::$cellSubfolders[] = basename($dir);
                    }
                }
            }
            self::$cacheModified = true;
        }

        foreach (self::$cellSubfolders as $subfolderName) {
            $testClass = 'App\\Cells\\' . $subfolderName . '\\' . $baseName;
            if (class_exists($testClass)) {
                self::$resolvedClasses[$shortName] = $testClass;
                self::$cacheModified = true;
                return $testClass;
            }
        }

        // 3. Namespace-mapped classes (App\View\Components or custom)
        $resolved = $this->resolveViewComponentClass($shortName);
        if ($resolved !== null) {
            self::$resolvedClasses[$shortName] = $resolved;
            self::$cacheModified = true;
            return $resolved;
        }

        self::$resolvedClasses[$shortName] = '';
        self::$cacheModified = true;
        return null;
    }

    /**
     * Check configured $componentNamespaces for a class matching the tag name.
     *
     * Tag format: "alert" or "forms.input" (prefix.component-name)
     * Prefix "" maps to '' key in $componentNamespaces.
     */
    public function resolveViewComponentClass(string $shortName): ?string
    {
        if (empty(self::$componentNamespaces)) {
            return null;
        }

        // Detect optional prefix (e.g. "forms.input" → prefix="forms", tail="input")
        if (str_contains($shortName, '.')) {
            [$prefix, $tail] = explode('.', $shortName, 2);
        } else {
            $prefix = '';
            $tail   = $shortName;
        }

        $pascalTail = str_replace(' ', '', ucwords(str_replace('-', ' ', $tail)));

        // Check each namespace map entry
        foreach (self::$componentNamespaces as $mapPrefix => $namespace) {
            if ($mapPrefix !== $prefix) {
                continue;
            }

            $fqn = $namespace . '\\' . $pascalTail;
            if (class_exists($fqn)) {
                return $fqn;
            }

            // Also try without "Cell" suffix (View\Components convention)
            // Already done above — no suffix needed.
        }

        return null;
    }

    /**
     * Resolves the anonymous view path for a given component short name.
     */
    public function resolveAnonymousView(string $shortName): ?string
    {
        if (isset(self::$resolvedViews[$shortName])) {
            return self::$resolvedViews[$shortName] ?: null;
        }

        // Search paths for anonymous view component fallbacks:
        // 1. components/{$shortName}
        // 2. cells/components/{$shortName}
        $searchViews = [
            'components/' . $shortName,
            'cells/components/' . $shortName,
        ];

        // Check view existence using CI4 locator or view check
        foreach ($searchViews as $viewName) {
            if ($this->viewExists($viewName)) {
                self::$resolvedViews[$shortName] = $viewName;
                self::$cacheModified = true;
                return $viewName;
            }
        }

        self::$resolvedViews[$shortName] = '';
        self::$cacheModified = true;
        return null;
    }

    /**
     * Check if a given view template file exists.
     */
    protected function viewExists(string $viewName): bool
    {
        if (isset(self::$viewExists[$viewName])) {
            return self::$viewExists[$viewName];
        }

        $viewsPath = self::$customViewsPath ?? (defined('APPPATH') ? rtrim(APPPATH . 'Views', DIRECTORY_SEPARATOR) : '');
        if ($viewsPath === '') {
            return false;
        }

        $searchPaths = [
            $viewsPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $viewName) . '.blade.php',
            $viewsPath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $viewName) . '.php',
        ];

        foreach ($searchPaths as $path) {
            if (is_file($path)) {
                self::$viewExists[$viewName] = true;
                self::$cacheModified = true;
                return true;
            }
        }

        self::$viewExists[$viewName] = false;
        self::$cacheModified = true;
        return false;
    }

    public static function preload(string $viewsPath): void
    {
        $cellsPath = defined('APPPATH') ? APPPATH . 'Cells' : '';
        if ($cellsPath !== '' && is_dir($cellsPath)) {
            $directoryIterator = new \RecursiveDirectoryIterator($cellsPath);
            $iterator          = new \RecursiveIteratorIterator($directoryIterator);
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $filePath = $file->getPathname();
                    $relative = substr($filePath, strlen($cellsPath) + 1);
                    $baseName = basename($relative, '.php');
                    if (str_ends_with($baseName, 'Cell')) {
                        $className = 'App\\Cells\\' . str_replace(['/', '\\', '.php'], ['\\', '\\', ''], $relative);
                        if (class_exists($className)) {
                            $short = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', substr($baseName, 0, -4)));
                            $subDir = dirname($relative);
                            if ($subDir !== '.' && $subDir !== '') {
                                $prefix = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', str_replace(['/', '\\'], '-', $subDir)));
                                $short = $prefix . '-' . $short;
                            }
                            self::$resolvedClasses[$short] = $className;
                        }
                    }
                }
            }
        }

        $searchDirs = [
            $viewsPath . DIRECTORY_SEPARATOR . 'components',
            $viewsPath . DIRECTORY_SEPARATOR . 'cells' . DIRECTORY_SEPARATOR . 'components',
        ];
        foreach ($searchDirs as $dir) {
            if (is_dir($dir)) {
                $directoryIterator = new \RecursiveDirectoryIterator($dir);
                $iterator          = new \RecursiveIteratorIterator($directoryIterator);
                foreach ($iterator as $file) {
                    if ($file->isFile() && in_array($file->getExtension(), ['php', 'html'], true)) {
                        $filePath = $file->getPathname();
                        $viewName = str_replace(DIRECTORY_SEPARATOR, '/', substr($filePath, strlen($viewsPath) + 1));
                        $viewName = preg_replace('/\.(blade\.php|php)$/', '', $viewName);
                        $short = basename($viewName);
                        self::$resolvedViews[$short] = $viewName;
                        self::$viewExists[$viewName] = true;
                    }
                }
            }
        }
        self::$cacheModified = true;
    }
}
