<?php
namespace WHMCS\Module\Server\HetznerCloud;

final class Firewall
{
    public static function actions() { return ['FirewallSave', 'FirewallEnable', 'FirewallDisable', 'FirewallDelete']; }
    public static function rules($input)
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 50) { throw new \InvalidArgumentException('Maximum 50 firewall rules.'); }
        $rules = []; $effective = 0;
        foreach ($input as $rule) {
            if (!is_array($rule) || !in_array($rule['direction'] ?? '', ['in', 'out'], true)
                || !in_array($rule['protocol'] ?? '', ['tcp', 'udp', 'icmp', 'esp', 'gre'], true)) { throw new \InvalidArgumentException('Invalid firewall direction or protocol.'); }
            $key = $rule['direction'] === 'in' ? 'source_ips' : 'destination_ips';
            $ips = $rule[$key] ?? [];
            if (!is_array($ips) || !array_is_list($ips) || !$ips || count($ips) > 100) { throw new \InvalidArgumentException('Specify 1-100 IP networks per rule.'); }
            $ips = array_values(array_unique(array_map([self::class, 'cidr'], $ips))); sort($ips);
            $effective += count($ips);
            $clean = ['direction' => $rule['direction'], 'protocol' => $rule['protocol'], $key => $ips];
            if (in_array($rule['protocol'], ['tcp', 'udp'], true)) {
                $port = $rule['port'] ?? '';
                if (!is_string($port) || ($port !== 'any' && !preg_match('/^([1-9][0-9]{0,4})(?:-([1-9][0-9]{0,4}))?$/D', $port, $match))) { throw new \InvalidArgumentException('Use a port, port range or any.'); }
                if ($port !== 'any' && ((int) $match[1] > 65535 || (isset($match[2]) && ((int) $match[2] < (int) $match[1] || (int) $match[2] > 65535)))) { throw new \InvalidArgumentException('Invalid port range.'); }
                $clean['port'] = $port;
            }
            if (!empty($rule['description'])) {
                if (!is_string($rule['description']) || strlen($rule['description']) > 255 || preg_match('/[\x00-\x1F\x7F]/', $rule['description'])) { throw new \InvalidArgumentException('Invalid rule description.'); }
                $clean['description'] = $rule['description'];
            }
            $rules[] = $clean;
        }
        if ($effective > 500) { throw new \InvalidArgumentException('Maximum 500 effective firewall rules.'); }
        usort($rules, function ($a, $b) { return strcmp(json_encode($a), json_encode($b)); });
        return $rules;
    }
    public static function cidr($value)
    {
        if (!is_string($value) || strlen($value) > 64) { throw new \InvalidArgumentException('Invalid IP network.'); }
        $parts = explode('/', trim($value)); $ip = @inet_pton($parts[0]);
        if ($ip === false || count($parts) > 2) { throw new \InvalidArgumentException('Invalid IP network.'); }
        $max = strlen($ip) * 8; $prefix = $parts[1] ?? (string) $max;
        if (!ctype_digit($prefix) || (int) $prefix > $max) { throw new \InvalidArgumentException('Invalid network prefix.'); }
        $prefix = (int) $prefix;
        for ($i = 0; $i < strlen($ip); $i++) { $bits = max(0, min(8, $prefix - $i * 8)); $ip[$i] = chr(ord($ip[$i]) & ($bits ? (255 << (8 - $bits)) & 255 : 0)); }
        return inet_ntop($ip) . '/' . $prefix;
    }
    private static function labels($row)
    {
        return Store::labels($row) + ['whmcs-firewall' => 'service'];
    }
    private static function verify($row, array $firewall)
    {
        if (!is_int($firewall['id'] ?? null) || $firewall['id'] < 1 || !is_array($firewall['applied_to'] ?? null)) { throw new \RuntimeException('Firewall identity could not be verified.'); }
        foreach (self::labels($row) as $key => $value) {
            if (($firewall['labels'][$key] ?? null) !== $value) { throw new \RuntimeException('This firewall is not managed by this service.'); }
        }
        foreach ($firewall['applied_to'] as $resource) {
            if (($resource['type'] ?? '') !== 'server' || (int) ($resource['server']['id'] ?? 0) !== (int) $row->server_id) { throw new \RuntimeException('Shared firewalls are read-only.'); }
        }
    }
    private static function owned($api, $row)
    {
        $binding = Runtime::read('firewall.' . $row->service_id);
        if (!empty($binding['id'])) {
            if ((int) $binding['account'] !== (int) $row->account_id || (int) $binding['server'] !== (int) $row->server_id) { throw new \RuntimeException('Firewall binding mismatch.'); }
            try { $firewall = $api->request('GET', '/firewalls/' . (int) $binding['id'])['firewall']; }
            catch (ApiException $e) { if ($e->httpStatus === 404 && $e->apiCode === 'not_found') { return null; } throw $e; }
            if ((int) $firewall['id'] !== (int) $binding['id']) { throw new \RuntimeException('Firewall identity mismatch.'); }
            self::verify($row, $firewall); return $firewall;
        }
        $matches = $api->all('/firewalls', 'firewalls', ['label_selector' => 'whmcs-binding=' . $row->nonce . ',whmcs-firewall=service']);
        if (count($matches) > 1) { throw new \RuntimeException('Multiple managed firewalls require administrator review.'); }
        if (!$matches) { return null; }
        self::verify($row, $matches[0]); self::bind($row, $matches[0]['id']); return $matches[0];
    }
    private static function bind($row, $id)
    {
        Runtime::write('firewall.' . $row->service_id, ['id' => $id, 'account' => (int) $row->account_id, 'server' => (int) $row->server_id]);
    }
    private static function revision($firewall)
    {
        return hash('sha256', json_encode($firewall ? [$firewall['id'], self::rules($firewall['rules']), $firewall['applied_to']] : [], JSON_THROW_ON_ERROR));
    }
    public static function listing($api, $row)
    {
        $server = Store::server($api, $row, true); $firewall = self::owned($api, $row);
        $external = 0;
        foreach ($server['public_net']['firewalls'] ?? [] as $item) { if ((int) $item['id'] !== (int) ($firewall['id'] ?? 0)) { $external++; } }
        return ['exists' => (bool) $firewall, 'enabled' => $firewall && count($firewall['applied_to']) > 0,
            'rules' => $firewall ? self::rules($firewall['rules']) : [], 'revision' => self::revision($firewall), 'external' => $external];
    }
    public static function begin($api, $row, $action, array $input)
    {
        if (!in_array($action, self::actions(), true)) { throw new \InvalidArgumentException('Invalid firewall action.'); }
        $request = $input['request_id'] ?? ''; Runtime::setRequestId($request);
        if ($request === '' || !is_string($input['confirmation'] ?? null) || !hash_equals((string) $row->server_id, $input['confirmation'])) { throw new \RuntimeException('Confirm this server ID before changing firewall access.'); }
        return Runtime::locked('service.' . $row->service_id, function () use ($api, $row, $action, $input, $request) {
            $key = 'operation.' . $row->service_id; $old = Runtime::read($key); Runtime::assertNoPendingOperation($old);
            if (($old['id'] ?? '') === $request) { throw new \RuntimeException('This firewall request was already recorded.'); }
            $server = Store::server($api, $row, true); $firewall = self::owned($api, $row);
            if (!is_string($input['revision'] ?? null) || !hash_equals(self::revision($firewall), $input['revision'])) { throw new \RuntimeException('Firewall changed. Refresh before saving.'); }
            $rules = $action === 'FirewallSave' ? self::rules($input['rules'] ?? null) : [];
            if ($action !== 'FirewallSave' && !$firewall) { throw new \RuntimeException('No managed firewall exists.'); }
            if ($action === 'FirewallDelete' && $firewall['applied_to']) { throw new \RuntimeException('Disable the firewall before deleting it.'); }
            $record = ['action' => $action, 'state' => 'sending', 'stage' => 'sending', 'at' => time(), 'id' => $request,
                'account' => (int) $row->account_id, 'server' => (int) $row->server_id, 'firewall_id' => (int) ($firewall['id'] ?? 0),
                'rules' => $rules, 'enabled' => $firewall ? (bool) $firewall['applied_to'] : true, 'actions' => []];
            Runtime::write($key, $record);
            try {
                if (!$firewall) {
                    $data = $api->request('POST', '/firewalls', ['name' => 'whmcs-' . $row->service_id . '-' . substr($row->nonce, 0, 12),
                        'labels' => self::labels($row), 'rules' => $rules, 'apply_to' => [['type' => 'server', 'server' => ['id' => (int) $row->server_id]]]]);
                    self::verify($row, $data['firewall'] ?? []); $record['firewall_id'] = $data['firewall']['id']; self::bind($row, $record['firewall_id']);
                } else {
                    $path = '/firewalls/' . $firewall['id'];
                    if ($action === 'FirewallDelete') { $data = $api->request('DELETE', $path); }
                    elseif ($action === 'FirewallSave') { $data = $api->request('POST', $path . '/actions/set_rules', ['rules' => $rules]); }
                    else {
                        $enable = $action === 'FirewallEnable'; $field = $enable ? 'apply_to' : 'remove_from';
                        $data = $api->request('POST', $path . '/actions/' . ($enable ? 'apply_to_resources' : 'remove_from_resources'), [$field => [['type' => 'server', 'server' => ['id' => (int) $row->server_id]]]]);
                    }
                }
                foreach ($data['actions'] ?? [] as $operation) {
                    self::verifyAction($operation, $record); $record['actions'][] = $operation['id'];
                }
                $record['state'] = 'running'; $record['stage'] = 'accepted';
            } catch (\Throwable $e) {
                $record['state'] = $e instanceof ApiException && !$e->ambiguous ? 'rejected' : 'uncertain';
                Runtime::write($key, $record); Runtime::audit($row->service_id, $action, $record['state']); throw $e;
            }
            Runtime::write($key, $record); Runtime::audit($row->service_id, $action, 'accepted'); return $record;
        });
    }
    private static function verifyAction(array $action, array $record)
    {
        $commands = ['FirewallSave'=>['set_firewall_rules','apply_firewall'], 'FirewallEnable'=>['apply_firewall'], 'FirewallDisable'=>['remove_firewall']];
        if (!is_int($action['id'] ?? null) || $action['id'] < 1 || !in_array($action['status'] ?? '', ['running', 'success', 'error'], true)
            || !in_array($action['command'] ?? '', $commands[$record['action']] ?? [], true)) { throw new \RuntimeException('Invalid firewall operation.'); }
        $owned = false;
        foreach ($action['resources'] ?? [] as $resource) {
            if (($resource['type'] ?? '') === 'firewall' && (int) $resource['id'] === (int) $record['firewall_id']) { $owned = true; }
            if (($resource['type'] ?? '') === 'firewall' && (int) $resource['id'] !== (int) $record['firewall_id']) { throw new \RuntimeException('Firewall operation affects another firewall.'); }
            if (($resource['type'] ?? '') === 'server' && (int) $resource['id'] !== (int) $record['server']) { throw new \RuntimeException('Firewall operation affects another server.'); }
        }
        if (!$owned) { throw new \RuntimeException('Firewall operation ownership unverified.'); }
    }
    public static function poll($sid, $api = null)
    {
        return Runtime::locked('service.' . $sid, function () use ($sid, $api) {
            $record = Runtime::read('operation.' . $sid);
            if (!in_array($record['action'] ?? '', self::actions(), true) || !in_array($record['state'] ?? '', ['sending', 'running', 'uncertain'], true)) { return $record; }
            $row = Store::binding($sid); $api = $api ?: Accounts::api($row->account_id);
            if ((int) $record['account'] !== (int) $row->account_id || (int) $record['server'] !== (int) $row->server_id) { throw new \RuntimeException('Firewall operation binding mismatch.'); }
            $server = Store::server($api, $row, true); $firewall = self::owned($api, $row);
            if ($firewall && !$record['firewall_id']) { $record['firewall_id'] = $firewall['id']; }
            $complete = true;
            foreach ($record['actions'] as $id) {
                $action = $api->request('GET', '/actions/' . (int) $id)['action'] ?? [];
                self::verifyAction($action, $record);
                if ((int) $action['id'] !== (int) $id) { throw new \RuntimeException('Firewall operation ID mismatch.'); }
                if ($action['status'] === 'error') { $record['state'] = 'rejected'; $record['stage'] = 'failed'; $complete = false; break; }
                if ($action['status'] !== 'success') { $complete = false; }
            }
            $enabled = $firewall && count($firewall['applied_to']) > 0;
            $matches = $record['action'] === 'FirewallDelete' ? !$firewall && $record['firewall_id'] > 0 : (bool) $firewall;
            if ($record['action'] === 'FirewallSave') { $matches = $matches && self::rules($firewall['rules']) === $record['rules'] && $enabled === $record['enabled']; }
            if ($record['action'] === 'FirewallEnable') { $matches = $matches && $enabled; }
            if ($record['action'] === 'FirewallDisable') {
                $matches = $matches && !$enabled;
                foreach ($server['public_net']['firewalls'] ?? [] as $item) { if ((int) $item['id'] === (int) $record['firewall_id']) { $matches = false; } }
            }
            if ($enabled) {
                $applied = false;
                foreach ($server['public_net']['firewalls'] ?? [] as $item) { if ((int) $item['id'] === (int) $record['firewall_id'] && ($item['status'] ?? '') === 'applied') { $applied = true; } }
                $matches = $matches && $applied;
            }
            if ($complete && $matches) {
                $record['state'] = 'success'; $record['stage'] = 'completed';
                if ($record['action'] === 'FirewallDelete') { Runtime::write('firewall.' . $sid, []); }
            }
            Runtime::write('operation.' . $sid, $record); return $record;
        });
    }
}
