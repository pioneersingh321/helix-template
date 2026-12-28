<?php

namespace Helix\Template\Security;

use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Exceptions\SecurityException;

/**
 * SecurityManager
 *
 * Unified security facade managing PathSecurity, CompilerSandbox,
 * PluginTrust, ManifestIntegrity, and SecurityPolicy enforcement.
 */
class SecurityManager
{
    public function __construct(
        private readonly BladeEngine $engine
    ) {}

    /**
     * Sanitize a view name string and check for path traversal vulnerabilities.
     */
    public function sanitizeViewName(string $name): string
    {
        return PathSecurity::sanitizeViewName($name);
    }

    /**
     * Verify path boundary containment.
     */
    public function verifyPathBoundary(string $path, array $roots = []): void
    {
        if (empty($roots)) {
            $roots = [$this->engine->getViewsPath()];
        }
        PathSecurity::ensureWithinRoots($path, $roots);
    }

    /**
     * Validate a plugin class against trusted plugin list.
     *
     * @throws SecurityException
     */
    public function validatePluginTrust(string $pluginClass): void
    {
        $securityConfig = $this->engine->getConfig()->security ?? [];
        $trustedPlugins = $securityConfig['trusted_plugins'] ?? [];

        // Helix\, App\Helix\, and App\Blade\ framework-internal plugins are always trusted
        $isInternal = str_starts_with($pluginClass, 'Helix\\')
            || str_starts_with($pluginClass, 'App\\Helix\\')
            || str_starts_with($pluginClass, 'App\\Blade\\');

        if ($isInternal) {
            return;
        }

        // Wildcard allows all plugins
        if (in_array('*', $trustedPlugins, true)) {
            return;
        }

        // If explicitly listed, allow
        if (in_array($pluginClass, $trustedPlugins, true)) {
            return;
        }

        throw new SecurityException(
            "Security violation: Plugin class [{$pluginClass}] is not in trusted plugin list. "
            . "Add it to security['trusted_plugins'] (or '*' to trust all plugins)."
        );
    }

    /**
     * Return security policy status array.
     */
    public function getPolicies(): array
    {
        $config   = $this->engine->getConfig();
        $policies = array_merge([
            'sandbox'           => false,
            'allow_php'         => false,
            'allow_raw_echo'    => true,
            'strict_components' => true,
            'strict_props'      => true,
            'strict_slots'      => true,
            'strict_plugins'    => true,
            'verify_manifests'  => true,
        ], $config->security ?? []);

        $policies['sandbox'] = $config->sandboxMode || ($policies['sandbox'] === true);

        return $policies;
    }
}
