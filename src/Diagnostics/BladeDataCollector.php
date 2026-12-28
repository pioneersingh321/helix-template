<?php

namespace Helix\Template\Diagnostics;

use CodeIgniter\Debug\Toolbar\Collectors\BaseCollector;

/**
 * BladeDataCollector
 *
 * CodeIgniter 4 Debug Toolbar collector exposing Blade metrics (compile times,
 * render times, memory allocation, cache hit ratios, component counts).
 */
class BladeDataCollector extends BaseCollector
{
    protected $hasTimeline = true;
    protected $hasVarData  = true;
    protected $title        = 'Blade';

    public function __construct()
    {
        $this->title = 'Blade Engine';
    }

    public function display(): array
    {
        $engine = \Config\Services::templateEngine(false);
        if ($engine === null) {
            return ['summary' => 'Blade Engine not active.'];
        }

        $pm    = $engine->getPerformanceManager();
        $stats = $pm->getStats();

        return [
            'Cache directory'       => $stats['cacheDirectory'],
            'AST Cache Enabled'     => $stats['astCacheEnabled'] ? 'Yes' : 'No',
            'AST Files Cached'      => $stats['astFileCount'],
            'Compiled Templates'    => $stats['compiledTemplateCount'],
            'Resolved Views'        => $stats['resolvedViewCount'],
            'Component Metadata'    => $stats['persistedMetadataCount'],
            'Configured Namespaces' => $stats['configuredNamespaces'],
        ];
    }

    public function getTitleDetails(): string
    {
        $engine = \Config\Services::templateEngine(false);
        if ($engine === null) {
            return '';
        }
        $stats = $engine->getPerformanceManager()->getStats();
        return '(' . $stats['compiledTemplateCount'] . ' compiled)';
    }

    public function getBadgeValue(): int
    {
        $engine = \Config\Services::templateEngine(false);
        if ($engine === null) {
            return 0;
        }
        return $engine->getPerformanceManager()->getStats()['compiledTemplateCount'];
    }
}
