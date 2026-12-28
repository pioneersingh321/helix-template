<?php

namespace Helix\Template\Compiler;

enum TokenType: string
{
    case HTML = 'HTML';
    case DIRECTIVE = 'DIRECTIVE';
    case ECHO_ESCAPED = 'ECHO_ESCAPED';
    case ECHO_RAW = 'ECHO_RAW';
    case VERBATIM = 'VERBATIM';
    case COMMENT = 'COMMENT';
    case PHP_BLOCK = 'PHP_BLOCK';
    case COMPONENT_OPEN = 'COMPONENT_OPEN';
    case COMPONENT_CLOSE = 'COMPONENT_CLOSE';
    case COMPONENT_SELF_CLOSING = 'COMPONENT_SELF_CLOSING';
    case ERROR = 'ERROR';
}
