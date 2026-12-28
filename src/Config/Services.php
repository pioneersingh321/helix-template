<?php

namespace Helix\Template\Config;

use CodeIgniter\Config\BaseService;
use Helix\Template\Engines\Blade\BladeEngine;
use Helix\Template\Runtime\Contracts\ViewRendererInterface;
use Helix\Template\Rendering\RendererResolver;

class Services extends BaseService
{
    /**
     * Canonical TemplateEngine service provider.
     */
    public static function templateEngine(bool $getShared = true): BladeEngine
    {
        return static::renderer('', $getShared);
    }

    public static function bladeEngine(bool $getShared = true): BladeEngine
    {
        return static::templateEngine($getShared);
    }

    public static function blade(bool $getShared = true): BladeEngine
    {
        return static::templateEngine($getShared);
    }

    /**
     * ViewRenderer service provider. Resolves and returns configured ViewRendererInterface.
     */
    public static function templateRenderer(bool $getShared = true): ViewRendererInterface
    {
        if ($getShared) {
            return static::getSharedInstance('templateRenderer');
        }

        $config   = \Helix\Template\Config\Template::resolve();
        $engine   = static::templateEngine();
        $resolver = new RendererResolver($config);
        $class    = $resolver->resolveRendererClass();

        return static::createRenderer($class, $engine);
    }

    public static function bladeRenderer(bool $getShared = true): ViewRendererInterface
    {
        return static::templateRenderer($getShared);
    }

    /**
     * Encapsulated renderer instantiation logic.
     *
     * @param class-string<ViewRendererInterface> $class
     */
    protected static function createRenderer(string $class, BladeEngine $engine): ViewRendererInterface
    {
        return new $class($engine);
    }

    public static function renderer(?string $basePath = '', bool $getShared = true): BladeEngine
    {
        $basePath ??= '';
        if ($getShared) {
            return static::getSharedInstance('renderer', $basePath);
        }

        $config = \Helix\Template\Config\Template::resolve();
        $engine = new BladeEngine($config, $basePath);

        $engine->setErrorHandler(static function (string $field) {
            return service('validation')->getError($field);
        });

        $engine->setCanHandler(static function (string $permission) {
            if (function_exists('auth')) {
                $user = auth()->user();
                return $user ? $user->can($permission) : false;
            }
            return false;
        });

        if (! empty($config->sharedData)) {
            $engine->share($config->sharedData);
        }

        return $engine;
    }
}
