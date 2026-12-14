<?php
use WHMCS\Database\Capsule;
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsProviderWaitRecoveryV1', false)) {
    /** Retire an obsolete local wait, never assert success or replay its provider request. */
    final class WhmcsProviderWaitRecoveryV1
    {
        public static function eligible(array $record)
        {
            return in_array($record['action'] ?? '', ['Rebuild', 'AjaxRestart', 'AjaxPassChange', 'ChangePassword',
                    'AjaxStart', 'AjaxStop', 'AjaxPowerOff', 'HostChange'], true)
                && (in_array($record['state'] ?? '', ['sending', 'running', 'uncertain'], true)
                    || (($record['action'] ?? '') === 'Rebuild' && ($record['state'] ?? '') === 'success'
                        && in_array($record['stage'] ?? '', ['accepted', 'installing'], true)))
                && (int) ($record['at'] ?? 0) > 0 && (int) $record['at'] <= time() - 1800;
        }
        private static function runtime($module)
        {
            if (!in_array($module, ['OneCloud', 'HetznerCloud', 'NetlenVps'], true)) { throw new RuntimeException('Unknown provider.'); }
            return 'WHMCS\\Module\\Server\\' . $module . '\\Runtime';
        }
        public static function context($module, $sid, $locked = false)
        {
            $runtime = self::runtime($module);
            $query = Capsule::table('tblhosting')->where('id', $sid);
            if ($locked) { $query->lockForUpdate(); }
            $service = $query->first();
            if (!$service || !in_array($service->domainstatus, ['Active', 'Suspended'], true)) { return null; }
            $product = Capsule::table('tblproducts')->where('id', $service->packageid);
            if ($locked) { $product->lockForUpdate(); }
            if ($product->value('servertype') !== $module) { return null; }
            if ($locked) {
                $prefix = $module === 'OneCloud' ? 'OneCloudV4.' : $module . 'V1.';
                Capsule::table('tblconfiguration')->where('setting', $prefix . 'operation.' . $sid)->lockForUpdate()->first();
            }
            if ($module === 'OneCloud') {
                if ($locked) {
                    Capsule::table('tblconfiguration')->where('setting', 'OneCloudV4.binding.' . $sid)->lockForUpdate()->first();
                    Capsule::table('tblcustomfieldsvalues')->where('relid', $sid)->lockForUpdate()->get();
                }
                $params = ['serviceid' => $sid, 'pid' => $service->packageid];
                $accounts = 'WHMCS\\Module\\Server\\OneCloud\\Accounts';
                $binding = ['account' => $accounts::serviceAccount($params), 'server' => \OneCloud_serviceVmId($params),
                    'saved' => $runtime::read('binding.' . $sid)];
            } else {
                $query = Capsule::table('mod_' . strtolower($module) . '_services')->where('service_id', $sid);
                if ($locked) { $query->lockForUpdate(); }
                $row = $query->first();
                if (!$row || $row->terminated) { return null; }
                $binding = ['account' => (string) $row->account_id, 'server' => (string) $row->server_id, 'nonce' => $row->nonce ?? ''];
            }
            if ($binding['server'] === '') { return null; }
            return ['client' => (int) $service->userid, 'product' => (int) $service->packageid,
                'status' => $service->domainstatus, 'binding' => $binding];
        }
        public static function assertNotRetired($module, $sid, $requestId)
        {
            if (!is_string($requestId) || $requestId === '') { return; }
            $runtime = self::runtime($module);
            if ($runtime::read('wait.retired.' . (int) $sid . '.' . hash('sha256', $requestId))) {
                throw new RuntimeException('This request was already retired. Refresh before starting a new operation.');
            }
        }
        public static function reset($module, $sid)
        {
            $runtime = self::runtime($module);
            if ($runtime::read('wait.observation.' . $sid)) { $runtime::write('wait.observation.' . $sid, []); }
        }
        /** The provider-specific caller holds its operation lock and supplies fresh authenticated evidence. */
        public static function observe($module, $sid, array $record, ?array $context, $stable, array $evidence)
        {
            $runtime = self::runtime($module);
            if (!self::eligible($record) || !$context) { return $record; }
            if (!$stable) { self::reset($module, $sid); return $record; }
            if (self::context($module, $sid) !== $context || $runtime::read('operation.' . $sid) !== $record) { return $record; }
            foreach (['account', 'server', 'vm'] as $field) {
                $expected = $context['binding'][$field === 'vm' ? 'server' : $field];
                if (isset($record[$field]) && $record[$field] !== '' && (string) $record[$field] !== (string) $expected) { return $record; }
            }
            $fingerprint = hash('sha256', json_encode([$record, $context, $evidence], JSON_THROW_ON_ERROR));
            $key = 'wait.observation.' . $sid; $previous = $runtime::read($key); $now = time();
            if (($previous['fingerprint'] ?? '') !== $fingerprint || (int) ($previous['last'] ?? 0) < $now - 3600
                || (int) ($previous['first'] ?? 0) > $now || (int) ($previous['first'] ?? 0) <= 0) {
                $runtime::write($key, ['fingerprint' => $fingerprint, 'first' => $now, 'last' => $now]);
                return $record;
            }
            if ($now - (int) $previous['first'] < 60) { return $record; }
            $closed = Capsule::connection()->transaction(function () use ($module, $sid, $runtime, $record, $context, $evidence, $key, $now) {
                if (self::context($module, $sid, true) !== $context || $runtime::read('operation.' . $sid) !== $record) {
                    throw new RuntimeException('Recovery observation became stale. Existing records were preserved.');
                }
                $archive = $runtime::read('wait.archive.' . $sid);
                $archive[] = ['operation' => $record, 'at' => $now, 'evidence' => $evidence, 'outcome' => 'unconfirmed'];
                $archive = array_slice($archive, -8);
                while (count($archive) > 1 && strlen(json_encode($archive, JSON_THROW_ON_ERROR)) > 50000) { array_shift($archive); }
                $runtime::write('wait.archive.' . $sid, $archive);
                $requestId = $module === 'NetlenVps' ? ($record['request_id'] ?? '') : ($record['id'] ?? '');
                if ($requestId !== '') { $runtime::write('wait.retired.' . $sid . '.' . hash('sha256', $requestId), ['at' => $now]); }
                $credentials = in_array($record['action'], ['Rebuild', 'AjaxPassChange', 'ChangePassword'], true);
                if ($credentials) {
                    if ($module === 'OneCloud') { $runtime::write('credential.' . $sid, ['unverified' => true, 'at' => $now]); }
                    else {
                        $changes = ['credential' => null];
                        if ($module === 'NetlenVps') { $changes['pending_credential'] = null; }
                        else { $runtime::write('credential.pending.' . $sid, []); }
                        Capsule::table('mod_' . strtolower($module) . '_services')->where('service_id', $sid)->update($changes);
                    }
                    Capsule::table('tblhosting')->where('id', $sid)->update(['password' => '']);
                }
                $closed = ['action' => 'OperationRecovery', 'state' => 'success', 'stage' => 'recovered', 'at' => $now,
                    'id' => $module === 'NetlenVps' ? '' : $requestId, 'request_id' => $requestId,
                    'previous_action' => $record['action'], 'outcome' => 'unconfirmed', 'credentials_cleared' => $credentials,
                    'account' => $context['binding']['account'], 'server' => $context['binding']['server']];
                $runtime::write('operation.' . $sid, $closed); $runtime::write($key, []);
                return $closed;
            });
            $runtime::audit($sid, 'OperationRecovery', 'idle_verified_previous_outcome_unconfirmed');
            return $closed;
        }
    }
}
