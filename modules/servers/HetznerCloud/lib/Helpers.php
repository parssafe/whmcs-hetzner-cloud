<?php
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\HetznerCloud\Runtime;

function HetznerCloud_jsonForScript($value)
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
}
function HetznerCloud_serviceUsername(array $params) { return 'root'; }
function HetznerCloud_normalizeHostname($value)
{
    if (!is_string($value)) { throw new InvalidArgumentException('Invalid hostname.'); }
    $value = strtolower(trim($value));
    if (strlen($value) > 253 || !preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $value)) { throw new InvalidArgumentException('Enter a valid hostname.'); }
    foreach (explode('.', $value) as $label) {
        if (strlen($label) > 63 || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/D', $label)) { throw new InvalidArgumentException('Enter a valid hostname.'); }
    }
    return $value;
}
function HetznerCloud_isReadOnlyClientAction($action)
{
    return in_array($action, ['Panel', 'PanelStatus', 'ResourceMetrics', 'getIPs', 'RdnsGet', 'Traffic', 'getTemplates', 'getIsos', 'getInstancelogs', 'SshList', 'FirewallList'], true);
}
function HetznerCloud_provisioningHostname($value)
{
    $value = HetznerCloud_normalizeHostname($value);
    return strlen($value) < 6 && strpos($value, '.') === false ? 'cloud-' . $value : $value;
}
function HetznerCloud_ipv6Host($subnet)
{
    $parts = explode('/', (string) $subnet); $address = @inet_pton($parts[0]);
    return $address !== false && strlen($address) === 16 && ($parts[1] ?? '') === '64' ? inet_ntop(substr($address, 0, 8) . str_repeat("\0", 7) . "\1") : '';
}
function HetznerCloud_verifyClientServiceOwnership(array $params)
{
    $id = (int) ($params['serviceid'] ?? 0);
    $service = $id ? Capsule::table('tblhosting')->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
        ->where('tblhosting.id', $id)->where('tblproducts.servertype', 'HetznerCloud')->select('tblhosting.*')->first() : null;
    if (!$service || (empty($_SESSION['adminid']) && (empty($_SESSION['uid']) || (int) $service->userid !== (int) $_SESSION['uid']))) {
        throw new RuntimeException('Service ownership could not be verified.');
    }
}
function HetznerCloud_jsonExit(array $data)
{
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private'); header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG); exit;
}
function HetznerCloud_safeError(Throwable $e) { return Runtime::errorMessage($e); }
function HetznerCloud_secureRequest()
{
    $site = parse_url($GLOBALS['CONFIG']['SystemURL'] ?? '');
    return ($site['scheme'] ?? '') === 'https' && (PHP_SAPI === 'cli' || strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on'
        || (string) ($_SERVER['HTTPS'] ?? '') === '1' || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
}
