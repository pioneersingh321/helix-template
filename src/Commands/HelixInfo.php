<?php

namespace Helix\Template\Commands;

use Helix\Template\Engines\Blade\BladeEngine;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * HelixInfo
 *
 * Spark CLI command to display operational status and diagnostic configuration
 * for Helix Template engine.
 */
class HelixInfo extends BaseCommand
{
    protected $group       = 'Helix';
    protected $name        = 'helix:info';
    protected $description = 'Display operational information and diagnostic configuration for Helix Template.';
    protected $usage       = 'helix:info';

    public function run(array $params): void
    {
        $config   = \Helix\Template\Config\Template::resolve();
        $renderer = \Config\Services::templateRenderer();
        $mode     = $renderer->getMode();

        /** @var \Helix\Template\Engines\Blade\BladeEngine $engine */
        $engine   = \Config\Services::templateEngine();
        $cache    = $engine->getCache();
        $stats    = $cache->getStats();

        CLI::write('');
        CLI::write(CLI::color('Helix Template Engine Operational Status', 'white', null, 'bold'));
        CLI::write(str_repeat('─', 50));

        $info = [
            'Engine Version' => BladeEngine::VERSION,
            'Engine'         => 'blade',
            'Renderer Mode'  => CLI::color($mode, $mode === 'native' ? 'cyan' : 'green'),
            'Compiler'       => 'AST Pass Pipeline',
            'Cache Status'   => is_dir($config->cachePath) ? CLI::color('Enabled', 'green') : CLI::color('Disabled', 'red'),
            'Cache Path'     => $config->cachePath,
            'Recompile'      => $config->forceRecompile ? CLI::color('Always (Dev)', 'yellow') : CLI::color('On-Demand (Prod)', 'green'),
            'Sandbox Mode'   => $config->sandboxMode ? CLI::color('Enforced', 'yellow') : 'Standard',
            'Security'       => ($config->security['sandbox'] ?? false) ? CLI::color('Strict Sandbox', 'yellow') : 'Standard',
            'Diagnostics'    => $config->enableDiagnostics ? CLI::color('Enabled', 'green') : 'Disabled',
            'Profiler'       => $config->enableProfiling ? CLI::color('Enabled', 'green') : 'Disabled',
        ];

        foreach ($info as $label => $value) {
            $paddedLabel = str_pad($label, 16, ' ');
            CLI::write("  {$paddedLabel}: {$value}");
        }

        CLI::write('');
        CLI::write(CLI::color('Cache Breakdown', 'white', null, 'bold'));
        CLI::write(str_repeat('─', 50));

        $cacheInfo = [
            'Compiled Templates' => "{$stats['compiled_count']} file(s)",
            'Compiler AST Cache' => "{$stats['ast_count']} file(s)",
            'Manifest Files'     => "{$stats['manifest_count']} file(s)",
            'Diagnostics Cache'  => "{$stats['diagnostics_count']} file(s)",
            'Benchmark Files'    => "{$stats['benchmark_count']} file(s)",
            'Total Disk Usage'   => CLI::color($stats['total_size_formatted'], 'cyan'),
        ];

        foreach ($cacheInfo as $label => $value) {
            $paddedLabel = str_pad($label, 18, ' ');
            CLI::write("  {$paddedLabel}: {$value}");
        }

        CLI::write('');
    }
}
