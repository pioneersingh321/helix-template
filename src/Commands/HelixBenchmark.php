<?php

namespace Helix\Template\Commands;

use CodeIgniter\CLI\CLI;

class HelixBenchmark extends HelixCommand
{
    protected $group       = 'Helix';
    protected $name        = 'helix:benchmark';
    protected $description = 'Run performance compilation benchmark tests.';
    protected $usage       = 'helix:benchmark';

    public function run(array $params): void
    {
        $engine = $this->engine(true);
        $benchmark = new \Helix\Template\Performance\Benchmark($engine);
        $result = $benchmark->runBenchmark(500);

        CLI::write('');
        CLI::write(CLI::color('[Benchmark Results]', 'white', null, 'bold'));
        CLI::write('  Total Templates Compiled : ' . $result['compiled_count']);
        CLI::write('  Total Time Taken         : ' . number_format($result['time_seconds'], 4) . ' seconds');
        CLI::write('  Compilations/Sec         : ' . number_format($result['compilations_per_sec'], 2));
        CLI::write('  Memory Delta             : ' . number_format($result['memory_mb'], 4) . ' MB');
        CLI::write('');
    }
}
