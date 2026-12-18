<?php

namespace App\Traits;

trait BuildMenuTrait
{
    /**
     * Build a menu item.
     */
    protected function item(
        string $label,
        string $icon,
        string $routeName
    ): array {
        return [
            'label' => $label,
            'icon' => $icon,
            'route' => route($routeName),
        ];
    }
}
