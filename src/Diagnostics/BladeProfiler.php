<?php

namespace Helix\Template\Diagnostics;

/**
 * BladeProfiler
 *
 * Telemetry profiler tracking compilation time, render duration,
 * memory deltas, component rendering counts, and cache hit/miss events.
 */
class BladeProfiler
{
    private float $startTime = 0.0;
    private int $startMemory = 0;

    private int $compileCount  = 0;
    private int $renderCount   = 0;
    private int $cacheHits     = 0;
    private int $cacheMisses   = 0;
    private int $componentCount = 0;

    private array $viewTimings = [];
    private array $passTimings = [
        'lexer'     => 0.0,
        'parser'    => 0.0,
        'semantic'  => 0.0,
        'optimizer' => 0.0,
        'generator' => 0.0,
    ];

    public function start(): void
    {
        $this->startTime   = microtime(true);
        $this->startMemory = memory_get_usage();
    }

    public function recordPassTiming(string $pass, float $durationMs): void
    {
        if (isset($this->passTimings[$pass])) {
            $this->passTimings[$pass] += $durationMs;
        } else {
            $this->passTimings[$pass] = $durationMs;
        }
    }

    public function getPassTimings(): array
    {
        return $this->passTimings;
    }

    public function recordCompile(string $view, float $duration): void
    {
        $this->compileCount++;
        $this->viewTimings[] = ['type' => 'compile', 'view' => $view, 'duration' => $duration];
    }

    public function recordRender(string $view, float $duration): void
    {
        $this->renderCount++;
        $this->viewTimings[] = ['type' => 'render', 'view' => $view, 'duration' => $duration];
    }

    public function recordCacheHit(string $key): void
    {
        $this->cacheHits++;
    }

    public function recordCacheMiss(string $key): void
    {
        $this->cacheMisses++;
    }

    public function recordComponent(string $name): void
    {
        $this->componentCount++;
    }

    public function getSummary(): array
    {
        $totalTime = round((microtime(true) - $this->startTime) * 1000, 2);
        $memoryMb  = round((memory_get_usage() - $this->startMemory) / 1024 / 1024, 2);

        $totalCacheAccess = $this->cacheHits + $this->cacheMisses;
        $hitRatio         = $totalCacheAccess > 0 ? round(($this->cacheHits / $totalCacheAccess) * 100, 1) : 100.0;

        return [
            'totalTimeMs'    => $totalTime,
            'memoryMb'       => $memoryMb,
            'compileCount'   => $this->compileCount,
            'renderCount'    => $this->renderCount,
            'componentCount' => $this->componentCount,
            'cacheHits'      => $this->cacheHits,
            'cacheMisses'    => $this->cacheMisses,
            'hitRatio'       => $hitRatio,
            'viewTimings'    => $this->viewTimings,
            'passTimings'    => $this->passTimings,
        ];
    }
}
