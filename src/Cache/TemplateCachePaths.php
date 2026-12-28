<?php

namespace Helix\Template\Cache;

/**
 * TemplateCachePaths
 *
 * Centralized path manager for Helix Template cache directories.
 * Ensures engine isolation, subfolder provisioning, and clean directory resolution.
 */
class TemplateCachePaths
{
    private string $rootPath;

    public function __construct(string $rootPath = '')
    {
        if ($rootPath === '') {
            $rootPath = WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'helix';
        }

        $this->rootPath = rtrim($rootPath, '\\/');
    }

    public function root(): string
    {
        return $this->rootPath;
    }

    public function enginePath(string $engine = 'blade'): string
    {
        return $this->rootPath . DIRECTORY_SEPARATOR . strtolower($engine);
    }

    public function compiled(string $engine = 'blade'): string
    {
        return $this->enginePath($engine) . DIRECTORY_SEPARATOR . 'compiled';
    }

    public function ast(string $engine = 'blade'): string
    {
        return $this->enginePath($engine) . DIRECTORY_SEPARATOR . 'ast';
    }

    public function manifests(string $engine = 'blade'): string
    {
        return $this->enginePath($engine) . DIRECTORY_SEPARATOR . 'manifests';
    }

    public function benchmark(): string
    {
        return $this->rootPath . DIRECTORY_SEPARATOR . 'benchmark';
    }

    public function diagnostics(): string
    {
        return $this->rootPath . DIRECTORY_SEPARATOR . 'diagnostics';
    }

    public function preload(): string
    {
        return $this->rootPath . DIRECTORY_SEPARATOR . 'preload';
    }

    public function locks(): string
    {
        return $this->rootPath . DIRECTORY_SEPARATOR . 'locks';
    }

    /**
     * Ensure all necessary engine and system subdirectories exist.
     */
    public function ensureDirectoryStructure(string $engine = 'blade'): void
    {
        $directories = [
            $this->compiled($engine),
            $this->ast($engine),
            $this->manifests($engine),
            $this->benchmark(),
            $this->diagnostics(),
            $this->preload(),
            $this->locks(),
        ];

        foreach ($directories as $dir) {
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }
    }
}
