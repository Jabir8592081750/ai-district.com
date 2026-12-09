<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Modules;
use App\Core\View;

/** Honest page for modules scheduled in a later phase. No fake data, no dead buttons. */
final class ModuleController
{
    public static function upcoming(string $key): void
    {
        $m = Modules::ALL[$key];
        View::render('modules/upcoming', ['title' => $m['label'], 'module' => $m, 'key' => $key]);
    }
}
