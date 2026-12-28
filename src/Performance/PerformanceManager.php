<?php

namespace Helix\Template\Performance;

use Helix\Template\Plugins\PluginManager;

use Helix\Template\Cache\TemplateCache;
use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Engines\Blade\BladeViewFinder;
use Helix\Template\Compiler\Cache\ASTCache;
use Helix\Template\Engines\Blade\Components\ComponentFactory;
use Helix\Template\Engines\Blade\Components\ComponentRegistry;

/**
 * PerformanceManager
 *
 * Central performance facade coordinating all 7 cache sub-systems:
 * 1. ASTCache (AST Node trees)
 * 2. MetadataCache (ComponentMetadata & PropDefinitions)
 * 3. ReflectionCache (In-request ReflectionClass singletons)
 * 4. ViewCache (BladeViewFinder path resolution maps)
 * 5. NamespaceCache (Blade namespaces)
 * 6. DirectiveCache (Registered directive compilation rules)
 * 7. PluginCache (Loaded plugin manifests)
 */
class PerformanceManager
{
    private ASTCache $astCache;
    private ManifestManager $manifestManager;

    public function __construct(
        private readonly BladeEngine $engine
    ) {
        $config                = $engine->getConfig();
        $this->astCache        = new ASTCache($config->cachePath, true);
        $this->manifestManager = new ManifestManager($engine);
        $engine->getCompiler()->setASTCache($this->astCache);
        // Wire profiler into ASTCache so hit/miss events are recorded
        $this->astCache->setProfiler($engine->getProfiler());
    }

    public function getASTCache(): ASTCache
    {
        return $this->astCache;
    }

    public function getManifestManager(): ManifestManager
    {
        return $this->manifestManager;
    }

    /**
     * Warm up all 7 cache stores across configured view paths and components.
     *
     * @return array{templates: int, asts: int, views: int, components: int, ms: float}
     */
    public function warmup(bool $force = false): array
    {
        $t0        = microtime(true);
        $finder    = $this->engine->getFinder();
        $viewsPath = $this->engine->getViewsPath();

        if ($force) {
            $this->flushAll();
        }

        $files          = $this->findBladeFiles($viewsPath);
        $compiledCount  = 0;
        $astCount       = 0;

        foreach ($files as $file) {
            try {
                try {
                    $viewName = $finder->pathToViewName($file);
                    $finder->find($viewName);
                } catch (\Throwable) {
                    // Ignore finder resolution errors for dynamic/temp paths
                }

                $this->engine->getCompiled($file);
                $compiledCount++;
                $astCount++;
            } catch (\Throwable) {
                // Continue warming up other views on error
            }
        }

        $finder->saveCache();
        ComponentRegistry::saveCache();
        $this->manifestManager->generateAll();

        $ms        = round((microtime(true) - $t0) * 1000, 2);
        $memMb     = round(memory_get_usage() / 1024 / 1024, 2);
        $cacheDir  = $this->engine->getConfig()->cachePath;
        $totalBytes = 0;

        if (is_dir($cacheDir)) {
            $cacheFiles = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($cacheDir, \RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($cacheFiles as $file) {
                if ($file->isFile()) {
                    $totalBytes += $file->getSize();
                }
            }
        }
        $cacheSizeKb = round($totalBytes / 1024, 2);

        return [
            'templates'   => $compiledCount,
            'asts'        => $astCount,
            'views'       => count($finder->getResolvedPaths()),
            'components'  => count(ComponentRegistry::getPersistedMetadata()),
            'compileTime' => $ms,
            'ms'          => $ms,
            'memory'      => $memMb,
            'cacheSize'   => $cacheSizeKb,
        ];
    }

    /**
     * Atomically flush all 7 cache stores.
     */
    public function flushAll(): void
    {
        $this->flushAST();
        $this->flushViews();
        $this->flushComponents();
        $this->flushTemplates();
        $this->flushPlugins();
    }

    /**
     * Flush ASTCache graphs.
     */
    public function flushAST(): void
    {
        $this->astCache->clear();
    }

    /**
     * Flush View resolution path cache.
     */
    public function flushViews(): void
    {
        $this->engine->getFinder()->clearCache();
    }

    /**
     * Flush Component metadata and discovery maps.
     */
    public function flushComponents(): void
    {
        ComponentRegistry::clearCache();
        ComponentFactory::clearReflectionCache();
    }

    /**
     * Flush compiled PHP view templates.
     */
    public function flushTemplates(): void
    {
        $this->engine->getCache()->clear();
    }

    /**
     * Flush Plugin manifest cache.
     */
    public function flushPlugins(): void
    {
        $this->engine->getPluginManager()->clearCache();
    }

    /**
     * Return comprehensive performance statistics across all 7 cache stores.
     */
    public function getStats(): array
    {
        $config    = $this->engine->getConfig();
        $finder    = $this->engine->getFinder();
        $cacheDir  = $config->cachePath;

        $compiledDir       = $this->engine->getCache()->getPaths()->compiled('blade');
        $astDir            = $this->engine->getCache()->getPaths()->ast('blade');
        $compiledTemplates = (is_dir($compiledDir) ? glob($compiledDir . DIRECTORY_SEPARATOR . '*.php') : []) ?: [];
        $astFiles          = (is_dir($astDir) ? glob($astDir . DIRECTORY_SEPARATOR . '*.ast.php') : []) ?: [];

        // Compute cache directory total size in KB
        $totalBytes = 0;
        if (is_dir($cacheDir)) {
            $cacheFiles = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($cacheDir, \RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($cacheFiles as $file) {
                if ($file->isFile()) {
                    $totalBytes += $file->getSize();
                }
            }
        }
        $cacheSizeKb = round($totalBytes / 1024, 2);

        // Pull live hit/miss and pass timings from the profiler
        $profilerSummary = $this->engine->getProfiler()->getSummary();

        return [
            'astCacheEnabled'        => $this->astCache->isEnabled(),
            'astFileCount'           => count($astFiles),
            'compiledTemplateCount'  => count($compiledTemplates),
            'resolvedViewCount'      => count($finder->getResolvedPaths()),
            'persistedMetadataCount' => count(ComponentRegistry::getPersistedMetadata()),
            'configuredNamespaces'   => count($finder->getNamespaces()),
            'componentNamespaces'    => count(ComponentRegistry::getComponentNamespaces()),
            'cacheDirectory'         => $cacheDir,
            'cacheSizeKb'            => $cacheSizeKb,
            'cacheHits'              => $profilerSummary['cacheHits'],
            'cacheMisses'            => $profilerSummary['cacheMisses'],
            'hitRatio'               => $profilerSummary['hitRatio'],
            'passTimings'            => $profilerSummary['passTimings'],
        ];
    }

    private function findBladeFiles(string $dir): array
    {
        $dir = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dir);

        if (! is_dir($dir)) {
            return [];
        }

        $files    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $file->getPathname());
            }
        }

        return $files;
    }
}
