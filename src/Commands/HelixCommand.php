<?php

namespace Helix\Template\Commands;

use Helix\Template\Engines\Blade\BladeEngine;
use CodeIgniter\CLI\BaseCommand;

/**
 * HelixCommand
 *
 * Base class for all Helix spark CLI commands.
 */
abstract class HelixCommand extends BaseCommand
{
    /**
     * Create and return a Template engine instance with cloned config.
     */
    protected function templateEngine(bool $force = false): BladeEngine
    {
        if (! $force) {
            return \Config\Services::templateEngine();
        }

        $config = clone \Helix\Template\Config\Template::resolve();
        $config->forceRecompile = true;

        return new BladeEngine($config);
    }

    /**
     * Alias for templateEngine().
     */
    protected function engine(bool $force = false): BladeEngine
    {
        return $this->templateEngine($force);
    }
}
