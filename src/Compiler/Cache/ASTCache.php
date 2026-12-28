<?php

namespace Helix\Template\Compiler\Cache;

use Helix\Template\Compiler\AST\RootNode;
use Helix\Template\Diagnostics\BladeProfiler;

/**
 * ASTCache
 *
 * Manages serialization and persistence of parsed AST Node graphs to bypass
 * Lexer and Parser compilation steps when source templates are unchanged.
 */
class ASTCache
{
    private string $cacheDir;
    private bool $enabled;
    private ?BladeProfiler $profiler = null;

    public function __construct(string $cacheDir, bool $enabled = true)
    {
        $paths          = new \Helix\Template\Cache\TemplateCachePaths($cacheDir);
        $this->cacheDir = $paths->ast('blade');
        $this->enabled  = $enabled;
    }

    /**
     * Inject a profiler to track AST cache hit/miss events.
     */
    public function setProfiler(?BladeProfiler $profiler): self
    {
        $this->profiler = $profiler;
        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getCachePath(string $sourcePath): string
    {
        $hash = md5($sourcePath);
        return $this->cacheDir . DIRECTORY_SEPARATOR . $hash . '.ast.php';
    }

    /** @var array<class-string> Allowed AST node classes for safe deserialization */
    private static array $allowedClasses = [
        \Helix\Template\Compiler\AST\ASTNode::class,
        \Helix\Template\Compiler\AST\CommentNode::class,
        \Helix\Template\Compiler\AST\ComponentNode::class,
        \Helix\Template\Compiler\AST\DirectiveNode::class,
        \Helix\Template\Compiler\AST\EchoNode::class,
        \Helix\Template\Compiler\AST\HtmlNode::class,
        \Helix\Template\Compiler\AST\IncludeNode::class,
        \Helix\Template\Compiler\AST\LayoutNode::class,
        \Helix\Template\Compiler\AST\PhpNode::class,
        \Helix\Template\Compiler\AST\RootNode::class,
        \Helix\Template\Compiler\AST\SectionNode::class,
        \Helix\Template\Compiler\AST\SlotNode::class,
        \Helix\Template\Compiler\AST\StackNode::class,
        \Helix\Template\Compiler\AST\VerbatimNode::class,
    ];

    /**
     * Retrieve a cached RootNode AST if the cache exists and is newer than source file mtime.
     * Reports cache hit/miss to the profiler when one is registered.
     */
    public function get(string $sourcePath, int $sourceMtime): ?RootNode
    {
        if (! $this->enabled) {
            return null;
        }

        $cachePath = $this->getCachePath($sourcePath);
        if (! is_file($cachePath)) {
            $this->profiler?->recordCacheMiss($sourcePath);
            return null;
        }

        if (filemtime($cachePath) < $sourceMtime) {
            $this->profiler?->recordCacheMiss($sourcePath);
            return null;
        }

        try {
            $contents = file_get_contents($cachePath);
            if ($contents === false) {
                $this->profiler?->recordCacheMiss($sourcePath);
                return null;
            }
            $ast = unserialize($contents, ['allowed_classes' => self::$allowedClasses]);
            if ($ast instanceof RootNode) {
                $this->profiler?->recordCacheHit($sourcePath);
                return $ast;
            }
            $this->profiler?->recordCacheMiss($sourcePath);
            return null;
        } catch (\Throwable) {
            $this->profiler?->recordCacheMiss($sourcePath);
            return null;
        }
    }

    /**
     * Save a RootNode AST to disk cache.
     */
    public function put(string $sourcePath, RootNode $ast): bool
    {
        if (! $this->enabled) {
            return false;
        }

        if (! is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0777, true);
        }

        $cachePath = $this->getCachePath($sourcePath);
        try {
            $serialized = serialize($ast);
            return file_put_contents($cachePath, $serialized, LOCK_EX) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Clear all cached AST files.
     */
    public function clear(): void
    {
        if (! is_dir($this->cacheDir)) {
            return;
        }

        $files = glob($this->cacheDir . DIRECTORY_SEPARATOR . '*.ast.php') ?: [];
        foreach ($files as $file) {
            @unlink($file);
        }
    }
}
