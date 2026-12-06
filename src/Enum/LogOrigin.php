<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Origine d'une action : utilisateur ou workflow.
 */
enum LogOrigin: string
{
    case USER = 'user';
    case WORKFLOW = 'workflow';
}
