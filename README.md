# Helix Template Engine for CodeIgniter 4

A production-ready, high-performance, multi-engine compiled template framework for CodeIgniter 4 (`helix/template`).

Designed with modularity and domain-driven decoupling at its core, Helix Template provides zero-overhead rendering, recursive dependency tracking, component caching, slot security enforcement, event-driven lifecycle hooks, stateless worker-mode execution, and a dependency-ordered plugin ecosystem.

---

## Table of Contents

- [Architecture & Design Principles](#architecture--design-principles)
- [Key Features](#key-features)
- [Installation & Setup](#installation--setup)
- [Configuration Reference (`app/Config/Template.php`)](#configuration-reference-appconfigtemplatephp)
- [Rendering Modes](#rendering-modes)
- [Template Syntax & Directives](#template-syntax--directives)
- [Blade Components, Props & Slots](#blade-components-props--slots)
  - [Anonymous View Components & Nested `@props`](#anonymous-view-components--nested-props)
  - [HTML-Style Boolean Props](#html-style-boolean-props)
  - [Slot Introspection & Strict Slot Security (`strict_slots`)](#slot-introspection--strict-slot-security-strict_slots)
  - [Class-Based Components & Output Caching (`CacheableComponent`)](#class-based-components--output-caching-cacheablecomponent)
- [Plugins & Dependency-Ordered Bootstrapping](#plugins--dependency-ordered-bootstrapping)
- [Spark CLI Toolkit](#spark-cli-toolkit)
- [Security, Sandboxing & Atomic Storage](#security-sandboxing--atomic-storage)
- [Performance & Caching Architecture](#performance--caching-architecture)
- [Future Roadmap](#future-roadmap)

---

## Architecture & Design Principles

Helix Template separates **engine-agnostic core services** from **engine-specific template drivers**:

```
src/
├── Contracts/         # System interfaces & capability contracts (CacheableComponent, PluginInterface)
├── Rendering/         # ViewRendererInterface adapters (CI4Renderer, NativeRenderer, RendererResolver)
├── Cache/             # TemplateCache, ASTCache, and dependency extraction
├── Runtime/           # Per-render execution context (BladeContext, BladeLoop, SlotBag, AttributeBag)
├── Plugins/           # Plugin discovery & topological lifecycle manager (PluginManager, BasePlugin)
├── Performance/       # Manifests, incremental compilation, and benchmarks
├── Diagnostics/       # Source mappers, diagnostics wrappers, profiler, and BladeLinter
├── Security/          # Sandbox rules, AST security checkers, and RuntimeValidation
├── Support/           # Path security, atomic dependency graph writes
├── Commands/          # Spark CLI toolkit (helix:*)
├── Helpers/           # Global helpers (template())
└── Engines/
    └── Blade/         # BladeEngine, BladeCompiler, BladeViewFinder, components & directives
```

---

## Key Features

- **Multi-Engine Prepared Architecture**: Unified `ViewRendererInterface` allowing seamless swapping of template engines.
- **Stateless Execution Context**: Request-isolated per-render state enabling memory-leak-free execution in long-running worker runtimes (FrankenPHP, Swoole, RoadRunner).
- **Dual Rendering Modes**:
  - **Native Mode** (`native`): Direct engine pass-through for maximum performance and minimal framework startup overhead.
  - **CI4 Mode** (`ci4`): Full compatibility adapter supporting standard CodeIgniter 4 view conventions, events, and filters.
- **Recursive Dependency Tracking**: Automatically tracks `@extends`, `@include`, and component references; recompiles cached files only when source views change.
- **Advanced Component Subsystem**:
  - Bracket-depth scanner for nested array defaults in `@props([...])`.
  - HTML-style boolean attribute shorthand (`<x-alert dismissible>`).
  - Strict prop validation (`strict_props`) and slot allow-list security enforcement (`strict_slots`).
  - Automatic output caching for class components implementing `CacheableComponent`.
- **Topological Plugin Bootstrapping**: Discovers directives, hooks, and extensions located under `app/Helix/` and executes lifecycle bootstrapping using Kahn's topological sort based on declared prerequisites (`requires()`).
- **Security & AST Sandbox**: Strict path traversal protection, sanitized attribute URI validation, restricted PHP expressions sandbox, and safe AST object serialization.

---

## Installation & Setup

1. Install via Composer from GitHub:

Add the repository to your project's `composer.json`:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/pioneersingh321/helix-template.git"
        }
    ],
    "require": {
        "helix/template": "^1.0"
    }
}
```

Then run:

```bash
composer require helix/template:^1.0
```

> **Release version:** Versioned via Git tags (current release: `v1.0.1`).

2. Publish the configuration file into your CodeIgniter 4 application:

```bash
php spark helix:publish
```

This creates `app/Config/Template.php`.

3. Use the primary helper in your controllers or views:

```php
// Render using the primary helper
echo template('home.index', ['title' => 'Welcome to Helix']);
```

---

## Configuration Reference (`app/Config/Template.php`)

All framework options are configured inside `app/Config/Template.php`:

| Property | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `$renderer` | `string` | `Template::RENDERER_CI4` | Renderer mode: `'ci4'` (CI4 View integration) or `'native'` (Direct engine execution). |
| `$cachePath` | `string` | `WRITEPATH . 'blade'` | Directory path where compiled PHP templates are cached. Must be writable. |
| `$forceRecompile` | `bool` | `ENVIRONMENT !== 'production'` | When `true`, templates recompile on every request. Set to `false` in production. |
| `$sandboxMode` | `bool` | `false` | When `true`, enforces strict AST sandbox compilation rules across all templates. |
| `$security` | `array` | *(See array below)* | Security policy settings (`allow_php`, `strict_props`, `strict_slots`, etc.). |
| `$namespaces` | `array` | `[]` | Named view namespaces map for HMVC / modular architectures (`'Blog' => APPPATH . 'Modules/Blog/Views'`). |
| `$componentNamespaces` | `array` | `['' => 'App\Cells']` | Class namespace maps for custom component resolution. |
| `$sharedData` | `array` | `[]` | Data array merged into every rendered view scope automatically. |
| `$providerPaths` | `array` | `[APPPATH . 'Helix']` | Application directories scanned for auto-discovered Template plugins/directives. |
| `$enableDiagnostics` | `bool` | `ENVIRONMENT !== 'production'` | When `true`, template hierarchy debugging comments (`<!-- START TEMPLATE: view -->`) are wrapped around views. |
| `$excludeDiagnostics` | `array` | `[]` | View names or patterns excluded from diagnostic comment wrapping. |
| `$enableProfiling` | `bool` | `true` | When `true`, appends execution time and view metrics to responses in non-production environments. |

> [!NOTE]
> Environment-derived options like `$forceRecompile` and `$enableDiagnostics` automatically resolve to `false` in production. If extending `Helix\Template\Config\Template` directly in custom code rather than via `php spark helix:publish`, you can redeclare them explicitly for environment-awareness (e.g. `public bool $forceRecompile = (ENVIRONMENT !== 'production');`).

### Security Configuration Schema

```php
public array $security = [
    'allow_php'         => false,  // Disallow raw <?php or @php blocks
    'allow_raw_echo'    => true,   // Allow {!! $var !!} raw echoes
    'trusted_plugins'   => [],     // List of explicitly allowed plugin FQCNs
    'strict_components' => true,   // Validate component existence during compilation
    'strict_props'      => true,   // Enforce declared component required props
    'strict_slots'      => true,   // Enforce declared allowed slots (SecurityException on unallowed slots)
    'verify_manifests'  => true,   // Validate compiled cache manifest checksums
    'sandbox'           => false,  // Enable sandbox mode
];
```

---

## Rendering Modes

### 1. CI4 Compatibility Mode (`ci4`)
Configured via `$renderer = Template::RENDERER_CI4;`.
Seamless drop-in replacement for standard `view()` calls:
```php
return view('home.index', $data);
```

### 2. Native Mode (`native`)
Configured via `$renderer = Template::RENDERER_NATIVE;`.
Direct evaluation bypassing standard CI4 view overhead for lean, low-latency API and web rendering:
```php
return template('home.index', $data);
```

---

## Template Syntax & Directives

### Layouts & Sections
```blade
@extends('layouts.app')

@section('title', 'Page Title')

@section('content')
    <h1>Welcome Header</h1>
@endsection
```

### Displaying Data
```blade
{{-- Escaped Echo --}}
{{ $name }}

{{-- Raw Echo --}}
{!! $rawHtml !!}

{{-- Default Values --}}
{{ $user->bio ?? 'No bio provided' }}
```

### Control Structures
```blade
@if($status === 'active')
    <span class="badge bg-success">Active</span>
@elseif($status === 'pending')
    <span class="badge bg-warning">Pending</span>
@else
    <span class="badge bg-danger">Inactive</span>
@endif

@unless(auth()->loggedIn())
    <a href="/login">Please Log In</a>
@endunless

@isset($records)
    <p>Records exist.</p>
@endisset

@empty($items)
    <p>No items found.</p>
@endempty
```

### Loops
```blade
@foreach($users as $user)
    <p>{{ $loop->iteration }}. {{ $user->name }}</p>
@endforeach

@forelse($posts as $post)
    <article>{{ $post->title }}</article>
@empty
    <p>No posts available.</p>
@endforelse
```

### Utilities & Helpers
```blade
@csrf
@method('PUT')

@json($configArray)

<div @class(['btn', 'btn-primary' => $isActive, 'disabled' => $isDisabled])></div>
<div @style(['color: red' => $hasError, 'font-weight: bold'])></div>
```

---

## Blade Components, Props & Slots

### Anonymous View Components & Nested `@props`

Create `app/Views/components/alert.blade.php`:
```blade
@props([
    'type'    => 'info',
    'options' => ['dismissible' => true, 'theme' => 'light'],
    'message', // Required prop (no default)
])

<div class="alert alert-{{ $type }}" {{ $attributes }}>
    <h4 class="alert-heading">{{ $title ?? 'Notice' }}</h4>
    <p>{{ $message }}</p>
    {{ $slot }}
</div>
```

> [!TIP]
> Helix Template uses a **bracket-depth scanner** for `@props(...)`, supporting multi-level nested arrays and mappings without regex truncation.

### HTML-Style Boolean Props

Components support native HTML boolean attribute shorthand:
```blade
{{-- All of the following evaluate to boolean true: --}}
<x-modal dismissible />
<x-modal dismissible="dismissible" />
<x-modal dismissible="" />
<x-modal :dismissible="true" />

{{-- All of the following evaluate to boolean false: --}}
<x-modal :dismissible="false" />
<x-modal dismissible="false" />
<x-modal dismissible="0" />
```

### Slot Introspection & Strict Slot Security (`strict_slots`)

When `strict_slots` is enabled in `Template.php`, unallowed slot names passed to components throw a `Helix\Template\Exceptions\SecurityException`.

#### 1. Anonymous View Components
Declare allowed slot names using `@slots` or `@props(['slots' => ...])`:
```blade
@slots(['header', 'actions'])
@props(['title'])

<div class="card">
    @if(isset($header))
        <div class="card-header">{{ $header }}</div>
    @endif
    <div class="card-body">{{ $slot }}</div>
    @if(isset($actions))
        <div class="card-footer">{{ $actions }}</div>
    @endif
</div>
```

#### 2. Class-Based Components
Allowed slots are automatically introspected through:
- **PHP 8 Attributes**: `#[Slot('header')]` or `#[Slots(['header', 'actions'])]`
- **Class Properties**: `public array $slots = ['header', 'actions'];`
- **Class Methods**: `public function slots(): array { return ['header', 'actions']; }`
- **Docblock Tags**: `@slot header`, `@slot actions`

```blade
<x-card>
    <x-slot:header>Card Title</x-slot:header>
    Main card body.
    <x-slot:actions><button>Save</button></x-slot:actions>
</x-card>
```

---

### Class-Based Components & Output Caching (`CacheableComponent`)

Class components implementing `Helix\Template\Contracts\CacheableComponent` automatically cache rendered output using CodeIgniter's Cache service:

```php
namespace App\Cells;

use Helix\Template\Contracts\RenderableComponent;
use Helix\Template\Contracts\CacheableComponent;

class UserProfileCell implements RenderableComponent, CacheableComponent
{
    public string $userId;

    public function cacheTtl(): int
    {
        return 300; // Cache rendered HTML for 5 minutes
    }

    public function cacheKey(): string
    {
        return 'user_profile_' . $this->userId; // Custom cache key
    }

    public function render(): string
    {
        // Database queries and heavy calculations only run on cache miss
        return view('cells/user_profile', ['user' => model('UserModel')->find($this->userId)]);
    }
}
```

On cache hits, `render()` is skipped entirely and the cached HTML is returned immediately.

---

## Plugins & Dependency-Ordered Bootstrapping

Custom directives, hooks, and plugins placed under `app/Helix/` (or nested subdirectories) are automatically discovered and loaded.

### Dependency Sorting (`requires()`) & Priority

Plugins can declare prerequisites via `requires()` and execution weight via `priority()`:

```php
namespace App\Helix\Plugins;

use Helix\Template\Plugins\BasePlugin;
use Helix\Template\Engines\Blade\BladeEngine;

class AnalyticsPlugin extends BasePlugin
{
    public function priority(): int
    {
        return 200;
    }

    public function requires(): array
    {
        // Guarantees AuthPlugin initializes before AnalyticsPlugin
        return [AuthPlugin::class];
    }

    public function register(BladeEngine $engine): void
    {
        $engine->directive('track', function ($expr) {
            return "<?php echo analytics_tag({$expr}); ?>";
        });
    }
}
```

- **Topological Sorting**: Bootstrapping resolves dependencies via Kahn's algorithm, catching circular dependencies at startup.
- **Recursive Subdirectory Tracking**: Adding new plugins anywhere in nested subdirectories (e.g. `app/Helix/Directives/Custom/`) automatically invalidates the auto-discovery cache.

---

## Spark CLI Toolkit

| Command | Description |
| :--- | :--- |
| `php spark helix:publish` | Publish default `app/Config/Template.php` configuration file. |
| `php spark helix:info` | Display operational metrics, active engine version, cache status, and diagnostics. |
| `php spark helix:cache` | Pre-compile and warm up all view templates into the compiled cache path. |
| `php spark helix:clear` | Flush and delete all compiled template cache files. |
| `php spark helix:plugins` | Audit discovered plugins, version metadata, and loaded extensions. |
| `php spark helix:make <type> <name>` | Generate new Helix asset scaffolding (`plugin`, `directive`, `hook`, `component`, or `cell`). |
| `php spark helix:benchmark` | Run performance compilation benchmark tests (reports compilations/sec & memory delta). |

---

## Security, Sandboxing & Atomic Storage

- **Fail-Closed Path Security**: `PathSecurity::ensureWithinRoots` verifies target paths against allowed roots, blocking directory traversal (`../`) before file writes.
- **Protocol Sanitization**: `RuntimeValidation::sanitizeAttribute` normalizes tabs and newlines to prevent obfuscated `java\tscript:` or unsafe `data:` URI injections.
- **Atomic Cache & Dependency Writes**: `DependencyGraph::save()` and cache operations write to temporary files first and execute atomic renames, preventing corrupt cache files on concurrent requests.
- **Compiler Sandbox**: Validates AST expression trees and restricts dangerous functions (`exec`, `system`, backticks `` `cmd` ``, dynamic function invocations).
- **Safe Object Deserialization**: `ASTCache` restricts `unserialize()` to verified AST node classes.

---

## Performance & Caching Architecture

- **AST Pass Pipeline**: Optimizes and transforms template syntax trees cleanly before code generation.
- **Metadata Cache**: Component metadata and prop definitions are introspected and persisted in `components.cache.php`.
- **OPcache Preloading**: Fully compatible with PHP OPcache file preloading for near-zero runtime latency in production.

---

## Future Roadmap

- [ ] **Multi-Engine Adapters (v2.0)**:
  - Native **Twig** template engine driver (`Helix\Template\Engines\Twig`).
  - Native **Latte** template engine driver (`Helix\Template\Engines\Latte`).
- [ ] **Precompiled Production Bundles**: Single-file combined PHP compilation manifest for zero filesystem read overhead in production deployments.
- [ ] **Reactive UI State Bindings**: Real-time server-driven component state diffing and WebSocket event bridges.
- [ ] **Built-in Translation Extractor**: Auto-extraction of `@lang('key')` and `__('key')` translation strings into CodeIgniter 4 language files.
