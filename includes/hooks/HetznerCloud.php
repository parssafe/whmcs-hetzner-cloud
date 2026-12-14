<?php
if (!defined('WHMCS')) { exit; }
require_once dirname(__DIR__, 2) . '/modules/servers/HetznerCloud/bootstrap.php';
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\HetznerCloud\Accounts;
use WHMCS\Module\Server\HetznerCloud\Catalog;
use WHMCS\Module\Server\HetznerCloud\Monitor;
use WHMCS\Module\Server\HetznerCloud\Runtime;

add_hook('AfterCronJob', 1, function () {
    if (!Capsule::schema()->hasTable('mod_hetznercloud_accounts')) { return; }
    try {
        if (!Runtime::read('order.display.v1')) {
            \WHMCS\Module\Server\HetznerCloud\Options::relabelIpv4();
            \WHMCS\Module\Server\HetznerCloud\OsPolicy::enforce();
            Runtime::write('order.display.v1', ['at' => time()]);
        }
    } catch (Throwable $e) { Runtime::audit(0, 'OrderDisplayMigration', 'preserved'); }
    try { Monitor::run(); } catch (Throwable $e) { Runtime::audit(0, 'Cron', 'failed'); }
    try { WhmcsPaidResumeV1::drain('HetznerCloud'); } catch (Throwable $e) { Runtime::audit(0,'PaidUnsuspend','deferred'); }
});
add_hook('ShoppingCartValidateCheckout', 1, function () {
    $errors = [];
    foreach ($_SESSION['cart']['products'] ?? [] as $item) {
        $product = Capsule::table('tblproducts')->where('id', (int) ($item['pid'] ?? 0))->first();
        if (!$product || $product->servertype !== 'HetznerCloud') { continue; }
        try {
            $config = Runtime::read('product.' . $product->id); $settings = Runtime::read('settings');
            $api = Accounts::api((int) ($config['account'] ?? 0) ?: (int) ($settings['default_account'] ?? 0), true);
            $type = Catalog::find($api, 'types', $config['type'] ?? '', true); $selected = [];
            foreach ($item['configoptions'] ?? [] as $id => $value) {
                $option = Capsule::table('tblproductconfigoptions')->where('id', (int) $id)->first();
                if (!$option || !Capsule::table('tblproductconfiglinks')->where(['pid' => $product->id, 'gid' => $option->gid])->exists()) { throw new RuntimeException('Unlinked product option.'); }
                $kind = explode('|', $option->optionname)[0];
                if (!in_array($kind, ['OS Image', 'Location', 'IPv4'], true)) { continue; }
                $sub = Capsule::table('tblproductconfigoptionssub')->where('configid', $option->id)->where('id', (int) $value)->first();
                if (!$sub || $sub->hidden) { throw new RuntimeException('Unavailable product option.'); }
                $selected[$kind] = explode('|', $sub->optionname)[0];
            }
            $linked = Capsule::table('tblproductconfiglinks')->join('tblproductconfigoptions', 'tblproductconfigoptions.gid', '=', 'tblproductconfiglinks.gid')
                ->where('tblproductconfiglinks.pid', $product->id)->pluck('tblproductconfigoptions.optionname');
            foreach ($linked as $name) {
                $kind = explode('|', $name)[0];
                if (in_array($kind, ['OS Image', 'Location', 'IPv4'], true) && !array_key_exists($kind, $selected)) { throw new RuntimeException('Select all required cloud options before ordering.'); }
            }
            if (isset($selected['IPv4']) && !in_array($selected['IPv4'], ['0', '1'], true)) { throw new RuntimeException('The IPv4 choice is not valid.'); }
            $location = $selected['Location'] ?? $config['location'] ?? '';
            if (empty(Catalog::locations($type)[$location]['available'])) { throw new RuntimeException('This plan is unavailable in the selected location.'); }
            $image = Catalog::find($api, 'images', $selected['OS Image'] ?? $settings['default_image'] ?? '');
            if (!Catalog::imageAllowed($image, $type)) { throw new RuntimeException('Select an operating system compatible with ' . $type['architecture'] . '.'); }
        } catch (Throwable $e) { $errors[] = htmlspecialchars($product->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ': ' . Runtime::errorMessage($e); }
    }
    return $errors;
});
