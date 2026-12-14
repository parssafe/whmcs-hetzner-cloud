<?php

namespace WHMCS\Module\Server\HetznerCloud;

if (!defined('WHMCS')) {
    exit;
}

final class PanelIcons
{
    public static function render($name)
    {
        static $icons;
        if ($icons === null) {
            $path = dirname(__DIR__) . '/assets/img/ui-icons.json';
            $icons = is_readable($path) ? (json_decode(file_get_contents($path), true) ?: []) : [];
        }
        // Only locally bundled library geometry is inserted; never provider or request HTML.
        return '<svg class="oc-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . ($icons[$name] ?? $icons['server'] ?? '') . '</svg>';
    }
}
