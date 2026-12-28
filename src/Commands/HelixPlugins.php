<?php

namespace Helix\Template\Commands;

use CodeIgniter\CLI\CLI;

class HelixPlugins extends HelixCommand
{
    protected $group       = 'Helix';
    protected $name        = 'helix:plugins';
    protected $description = 'List all discovered and loaded Template plugins with metadata.';
    protected $usage       = 'helix:plugins';

    public function run(array $params): void
    {
        $engine = $this->engine();
        $plugins = $engine->getPlugins();

        CLI::write('');
        CLI::write(CLI::color('Installed Helix Plugins', 'white', null, 'bold'));
        CLI::write('');

        if (empty($plugins)) {
            CLI::write('No plugins discovered.', 'yellow');
            return;
        }

        foreach ($plugins as $plugin) {
            $nameStr = CLI::color('✓ ' . $plugin->name(), 'green');
            CLI::write($nameStr);
            CLI::write('  Version     : ' . $plugin->version());
            if ($plugin->author() !== '') {
                CLI::write('  Author      : ' . $plugin->author());
            }
            if ($plugin->description() !== '') {
                CLI::write('  Description : ' . $plugin->description());
            }
            CLI::write('');
        }
    }
}
