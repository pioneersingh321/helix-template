<?php

namespace Helix\Template\Performance;

use Helix\Template\Plugins\PluginManager;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * ManifestManager
 *
 * Manages production manifests with atomic temporary writes, versioning envelopes,
 * SHA256 integrity verification, and lazy demand-based loading.
 */
class ManifestManager
{
    public const MANIFEST_SCHEMA  = 1;
    public const MANIFEST_VERSION = 1;

    private string $manifestDir;

    /** @var array<string, array|null> In-memory cache of loaded manifests */
    private array $loadedManifests = [];

    public function __construct(
        private readonly BladeEngine $engine
    ) {
        $this->manifestDir = rtrim($engine->getConfig()->cachePath, '/\\') . DIRECTORY_SEPARATOR . 'manifests';
    }

    public function getManifestDir(): string
    {
        return $this->manifestDir;
    }

    /**
     * Compute deterministic content hash using JSON encoding.
     */
    public static function computeHash(mixed $data): string
    {
        $json = @json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $json = serialize($data);
        }
        return hash('sha256', $json);
    }

    /**
     * Atomically write a manifest file with versioning envelope and deterministic SHA256 content hash.
     */
    public function writeAtomic(string $filePath, array $data): bool
    {
        $dir = dirname($filePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $envelope = [
            'schema'       => self::MANIFEST_SCHEMA,
            'version'      => self::MANIFEST_VERSION,
            'generated_at' => time(),
            'framework'    => BladeEngine::VERSION,
            'hash'         => self::computeHash($data),
            'data'         => $data,
        ];

        $tmpPath = $filePath . '.tmp.' . bin2hex(random_bytes(4));
        $content = '<?php return ' . var_export($envelope, true) . ';';

        if (file_put_contents($tmpPath, $content, LOCK_EX) === false) {
            return false;
        }

        // Windows safe atomic replace
        if (str_starts_with(PHP_OS, 'WIN') && is_file($filePath)) {
            @unlink($filePath);
        }

        return rename($tmpPath, $filePath);
    }

    /**
     * Lazy-load a manifest file by type ('components', 'directives', 'namespaces', 'plugins', 'views').
     * Verifies envelope schema version, framework string, and SHA256 content hash integrity.
     */
    public function loadManifest(string $type): ?array
    {
        if (array_key_exists($type, $this->loadedManifests)) {
            return $this->loadedManifests[$type];
        }

        $filePath = $this->manifestDir . DIRECTORY_SEPARATOR . $type . '.php';
        if (! is_file($filePath)) {
            $this->loadedManifests[$type] = null;
            return null;
        }

        try {
            $envelope = include $filePath;
            if (! is_array($envelope)) {
                $this->loadedManifests[$type] = null;
                return null;
            }

            // Verify Schema Version & Framework Version
            $schemaVersion = $envelope['schema'] ?? $envelope['version'] ?? 0;
            if ($schemaVersion !== self::MANIFEST_SCHEMA) {
                $this->loadedManifests[$type] = null;
                return null;
            }

            if (($envelope['framework'] ?? '') !== BladeEngine::VERSION) {
                $this->loadedManifests[$type] = null;
                return null;
            }

            $data = $envelope['data'] ?? null;
            if (! is_array($data)) {
                $this->loadedManifests[$type] = null;
                return null;
            }

            // Verify SHA256 Integrity
            $expectedHash = $envelope['hash'] ?? '';
            $actualHash   = self::computeHash($data);

            if (! hash_equals($expectedHash, $actualHash)) {
                $this->loadedManifests[$type] = null;
                return null;
            }

            $this->loadedManifests[$type] = $data;
            return $data;
        } catch (\Throwable) {
            $this->loadedManifests[$type] = null;
            return null;
        }
    }

    /**
     * Generate all 5 production manifest files atomically.
     */
    public function generateAll(): array
    {
        $finder = $this->engine->getFinder();

        // 1. components.php
        $componentsFile = $this->manifestDir . DIRECTORY_SEPARATOR . 'components.php';
        $componentsData = [
            'namespaces' => \Helix\Template\Engines\Blade\Components\ComponentRegistry::getComponentNamespaces(),
            'metadata'   => \Helix\Template\Engines\Blade\Components\ComponentRegistry::getPersistedMetadata(),
        ];
        $this->writeAtomic($componentsFile, $componentsData);

        // 2. directives.php
        $directivesFile = $this->manifestDir . DIRECTORY_SEPARATOR . 'directives.php';
        $directivesData = array_keys($this->engine->getDirectives());
        $this->writeAtomic($directivesFile, $directivesData);

        // 3. namespaces.php
        $namespacesFile = $this->manifestDir . DIRECTORY_SEPARATOR . 'namespaces.php';
        $namespacesData = $finder->getNamespaces();
        $this->writeAtomic($namespacesFile, $namespacesData);

        // 4. plugins.php
        $pluginsFile = $this->manifestDir . DIRECTORY_SEPARATOR . 'plugins.php';
        $pluginsData = array_map(fn($p) => get_class($p), $this->engine->getPluginManager()->getPlugins());
        $this->writeAtomic($pluginsFile, $pluginsData);

        // 5. views.php
        $viewsFile = $this->manifestDir . DIRECTORY_SEPARATOR . 'views.php';
        $viewsData = $finder->getResolvedPaths();
        $this->writeAtomic($viewsFile, $viewsData);

        $this->loadedManifests = [];

        return [
            'components' => $componentsFile,
            'directives' => $directivesFile,
            'namespaces' => $namespacesFile,
            'plugins'    => $pluginsFile,
            'views'      => $viewsFile,
        ];
    }

    /**
     * Load production view manifest lazily.
     */
    public function loadAll(): bool
    {
        $views = $this->loadManifest('views');
        if (is_array($views)) {
            foreach ($views as $name => $path) {
                if (is_file($path)) {
                    $this->engine->getFinder()->find($name);
                }
            }
            return true;
        }
        return false;
    }

    /**
     * Generate OPcache preload script (blade_preload.php) for PHP-FPM servers.
     */
    public function generatePreloadScript(): string
    {
        $cacheDir    = rtrim($this->engine->getConfig()->cachePath, '/\\');
        $preloadFile = $cacheDir . DIRECTORY_SEPARATOR . 'blade_preload.php';

        $manifests = ['components.php', 'directives.php', 'namespaces.php', 'plugins.php', 'views.php'];
        $lines     = [];
        $lines[]   = '<?php';
        $lines[]   = '// Auto-generated OPcache Preload Script for Blade Engine';
        $lines[]   = 'if (function_exists("opcache_compile_file")) {';

        foreach ($manifests as $manifest) {
            $path = $this->manifestDir . DIRECTORY_SEPARATOR . $manifest;
            if (is_file($path)) {
                $lines[] = '    @opcache_compile_file(' . var_export($path, true) . ');';
            }
        }

        $compiledTemplates = glob($cacheDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
        foreach ($compiledTemplates as $compiled) {
            if (basename($compiled) !== 'blade_preload.php') {
                $lines[] = '    @opcache_compile_file(' . var_export($compiled, true) . ');';
            }
        }

        $lines[] = '}';
        $lines[] = '';

        $content = implode("\n", $lines);
        $tmp = $preloadFile . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) !== false) {
            if (str_starts_with(PHP_OS, 'WIN') && is_file($preloadFile)) {
                @unlink($preloadFile);
            }
            @rename($tmp, $preloadFile);
        }

        return $preloadFile;
    }
}
