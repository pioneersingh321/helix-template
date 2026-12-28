<?php

namespace Helix\Template\Hooks;

use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Plugins\BasePlugin;

/**
 * ProfilingHook
 *
 * Appends an HTML comment with the view name and render time to every
 * response. Active in non-production environments only.
 *
 * Output (visible in browser DevTools → Sources):
 *   <!-- [home.index] rendered in 4.2ms -->
 */
class ProfilingHook extends BasePlugin
{
    public function register(BladeEngine $engine): void
    {
        $config = $engine->getConfig();

        $isProduction = defined('ENVIRONMENT') && ENVIRONMENT === 'production';
        $isCli = function_exists('is_cli') ? is_cli() : (PHP_SAPI === 'cli');

        if (! ($config->enableProfiling ?? true) || $isProduction || $isCli) {
            return;
        }

        $engine
            ->beforeRender(function (\Helix\Template\Events\TemplateEvent $event): void {
                $data = $event->getData();
                $data['_blade_t0'] = hrtime(true);
                $event->setData($data);
            })
            ->afterRender(function (\Helix\Template\Events\TemplateEvent $event): void {
                $data = $event->getData();
                $ms = round((hrtime(true) - ($data['_blade_t0'] ?? hrtime(true))) / 1e6, 2);
                $event->setOutput($event->getOutput() . "\n<!-- [" . $event->getView() . "] rendered in {$ms}ms -->");
            });
    }
}
