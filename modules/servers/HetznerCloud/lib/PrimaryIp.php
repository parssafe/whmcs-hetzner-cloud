<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

/** Resumable IPv4 replacement. Keep the original IP until the new assignment is verified. */
final class PrimaryIp
{
    const ACTION = 'ChangePrimaryIpv4';

    public static function begin(array $params, $api, $requestId, $expectedId)
    {
        $sid = (int) $params['serviceid'];
        Runtime::locked('service.' . $sid, function () use ($params, $api, $sid, $requestId, $expectedId) {
            $previous = Runtime::read('operation.' . $sid);
            Runtime::assertNoPendingOperation($previous);
            if (!is_string($requestId) || !preg_match('/^[a-f0-9]{24,64}$/D', $requestId) || ($previous['id'] ?? '') === $requestId) { throw new \RuntimeException('Refresh before submitting a new IP replacement.'); }
            $row = Store::binding($sid); $server = Store::server($api, $row, true);
            if (($server['status'] ?? '') !== 'off' || !empty($server['locked'])) { throw new \RuntimeException('Power off the server before replacing its Primary IPv4.'); }
            if (ServicePanel::blockedFamilies($server)) { throw new \RuntimeException('IP replacement is not allowed while Hetzner has blocked this server network.'); }
            $id = (int) ($server['public_net']['ipv4']['id'] ?? 0);
            $owned = self::owned($row);
            if (!$id || $id !== (int) $expectedId || !in_array($id, $owned, true)) { throw new \RuntimeException('The current Primary IPv4 is not the verified module-managed IP. Refresh the network view.'); }
            $ip = $api->request('GET', '/primary_ips/' . $id)['primary_ip'] ?? [];
            $location = $server['location']['name'] ?? '';
            self::original($ip, $row, $id, $location);
            if (!empty($ip['protection']['delete'])) { throw new \RuntimeException('Primary IPv4 deletion protection is enabled. No replacement was created.'); }
            $after = self::availableAfter($sid);
            if (empty($_SESSION['adminid']) && $after > time()) { throw new \RuntimeException('The free IPv4 replacement cooldown has not ended.'); }
            $record = ['action' => self::ACTION, 'state' => 'running', 'stage' => 'create_ready', 'at' => time(),
                'id' => $requestId, 'old_ip' => $id, 'old_address' => $ip['ip'], 'new_ip' => 0, 'location' => $location];
            Runtime::write('operation.' . $sid, $record);
            Runtime::audit($sid, self::ACTION, 'started');
        });
        return self::poll($sid, $api);
    }

    public static function availableAfter($sid)
    {
        $hours = max(1, min(720, (int) (Runtime::read('settings')['ipv4_change_hours'] ?? 24)));
        $last = (int) (Runtime::read('ipv4.changed.' . (int) $sid)['at'] ?? 0);
        return $last ? $last + $hours * 3600 : 0;
    }

    public static function retryRejectedRollback($sid, $requestId = null)
    {
        Runtime::locked('service.' . (int) $sid, function () use ($sid, $requestId) {
            $r = Runtime::read('operation.' . (int) $sid);
            if ($requestId !== null && ($r['id'] ?? '') !== $requestId) { return; }
            if (($r['action'] ?? '') === self::ACTION && ($r['stage'] ?? '') === 'rolling_back' && !empty($r['rollback_rejected'])) {
                unset($r['rollback_rejected'], $r['failure_code']); $r['stage'] = 'rollback_ready'; $r['state'] = 'running';
                Runtime::write('operation.' . (int) $sid, $r);
            }
        });
    }

    public static function poll($sid, $api)
    {
        $record = Runtime::read('operation.' . $sid);
        $lock = Runtime::lock('service.' . $sid);
        if ($lock === '') { return $record; }
        try {
            $record = Runtime::read('operation.' . $sid); $row = Store::binding($sid);
            for ($step = 0; $step < 6 && $record['action'] === self::ACTION && in_array($record['state'], ['running', 'uncertain'], true); $step++) {
                if (!self::advance($api, $row, $record)) { break; }
            }
            return $record;
        } catch (\Throwable $e) {
            // A failed read is not evidence that a mutation failed. Retain its journal.
            $record = Runtime::read('operation.' . $sid);
            $codes = ['Original Primary IPv4 ownership could not be verified.' => 'original_ip_scope',
                'Replacement Primary IPv4 identity could not be verified.' => 'replacement_ip_scope',
                'Replacement IP ownership labels do not match.' => 'replacement_ip_labels',
                'Primary IPv4 changed outside this operation.' => 'external_ip_change',
                'IP action ownership mismatch.' => 'ip_action_scope'];
            $record['verification_code'] = $e instanceof ApiException ? $e->apiCode : ($codes[$e->getMessage()] ?? ($e instanceof \ErrorException ? 'php_warning_' . $e->getLine() : 'ip_verification_failed'));
            Runtime::write('operation.' . $sid, $record);
            Runtime::audit($sid, self::ACTION, 'verification_pending');
            return Runtime::read('operation.' . $sid);
        } finally { Runtime::unlock($lock); }
    }

    private static function advance($api, $row, array &$r)
    {
        $server = Store::server($api, $row, true);
        $assigned = (int) ($server['public_net']['ipv4']['id'] ?? 0);
        $stage = $r['stage'];
        if (!in_array($assigned, [0, (int) $r['old_ip'], (int) $r['new_ip']], true)) { throw new \RuntimeException('Primary IPv4 changed outside this operation.'); }
        if ($stage === 'create_ready' || $stage === 'creating') {
            if ($assigned !== (int) $r['old_ip'] || $server['status'] !== 'off' || $server['locked'] || ServicePanel::blockedFamilies($server)) { return false; }
            if ($stage === 'creating') {
                $items = $api->all('/primary_ips', 'primary_ips', ['label_selector' => 'whmcs-ip-change=' . $r['id']]);
                if (count($items) !== 1) { return false; }
                $ip = $items[0];
            } else {
                $ip = self::send($api, $row, $r, 'creating', '/primary_ips', [
                    'name' => 'whmcs-ip-' . $row->service_id . '-' . substr($r['id'], 0, 12), 'type' => 'ipv4',
                    'location' => $r['location'], 'auto_delete' => true, 'labels' => self::labels($row, $r)]);
                if ($ip === null) { return false; }
                $ip = $ip['primary_ip'] ?? [];
            }
            self::replacement($ip, $row, $r);
            if (!empty($ip['assignee_id']) || $ip['ip'] === $r['old_address']) { throw new \RuntimeException('Replacement IP allocation was not verified.'); }
            $r['new_ip'] = (int) $ip['id'];
            $owned = array_values(array_unique(array_merge(self::owned(Store::binding($row->service_id)), [$r['new_ip']])));
            Capsule::table('mod_hetznercloud_services')->where('service_id', $row->service_id)->update(['owned_ips' => json_encode($owned)]);
            self::stage($row, $r, 'unassign_ready'); return true;
        }
        if ($stage === 'unassign_ready' || $stage === 'unassigning') {
            if ($stage === 'unassign_ready' && ServicePanel::blockedFamilies($server)) { self::stage($row, $r, 'cleanup_new_ready'); return true; }
            if (!$assigned) {
                $old = self::get($api, $r['old_ip']); self::original($old, $row, $r['old_ip'], $r['location'], false);
                if (!empty($old['assignee_id']) || $server['locked']) { return false; }
                if ($stage === 'unassigning' && !self::finishedAction($api, $row, $r)) { return false; }
                self::stage($row, $r, 'assign_ready'); return true;
            }
            if ($assigned !== (int) $r['old_ip'] || $server['status'] !== 'off' || $server['locked']) { return false; }
            if ($stage === 'unassigning') { return self::failedAction($api, $row, $r, 'cleanup_new_ready'); }
            self::original(self::get($api, $r['old_ip']), $row, $r['old_ip'], $r['location']);
            self::send($api, $row, $r, 'unassigning', '/primary_ips/' . $r['old_ip'] . '/actions/unassign'); return false;
        }
        if (in_array($stage, ['assign_ready', 'assigning', 'rollback_ready', 'rolling_back'], true)) {
            $rollback = in_array($stage, ['rollback_ready', 'rolling_back'], true);
            $target = (int) $r[$rollback ? 'old_ip' : 'new_ip'];
            if ($assigned === $target) {
                $ip = self::get($api, $target);
                if ($rollback) { self::original($ip, $row, $target, $r['location']); }
                else { self::replacement($ip, $row, $r); }
                if ((int) ($ip['assignee_id'] ?? 0) !== (int) $row->server_id || ($ip['assignee_type'] ?? '') !== 'server' || $server['locked']) { return false; }
                if (in_array($stage, ['assigning', 'rolling_back'], true) && !self::finishedAction($api, $row, $r)) { return false; }
                Capsule::table('tblhosting')->where('id', $row->service_id)->update(['dedicatedip' => $ip['ip']]);
                self::stage($row, $r, $rollback ? 'cleanup_new_ready' : 'cleanup_old_ready'); return true;
            }
            if ($assigned || $server['status'] !== 'off' || $server['locked']) { return false; }
            if (in_array($stage, ['assigning', 'rolling_back'], true)) {
                return self::failedAction($api, $row, $r, $rollback ? '' : 'rollback_ready');
            }
            $ip = self::get($api, $target);
            if ($rollback) { self::original($ip, $row, $target, $r['location'], false); }
            else { self::replacement($ip, $row, $r); }
            if (!empty($ip['assignee_id'])) { throw new \RuntimeException('The replacement IP is not assignable.'); }
            if (!$rollback && (!empty($ip['blocked']) || !empty(self::get($api, $r['old_ip'])['blocked']))) { self::stage($row, $r, 'rollback_ready'); return true; }
            self::send($api, $row, $r, $rollback ? 'rolling_back' : 'assigning', '/primary_ips/' . $target . '/actions/assign',
                ['assignee_type' => 'server', 'assignee_id' => (int) $row->server_id]); return false;
        }
        if (in_array($stage, ['cleanup_old_ready', 'deleting_old', 'cleanup_new_ready', 'deleting_new'], true)) {
            $rollback = in_array($stage, ['cleanup_new_ready', 'deleting_new'], true);
            $keep = (int) $r[$rollback ? 'old_ip' : 'new_ip']; $remove = (int) $r[$rollback ? 'new_ip' : 'old_ip'];
            if ($assigned !== $keep) { return false; }
            $keptIp = self::get($api, $keep);
            if ($rollback) { self::original($keptIp, $row, $keep, $r['location']); }
            else { self::replacement($keptIp, $row, $r); }
            if ((int) ($keptIp['assignee_id'] ?? 0) !== (int) $row->server_id) { return false; }
            try { $ip = self::get($api, $remove); }
            catch (ApiException $e) {
                if ($e->httpStatus !== 404 || $e->apiCode !== 'not_found') { throw $e; }
                self::finish($row, $r, $rollback, $remove); return false;
            }
            if ($rollback) { self::replacement($ip, $row, $r); }
            else { self::original($ip, $row, $remove, $r['location'], false); }
            if (!empty($ip['assignee_id']) || !empty($ip['protection']['delete'])) { return false; }
            // Unknown DELETE results are reconciled by GET, never blindly retransmitted.
            if (in_array($stage, ['deleting_old', 'deleting_new'], true)) { return false; }
            $result = self::send($api, $row, $r, $rollback ? 'deleting_new' : 'deleting_old', '/primary_ips/' . $remove, [], 'DELETE');
            if ($result === null) { return false; }
            return true;
        }
        return false;
    }

    private static function send($api, $row, array &$r, $stage, $path, array $body = [], $method = 'POST')
    {
        $r['stage'] = $stage; $r['state'] = 'uncertain'; $r['phase_at'] = time(); unset($r['provider_id'], $r['verification_code']);
        Runtime::write('operation.' . $row->service_id, $r);
        try {
            $data = $api->request($method, $path, $body);
            if ($stage === 'creating' && isset($data['primary_ip'])) { self::replacement($data['primary_ip'], $row, $r); $r['new_ip'] = (int) $data['primary_ip']['id']; }
            if (isset($data['action'])) {
                $action = $data['action'];
                if (!self::ownsAction($action, $row, $r) || !in_array($action['status'] ?? '', ['running', 'success', 'error'], true)) {
                    throw new ApiException('invalid_ip_action_scope', 200, true);
                }
                $r['provider_id'] = (int) $action['id'];
            }
            $r['state'] = 'running'; Runtime::write('operation.' . $row->service_id, $r);
            Store::invalidateServer($row); return $data;
        } catch (ApiException $e) {
            $r['failure_code'] = $e->apiCode;
            if (!$e->ambiguous) {
                if ($stage === 'creating') { $r['state'] = 'rejected'; $r['stage'] = 'allocation_rejected'; }
                elseif ($stage === 'unassigning') { $r['state'] = 'running'; $r['stage'] = 'cleanup_new_ready'; }
                elseif ($stage === 'assigning') { $r['state'] = 'running'; $r['stage'] = 'rollback_ready'; }
                elseif ($stage === 'rolling_back') { $r['rollback_rejected'] = true; }
                elseif ($method === 'DELETE') { $r['state'] = 'running'; $r['stage'] = $stage === 'deleting_old' ? 'cleanup_old_ready' : 'cleanup_new_ready'; }
            }
            Runtime::write('operation.' . $row->service_id, $r); return null;
        }
    }

    private static function failedAction($api, $row, array &$r, $next)
    {
        if (empty($r['provider_id'])) { return false; }
        $a = $api->request('GET', '/actions/' . (int) $r['provider_id'])['action'] ?? [];
        if ((int) ($a['id'] ?? 0) !== (int) $r['provider_id'] || !self::ownsAction($a, $row, $r)) { throw new \RuntimeException('IP action ownership mismatch.'); }
        if (($a['status'] ?? '') === 'error' && $next !== '') { self::stage($row, $r, $next); return true; }
        return false;
    }
    private static function finishedAction($api, $row, array &$r)
    {
        if (empty($r['provider_id'])) {
            $target = $r['stage'] === 'unassigning' || $r['stage'] === 'rolling_back' ? $r['old_ip'] : $r['new_ip'];
            $command = $r['stage'] === 'unassigning' ? 'unassign_primary_ip' : 'assign_primary_ip'; $matches = [];
            foreach ($api->all('/primary_ips/' . (int) $target . '/actions', 'actions') as $a) {
                $at = strtotime($a['started'] ?? '');
                if (($a['command'] ?? '') === $command && $at !== false && $at >= ($r['phase_at'] ?? $r['at']) - 5 && self::ownsAction($a, $row, $r)) { $matches[] = $a; }
            }
            if (count($matches) !== 1) { return false; }
            $r['provider_id'] = (int) $matches[0]['id']; Runtime::write('operation.' . $row->service_id, $r);
        }
        $a = $api->request('GET', '/actions/' . (int) $r['provider_id'])['action'] ?? [];
        if ((int) ($a['id'] ?? 0) !== (int) $r['provider_id'] || !self::ownsAction($a, $row, $r)) { throw new \RuntimeException('IP action ownership mismatch.'); }
        return ($a['status'] ?? '') === 'success';
    }
    private static function ownsAction(array $a, $row, array $r)
    {
        $command = $r['stage'] === 'unassigning' ? 'unassign_primary_ip' : 'assign_primary_ip';
        if (!is_int($a['id'] ?? null) || $a['id'] < 1 || ($a['command'] ?? '') !== $command) { return false; }
        $target = in_array($r['stage'], ['unassigning', 'rolling_back'], true) ? $r['old_ip'] : $r['new_ip'];
        $owned = false;
        foreach ($a['resources'] ?? [] as $resource) {
            if (($resource['type'] ?? '') === 'server' && (int) ($resource['id'] ?? 0) !== (int) $row->server_id) { return false; }
            if (($resource['type'] ?? '') === 'primary_ip') {
                if ((int) ($resource['id'] ?? 0) !== (int) $target) { return false; }
                $owned = true;
            }
        }
        return $owned;
    }
    private static function stage($row, array &$r, $stage)
    {
        $r['stage'] = $stage; $r['state'] = 'running'; unset($r['provider_id'], $r['verification_code']);
        Runtime::write('operation.' . $row->service_id, $r); Store::invalidateServer($row);
    }
    private static function get($api, $id) { return $api->request('GET', '/primary_ips/' . (int) $id)['primary_ip'] ?? []; }
    private static function owned($row) { return array_map('intval', json_decode($row->owned_ips ?? '[]', true, 32, JSON_THROW_ON_ERROR) ?: []); }
    private static function labels($row, array $r) { return Store::labels($row) + ['whmcs-ip-change' => $r['id']]; }
    private static function original(array $ip, $row, $id, $location, $assigned = true)
    {
        if ((int) ($ip['id'] ?? 0) !== (int) $id || ($ip['type'] ?? '') !== 'ipv4' || ($ip['location']['name'] ?? '') !== $location
            || !filter_var($ip['ip'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || !in_array((int) $id, self::owned(Store::binding($row->service_id)), true)
            || ($assigned && ((int) ($ip['assignee_id'] ?? 0) !== (int) $row->server_id || ($ip['assignee_type'] ?? '') !== 'server'))) {
            throw new \RuntimeException('Original Primary IPv4 ownership could not be verified.');
        }
    }
    private static function replacement(array $ip, $row, array $r)
    {
        if (empty($ip['id']) || ($ip['type'] ?? '') !== 'ipv4' || ($ip['location']['name'] ?? '') !== $r['location']
            || ($ip['auto_delete'] ?? null) !== true
            || !filter_var($ip['ip'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || (!empty($r['new_ip']) && (int) $ip['id'] !== (int) $r['new_ip']) || (int) $ip['id'] === (int) $r['old_ip']) {
            throw new \RuntimeException('Replacement Primary IPv4 identity could not be verified.');
        }
        foreach (self::labels($row, $r) as $key => $value) {
            if (!is_string($ip['labels'][$key] ?? null) || !hash_equals($value, $ip['labels'][$key])) { throw new \RuntimeException('Replacement IP ownership labels do not match.'); }
        }
    }
    private static function finish($row, array &$r, $rollback, $removed)
    {
        Capsule::connection()->transaction(function () use ($row, &$r, $rollback, $removed) {
            $owned = array_values(array_filter(self::owned(Store::binding($row->service_id)), function ($id) use ($removed) { return $id !== $removed; }));
            Capsule::table('mod_hetznercloud_services')->where('service_id', $row->service_id)->update(['owned_ips' => json_encode($owned)]);
            $r['state'] = $rollback ? 'rejected' : 'success'; $r['stage'] = $rollback ? 'rolled_back' : 'completed';
            Runtime::write('operation.' . $row->service_id, $r);
            if (!$rollback) { Runtime::write('ipv4.changed.' . $row->service_id, ['at' => time()]); }
        });
        Store::invalidateServer($row); Runtime::audit($row->service_id, self::ACTION, $r['state']);
    }
}
