<?php
use WHMCS\Database\Capsule;

if (!class_exists('WhmcsProviderNativeNetworkV1', false)) {
    final class WhmcsProviderNativeNetworkV1
    {
        public static function fields(array $addresses)
        {
            $v4 = []; $v6 = [];
            foreach ($addresses as $address) {
                if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP)) { continue; }
                $ip = inet_ntop(inet_pton($address));
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $v4[$ip] = $ip; }
                else { $v6[$ip] = $ip; }
            }
            $ips = array_values($v4 + $v6);
            if (!$ips) { return []; }
            return ['dedicatedip' => array_shift($ips), 'assignedips' => implode("\n", $ips)];
        }

        public static function sync($sid, $module, array $addresses)
        {
            $fields = self::fields($addresses);
            if (!$fields) { return; }
            $service = Capsule::table('tblhosting')->where('id', (int) $sid)->first();
            if (!$service || !Capsule::table('tblproducts')->where(['id' => $service->packageid, 'servertype' => $module])->exists()) { return; }
            // Never clear a previously known address when an API response is incomplete.
            if ($fields['assignedips'] === '') {
                $previous = preg_split('/[\s,]+/', (string) ($service->assignedips ?? ''), -1, PREG_SPLIT_NO_EMPTY);
                $kept = array_filter($previous, fn($ip) => $ip !== $fields['dedicatedip']);
                if (count($kept) === count($previous)) { unset($fields['assignedips']); }
                else { $fields['assignedips'] = implode("\n", $kept); }
            }
            $changes = [];
            foreach ($fields as $key => $value) {
                if ((string) ($service->$key ?? '') !== $value) { $changes[$key] = $value; }
            }
            if ($changes) { Capsule::table('tblhosting')->where('id', $sid)->where('packageid', $service->packageid)->update($changes); }
        }
    }
}
