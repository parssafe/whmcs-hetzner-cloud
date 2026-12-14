<?php
if (!defined('WHMCS')) { exit; }
require_once __DIR__ . '/bootstrap.php';
use WHMCS\Module\Server\HetznerCloud\Lifecycle;
use WHMCS\Module\Server\HetznerCloud\Runtime;
use WHMCS\Module\Server\HetznerCloud\ServicePanel;

function HetznerCloud_MetaData() { return ['DisplayName' => 'Hetzner Cloud', 'APIVersion' => '1.1', 'RequiresServer' => false]; }
function HetznerCloud_ConfigOptions()
{
    return [];
}
function HetznerCloud_CreateAccount($params) { try { return Lifecycle::create($params); } catch (Throwable $e) { return Runtime::errorMessage($e); } }
function HetznerCloud_SuspendAccount($params) { return HetznerCloud_lifecycle($params, 'SuspendAccount'); }
function HetznerCloud_UnsuspendAccount($params) {
    try { return WhmcsPaidResumeV1::request('HetznerCloud', $params, function () use ($params) {
        return HetznerCloud_lifecycle($params, 'UnsuspendAccount');
    }); } catch (Throwable $e) { return Runtime::errorMessage($e); }
}
function HetznerCloud_TerminateAccount($params) { return HetznerCloud_lifecycle($params, 'TerminateAccount'); }
function HetznerCloud_ChangePackage($params) { return HetznerCloud_lifecycle($params, 'ChangePackage'); }
function HetznerCloud_ChangePassword($params) { return 'Hetzner generates root passwords. Use Reset Password in the service panel; a custom password cannot be sent through this API.'; }
function HetznerCloud_lifecycle($params, $action) { try { return Lifecycle::run($params, $action); } catch (Throwable $e) { return Runtime::errorMessage($e); } }
function HetznerCloud_ClientArea($params) { return ServicePanel::entry($params, false); }
function HetznerCloud_AdminServicesTabFields($params) { return ['Hetzner Cloud' => ServicePanel::entry($params, true)]; }
