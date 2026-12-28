<?php

namespace Helix\Template\Cache;

use Helix\Template\Engines\Blade\BladeViewFinder;
use Helix\Template\Support\DependencyGraph;

/**
 * TemplateCache
 *
 * Manages compiled views cache, dependencies manifests, centralized manifest maps,
 * staleness checking (including transitive dependency checks), and cache invalidation.
 */
class TemplateCache
{
    private mixed $config;
    private BladeViewFinder $finder;
    private TemplateCachePaths $paths;
    private array $manifest = [];
    private string $manifestPath;
    private DependencyGraph $dependencyGraph;
    private string $engine = 'blade';
    private ?\Helix\Template\Engines\Blade\Components\ComponentResolver $resolver = null;
    /** @var callable|null */
    private $resolverProvider = null;

    public function __construct(
        mixed $config,
        BladeViewFinder $finder,
        \Helix\Template\Engines\Blade\Components\ComponentResolver|callable|null $resolver = null
    ) {
        $this->config          = $config;
        $this->finder          = $finder;
        if (is_callable($resolver)) {
            $this->resolverProvider = $resolver;
        } elseif ($resolver instanceof \Helix\Template\Engines\Blade\Components\ComponentResolver) {
            $this->resolver = $resolver;
        }
        $this->paths           = new TemplateCachePaths($this->config->cachePath ?? '');
        $this->paths->ensureDirectoryStructure($this->engine);

        $this->manifestPath    = $this->paths->manifests($this->engine) . DIRECTORY_SEPARATOR . 'manifest.php';
        $this->dependencyGraph = new DependencyGraph($this->paths->manifests($this->engine));

        if (is_file($this->manifestPath)) {
            $this->manifest = include $this->manifestPath;
            if (! is_array($this->manifest)) {
                $this->manifest = [];
            }
        }
    }

    public function setComponentResolver(\Helix\Template\Engines\Blade\Components\ComponentResolver|callable|null $resolver): self
    {
        if (is_callable($resolver)) {
            $this->resolverProvider = $resolver;
            $this->resolver = null;
        } else {
            $this->resolver = $resolver;
            $this->resolverProvider = null;
        }
        return $this;
    }

    public function getComponentResolver(): ?\Helix\Template\Engines\Blade\Components\ComponentResolver
    {
        if (is_callable($this->resolverProvider)) {
            return ($this->resolverProvider)();
        }
        return $this->resolver;
    }

    public function getPaths(): TemplateCachePaths
    {
        return $this->paths;
    }

    public function getDependencyGraph(): DependencyGraph
    {
        return $this->dependencyGraph;
    }

    /**
     * Resolve cached path for a source view, compiling it if stale.
     */
    public function getCompiledPath(string $sourcePath, callable $compilerCallback): string
    {
        if (! str_ends_with($sourcePath, '.blade.php')) {
            return $sourcePath;
        }

        $hash       = sha1(realpath($sourcePath) ?: $sourcePath);
        $compiledDir = $this->paths->compiled($this->engine);
        $cachedPath  = $compiledDir . DIRECTORY_SEPARATOR . $hash . '.php';

        if ($this->isStale($sourcePath, $cachedPath)) {
            $rawSource = file_get_contents($sourcePath);

            // Extract dependencies from raw source
            $deps = $this->extractDependencies($rawSource);

            // Track dependencies in DependencyGraph
            $this->dependencyGraph->setDependencies($sourcePath, $deps);

            // Execute the compile callback
            $compiled = $compilerCallback($rawSource, $sourcePath);

            // Write compiled file to cache directory with SHA256 tamper header
            if (! is_dir($compiledDir)) {
                mkdir($compiledDir, 0755, true);
            }
            $hashHeader = "<?php /* BLADE_HASH: " . hash('sha256', $compiled) . " */ ?>\n";
            file_put_contents($cachedPath, $hashHeader . $compiled, LOCK_EX);

            // Write dependencies sidecar
            $depsPath = $this->depsPath($cachedPath);
            if (! empty($deps)) {
                file_put_contents($depsPath, json_encode($deps, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
            } elseif (is_file($depsPath)) {
                @unlink($depsPath);
            }

            // Update manifest mapping
            $viewName = $this->finder->pathToViewName($sourcePath);
            $this->manifest[$viewName] = $hash . '.php';
            $this->writeManifest();
        }

        return $cachedPath;
    }

    /**
     * Check if a cached view is stale.
     */
    public function isStale(string $sourcePath, string $cachedPath): bool
    {
        if ($this->config->forceRecompile) {
            return true;
        }

        if (! is_file($cachedPath)) {
            return true;
        }

        $sourceMtime = filemtime($sourcePath);
        $cacheMtime  = filemtime($cachedPath);

        if ($sourceMtime > $cacheMtime) {
            return true;
        }

        return $this->dependenciesChanged($cachedPath);
    }

    /**
     * Direct dependency lookup.
     */
    public function getDependencies(string $sourcePath): array
    {
        return $this->dependencyGraph->getDependencies($sourcePath);
    }

    /**
     * Return all transitive dependencies (walk recursively).
     */
    public function getTransitiveDependencies(string $sourcePath, array &$visited = []): array
    {
        if (in_array($sourcePath, $visited, true)) {
            return [];
        }

        $visited[] = $sourcePath;
        $direct    = $this->getDependencies($sourcePath);
        $all       = $direct;

        foreach ($direct as $depPath) {
            if (is_file($depPath)) {
                $all = array_merge($all, $this->getTransitiveDependencies($depPath, $visited));
            }
        }

        return array_values(array_unique($all));
    }

    /**
     * Pre-compile all template views into the cache directory.
     */
    public function warmUp(callable $compilerCallback): int
    {
        $views = $this->finder->allViews();
        $count = 0;

        foreach ($views as $viewPath) {
            $this->getCompiledPath($viewPath, $compilerCallback);
            $count++;
        }

        return $count;
    }

    /**
     * Purge compiled views cache selectively or completely.
     *
     * @param string|null $type 'compiled', 'ast', 'manifests', 'diagnostics', 'benchmark', or null (all)
     * @return int Total number of files deleted.
     */
    public function clear(?string $type = null): int
    {
        $this->finder->clearCache();
        $count = 0;

        $targetDirs = match (strtolower((string) $type)) {
            'compiled'    => [$this->paths->compiled($this->engine)],
            'ast'         => [$this->paths->ast($this->engine)],
            'manifests'   => [$this->paths->manifests($this->engine)],
            'diagnostics' => [$this->paths->diagnostics()],
            'benchmark'   => [$this->paths->benchmark()],
            default       => [
                $this->paths->compiled($this->engine),
                $this->paths->ast($this->engine),
                $this->paths->manifests($this->engine),
                $this->paths->diagnostics(),
                $this->paths->benchmark(),
                $this->paths->preload(),
                $this->paths->locks(),
            ],
        };

        foreach ($targetDirs as $dir) {
            if (is_dir($dir)) {
                $count += $this->deleteFilesInDirectory($dir);
            }
        }

        $this->dependencyGraph->clear();
        $this->manifest = [];

        return $count;
    }

    /**
     * Delete files in directory recursively.
     */
    private function deleteFilesInDirectory(string $dir): int
    {
        $count = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $fileinfo) {
            if ($fileinfo->isFile()) {
                if (@unlink($fileinfo->getRealPath())) {
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Return detailed statistics across all cache subfolders.
     */
    public function getStats(): array
    {
        $compiled    = $this->scanDirStats($this->paths->compiled($this->engine));
        $ast         = $this->scanDirStats($this->paths->ast($this->engine));
        $manifests   = $this->scanDirStats($this->paths->manifests($this->engine));
        $diagnostics = $this->scanDirStats($this->paths->diagnostics());
        $benchmark   = $this->scanDirStats($this->paths->benchmark());

        $totalBytes = $compiled['size'] + $ast['size'] + $manifests['size'] + $diagnostics['size'] + $benchmark['size'];

        return [
            'compiled_count'       => $compiled['count'],
            'compiled_size'        => $compiled['size'],
            'ast_count'            => $ast['count'],
            'ast_size'             => $ast['size'],
            'manifest_count'       => $manifests['count'],
            'manifest_size'        => $manifests['size'],
            'diagnostics_count'    => $diagnostics['count'],
            'diagnostics_size'     => $diagnostics['size'],
            'benchmark_count'      => $benchmark['count'],
            'benchmark_size'       => $benchmark['size'],
            'total_size_bytes'     => $totalBytes,
            'total_size_formatted' => $this->formatBytes($totalBytes),
        ];
    }

    private function scanDirStats(string $dir): array
    {
        if (! is_dir($dir)) {
            return ['count' => 0, 'size' => 0];
        }

        $count = 0;
        $size  = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $count++;
                $size += $file->getSize();
            }
        }

        return ['count' => $count, 'size' => $size];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        }

        return $bytes . ' B';
    }

    /**
     * Return the cached manifest mapping.
     */
    public function getManifest(): array
    {
        return $this->manifest;
    }

    /**
     * Check whether dependencies are changed recursively.
     */
    private function dependenciesChanged(string $cachedPath, array &$visited = []): bool
    {
        if (in_array($cachedPath, $visited, true)) {
            return false;
        }

        $visited[] = $cachedPath;
        $depsPath  = $this->depsPath($cachedPath);

        if (! is_file($depsPath)) {
            return false;
        }

        $cacheTime = filemtime($cachedPath);
        $deps      = json_decode(file_get_contents($depsPath), true) ?? [];

        foreach ($deps as $depPath) {
            if (! is_file($depPath)) {
                continue;
            }
            if (filemtime($depPath) > $cacheTime) {
                return true;
            }
            // Check recursive transitive dependencies
            $depHash       = sha1(realpath($depPath) ?: $depPath);
            $depCachedPath = $this->paths->compiled($this->engine) . DIRECTORY_SEPARATOR . $depHash . '.php';
            if (is_file($depCachedPath) && $this->dependenciesChanged($depCachedPath, $visited)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract direct view dependencies from raw content.
     */
    private function extractDependencies(string $source): array
    {
        $views = [];

        preg_match_all('/@extends\s*\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $source, $m);
        array_push($views, ...$m[1]);

        preg_match_all('/@include(?:If)?\s*\(\s*[\'"]([^\'"]+)[\'"]/', $source, $m);
        array_push($views, ...$m[1]);

        preg_match_all('/@include(?:When|Unless)\s*\([^,]+,\s*[\'"]([^\'"]+)[\'"]/', $source, $m);
        array_push($views, ...$m[1]);

        // @each('view', $items, 'item', 'empty-view')
        preg_match_all('/@each\s*\(\s*[\'"]([^\'"]+)[\'"]/', $source, $m);
        array_push($views, ...$m[1]);

        preg_match_all('/@each\s*\(\s*[\'"][^\'"]+[\'"]\s*,[^,]+,\s*[\'"][^\'"]+[\'"]\s*,\s*[\'"](?!raw\|)([^\'"]+)[\'"]/', $source, $m);
        array_push($views, ...$m[1]);

        // Extract components x-
        preg_match_all('/\<x-([a-zA-Z0-9\-\:]+)/', $source, $m);
        $resolver = $this->getComponentResolver() ?? new \Helix\Template\Engines\Blade\Components\ComponentResolver(
            new \Helix\Template\Engines\Blade\Components\ComponentRegistry()
        );
        foreach (array_unique($m[1]) as $rawName) {
            if ($rawName === 'slot' || str_starts_with($rawName, 'slot:')) {
                continue;
            }
            try {
                $resolved = $resolver->resolve($rawName);
                if ($resolved->isView()) {
                    $views[] = $resolved->getTarget();
                }
            } catch (\Throwable) {
                // Ignore dynamic/unresolved components
            }
        }

        $paths = [];
        foreach (array_unique($views) as $view) {
            try {
                $paths[] = $this->finder->find($view);
            } catch (\RuntimeException) {
                // Ignore dynamic/unresolvable views at compile-time
            }
        }

        return array_values(array_unique($paths));
    }

    private function depsPath(string $cachedPath): string
    {
        return substr($cachedPath, 0, -4) . '.deps';
    }

    private function writeManifest(): void
    {
        $content = "<?php\n\nreturn " . var_export($this->manifest, true) . ";\n";
        file_put_contents($this->manifestPath, $content, LOCK_EX);
    }
}
