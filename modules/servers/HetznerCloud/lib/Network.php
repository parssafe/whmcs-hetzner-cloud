<?php
namespace WHMCS\Module\Server\HetznerCloud;
require_once __DIR__ . '/shared/NativeNetwork.php';

final class Network
{
    public static function addresses(array $server)
    {
        return [$server['public_net']['ipv4']['ip'] ?? '', \HetznerCloud_ipv6Host($server['public_net']['ipv6']['ip'] ?? '')];
    }
    public static function sync($sid, array $server)
    {
        self::save($sid, self::addresses($server));
    }
    public static function save($sid, array $addresses) { \WhmcsProviderNativeNetworkV1::sync($sid, 'HetznerCloud', $addresses); }
}
