<?php

namespace Helix\Template\Enums;

/**
 * CompilerPassPriority
 *
 * Defines the standard compiler pass priorities as a backed enum.
 * Lower priority executes first.
 */
enum CompilerPassPriority: int
{
    case STASH_VERBATIM = 10;
    case COMMENTS = 20;
    case ESCAPED_ECHOES = 30;
    case PHP_BLOCKS = 40;
    case AUTH = 50;
    case LAYOUT = 60;
    case SECTIONS = 70;
    case STACKS = 80;
    case INCLUDES = 90;
    case CONTROL = 100;
    case LOOPS = 110;
    case SWITCHES = 120;
    case ONCE = 130;
    case EXTRAS = 140;
    case UTILITIES = 150;
    case CUSTOM_DIRECTIVES = 160;
    case ECHOES = 170;
}
