<?php

namespace Helix\Template\Performance;

use Helix\Template\Engines\Blade\BladeEngine;

/**
 * Benchmark
 *
 * Runs compiler throughput and memory delta benchmarks.
 */
class Benchmark
{
    public function __construct(
        private readonly BladeEngine $engine
    ) {}

    /**
     * Run benchmark compiling $count templates and return execution statistics.
     *
     * @return array{compiled_count: int, time_seconds: float, compilations_per_sec: float, memory_mb: float}
     */
    public function runBenchmark(int $count = 500): array
    {
        $templates = [
            'Hello {{ $name }}, your status is @if($status === "active") Active @else Inactive @endif',
            '<h1>{{ $title }}</h1> @foreach($items as $item) <p>{{ $loop->iteration }}. {{ $item }}</p> @endforeach',
            '@json($data) @method("PUT") <div @class(["btn", "btn-primary" => $active])></div>',
            '@forelse($items as $item) <span>{{ $item }}</span> @empty <p>No items</p> @endforelse',
            '@unless(empty($name)) <p>User: {{ $name }}</p> @endunless',
        ];

        $mem0 = memory_get_usage();
        $t0   = microtime(true);

        for ($i = 0; $i < $count; $i++) {
            $template = $templates[$i % count($templates)];
            $this->engine->renderString($template, [
                'name'   => 'User',
                'status' => 'active',
                'title'  => 'Test Benchmark',
                'items'  => [1, 2, 3, 4, 5],
                'data'   => ['key' => 'val'],
                'active' => true,
            ]);
        }

        $t1   = microtime(true);
        $mem1 = memory_get_usage();

        $timeTaken = max($t1 - $t0, 0.0001);
        $memDelta  = max(($mem1 - $mem0) / 1024 / 1024, 0);

        return [
            'compiled_count'       => $count,
            'time_seconds'         => $timeTaken,
            'compilations_per_sec' => $count / $timeTaken,
            'memory_mb'            => $memDelta,
        ];
    }
}
