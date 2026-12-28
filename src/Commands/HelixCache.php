<?php

namespace Helix\Template\Commands;

use CodeIgniter\CLI\CLI;

class HelixCache extends HelixCommand
{
    protected $group       = 'Helix';
    protected $name        = 'helix:cache';
    protected $description = 'Pre-compile and cache all views in the views directory.';
    protected $usage       = 'helix:cache';

    public function run(array $params): void
    {
        $engine = $this->engine();
        $count  = $engine->getCache()->warmUp(
            static fn (string $source, string $path) => $engine->getCompiler()->compile($source, $path)
        );

        CLI::write("Pre-compiled and cached {$count} template view(s).", 'green');
    }
}
