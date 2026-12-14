<?php
namespace WHMCS\Module\Server\HetznerCloud;

final class ResourceMetrics
{
    public static function read($api, $row)
    {
        Store::server($api, $row);
        return Store::cached('metrics:' . $row->account_id . ':' . $row->server_id, 60, function () use ($api, $row) {
            $now = time();
            $reply = $api->request('GET', '/servers/' . (int) $row->server_id . '/metrics', [],
                ['type' => 'cpu', 'start' => gmdate('c', $now - 180), 'end' => gmdate('c', $now), 'step' => 15]);
            return self::normalize($reply['metrics'] ?? [], $now);
        });
    }
    public static function normalize(array $metrics, $now)
    {
        $unknown = ['used' => null, 'total' => null, 'unit' => '%', 'percent' => null, 'fetchedAt' => $now, 'status' => 'unknown'];
        $result = ['cpu' => $unknown, 'ram' => array_merge($unknown, ['unit' => 'MB']), 'disk' => array_merge($unknown, ['unit' => 'GB'])];
        $latest = 0;
        foreach ($metrics['time_series']['cpu']['values'] ?? [] as $point) {
            if (!is_array($point) || count($point) !== 2 || !is_numeric($point[0]) || !is_numeric($point[1])) { continue; }
            [$at, $percent] = $point;
            if (!is_finite((float) $percent) || $percent < 0 || $percent > 100 || $at < $now - 180 || $at > $now + 5 || $at <= $latest) { continue; }
            $latest = $at;
            $result['cpu'] = ['used' => (float) $percent, 'total' => 100.0, 'unit' => '%', 'percent' => (float) $percent, 'fetchedAt' => (int) $at, 'status' => 'verified'];
        }
        // Disk I/O and network counters do not measure guest disk/RAM occupancy.
        return $result;
    }
}
