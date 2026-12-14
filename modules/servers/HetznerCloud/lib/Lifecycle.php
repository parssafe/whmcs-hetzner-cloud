<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class Lifecycle
{
    public static function command($action)
    {
        return ['CreateAccount' => 'create_server', 'TerminateAccount' => 'delete_server',
            'AjaxStart' => 'start_server', 'AjaxRestart' => 'reboot_server', 'AjaxStop' => 'shutdown_server',
            'AjaxPowerOff' => 'stop_server', 'SuspendAccount' => 'stop_server', 'UnsuspendAccount' => 'start_server',
            'Rebuild' => 'rebuild_server', 'IsoMount' => 'attach_iso', 'IsoUnmount' => 'detach_iso',
            'RescueEnable' => 'enable_rescue', 'RescueDisable' => 'disable_rescue',
            'AjaxPassChange' => 'reset_password', 'ChangePassword' => 'reset_password', 'ChangePackage' => 'change_server_type',
            'RdnsAdd' => 'change_dns_ptr', 'RdnsEdit' => 'change_dns_ptr', 'RdnsDelete' => 'change_dns_ptr'][$action] ?? '';
    }
    public static function create(array $params, $api = null)
    {
        $sid = (int) $params['serviceid']; $pid = (int) ($params['pid'] ?? $params['packageid']);
        $existing = Capsule::table('mod_hetznercloud_services')->where('service_id', $sid)->first();
        if ($existing && $existing->terminated) { throw new \RuntimeException('This binding was terminated. Create a new WHMCS service instead of reusing its VM identity.'); }
        if ($existing && $existing->server_id) {
            $boundApi = $api ?: Accounts::api($existing->account_id);
            self::confirmCreate($sid, $boundApi);
            $server = Store::server($boundApi, $existing, true); self::prepareIps($boundApi, $existing, $server);
            return 'success';
        }
        $config = Runtime::read('product.' . $pid); $settings = Runtime::read('settings');
        $account = $existing ? (int) $existing->account_id : ((int) ($config['account'] ?? 0) ?: Accounts::defaultId());
        $api = $api ?: Accounts::api($account, true);
        $type = Catalog::find($api, 'types', $config['type'] ?? '', true);
        $location = self::option($params, 'Location', $config['location'] ?? '');
        $locations = Catalog::locations($type);
        if (empty($locations[$location]['available'])) { throw new \RuntimeException('This plan is not currently available in the selected location.'); }
        $image = Catalog::find($api, 'images', self::option($params, 'OS Image', $settings['default_image'] ?? ''), true);
        if (!Catalog::imageAllowed($image, $type)) { throw new \RuntimeException('The OS image is not compatible with this plan.'); }
        $hostname = \HetznerCloud_provisioningHostname(($params['domain'] ?? '') ?: (($settings['hostname_prefix'] ?? 'cloud') . '-' . $sid));
        $ipv4 = (string) self::option($params, 'IPv4', '1') === '1';
        Runtime::locked('binding.' . $sid, function () use ($sid, $account, $existing) {
            if (!$existing) {
                Capsule::table('mod_hetznercloud_services')->insert(['service_id' => $sid, 'account_id' => $account,
                    'nonce' => bin2hex(random_bytes(16)), 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            } elseif ($existing->terminated || (int) $existing->account_id !== $account) {
                throw new \RuntimeException('This service already has an account binding. Reconcile it before provisioning.');
            }
        });
        $row = Store::binding($sid);
        Operations::poll($sid, $api); Runtime::assertNoPendingOperation(Runtime::read('operation.' . $sid));
        $row = Store::binding($sid);
        if ($row->server_id) { return 'success'; }
        $body = ['name' => $hostname, 'server_type' => (string) $type['id'], 'image' => (string) $image['id'],
            'location' => $location, 'labels' => Store::labels($row), 'start_after_create' => true,
            'public_net' => ['enable_ipv4' => $ipv4, 'enable_ipv6' => true]];
        $keys = Capsule::table('mod_hetznercloud_ssh')->where('client_id', (int) $params['userid'])->get();
        if (count($keys)) {
            $providerKeys = $api->all('/ssh_keys', 'ssh_keys'); $ids = [];
            foreach ($keys as $key) {
                $parsed = Runtime::parsePublicKey($key->public_key); $found = null;
                foreach ($providerKeys as $candidate) { if (($candidate['public_key'] ?? '') === $parsed['public_key']) { $found = $candidate; break; } }
                if (!$found) { $found = $api->request('POST', '/ssh_keys', ['name' => 'whmcs-' . $params['userid'] . '-' . substr(hash('sha256', $parsed['public_key']), 0, 16), 'public_key' => $parsed['public_key']])['ssh_key']; }
                $ids[] = (string) $found['id'];
            }
            $body['ssh_keys'] = $ids;
        }
        $data = Runtime::mutation($sid, 'CreateAccount', [$type['id'], $location, $image['id'], $ipv4], function () use ($api, $body, $row) {
            $data = $api->request('POST', '/servers', $body);
            if (empty($data['server']['id'])) { throw new ApiException('missing_server_id', 201, true); }
            self::bindCreated($row, $data['server']);
            return $data;
        }, true);
        self::prepareIps($api, Store::binding($sid), $data['server']);
        self::confirmCreate($sid, $api);
        return 'success';
    }
    private static function confirmCreate($sid, $api)
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $record = Operations::poll($sid, $api);
            if (($record['action'] ?? '') !== 'CreateAccount' || ($record['state'] ?? '') === 'success') { return; }
            if (($record['state'] ?? '') === 'rejected') { throw new \RuntimeException('The provider rejected provisioning. The existing VM binding was preserved.'); }
            sleep(1);
        }
        throw new \RuntimeException('Provisioning was accepted but is not yet confirmed. Check status; no duplicate VM will be created.');
    }
    public static function bindCreated($row, array $server)
    {
        $row->server_id = $server['id'] ?? 0; Store::verifyServer($row, $server);
        Capsule::connection()->transaction(function () use ($row, $server) {
            Capsule::table('mod_hetznercloud_services')->where('service_id', $row->service_id)->whereNull('server_id')
                ->update(['server_id' => $row->server_id, 'owned_ips' => json_encode(array_values(array_filter([
                    $server['public_net']['ipv4']['id'] ?? null, $server['public_net']['ipv6']['id'] ?? null]))), 'updated_at' => date('Y-m-d H:i:s')]);
            Capsule::table('tblhosting')->where('id', $row->service_id)->update(['domain' => $server['name']]);
            Network::sync($row->service_id, $server);
            NativeService::mirror($row->service_id);
        });
    }
    public static function prepareIps($api, $row, array $server)
    {
        if ($api->accountId !== (int) $row->account_id) { throw new \RuntimeException('Service account binding mismatch.'); }
        Store::verifyServer($row, $server);
        $owned = json_decode($row->owned_ips ?? '[]', true) ?: [];
        foreach ($owned as $id) {
            try { $ip = $api->request('GET', '/primary_ips/' . (int) $id)['primary_ip'] ?? []; }
            catch (ApiException $e) {
                if ($e->httpStatus === 404 && $e->apiCode === 'not_found') { continue; }
                throw $e;
            }
            if ((int) ($ip['assignee_id'] ?? 0) !== (int) $row->server_id || ($ip['assignee_type'] ?? '') !== 'server') {
                throw new \RuntimeException('A managed Primary IP is not assigned to this service.');
            }
            if (empty($ip['auto_delete'])) { $api->request('PUT', '/primary_ips/' . (int) $id, ['auto_delete' => true]); }
        }
    }
    public static function run(array $params, $action, $api = null)
    {
        NativeService::assertPower($params, $action);
        $old = Capsule::table('mod_hetznercloud_services')->where('service_id', (int) $params['serviceid'])->first();
        if ($action === 'TerminateAccount' && $old && $old->terminated) { return 'success'; }
        $sid = (int) $params['serviceid']; $row = Store::binding($sid); $api = $api ?: Accounts::api($row->account_id);
        if ($action === 'TerminateAccount' && self::reconcileMissing($sid, $api)) { return 'success'; }
        Operations::poll($sid, $api);
        if ($action === 'TerminateAccount' && Capsule::table('mod_hetznercloud_services')->where('service_id', $sid)->value('terminated')) { return 'success'; }
        try { $server = Store::server($api, $row, true); }
        catch (ApiException $e) {
            $previous = Runtime::read('operation.' . $sid);
            if ($action === 'TerminateAccount' && ($previous['action'] ?? '') === $action && $e->httpStatus === 404 && $e->apiCode === 'not_found') {
                self::terminated($sid); return 'success';
            }
            throw $e;
        }
        $path = '/servers/' . $row->server_id;
        if ($action === 'UnsuspendAccount' && !empty(Runtime::notifications()['auto_suspend']) && ServicePanel::summary($server)['percent'] >= 100) {
            throw new \RuntimeException('The outbound traffic quota is exhausted. Power-on is blocked until the quota resets.');
        }
        $journal = Runtime::read('operation.' . $sid);
        if (in_array($action, ['SuspendAccount', 'UnsuspendAccount'], true)) {
            Runtime::assertNoPendingOperation($journal);
            if (($journal['action'] ?? '') === $action && ($journal['state'] ?? '') === 'success') {
                NativeService::assertPowerRequest($sid, $action);
            }
            $target = $action === 'SuspendAccount' ? 'off' : 'running';
            if (($server['status'] ?? '') === $target) { return 'success'; }
        }
        if ($action === 'ChangePackage' && ($journal['action'] ?? '') === 'ChangePackage') {
            $target = Runtime::read('product.' . (int) ($params['pid'] ?? $params['packageid']))['type'] ?? 0;
            if ((int) ($journal['input']['server_type'] ?? 0) === (int) $target && ($journal['state'] ?? '') === 'success'
                && (int) $server['server_type']['id'] === (int) $target) { return 'success'; }
        }
        if ($action === 'TerminateAccount') {
            if (!empty($server['protection']['delete'])) { throw new \RuntimeException('Server deletion protection is enabled.'); }
            self::prepareIps($api, $row, $server);
            Runtime::mutation($sid, $action, [], function () use ($api, $path) { return $api->request('DELETE', $path); }, true);
            for ($attempt = 0; $attempt < 10; $attempt++) {
                try { $api->request('GET', $path); }
                catch (ApiException $e) {
                    if ($e->httpStatus === 404 && $e->apiCode === 'not_found') {
                        self::terminated($sid);
                        return 'success';
                    }
                    throw $e;
                }
                sleep(1);
            }
            throw new \RuntimeException('Deletion was accepted but is not yet confirmed. Verify the operation before retrying.');
        }
        if ($action === 'ChangePackage') {
            $config = Runtime::read('product.' . (int) ($params['pid'] ?? $params['packageid']));
            $type = Catalog::find($api, 'types', $config['type'] ?? '', true);
            self::validateResize($server, $type);
            $body = ['server_type' => (string) $type['id'], 'upgrade_disk' => false]; $command = 'change_type';
        } else {
            $command = ['SuspendAccount' => 'poweroff', 'UnsuspendAccount' => 'poweron', 'ChangePassword' => 'reset_password'][$action] ?? '';
            if (!$command) { throw new \RuntimeException('Unsupported module operation.'); }
            $body = [];
        }
        Runtime::mutation($sid, $action, $body, function () use ($api, $path, $command, $body) { return $api->request('POST', $path . '/actions/' . $command, $body); }, true, null, $params);
        Store::invalidateServer($row);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $journal = Operations::poll($sid, $api);
            if (($journal['state'] ?? '') === 'success') {
                $current = Store::server($api, $row, true);
                if ($action === 'ChangePackage' && (int) $current['server_type']['id'] !== (int) $type['id']) { throw new \RuntimeException('The provider action finished but the new plan was not verified.'); }
                NativeService::assertPowerCompletion($sid, $action);
                return 'success';
            }
            if (($journal['state'] ?? '') === 'rejected') { throw new \RuntimeException('Hetzner rejected this operation. No completed result was reported to WHMCS.'); }
            sleep(1);
        }
        throw new \RuntimeException('Operation accepted but not yet completed. Verify its status before retrying; the API request will not be repeated automatically.');
    }
    public static function validateResize(array $server, array $type)
    {
        if (($server['status'] ?? '') !== 'off') { throw new \RuntimeException('Power off this server before changing its plan. No resize request was sent.'); }
        if ($type['architecture'] !== $server['server_type']['architecture'] || $type['storage_type'] !== $server['server_type']['storage_type']
            || $type['disk'] < ($server['primary_disk_size'] ?? $server['server_type']['disk'])) {
            throw new \RuntimeException('This plan is not compatible with the existing architecture, storage type or disk size.');
        }
        $location = $server['location']['name'] ?? $server['datacenter']['location']['name'] ?? '';
        if (empty(Catalog::locations($type)[$location]['available'])) { throw new \RuntimeException('The target plan is not available in this server location.'); }
    }
    public static function terminated($sid)
    {
        Runtime::write('credential.pending.' . $sid, []);
        Capsule::table('mod_hetznercloud_services')->where('service_id', $sid)->update(['terminated' => true, 'credential' => null, 'rescue_credential' => null]);
        Capsule::table('tblhosting')->where('id', $sid)->update(['password' => '']);
        $journal = Runtime::read('operation.' . $sid); $journal['state'] = 'success'; $journal['stage'] = 'completed'; Runtime::write('operation.' . $sid, $journal);
        NativeService::complete($sid, $journal);
    }
    private static function reconcileMissing($sid, $api)
    {
        return Runtime::locked('service.' . $sid, function () use ($sid, $api) {
            $row = Store::binding($sid);
            try { Store::server($api, $row, true); return false; }
            catch (ApiException $e) {
                if ($e->httpStatus !== 404 || $e->apiCode !== 'not_found') { throw $e; }
            }
            $previous = Runtime::read('operation.' . $sid);
            if (($previous['action'] ?? '') === 'CreateAccount' && in_array($previous['state'] ?? '', ['sending', 'running', 'uncertain'], true)) {
                throw new \RuntimeException('Provisioning is not yet confirmed. Server absence cannot retire a pending creation.');
            }
            // Only the bound server GET may prove absence, never a missing action or IP.
            $record = ['action' => 'TerminateAccount', 'state' => 'success', 'stage' => 'completed', 'at' => time(),
                'id' => bin2hex(random_bytes(16)), 'account' => (int) $row->account_id, 'server' => (string) $row->server_id,
                'native' => NativeService::intent($sid, 'TerminateAccount'), 'absence_verified' => true];
            Capsule::connection()->transaction(function () use ($sid, $record, $row) {
                $current = Capsule::table('mod_hetznercloud_services')->where('service_id', $sid)->lockForUpdate()->first();
                if (!$current || $current->terminated || (int) $current->account_id !== (int) $row->account_id
                    || (string) $current->server_id !== (string) $row->server_id || $current->nonce !== $row->nonce) {
                    throw new \RuntimeException('Termination binding changed. Existing records were preserved.');
                }
                Runtime::write('operation.' . $sid, $record);
                self::terminated($sid);
                Store::invalidateServer($row);
            });
            Runtime::audit($sid, 'TerminateAccount', 'absence_verified');
            return true;
        });
    }
    public static function option(array $params, $key, $default)
    {
        foreach ($params['configoptions'] ?? [] as $name => $value) {
            if (explode('|', (string) $name, 2)[0] === $key) { return explode('|', (string) $value, 2)[0]; }
        }
        return $default;
    }
}
