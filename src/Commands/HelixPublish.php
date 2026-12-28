<?php

namespace Helix\Template\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * HelixPublish
 *
 * Publishes default Helix Template configuration file into app/Config/Template.php.
 */
class HelixPublish extends BaseCommand
{
    protected $group       = 'Helix';
    protected $name        = 'helix:publish';
    protected $description = 'Publish default Helix Template configuration file to the app/Config directory.';
    protected $usage       = 'helix:publish [--force]';
    protected $options     = [
        '--force' => 'Overwrite existing app/Config/Template.php file.',
    ];

    public function run(array $params): void
    {
        $target = APPPATH . 'Config' . DIRECTORY_SEPARATOR . 'Template.php';

        if (is_file($target) && ! (array_key_exists('force', $params) || CLI::getOption('force'))) {
            CLI::write('Config file app/Config/Template.php already exists. Use --force to overwrite.', 'yellow');
            return;
        }

        $content = <<<'PHP'
<?php

namespace Config;

use Helix\Template\Config\Template as BaseTemplateConfig;

class Template extends BaseTemplateConfig
{
    public const RENDERER_CI4 = 'ci4';
    public const RENDERER_NATIVE = 'native';

    /**
     * Renderer mode: 'ci4' (CI4 View integration) or 'native' (direct Template Engine rendering).
     */
    public string $renderer = self::RENDERER_CI4;

    /**
     * Directory where compiled Blade templates are cached.
     * Must be writable. Add writable/blade/ to .gitignore.
     */
    public string $cachePath = WRITEPATH . 'cache' . DIRECTORY_SEPARATOR . 'helix';

    /**
     * When true, templates are always recompiled on every request.
     * Defaults to true outside production (safe for development).
     * Set to false in production.
     */
    public bool $forceRecompile = (ENVIRONMENT !== 'production');

    /**
     * When true, enforces strict sandbox compilation rules.
     */
    public bool $sandboxMode = false;

    /**
     * Security policies configuration settings.
     *
     * @var array<string, mixed>
     */
    public array $security = [
        'allow_php'         => false,
        'allow_raw_echo'    => true,
        'trusted_plugins'   => [],
        'strict_components' => true,
        'strict_props'      => true,
        'strict_slots'      => true,
        'strict_plugins'    => false,
        'verify_manifests'  => true,
        'sandbox'           => false,
    ];

    /**
     * Named view namespaces for modular / HMVC projects.
     *
     * @var array<string, string|list<string>>
     */
    public array $namespaces = [];

    /**
     * Component class namespace map.
     *
     * @var array<string, string>
     */
    public array $componentNamespaces = [
        '' => 'App\\Cells',
    ];

    /**
     * Data that is automatically merged into every render.
     *
     * @var array<string, mixed>
     */
    public array $sharedData = [];

    /**
     * Directories to scan for auto-discovered app-specific TemplateProviders.
     *
     * @var list<string>
     */
    public array $providerPaths = [
        APPPATH . 'Helix',
    ];

    /**
     * When true, HTML comments like <!-- START TEMPLATE: view --> are wrapped around templates
     * in non-production environments to help debug template hierarchies.
     */
    public bool $enableDiagnostics = (ENVIRONMENT !== 'production');

    /**
     * View name or file path patterns (glob patterns or suffixes) that should be excluded
     * from diagnostics wrapping.
     *
     * @var list<string>
     */
    public array $excludeDiagnostics = [];

    /**
     * When true, beforeRender and afterRender hooks are executed recursively for `@include` views.
     */
    public bool $recursiveHooks = false;

    /**
     * When true, an HTML comment with the view name and render time is appended
     * to every response in non-production environments.
     */
    public bool $enableProfiling = true;
}
PHP;

        $dir = dirname($target);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (file_put_contents($target, $content) !== false) {
            CLI::write('Successfully published Helix Template config to: ' . $target, 'green');
        } else {
            CLI::error('Failed to write configuration file.');
        }
    }
}
