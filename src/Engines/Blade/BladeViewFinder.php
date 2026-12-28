<?php

namespace Helix\Template\Engines\Blade;

use Helix\Template\Config\Blade as BladeConfig;

/**
 * BladeViewFinder
 *
 * Responsible for namespace resolution, view path resolution,
 * and checking template existence.
 */
class BladeViewFinder
{
    private mixed $config;
    private string $viewsPath;
    private array $resolvedPaths = [];
    private string $cacheFile;

    public function __construct(mixed $config, string $viewsPath)
    {
        $this->config = $config;
        $this->viewsPath = $viewsPath;
        $this->cacheFile = $config->cachePath . DIRECTORY_SEPARATOR . 'views.cache.php';

        if (is_file($this->cacheFile)) {
            $cached = include $this->cacheFile;
            if (is_array($cached)) {
                $this->resolvedPaths = $cached;
            }
        }
    }

    private function writeCache(): void
    {
        if (is_dir($this->config->cachePath)) {
            $tmp = $this->cacheFile . '.tmp.' . bin2hex(random_bytes(4));
            $content = '<?php return ' . var_export($this->resolvedPaths, true) . ';';
            if (file_put_contents($tmp, $content, LOCK_EX) !== false) {
                if (str_starts_with(PHP_OS, 'WIN') && is_file($this->cacheFile)) {
                    @unlink($this->cacheFile);
                }
                @rename($tmp, $this->cacheFile);
            }
        }
    }

    public function saveCache(): void
    {
        $this->writeCache();
    }

    public function getResolvedPaths(): array
    {
        return $this->resolvedPaths;
    }

    public function clearCache(): void
    {
        $this->resolvedPaths = [];
        if (is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
    }

    /**
     * Resolve a Blade view name to its absolute source path.
     */
    public function find(string $view): string
    {
        $view = \Helix\Template\Security\PathSecurity::sanitizeViewName($view);

        if (isset($this->resolvedPaths[$view]) && is_file($this->resolvedPaths[$view])) {
            return $this->resolvedPaths[$view];
        }

        if (str_contains($view, '::')) {
            $path = $this->resolveNamespaced($view);
            $this->resolvedPaths[$view] = $path;
            $this->writeCache();
            return $path;
        }

        $cleanView = $view;
        if (str_ends_with($cleanView, '.blade.php')) {
            $cleanView = substr($cleanView, 0, -10);
        } elseif (str_ends_with($cleanView, '.php')) {
            $cleanView = substr($cleanView, 0, -4);
        }

        $relative = str_replace(['.', '/'], DIRECTORY_SEPARATOR, $cleanView);
        $base     = $this->viewsPath . DIRECTORY_SEPARATOR;

        // 1. Blade template takes priority
        $bladePath = $base . $relative . '.blade.php';
        if (is_file($bladePath)) {
            \Helix\Template\Security\PathSecurity::ensureWithinRoots($bladePath, [$this->viewsPath]);
            $this->resolvedPaths[$view] = $bladePath;
            $this->writeCache();
            return $bladePath;
        }

        // 2. Plain PHP view fallback
        $phpPath = $base . $relative . '.php';
        if (is_file($phpPath)) {
            \Helix\Template\Security\PathSecurity::ensureWithinRoots($phpPath, [$this->viewsPath]);
            $this->resolvedPaths[$view] = $phpPath;
            $this->writeCache();
            return $phpPath;
        }

        // 3. Fallback: try to locate the file using CodeIgniter's native FileLocator
        $locator = \Config\Services::locator();
        $locatedPath = $locator->locateFile($cleanView, 'Views', 'php');
        if ($locatedPath && is_file($locatedPath)) {
            $this->resolvedPaths[$view] = $locatedPath;
            $this->writeCache();
            return $locatedPath;
        }

        throw new \RuntimeException(
            "View [{$view}] not found. Searched:\n"
            . "  {$bladePath}\n"
            . "  {$phpPath}"
        );
    }

    /**
     * Check if a view exists.
     */
    public function exists(string $view): bool
    {
        try {
            $this->find($view);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * Add a namespace path or fallback paths.
     */
    public function addNamespace(string $name, string|array $paths): self
    {
        $existing = (array) ($this->config->namespaces[$name] ?? []);
        $this->config->namespaces[$name] = array_values(
            array_unique(array_merge($existing, (array) $paths))
        );
        return $this;
    }

    /**
     * Prepend a namespace path.
     */
    public function prependNamespace(string $name, string|array $paths): self
    {
        $existing = (array) ($this->config->namespaces[$name] ?? []);
        $this->config->namespaces[$name] = array_values(
            array_unique(array_merge((array) $paths, $existing))
        );
        return $this;
    }

    /**
     * Get currently configured namespaces.
     */
    public function getNamespaces(): array
    {
        return $this->config->namespaces;
    }

    /**
     * Resolve a namespaced view name to a file path.
     */
    private function resolveNamespaced(string $view): string
    {
        [$ns, $name] = explode('::', $view, 2);

        if (! array_key_exists($ns, $this->config->namespaces)) {
            $registered = implode(', ', array_keys($this->config->namespaces));
            throw new \RuntimeException(
                "Blade namespace '{$ns}' is not registered. "
                . ($registered !== ''
                    ? "Registered namespaces: {$registered}. "
                    : 'No namespaces are registered. ')
                . "Add it to Config\\Blade::\$namespaces or call "
                . "service('blade')->addNamespace('{$ns}', '/path/to/views')."
            );
        }

        $bases = array_values(array_filter((array) $this->config->namespaces[$ns]));

        if ($bases === []) {
            throw new \RuntimeException(
                "Blade namespace '{$ns}' is registered but has no paths configured."
            );
        }

        $relative = str_replace(['.', '/'], DIRECTORY_SEPARATOR, $name);
        $searched = [];

        foreach ($bases as $base) {
            $candidate = rtrim($base, DIRECTORY_SEPARATOR)
                       . DIRECTORY_SEPARATOR . $relative . '.blade.php';

            if (is_file($candidate)) {
                \Helix\Template\Security\PathSecurity::ensureWithinRoots($candidate, [$base]);
                return $candidate;
            }

            $searched[] = $candidate;
        }

        throw new \RuntimeException(sprintf(
            "Blade view [%s] not found. Searched %d path%s:\n  %s",
            $view,
            count($searched),
            count($searched) === 1 ? '' : 's',
            implode("\n  ", $searched)
        ));
    }

    /**
     * Convert an absolute source path back to a human-readable view name.
     */
    public function pathToViewName(string $absolutePath): string
    {
        $ds      = DIRECTORY_SEPARATOR;
        $appRoot = realpath($this->viewsPath) ?: $this->viewsPath;
        $appRoot = rtrim($appRoot, $ds) . $ds;
        $absolutePath = realpath($absolutePath) ?: $absolutePath;

        if (str_starts_with($absolutePath, $appRoot)) {
            $rel = substr($absolutePath, strlen($appRoot));
            // Strip both .blade.php and plain .php extensions
            $rel = preg_replace('/\.(blade\.php|php)$/', '', $rel);
            return str_replace($ds, '.', $rel);
        }

        foreach ($this->config->namespaces as $ns => $nsPaths) {
            foreach ((array) $nsPaths as $nsPath) {
                $nsRoot = realpath($nsPath) ?: $nsPath;
                $nsRoot = rtrim($nsRoot, $ds) . $ds;
                if (str_starts_with($absolutePath, $nsRoot)) {
                    $rel = substr($absolutePath, strlen($nsRoot));
                    $rel = preg_replace('/\.(blade\.php|php)$/', '', $rel);
                    return $ns . '::' . str_replace($ds, '.', $rel);
                }
            }
        }

        return $absolutePath;
    }

    /**
     * Find all template view files in the views directory and namespaces.
     *
     * @return list<string>
     */
    public function allViews(): array
    {
        $views = [];
        $dirs  = array_merge([$this->viewsPath], ...array_values($this->config->namespaces ?? []));

        foreach ($dirs as $dir) {
            if (is_dir($dir)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
                );
                foreach ($iterator as $file) {
                    if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                        $views[] = $file->getPathname();
                    }
                }
            }
        }

        return array_values(array_unique($views));
    }
}
