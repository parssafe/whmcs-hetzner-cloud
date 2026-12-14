<?php
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsProviderServiceAttachmentV1', false)) {
    final class WhmcsProviderServiceAttachmentV1
    {
        public static function render($module, $sid)
        {
            $fields = ['OneCloud'=>'oc_action', 'HetznerCloud'=>'hc_action', 'NetlenVps'=>'nv_action'];
            if (!isset($fields[$module]) || empty($_SESSION['adminid'])) { throw new RuntimeException('Administrator authentication is required.'); }
            require_once __DIR__ . '/Inventory.php';
            require_once __DIR__ . '/view.php';
            require_once dirname(__DIR__) . ($module === 'OneCloud' ? '/lib' : '') . '/InventoryAdapter.php';
            $class = 'WHMCS\\Module\\Addon\\' . $module . '\\InventoryAdapter';
            $adapter = new $class();
            $service = (new WhmcsProviderInventoryV1($adapter))->inspectService($sid);
            $fa = in_array(strtolower($_SESSION['Language'] ?? ''), ['fa','farsi','persian'], true);
            $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $t = fn($en, $faText) => $e($fa ? $faText : $en);
            $addon = $module === 'OneCloud' ? $module : strtolower($module);
            $base = rtrim($GLOBALS['CONFIG']['SystemURL'] ?? '', '/') . '/modules';
            $config = ['url'=>'addonmodules.php?module=' . $addon . ($module === 'OneCloud' ? '&view=vms' : '&page=services'),
                'token'=>generate_token('plain'), 'actionField'=>$fields[$module], 'fa'=>$fa];
            ob_start();
            try {
                echo '<link rel="stylesheet" href="' . $e($base . '/servers/' . $module . '/assets/' . ($module === 'NetlenVps' ? '' : 'css/') . 'panel.css?v=attachment3') . '">';
                echo '<section class="oc-panel" data-attachment dir="' . ($fa ? 'rtl' : 'ltr') . '"><script type="application/json" data-inventory-config>' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '</script>';
                echo '<p class="oc-notice">' . $t('No VM is connected to this service. Service status: ', 'هنوز VM به این سرویس متصل نشده است. وضعیت سرویس: ') . $e($service->domainstatus) . '</p>';
                WhmcsProviderInventoryViewV1::attachment($adapter, $sid);
                echo '<button type="button" data-attach-reload hidden>' . $t('Reload service page', 'تازه‌سازی صفحه سرویس') . '</button></section><script src="' . $e($base . '/addons/' . $addon . '/shared/inventory.js?v=5') . '" defer></script>';
                return ob_get_contents();
            } finally { ob_end_clean(); }
        }
    }
}
