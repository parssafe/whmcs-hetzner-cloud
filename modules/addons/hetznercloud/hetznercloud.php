<?php
if (!defined('WHMCS')) { exit; }
require_once dirname(__DIR__, 2) . '/servers/HetznerCloud/bootstrap.php';
require_once __DIR__ . '/Admin.php';
use WHMCS\Module\Server\HetznerCloud\Store;
use WHMCS\Module\Server\HetznerCloud\Runtime;
function hetznercloud_config()
{
    return [
        'name' => 'Hetzner Cloud',
        'description' => 'Hetzner Cloud 1.0 Final. Designed by Mahdi Sedighi. Manage accounts, products and virtual servers.',
        'version' => '1.0',
        'author' => 'Mahdi Sedighi',
        'language' => 'english',
        'fields' => [],
    ];
}
function hetznercloud_activate()
{
    try {
        Store::install();
        return ['status' => 'success', 'description' => 'Hetzner Cloud 1.0 Final activated. Designed by Mahdi Sedighi. Open Addons > Hetzner Cloud to configure the module.'];
    } catch (Throwable $e) {
        return ['status' => 'error', 'description' => Runtime::adminErrorMessage($e)];
    }
}
function hetznercloud_deactivate() { return ['status' => 'success', 'description' => 'All account bindings and product records were preserved.']; }
function hetznercloud_output($vars) { \WHMCS\Module\Addon\HetznerCloud\Admin::output($vars); }
