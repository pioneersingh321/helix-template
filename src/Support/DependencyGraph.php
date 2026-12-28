<?php

namespace Helix\Template\Support;

use Helix\Template\Engines\Blade\BladeCompiler;

/**
 * DependencyGraph
 *
 * Tracks bidirectional template dependencies:
 * - A depends on B, C (layouts, includes, components)
 * - B and C have dependents A
 */
class DependencyGraph
{
    private array $dependencies = [];
    private array $dependents = [];
    private array $hashes = [];
    private string $cacheFile;

    public function __construct(string $cachePath)
    {
        $this->cacheFile = $cachePath . DIRECTORY_SEPARATOR . 'deps_graph.cache.php';
        $this->load();
    }

    public function updateHash(string $path): string
    {
        $path = realpath($path) ?: $path;
        $hash = is_file($path) ? hash_file('sha256', $path) : '';
        $this->hashes[$path] = $hash;
        return $hash;
    }

    public function hasHashChanged(string $path): bool
    {
        $path = realpath($path) ?: $path;
        $old  = $this->hashes[$path] ?? '';
        $new  = is_file($path) ? hash_file('sha256', $path) : '';
        return $old !== $new;
    }

    /**
     * Set dependencies for a given template path.
     *
     * @param string $path The template path (e.g. index.blade.php)
     * @param array<string> $deps The absolute paths of layouts, includes, and components it depends on.
     */
    public function setDependencies(string $path, array $deps): void
    {
        $path = realpath($path) ?: $path;
        $deps = array_map(fn($d) => realpath($d) ?: $d, $deps);

        $oldDeps = $this->dependencies[$path] ?? [];

        // Temporarily apply the new dependencies to check for cycles
        $this->dependencies[$path] = array_values(array_unique($deps));

        // Check for cycles starting from this node
        $visited = [];
        $stack = [];
        if ($this->hasCycle($path, $visited, $stack)) {
            // Revert changes
            $this->dependencies[$path] = $oldDeps;
            
            $cycleNodes = array_keys(array_filter($stack));
            $cycleNodes[] = $path;
            $pathNames = array_map(fn($n) => basename($n), $cycleNodes);

            throw new \Helix\Template\Exceptions\BladeCompilerException(
                "Circular include path detected: " . implode(' -> ', $pathNames)
            );
        }

        // Update dependents
        foreach ($oldDeps as $oldDep) {
            if (isset($this->dependents[$oldDep])) {
                $this->dependents[$oldDep] = array_values(array_diff($this->dependents[$oldDep], [$path]));
                if (empty($this->dependents[$oldDep])) {
                    unset($this->dependents[$oldDep]);
                }
            }
        }

        if (empty($deps)) {
            unset($this->dependencies[$path]);
        } else {
            foreach ($this->dependencies[$path] as $dep) {
                $this->dependents[$dep][] = $path;
                $this->dependents[$dep] = array_values(array_unique($this->dependents[$dep]));
            }
        }

        $this->save();
    }

    /**
     * Detect if the dependency graph contains any cycles.
     */
    public function hasCycle(string $node, array &$visited = [], array &$stack = []): bool
    {
        $node = realpath($node) ?: $node;

        if (isset($stack[$node])) {
            return true;
        }

        if (isset($visited[$node])) {
            return false;
        }

        $visited[$node] = true;
        $stack[$node] = true;

        foreach ($this->getDependencies($node) as $dep) {
            if ($this->hasCycle($dep, $visited, $stack)) {
                return true;
            }
        }

        unset($stack[$node]);
        return false;
    }

    /**
     * Get all direct dependencies of a path.
     */
    public function getDependencies(string $path): array
    {
        $path = realpath($path) ?: $path;
        return $this->dependencies[$path] ?? [];
    }

    /**
     * Get all direct dependents of a path.
     */
    public function getDependents(string $path): array
    {
        $path = realpath($path) ?: $path;
        return $this->dependents[$path] ?? [];
    }

    /**
     * Get all transitively affected dependents of a changed path.
     *
     * @param string $path The changed template path
     * @param array $visited internal recursion tracker
     * @return array<string> List of all parent files that must be recompiled
     */
    public function getAffectedTransitively(string $path, array &$visited = []): array
    {
        $path = realpath($path) ?: $path;
        if (in_array($path, $visited, true)) {
            return [];
        }

        $visited[] = $path;
        $direct = $this->getDependents($path);
        $all = $direct;

        foreach ($direct as $dep) {
            $all = array_merge($all, $this->getAffectedTransitively($dep, $visited));
        }

        return array_values(array_unique($all));
    }

    /**
     * Clear the graph.
     */
    public function clear(): void
    {
        $this->dependencies = [];
        $this->dependents = [];
        if (is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }
    }

    private function load(): void
    {
        if (is_file($this->cacheFile)) {
            $data = include $this->cacheFile;
            if (is_array($data)) {
                $this->dependencies = $data['dependencies'] ?? [];
                $this->dependents = $data['dependents'] ?? [];
            }
        }
    }

    private function save(): void
    {
        $dir = dirname($this->cacheFile);
        if (is_dir($dir)) {
            $data = [
                'dependencies' => $this->dependencies,
                'dependents' => $this->dependents,
            ];
            $tmp = $this->cacheFile . '.tmp.' . bin2hex(random_bytes(4));
            $content = '<?php return ' . var_export($data, true) . ';';
            if (file_put_contents($tmp, $content, LOCK_EX) !== false) {
                if (str_starts_with(PHP_OS, 'WIN') && is_file($this->cacheFile)) {
                    @unlink($this->cacheFile);
                }
                @rename($tmp, $this->cacheFile);
            }
        }
    }
}
