<?php

namespace Helix\Template\Events;

/**
 * TemplateEvent
 *
 * Dispatched during template evaluation, includes, layouts and rendering stages.
 */
class TemplateEvent
{
    public function __construct(
        private string $viewOrPath,
        private array $data = [],
        private ?string $output = null
    ) {}

    public function getView(): string
    {
        return $this->viewOrPath;
    }

    public function getPath(): string
    {
        return $this->viewOrPath;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public function setData(array $data): void
    {
        $this->data = $data;
    }

    public function getOutput(): ?string
    {
        return $this->output;
    }

    public function setOutput(?string $output): void
    {
        $this->output = $output;
    }
}
