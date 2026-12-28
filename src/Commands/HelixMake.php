<?php

namespace Helix\Template\Commands;

use CodeIgniter\CLI\CLI;

/**
 * HelixMake
 *
 * Spark CLI command to generate new Helix plugins, directives, hooks, components, or cells.
 */
class HelixMake extends HelixCommand
{
    protected $group       = 'Helix';
    protected $name        = 'helix:make';
    protected $description = 'Generate new Helix plugins, directives, hooks, components, or cells.';
    protected $usage       = 'helix:make <type> <name> [options]';
    protected $arguments   = [
        'type' => 'The generator type: plugin, directive, hook, component, cell.',
        'name' => 'The asset name (e.g. SEO, Money, AppFilter, Alert, ProductTable).',
    ];
    protected $options     = [
        '--class' => 'Generate a class-based component in addition to view template.',
        '--force' => 'Overwrite existing target files if they exist.',
    ];

    public function run(array $params): void
    {
        $type  = strtolower((string) ($params[0] ?? CLI::getOption('type') ?? ''));
        $name  = ucfirst((string) ($params[1] ?? CLI::getOption('name') ?? ''));
        $force = (bool) (CLI::getOption('force') ?? false);
        $withClass = (bool) (CLI::getOption('class') ?? false);

        if ($type === '' || $name === '') {
            CLI::write('Usage: php spark helix:make <type> <name>', 'yellow');
            CLI::write('Available types: plugin, directive, hook, component, cell', 'white');
            return;
        }

        match ($type) {
            'plugin'    => $this->makePlugin($name, $force),
            'directive' => $this->makeDirective($name, $force),
            'hook'      => $this->makeHook($name, $force),
            'component' => $this->makeComponent($name, $force, $withClass),
            'cell'      => $this->makeCell($name, $force),
            default     => CLI::write("Unknown generator type [{$type}]. Supported: plugin, directive, hook, component, cell.", 'red'),
        };
    }

    private function makePlugin(string $name, bool $force): void
    {
        $className = str_ends_with($name, 'Plugin') ? $name : $name . 'Plugin';
        $target    = APPPATH . 'Helix' . DIRECTORY_SEPARATOR . 'Plugins' . DIRECTORY_SEPARATOR . $className . '.php';

        $content = <<<PHP
<?php

namespace App\Helix\Plugins;

use Helix\Template\Plugins\BasePlugin;
use Helix\Template\Engines\Blade\BladeEngine;

class {$className} extends BasePlugin
{
    public function name(): string
    {
        return '{$className}';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function description(): string
    {
        return 'Custom Helix Template plugin.';
    }

    public function register(BladeEngine \$engine): void
    {
        // Register custom directives, hooks, or component namespaces here
    }
}
PHP;

        $this->writeFile($target, $content, $force);
    }

    private function makeDirective(string $name, bool $force): void
    {
        $className     = str_ends_with($name, 'Directive') ? $name : $name . 'Directive';
        $directiveName = strtolower(str_replace('Directive', '', $className));
        $target        = APPPATH . 'Helix' . DIRECTORY_SEPARATOR . 'Directives' . DIRECTORY_SEPARATOR . $className . '.php';

        $content = <<<PHP
<?php

namespace App\Helix\Directives;

use Helix\Template\Plugins\BasePlugin;
use Helix\Template\Engines\Blade\BladeEngine;

class {$className} extends BasePlugin
{
    public function register(BladeEngine \$engine): void
    {
        \$engine->directive('{$directiveName}', static function (\$expression) {
            return "<?php echo {$directiveName}(" . (\$expression) . "); ?>";
        });
    }
}
PHP;

        $this->writeFile($target, $content, $force);
    }

    private function makeHook(string $name, bool $force): void
    {
        $className = str_ends_with($name, 'Hook') ? $name : $name . 'Hook';
        $target    = APPPATH . 'Helix' . DIRECTORY_SEPARATOR . 'Hooks' . DIRECTORY_SEPARATOR . $className . '.php';

        $content = <<<PHP
<?php

namespace App\Helix\Hooks;

use Helix\Template\Plugins\BasePlugin;
use Helix\Template\Engines\Blade\BladeEngine;

class {$className} extends BasePlugin
{
    public function register(BladeEngine \$engine): void
    {
        \$engine->beforeRender(static function (\$event) {
            // Logic executed before view rendering
        });

        \$engine->afterRender(static function (\$event) {
            // Logic executed after view rendering
        });
    }
}
PHP;

        $this->writeFile($target, $content, $force);
    }

    private function makeComponent(string $name, bool $force, bool $withClass): void
    {
        $slug       = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
        $viewTarget = APPPATH . 'Views' . DIRECTORY_SEPARATOR . 'components' . DIRECTORY_SEPARATOR . $slug . '.blade.php';

        $viewContent = <<<'BLADE'
@props([
    'type' => 'default',
])

<div class="component-{{ $type }}" {{ $attributes }}>
    @if(isset($title))
        <h4 class="component-title">{{ $title }}</h4>
    @endif
    {{ $slot }}
</div>
BLADE;

        $this->writeFile($viewTarget, $viewContent, $force);

        if ($withClass) {
            $className   = str_ends_with($name, 'Cell') ? $name : $name . 'Cell';
            $classTarget = APPPATH . 'Cells' . DIRECTORY_SEPARATOR . $className . '.php';
            $classContent = <<<PHP
<?php

namespace App\Cells;

class {$className}
{
    public function __construct(
        public string \$type = 'default'
    ) {}

    public function render(): string
    {
        return view('components.{$slug}');
    }
}
PHP;
            $this->writeFile($classTarget, $classContent, $force);
        }
    }

    private function makeCell(string $name, bool $force): void
    {
        $className  = str_ends_with($name, 'Cell') ? $name : $name . 'Cell';
        $slug       = strtolower(str_replace('cell', '', strtolower($className)));
        $cellTarget = APPPATH . 'Cells' . DIRECTORY_SEPARATOR . $className . '.php';
        $viewTarget = APPPATH . 'Views' . DIRECTORY_SEPARATOR . 'cells' . DIRECTORY_SEPARATOR . $slug . '.blade.php';

        $cellContent = <<<PHP
<?php

namespace App\Cells;

class {$className}
{
    public function render(array \$params = []): string
    {
        return view('cells/{$slug}', \$params);
    }
}
PHP;

        $viewContent = <<<BLADE
<div class="cell-{$slug}">
    <!-- {$className} Template -->
</div>
BLADE;

        $this->writeFile($cellTarget, $cellContent, $force);
        $this->writeFile($viewTarget, $viewContent, $force);
    }

    private function writeFile(string $filePath, string $content, bool $force): void
    {
        $dir = dirname($filePath);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (is_file($filePath) && ! $force) {
            CLI::write("File [{$filePath}] already exists. Use --force to overwrite.", 'yellow');
            return;
        }

        file_put_contents($filePath, $content, LOCK_EX);
        CLI::write("Created: {$filePath}", 'green');
    }
}
