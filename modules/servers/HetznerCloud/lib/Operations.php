<?php
namespace WHMCS\Module\Server\HetznerCloud;

final class Operations
{
    public static function send($serviceId, $action, array $input, callable $send, $requestId = '', $native = false, ?array $server = null, array $nativeParams = [])
    {
        return Runtime::locked('service.' . $serviceId, function () use ($serviceId, $action, $input, $send, $requestId, $native, $server, $nativeParams) {
            $key = 'operation.' . $serviceId; $old = Runtime::read($key);
            \WhmcsProviderWaitRecoveryV1::assertNotRetired('HetznerCloud', $serviceId, $requestId);
            Runtime::assertNoPendingOperation($old);
            if ($action === 'UnsuspendAccount') { \WhmcsPaidResumeV1::beforeStart('HetznerCloud',$serviceId); }
            $fingerprint = hash('sha256', json_encode([$action, $input], JSON_THROW_ON_ERROR));
            if ($requestId !== '' && ($old['id'] ?? '') === $requestId && (($old['state'] ?? '') !== 'rejected' || ($old['fingerprint'] ?? '') !== $fingerprint)) {
                throw new \RuntimeException('This request was already recorded. Check its status before repeating it.');
            }
            if (($old['fingerprint'] ?? '') === $fingerprint && ($old['state'] ?? '') === 'success' && time() - ($old['at'] ?? 0) < 30) {
                throw new \RuntimeException('This operation just completed. Refresh before repeating it.');
            }
            $record = ['action' => $action, 'state' => 'sending', 'stage' => '', 'at' => time(), 'fingerprint' => $fingerprint,
                'id' => $requestId ?: bin2hex(random_bytes(16)), 'input' => $input,
                'account' => (int) Store::binding($serviceId)->account_id,
                'native' => $native ? NativeService::intent($serviceId, $action, $nativeParams) : []];
            if (in_array($action, ['SuspendAccount','UnsuspendAccount'], true)) { $record['server'] = (string)Store::binding($serviceId)->server_id; }
            if (Store::credentialAction($action)) { $record['credential_unknown'] = true; Runtime::write('credential.pending.' . $serviceId, []); }
            Runtime::write($key, $record);
            try {
                $data = $send();
                $providerAction = $data['action'] ?? null;
                if (is_array($providerAction)) {
                    $row = Store::binding($serviceId);
                    if (!self::ownsAction($providerAction, $row, $record, $server)
                        || !in_array($providerAction['status'] ?? '', ['success', 'error', 'running'], true)) { throw new ApiException('invalid_action_scope', 200, true); }
                    $record['server'] = (string) $row->server_id;
                    $record['provider_id'] = (int) $providerAction['id'];
                    $record['provider_command'] = (string) ($providerAction['command'] ?? '');
                    if (!$record['provider_id'] || !in_array($providerAction['status'] ?? '', ['success', 'error', 'running'], true)) { throw new ApiException('invalid_action_response', 200, true); }
                    $record['state'] = ($providerAction['status'] ?? '') === 'success' ? 'success' : (($providerAction['status'] ?? '') === 'error' ? 'rejected' : 'running');
                    $record['stage'] = $record['state'] === 'success' ? 'completed' : ($record['state'] === 'rejected' ? 'failed' : 'accepted');
                } elseif ($action === 'HostChange' && is_array($data['server'] ?? null)) {
                    Store::verifyServer(Store::binding($serviceId), $data['server']);
                    if (($data['server']['name'] ?? '') !== ($input['name'] ?? null)) { throw new ApiException('invalid_hostname_response', 200, true); }
                    $record['state'] = 'success'; $record['stage'] = 'completed';
                } elseif ($action === 'TerminateAccount' && $data === []) {
                    $record['state'] = 'running'; $record['stage'] = 'accepted';
                } else { throw new ApiException('invalid_action_response', 200, true); }
                if ($action === 'TerminateAccount' && $record['state'] === 'success') { $record['state'] = 'running'; $record['stage'] = 'accepted'; }
                if (Store::credentialAction($action)) {
                    Store::clearCredential($serviceId, $action === 'RescueEnable');
                    if ($record['state'] !== 'rejected') { Store::stageCredential($serviceId, $record, $data['root_password'] ?? null); }
                }
                self::persist($serviceId, $record);
                if (Store::credentialAction($action) && ($record['state'] !== 'success' || !empty($record['credential_unknown']))) { unset($data['root_password']); }
                NativeService::complete($serviceId, $record);
                Runtime::audit($serviceId, $action, $record['state']);
                return $data;
            } catch (\Throwable $e) {
                $record['state'] = $e instanceof ApiException && !$e->ambiguous ? 'rejected' : 'uncertain';
                if (Store::credentialAction($action)) {
                    if ($record['state'] === 'uncertain') { Store::clearCredential($serviceId, $action === 'RescueEnable'); }
                    else { unset($record['credential_unknown']); }
                }
                Runtime::write($key, $record);
                Runtime::audit($serviceId, $action, $record['state']);
                throw $e;
            }
        });
    }
    public static function poll($serviceId, $api = null)
    {
        $key = 'operation.' . $serviceId; $record = Runtime::read($key);
        $pending = in_array($record['state'] ?? '', ['running', 'sending', 'uncertain'], true);
        if ($pending && in_array($record['action'] ?? '', Firewall::actions(), true)) { return Firewall::poll($serviceId, $api); }
        if ($pending && ($record['action'] ?? '') === PrimaryIp::ACTION) {
            $row = Store::binding($serviceId);
            return PrimaryIp::poll($serviceId, $api ?: Accounts::api($row->account_id));
        }
        $lock = Runtime::lock('service.' . $serviceId);
        if ($lock === '') { return $record; }
        try {
            $record = Runtime::read($key);
            $recoveryContext = \WhmcsProviderWaitRecoveryV1::eligible($record)
                ? \WhmcsProviderWaitRecoveryV1::context('HetznerCloud', $serviceId) : null;
            if (!in_array($record['state'] ?? '', ['running', 'sending', 'uncertain'], true)) { NativeService::complete($serviceId, $record); return Runtime::read($key); }
            if (in_array($record['action'] ?? '', array_merge(Firewall::actions(), [PrimaryIp::ACTION]), true)) { return $record; }
            $row = Store::binding($serviceId); $api = $api ?: Accounts::api($row->account_id);
            if ($api->accountId !== (int) $row->account_id || (isset($record['account']) && (int) $record['account'] !== (int) $row->account_id)) { throw new ApiException('invalid_action_scope', 200); }
            if (isset($record['server']) && $record['server'] !== (string) $row->server_id) { throw new ApiException('invalid_action_scope', 200); }
            $deleting = ($record['action'] ?? '') === 'TerminateAccount';
            $boundThisPoll = false;
            if ($deleting && $row->server_id) {
                try { Store::server($api, $row, true); }
                catch (ApiException $e) {
                    if ($e->httpStatus !== 404 || $e->apiCode !== 'not_found') { throw $e; }
                    Lifecycle::terminated($serviceId);
                    return Runtime::read($key);
                }
                // A present server may have a failed delete action. Reconcile it below,
                // but only the verified 404 above can complete termination.
            }
            if (!empty($record['provider_id']) && !empty($row->server_id)) {
                try { $result = $api->request('GET', '/actions/' . (int) $record['provider_id']); }
                catch (ApiException $e) {
                    if ($e->httpStatus !== 404 || $e->apiCode !== 'not_found' || $e->ambiguous) { throw $e; }
                    $result = null;
                }
                if ($result !== null) {
                $action = $result['action'] ?? [];
                $server = null;
                if (in_array($record['action'] ?? '', ['RdnsAdd', 'RdnsEdit', 'RdnsDelete'], true)) { $server = Store::server($api, $row, true); }
                if (!self::ownsAction($action, $row, $record, $server) || (int) ($action['id'] ?? 0) !== (int) $record['provider_id']) { throw new ApiException('invalid_action_scope', 200); }
                unset($record['receipt_missing']);
                $status = $result['action']['status'] ?? '';
                if ($status === 'success') { $record['state'] = $deleting ? 'running' : 'success'; $record['stage'] = $deleting ? 'accepted' : 'completed'; }
                elseif ($status === 'error') { $record['state'] = 'rejected'; $record['stage'] = 'failed'; }
                elseif ($status === 'running') { $record['state'] = 'running'; $record['stage'] = in_array($record['action'] ?? '', ['CreateAccount', 'Rebuild'], true) ? 'installing' : 'running'; }
                else { throw new ApiException('invalid_action_response', 200); }
                } else { $record['receipt_missing'] = true; }
            } elseif (($record['action'] ?? '') === 'CreateAccount' && !$row->server_id) {
                $found = $api->all('/servers', 'servers', ['label_selector' => 'whmcs-binding=' . $row->nonce]);
                if (count($found) === 1) {
                    Lifecycle::bindCreated($row, $found[0]);
                    $boundThisPoll = true;
                    // Finding the labelled VM confirms identity, not completion of its installation.
                    $record['server'] = (string) $found[0]['id'];
                    $record['state'] = 'uncertain'; $record['stage'] = 'accepted';
                }
            }
            if (!$boundThisPoll && !empty($row->server_id) && (empty($record['provider_id']) || !empty($record['receipt_missing']))
                && in_array($record['state'] ?? '', ['running', 'sending', 'uncertain'], true)) {
                $server = Store::server($api, $row, true);
                if (($record['action'] ?? '') === 'HostChange' && ($server['name'] ?? '') === ($record['input']['name'] ?? null)) {
                    \WHMCS\Database\Capsule::table('tblhosting')->where('id', $serviceId)->update(['domain' => $server['name']]);
                    $record['state'] = 'success'; $record['stage'] = 'completed'; Runtime::write($key, $record); return $record;
                }
                $actions = $api->all('/servers/' . $row->server_id . '/actions', 'actions');
                $ipId = self::primaryIp($record, $server);
                if ($ipId) { $actions = array_merge($actions, $api->all('/primary_ips/' . $ipId . '/actions', 'actions')); }
                $actions = array_values(array_column($actions, null, 'id'));
                $command = Lifecycle::command($record['action'] ?? '');
                $aliases = array_filter([$command, str_replace('_server', '_resource', $command)]);
                $matches = array_values(array_filter($actions, function ($a) use ($record, $aliases, $row, $server) {
                    $started = strtotime($a['started'] ?? '');
                    return self::ownsAction($a, $row, $record, $server) && in_array($a['command'] ?? '', $aliases, true)
                        && in_array($a['status'] ?? '', ['success', 'error', 'running'], true)
                        && $started >= (int) $record['at'] - 2 && $started <= (int) $record['at'] + 120;
                }));
                if (count($matches) === 1) {
                    unset($record['receipt_missing']);
                    $record['provider_id'] = (int) $matches[0]['id'];
                    $record['state'] = $matches[0]['status'] === 'success' && !$deleting ? 'success' : ($matches[0]['status'] === 'error' ? 'rejected' : 'running');
                    $record['stage'] = $record['state'] === 'success' ? 'completed' : ($record['state'] === 'rejected' ? 'failed' : 'accepted');
                    if ($record['state'] !== 'rejected' && Store::credentialAction($record['action'])) {
                        Store::clearCredential($serviceId, $record['action'] === 'RescueEnable');
                        $record['credential_unknown'] = true;
                    }
                }
                if (!$matches) {
                    $idle = ($server['locked'] ?? null) === false && in_array($server['status'] ?? '', ['running', 'off'], true);
                    foreach ($actions as $a) {
                        if (!in_array($a['status'] ?? '', ['success', 'error'], true)) { $idle = false; }
                    }
                    $powerTarget = ['SuspendAccount' => 'off', 'AjaxStop' => 'off', 'AjaxPowerOff' => 'off',
                        'UnsuspendAccount' => 'running', 'AjaxStart' => 'running'][$record['action'] ?? ''] ?? null;
                    if (\WhmcsPaidResumeV1::obsoleteStop('HetznerCloud',$serviceId,$record,
                        ($server['status'] ?? '') === 'off' ? 'stopped' : 'running',$idle)) { return Runtime::read($key); }
                    if ($idle && $powerTarget !== null && ($server['status'] ?? '') === $powerTarget) {
                        $record['state'] = 'success'; $record['stage'] = 'completed';
                        $record['completion_evidence'] = 'fresh_unlocked_power_state';
                    }
                    if ($recoveryContext) {
                    Runtime::write($key, $record);
                    $record = \WhmcsProviderWaitRecoveryV1::observe('HetznerCloud', $serviceId, $record, $recoveryContext, $idle,
                        ['server' => (string) $row->server_id, 'power' => $server['status'] ?? '', 'image' => $server['image']['id'] ?? null,
                            'created' => $server['created'] ?? '']);
                    }
                }
            }
            self::persist($serviceId, $record);
            NativeService::complete($serviceId, $record);
            if (in_array($record['state'] ?? '', ['success', 'rejected'], true)) { Store::invalidateServer($row); }
            return $record;
        } catch (ApiException $e) {
            \WhmcsProviderWaitRecoveryV1::reset('HetznerCloud', $serviceId);
            return $record;
        } catch (\Throwable $e) {
            \WhmcsProviderWaitRecoveryV1::reset('HetznerCloud', $serviceId);
            throw $e;
        } finally { Runtime::unlock($lock); }
    }
    private static function primaryIp(array $record, array $server)
    {
        if (!in_array($record['action'] ?? '', ['RdnsAdd', 'RdnsEdit', 'RdnsDelete'], true)
            || !ServicePanel::ownsIp($server, $record['input']['ip'] ?? '')) { return 0; }
        $family = ($record['input']['ip'] ?? '') === ($server['public_net']['ipv4']['ip'] ?? null) ? 'ipv4' : 'ipv6';
        return (int) ($server['public_net'][$family]['id'] ?? 0);
    }
    private static function persist($sid, array &$record)
    {
        \WHMCS\Database\Capsule::connection()->transaction(function () use ($sid, &$record) {
            Store::settleCredential($sid, $record);
            if (($record['action'] ?? '') === 'RescueDisable' && ($record['state'] ?? '') === 'success') { Store::clearCredential($sid, true); }
            Runtime::write('operation.' . $sid, $record);
        });
    }
    private static function ownsAction(array $action, $row, array $record, $server)
    {
        $command = Lifecycle::command($record['action'] ?? '');
        if (!is_int($action['id'] ?? null) || $action['id'] < 1 || !$command
            || !in_array($action['command'] ?? '', [$command, str_replace('_server', '_resource', $command)], true)) { return false; }
        $owned = false;
        foreach ($action['resources'] ?? [] as $resource) {
            if (($resource['type'] ?? '') === 'server') {
                if ((int) ($resource['id'] ?? 0) !== (int) $row->server_id) { return false; }
                $owned = true;
            }
            // PTR actions can reference only the Primary IP, not its assigned server.
            if (($resource['type'] ?? '') === 'primary_ip' && ($action['command'] ?? '') === 'change_dns_ptr'
                && is_array($server) && self::primaryIp($record, $server) > 0
                && (int) ($resource['id'] ?? 0) === self::primaryIp($record, $server)) { $owned = true; }
        }
        return $owned;
    }
}
