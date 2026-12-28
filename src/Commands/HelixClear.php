<?php

namespace Helix\Template\Commands;

use CodeIgniter\CLI\CLI;

class HelixClear extends HelixCommand
{
    protected $group       = 'Helix';
    protected $name        = 'helix:clear';
    protected $description = 'Flush and clear compiled template cache files selectively or completely.';
    protected $usage       = 'helix:clear [compiled|ast|manifests|diagnostics|benchmark|all]';
    protected $arguments   = [
        'type' => 'Optional cache layer to clear: compiled, ast, manifests, diagnostics, benchmark, or all (default).',
    ];

    public function run(array $params): void
    {
        $type   = $params[0] ?? CLI::getOption('type') ?? null;
        $engine = $this->engine();
        $count  = $engine->getCache()->clear($type);

        $label = $type ? ucfirst((string) $type) . ' cache' : 'all template cache';
        CLI::write("Cleared {$count} file(s) from {$label}.", 'green');
    }
}
