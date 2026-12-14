<?php
namespace WHMCS\Module\Server\HetznerCloud;

final class Catalog
{
    public static function get($api, $kind, $force = false)
    {
        $keys = ['types' => ['server_types', []], 'images' => ['images', ['type' => 'system']],
            'locations' => ['locations', []], 'isos' => ['isos', []]];
        if ($kind === 'pricing') {
            return Store::cached('catalog:' . $api->accountId . ':pricing', 300, function () use ($api) {
                return $api->request('GET', '/pricing')['pricing'];
            }, $force);
        }
        if (!isset($keys[$kind])) { throw new \InvalidArgumentException('Unknown catalog.'); }
        [$key, $query] = $keys[$kind];
        return Store::cached('catalog:' . $api->accountId . ':' . $kind, 300, function () use ($api, $key, $query) {
            return $api->all('/' . $key, $key, $query);
        }, $force);
    }
    public static function find($api, $kind, $id, $force = false)
    {
        foreach (self::get($api, $kind, $force) as $item) {
            if ((string) $item['id'] === (string) $id || ($item['name'] ?? '') === (string) $id) { return $item; }
        }
        throw new \RuntimeException('The selected ' . $kind . ' item is not in the provider catalog.');
    }
    public static function locations(array $type)
    {
        if (!isset($type['locations']) || !is_array($type['locations'])) { throw new \RuntimeException('Provider location availability could not be verified.'); }
        $locations = [];
        foreach ($type['locations'] ?? [] as $location) {
            if (!is_string($location['name'] ?? null) || !preg_match('/^[a-z][a-z0-9-]{1,30}$/D', $location['name']) || !is_bool($location['available'] ?? null)) {
                throw new \RuntimeException('Provider location availability could not be verified.');
            }
            $retired = $location['deprecation']['unavailable_after'] ?? null;
            if ($retired && strtotime($retired) === false) { throw new \RuntimeException('Provider location deprecation date could not be verified.'); }
            if ($retired && strtotime($retired) <= time()) { continue; }
            $locations[$location['name']] = $location;
        }
        return $locations;
    }
    public static function imageAllowed(array $image, array $type, $policy = null)
    {
        return OsPolicy::allowed($image, $policy) && ($image['type'] ?? '') === 'system' && empty($image['deprecated']) && empty($image['deprecation'])
            && ($image['status'] ?? '') === 'available' && ($image['architecture'] ?? '') === ($type['architecture'] ?? '')
            && (float) ($image['disk_size'] ?? 0) <= (float) $type['disk'];
    }
    public static function locationLabels($api)
    {
        $labels = [];
        foreach (self::get($api, 'locations') as $location) {
            $name = $location['name'] ?? '';
            if (is_string($name) && preg_match('/^[a-z][a-z0-9-]{1,30}$/D', $name)) {
                $labels[$name] = LocationLabels::format($location, $name);
            }
        }
        return $labels;
    }
    public static function price(array $type, $location)
    {
        foreach ($type['prices'] ?? [] as $p) {
            if (($p['location'] ?? '') === $location && is_numeric($p['price_monthly']['net'] ?? null)) {
                return (float) $p['price_monthly']['net'];
            }
        }
        throw new \RuntimeException('Provider pricing for this location is unavailable.');
    }
    public static function ipv4Price(array $pricing, $location)
    {
        foreach ($pricing['primary_ips'] ?? [] as $ip) {
            if (($ip['type'] ?? '') !== 'ipv4') { continue; }
            foreach ($ip['prices'] ?? [] as $p) {
                if (($p['location'] ?? '') === $location && is_numeric($p['price_monthly']['net'] ?? null)) { return (float) $p['price_monthly']['net']; }
            }
        }
        throw new \RuntimeException('The billable IPv4 price was not returned by Hetzner.');
    }
}
