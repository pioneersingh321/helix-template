<?php

namespace Helix\Template\Engines\Blade;

use Helix\Template\Engines\Blade\BladeEngine;

use Helix\Template\Engines\Blade\Components\ComponentRegistry;

class CompilerContext
{
    public function __construct(
        protected string $path,
        protected BladeEngine $engine,
        protected ?ComponentRegistry $registry = null
    ) {}

    public function getPath(): string
    {
        return $this->path;
    }

    public function getEngine(): BladeEngine
    {
        return $this->engine;
    }

    public function getRegistry(): ComponentRegistry
    {
        if ($this->registry === null) {
            $this->registry = new ComponentRegistry();
        }
        return $this->registry;
    }
}
