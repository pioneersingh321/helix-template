<?php

/**
 * template_helper.php
 *
 * Drop-in companion to CI4's native view() helper, providing access to the Template framework.
 *
 * Usage:
 *   template('home.index', ['title' => 'Hello'])
 */

if (! function_exists('template')) {
    /**
     * Render a template and return the HTML string.
     *
     * @param string               $view    Dot-notation view name.
     * @param array<string, mixed> $data    Variables extracted into the template scope.
     * @param bool                 $return  When false, output is echoed directly.
     *
     * @return string
     */
    function template(string $view, array $data = [], bool $return = true): string
    {
        /** @var \Helix\Template\Runtime\Contracts\ViewRendererInterface $renderer */
        $renderer = \Config\Services::templateRenderer();

        $output = $renderer->render($view, $data);

        if (! $return) {
            echo $output;
            return '';
        }

        return $output;
    }
}
