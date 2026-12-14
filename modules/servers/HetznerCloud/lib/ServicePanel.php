<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class ServicePanel
{
    public static function entry(array $params, $admin)
    {
        $authorizedAction = false;
        try {
            Runtime::authorize('Panel', $params);
            if (in_array($params['status'] ?? '', ['Terminated', 'Cancelled', 'Fraud'], true)) {
                if (!empty($_POST['subaction'])) { throw new \RuntimeException('VM controls are unavailable for this service status.'); }
                return $admin ? '' : [];
            }
            $binding = Capsule::table('mod_hetznercloud_services')->where('service_id', (int) $params['serviceid'])->first();
            $operation = Runtime::read('operation.' . (int) $params['serviceid']);
            if ($admin && empty($_POST['subaction']) && (!$binding || (!$binding->terminated && !$binding->server_id && ($operation['action'] ?? '') === 'CreateAccount' && ($operation['state'] ?? '') === 'rejected'))) {
                require_once dirname(__DIR__, 3) . '/addons/hetznercloud/shared/service-attachment.php';
                return \WhmcsProviderServiceAttachmentV1::render('HetznerCloud', (int) $params['serviceid']);
            }
            $row = Store::binding($params['serviceid']);
            if (!empty($_POST['subaction'])) {
                if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !function_exists('check_token')) { throw new \RuntimeException('POST and a WHMCS security token are required.'); }
                \check_token($admin ? 'WHMCS.admin.default' : 'WHMCS.default');
                $action = is_string($_POST['subaction']) ? $_POST['subaction'] : '';
                Runtime::authorize($action, $params);
                $authorizedAction = true;
                if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
                \HetznerCloud_jsonExit(self::dispatch($action, $params, $row));
            }
            $html = self::render($params, (string) ($row->server_id ?? ''), $admin);
            return $admin ? $html : ['tabOverviewReplacementTemplate' => 'templates/panel.tpl', 'templateVariables' => ['hetznercloudPanel' => $html]];
        } catch (\Throwable $e) {
            if (!empty($_POST['subaction'])) {
                $result = ['status' => 'error', 'message' => Runtime::errorMessage($e),
                    'code' => $e instanceof ApiException ? $e->apiCode : 'request_rejected'];
                if ($authorizedAction) { $result['operation'] = Runtime::publicPayload(Runtime::read('operation.' . (int) $params['serviceid'])); }
                \HetznerCloud_jsonExit($result);
            }
            $message = htmlspecialchars($admin ? Runtime::adminErrorMessage($e) : Runtime::errorMessage($e), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return $admin ? $message : ['tabOverviewReplacementTemplate' => 'templates/unavailable.tpl', 'templateVariables' => ['message' => $message]];
        }
    }
    public static function dispatch($action, array $params, $row, $api = null)
    {
        $allowed = ['PanelStatus', 'ResourceMetrics', 'getIPs', 'RdnsGet', 'Traffic', 'getTemplates', 'getIsos', 'getInstancelogs', 'SshList', 'SshAdd',
            'RevealPassword', 'RevealRescuePassword', 'AjaxVncInfo', 'RetryOperation', 'AjaxStart', 'AjaxStop', 'AjaxPowerOff', 'AjaxRestart',
            'AjaxPassChange', 'HostChange', 'Rebuild', 'IsoMount', 'IsoUnmount', 'RescueEnable', 'RescueDisable', 'RdnsAdd', 'RdnsEdit', 'RdnsDelete', PrimaryIp::ACTION];
        $allowed = array_merge($allowed, ['FirewallList'], Firewall::actions());
        if (!in_array($action, $allowed, true)) { throw new \RuntimeException('Unsupported service operation.'); }
        $api = $api ?: Accounts::api($row->account_id, false, \HetznerCloud_isReadOnlyClientAction($action) ? 18 : 32); $sid = (int) $row->service_id;
        $active = ($params['status'] ?? '') === 'Active';
        if (!\HetznerCloud_isReadOnlyClientAction($action) && !$active) { throw new \RuntimeException('This service is not active.'); }
        if (in_array($action, ['RevealPassword', 'RevealRescuePassword', 'AjaxVncInfo', 'AjaxPassChange', 'RescueEnable', 'Rebuild'], true) && !\HetznerCloud_secureRequest()) {
            throw new \RuntimeException('Verified HTTPS is required for credentials and console access.');
        }
        if ($action === 'RetryOperation') {
            $requestId = $_POST['request_id'] ?? ''; $retryAction = $_POST['retry_action'] ?? '';
            if (!is_string($requestId) || !preg_match('/^[a-f0-9]{24,64}$/D', $requestId) || !is_string($retryAction)) { throw new \InvalidArgumentException('Invalid operation reference.'); }
            $matches = function (array $record) use ($requestId, $retryAction) {
                $recordAction = ($record['action'] ?? '') === 'ChangePassword' ? 'AjaxPassChange' : ($record['action'] ?? '');
                return ($record['id'] ?? '') === $requestId && $recordAction === $retryAction;
            };
            $record = Runtime::read('operation.' . $sid);
            if (!$matches($record)) { return ['status' => 'success', 'resolution' => 'superseded', 'operation' => Runtime::publicPayload($record)]; }
            PrimaryIp::retryRejectedRollback($sid, $requestId);
            $record = Operations::poll($sid, $api);
            return ['status' => 'success', 'resolution' => !$matches($record) ? 'superseded' : (($record['state'] ?? '') === 'success' ? 'applied'
                : (($record['state'] ?? '') === 'rejected' ? 'retry' : 'pending')), 'operation' => Runtime::publicPayload($record)];
        }
        if ($action === 'SshList') {
            $keys = Capsule::table('mod_hetznercloud_ssh')->where('client_id', (int) $params['userid'])->get();
            return ['status' => 'success', 'keys' => array_map(function ($k) { return ['name' => $k->name, 'fingerprint' => $k->fingerprint, 'state' => 'registered', 'publicKey' => $k->public_key]; }, $keys->all())];
        }
        if ($action === 'SshAdd') {
            $parsed = Runtime::parsePublicKey($_POST['public_key'] ?? ''); $name = trim((string) ($_POST['name'] ?? ''));
            if ($name === '' || strlen($name) > 80) { throw new \InvalidArgumentException('An SSH key name is required (max 80 characters).'); }
            Capsule::table('mod_hetznercloud_ssh')->updateOrInsert(['client_id' => (int) $params['userid'], 'fingerprint' => $parsed['fingerprint']], ['name' => $name, 'public_key' => $parsed['public_key']]);
            return ['status' => 'success'];
        }
        if (in_array($action, ['RevealPassword', 'RevealRescuePassword'], true)) {
            return Runtime::locked('service.' . $sid, function () use ($sid, $action) {
                $row = Store::binding($sid); $journal = Runtime::read('operation.' . $sid);
                $rescue = $action === 'RevealRescuePassword';
                $affected = (($journal['action'] ?? '') === 'RescueEnable') === $rescue;
                if ($affected && (!empty($journal['credential_unknown'])
                    || (Store::credentialAction($journal['action'] ?? '') && in_array($journal['state'] ?? '', ['sending', 'running', 'uncertain'], true)))) { return ['status' => 'empty']; }
                $secret = $rescue ? $row->rescue_credential : $row->credential;
                return ['status' => $secret ? 'success' : 'empty', 'password' => $secret ? \decrypt($secret) : ''];
            });
        }
        if ($action === 'PanelStatus') {
            if ((Runtime::read('operation.' . $sid)['action'] ?? '') === PrimaryIp::ACTION) { Operations::poll($sid, $api); }
            $operation = Runtime::operationStatus($sid, $api);
            $row = Store::binding($sid);
            // Read after polling the action, so a completed operation cannot leave a stale VM state.
            $recentPower = in_array($operation['action'], ['AjaxStart', 'AjaxStop', 'AjaxPowerOff', 'AjaxRestart'], true)
                && $operation['at'] >= time() - 120;
            $server = Store::server($api, $row, $recentPower || in_array($operation['state'], ['sending', 'uncertain', 'running'], true));
            return ['status' => 'success', 'snapshot' => self::snapshot($params, $server, $api, $operation)];
        }
        $server = Store::server($api, $row, !\HetznerCloud_isReadOnlyClientAction($action));
        if ($action === 'ResourceMetrics') { return ['status' => 'success', 'metrics' => ResourceMetrics::read($api, $row)]; }
        if ($action === 'FirewallList') {
            $op = Runtime::read('operation.' . $sid);
            if (in_array($op['action'] ?? '', Firewall::actions(), true)) { $op = Operations::poll($sid, $api); }
            return ['status' => 'success', 'firewall' => Firewall::listing($api, $row), 'operation' => array_intersect_key($op, array_flip(['action', 'state', 'id', 'stage', 'at']))];
        }
        if (in_array($action, Firewall::actions(), true)) {
            Runtime::authorize($action, $params);
            $input = $_POST;
            if ($action === 'FirewallSave') {
                if (!is_string($input['rules'] ?? null) || strlen($input['rules']) > 50000) { throw new \InvalidArgumentException('Invalid firewall rules.'); }
                $input['rules'] = json_decode($input['rules'], true, 16, JSON_THROW_ON_ERROR);
            }
            $op = Firewall::begin($api, $row, $action, $input);
            return ['status' => 'success', 'operation' => array_intersect_key($op, array_flip(['action', 'state', 'id', 'stage', 'at']))];
        }
        if ($action === 'getIsos') {
            $isos = [];
            foreach (Catalog::get($api, 'isos') as $iso) {
                if (empty($iso['deprecation']) && (empty($iso['architecture']) || $iso['architecture'] === $server['server_type']['architecture'])) { $isos[] = ['id' => $iso['id'], 'name' => $iso['description']]; }
            }
            return ['status' => 'success', 'isos' => $isos];
        }
        if ($action === 'getIPs') {
            $ips = [];
            if (!empty($server['public_net']['ipv4']['ip'])) { $ips[] = [$server['public_net']['ipv4']['ip'], '172.31.1.1', '255.255.255.255']; }
            if (!empty($server['public_net']['ipv6']['ip'])) { $ips[] = [$server['public_net']['ipv6']['ip'], 'fe80::1', '/64']; }
            return ['status' => 'success', 'data' => $ips, 'cache' => 'live'];
        }
        if ($action === 'RdnsGet') {
            $records = []; $v4 = $server['public_net']['ipv4'] ?? null;
            if ($v4 && !empty($v4['dns_ptr'])) { $records[] = ['id' => $v4['ip'], 'ip' => $v4['ip'], 'hostname' => $v4['dns_ptr']]; }
            foreach ($server['public_net']['ipv6']['dns_ptr'] ?? [] as $r) {
                if (!empty($r['dns_ptr'])) { $records[] = ['id' => $r['ip'], 'ip' => $r['ip'], 'hostname' => $r['dns_ptr']]; }
            }
            return ['status' => 'success', 'records' => $records, 'partial' => false, 'cache' => 'live'];
        }
        if ($action === 'getTemplates') {
            $templates = []; $osPolicy = OsPolicy::rules();
            foreach (Catalog::get($api, 'images') as $image) {
                if (!Catalog::imageAllowed($image, $server['server_type'], $osPolicy)) { continue; }
                $templates[] = ['TemplateID' => (string) $image['id'], 'TemplateName' => $image['description'],
                    'TemplatePrefix' => ucfirst($image['os_flavor']), 'image' => self::osAsset($image, '')];
            }
            return ['status' => 'success', 'templates' => $templates, 'cache' => 'fresh'];
        }
        if ($action === 'getInstancelogs') {
            $actions = $api->all('/servers/' . $row->server_id . '/actions', 'actions');
            usort($actions, function ($a, $b) { return strcmp($b['started'], $a['started']); });
            return ['status' => 'success', 'data' => array_map(function ($a) { return [$a['command'], $a['started'], $a['status']]; }, $actions)];
        }
        if ($action === 'Traffic') { return ['status' => 'success', 'traffic' => self::traffic($api, $server, $_POST['from'] ?? '', $_POST['to'] ?? '')]; }
        if ($action === 'AjaxVncInfo') {
            if (!in_array($server['status'], ['running', 'off'], true)) { throw new \RuntimeException('Wait for the current VM operation before opening the console.'); }
            $data = $api->request('POST', '/servers/' . $row->server_id . '/actions/request_console');
            self::validateConsole($data, $row->server_id);
            return ['status' => 'success', 'transport' => 'websocket', 'url' => $data['wss_url'], 'password' => $data['password']];
        }
        Runtime::setRequestId($_POST['request_id'] ?? '');
        Operations::poll($sid, $api); Runtime::assertNoPendingOperation(Runtime::read('operation.' . $sid));
        if ($action === PrimaryIp::ACTION) {
            if (!is_string($_POST['confirmation'] ?? null) || !hash_equals((string) $row->server_id, $_POST['confirmation'])) { throw new \RuntimeException('Enter the VM ID to confirm Primary IPv4 replacement.'); }
            $record = PrimaryIp::begin($params, $api, (string) ($_POST['request_id'] ?? ''), $_POST['primary_ip_id'] ?? 0);
            return ['status' => $record['state'] === 'rejected' ? 'error' : 'success', 'message' => $record['state'] === 'rejected' ? 'IPv4 replacement was rejected. The original IP was preserved.' : '', 'operation' => Runtime::publicPayload($record)];
        }
        if (empty($_SESSION['adminid']) && !empty(Runtime::notifications()['auto_suspend'])
            && in_array($action, ['AjaxStart', 'AjaxRestart', 'Rebuild'], true) && self::summary($server)['percent'] >= 100) {
            throw new \RuntimeException('The outbound traffic quota is exhausted. Wait for a quota reset before powering on.');
        }
        $path = '/servers/' . $row->server_id; $method = 'POST'; $body = [];
        $commands = ['AjaxStart' => 'poweron', 'AjaxStop' => 'shutdown', 'AjaxPowerOff' => 'poweroff', 'AjaxRestart' => 'reboot',
            'AjaxPassChange' => 'reset_password', 'Rebuild' => 'rebuild', 'IsoMount' => 'attach_iso', 'IsoUnmount' => 'detach_iso',
            'RescueEnable' => 'enable_rescue', 'RescueDisable' => 'disable_rescue', 'RdnsAdd' => 'change_dns_ptr',
            'RdnsEdit' => 'change_dns_ptr', 'RdnsDelete' => 'change_dns_ptr'];
        if ($action === 'AjaxPassChange' && (($server['status'] ?? '') !== 'running' || !empty($server['locked']))) {
            throw new \RuntimeException('Power on the server and wait for its current operation before resetting the root password.');
        }
        if ($action === 'HostChange') { $body['name'] = \HetznerCloud_normalizeHostname($_POST['hostname'] ?? ''); $method = 'PUT'; }
        else { $path .= '/actions/' . $commands[$action]; }
        if ($action === 'Rebuild') {
            if (($_POST['confirmation'] ?? '') !== 'yes') { throw new \RuntimeException('Confirm data erasure before reinstalling.'); }
            if (!empty($server['protection']['rebuild']) || $server['locked']) { throw new \RuntimeException('Rebuild protection or a running operation prevents reinstallation.'); }
            $image = Catalog::find($api, 'images', $_POST['LinuxOS'] ?? '', true);
            if (!Catalog::imageAllowed($image, $server['server_type'])) { throw new \RuntimeException('The selected OS is not compatible. No rebuild request was sent.'); }
            $body = ['image' => (string) $image['id'], 'user_data' => ''];
        }
        if ($action === 'IsoMount') {
            $iso = Catalog::find($api, 'isos', $_POST['isoimg'] ?? '', true);
            if (!empty($iso['deprecation']) || (!empty($iso['architecture']) && $iso['architecture'] !== $server['server_type']['architecture'])) {
                throw new \RuntimeException('The ISO is not compatible with this server.');
            }
            $body['iso'] = (string) $iso['id'];
        }
        if (in_array($action, ['RdnsAdd', 'RdnsEdit', 'RdnsDelete'], true)) {
            $ip = $_POST[$action === 'RdnsAdd' ? 'ip' : 'record_id'] ?? '';
            if (!self::ownsIp($server, $ip)) { throw new \RuntimeException('This IP does not belong to this VM.'); }
            $body = ['ip' => $ip, 'dns_ptr' => $action === 'RdnsDelete' ? null : \HetznerCloud_normalizeHostname($_POST['hostname'] ?? '')];
        }
        $data = Runtime::mutation($sid, $action, $body, function () use ($api, $method, $path, $body) { return $api->request($method, $path, $body); }, false, $server);
        if ($action === 'HostChange') { Capsule::table('tblhosting')->where('id', $sid)->update(['domain' => $body['name']]); }
        Store::invalidateServer($row);
        $operation = Runtime::read('operation.' . $sid);
        $result = ['status' => ($operation['state'] ?? '') === 'rejected' ? 'error' : 'success', 'operation' => Runtime::publicPayload($operation)];
        if ($result['status'] === 'error') { $result['message'] = 'Hetzner rejected this operation. No completed result was reported.'; }
        if ($action === 'HostChange') { $result['hostname'] = $body['name']; }
        if ($action === 'RescueEnable' && !empty($data['root_password'])) { $result['rescuePassword'] = $data['root_password']; }
        if ($action === 'AjaxPassChange' && !empty($data['root_password'])) { $result['password'] = $data['root_password']; }
        return $result;
    }
    public static function ownsIp(array $server, $ip)
    {
        if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) { return false; }
        if ($ip === ($server['public_net']['ipv4']['ip'] ?? null)) { return true; }
        $subnet = explode('/', $server['public_net']['ipv6']['ip'] ?? '');
        if (count($subnet) !== 2 || (int) $subnet[1] !== 64) { return false; }
        $a = @inet_pton($ip); $b = @inet_pton($subnet[0]);
        return $a !== false && $b !== false && strlen($a) === 16 && strlen($b) === 16 && hash_equals(substr($a, 0, 8), substr($b, 0, 8));
    }
    public static function blockedFamilies(array $server)
    {
        $blocked = [];
        foreach (['ipv4', 'ipv6'] as $family) {
            if (($server['public_net'][$family]['blocked'] ?? false) === true) { $blocked[] = strtoupper($family); }
        }
        return $blocked;
    }
    public static function validateConsole(array $data, $vmId)
    {
        $url = is_string($data['wss_url'] ?? null) ? parse_url($data['wss_url']) : false;
        if (!$url || strlen($data['wss_url']) > 8192 || ($url['scheme'] ?? '') !== 'wss' || ($url['host'] ?? '') !== 'web-console.hetzner.cloud'
            || isset($url['user']) || isset($url['pass']) || isset($url['fragment']) || (isset($url['port']) && $url['port'] !== 443)
            || !is_string($data['password'] ?? null) || $data['password'] === '' || strlen($data['password']) > 256) {
            throw new \RuntimeException('Hetzner returned an invalid console endpoint.');
        }
        parse_str($url['query'] ?? '', $query);
        if (isset($query['server_id']) || isset($query['token'])) {
            if ((string) ($query['server_id'] ?? '') !== (string) $vmId || !is_string($query['token'] ?? null) || $query['token'] === '') {
                throw new \RuntimeException('The console endpoint does not match this service.');
            }
            return;
        }
        // Current capabilities are opaque; bind them via the authenticated API action.
        foreach (['data', 'nonce', 'tag'] as $key) {
            if (!is_string($query[$key] ?? null) || $query[$key] === '' || strlen($query[$key]) > 4096) {
                throw new \RuntimeException('Hetzner returned an invalid console capability.');
            }
        }
        $action = $data['action'] ?? [];
        if (empty($action['id']) || !in_array($action['status'] ?? '', ['running', 'success'], true)) {
            throw new \RuntimeException('The console action could not be verified.');
        }
        foreach ($action['resources'] ?? [] as $resource) {
            if (($resource['type'] ?? '') === 'server' && (string) ($resource['id'] ?? '') === (string) $vmId) {
                return;
            }
        }
        throw new \RuntimeException('The console action does not belong to this service.');
    }
    public static function summary(array $server)
    {
        $number = function ($v) { return is_numeric($v) && $v >= 0 ? (float) $v / 1000000000 : null; };
        $out = $number($server['outgoing_traffic'] ?? null); $in = $number($server['ingoing_traffic'] ?? null); $quota = $number($server['included_traffic'] ?? null);
        $percent = $quota > 0 && $out !== null ? 100 * $out / $quota : null;
        return ['mode' => $quota > 0 ? 'limited' : 'unknown', 'used' => $out, 'out' => $out, 'in' => $in, 'quota' => $quota,
            'remaining' => $quota !== null && $out !== null ? max(0, $quota - $out) : null, 'percent' => $percent,
            'level' => $percent >= 100 ? 'exceeded' : ($percent >= 80 ? 'near' : 'normal')];
    }
    public static function snapshot(array $params, array $server, $api, ?array $operation = null)
    {
        $operation = $operation ?? Runtime::operationStatus($params['serviceid'], $api); $type = $server['server_type'];
        $states = ['running' => 'online', 'off' => 'offline', 'starting' => 'starting', 'stopping' => 'stopping',
            'initializing' => 'installing', 'rebuilding' => 'installing', 'deleting' => 'deleting', 'migrating' => 'busy'];
        $state = $states[$server['status'] ?? ''] ?? 'unknown';
        $location = $server['location'] ?? $server['datacenter']['location'] ?? [];
        $prefix = !empty($_SESSION['adminid']) ? '../' : '';
        return ['vmId' => (string) $server['id'], 'hostname' => $server['name'], 'ip' => $server['public_net']['ipv4']['ip'] ?? \HetznerCloud_ipv6Host($server['public_net']['ipv6']['ip'] ?? ''),
            'ipv6' => \HetznerCloud_ipv6Host($server['public_net']['ipv6']['ip'] ?? ''),
            'username' => 'root', 'os' => $server['image']['description'] ?? '', 'osImage' => self::osAsset($server['image'] ?? [], $prefix),
            'plan' => strtoupper((string) ($type['name'] ?? '')), 'architecture' => $type['architecture'] ?? '',
            'flag' => self::flagAsset($location['country'] ?? '', $prefix), 'location' => ($location['city'] ?? '') . ' / ' . ($location['name'] ?? ''),
            'cpu' => (float) $type['cores'], 'ram' => (float) $type['memory'] * 1024, 'disk' => (float) ($server['primary_disk_size'] ?? $type['disk']),
            'traffic' => self::summary($server), 'resourceUsage' => [], 'billingState' => $params['status'] ?? 'Unknown',
            'state' => $state,
            'cache' => 'live', 'installing' => $state === 'installing', 'progress' => null,
            'operation' => $operation, 'operationPending' => in_array($operation['state'], ['sending', 'uncertain', 'running'], true),
            'iso' => $server['iso']['id'] ?? '', 'isoName' => $server['iso']['description'] ?? $server['iso']['name'] ?? '',
            'rescueEnabled' => (bool) $server['rescue_enabled'], 'bandSuspend' => !empty(Runtime::notifications()['auto_suspend']),
            'blockedFamilies' => self::blockedFamilies($server),
            'quotaBlocked' => !empty(Runtime::notifications()['auto_suspend']) && self::summary($server)['percent'] !== null && self::summary($server)['percent'] >= 100,
            'primaryIpv4Id' => (int) ($server['public_net']['ipv4']['id'] ?? 0),
            'ipv4ChangeAfter' => empty($_SESSION['adminid']) ? PrimaryIp::availableAfter((int) $params['serviceid']) : 0];
    }
    public static function traffic($api, array $server, $from, $to)
    {
        foreach ([$from, $to] as $date) {
            $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC')) : false;
            if (!$parsed || $parsed->format('Y-m-d') !== $date) { throw new \InvalidArgumentException('Use YYYY-MM-DD dates.'); }
        }
        $start = max(strtotime($from . ' UTC'), time() - 30 * 86400); $end = min(strtotime($to . ' UTC') + 86400, time());
        if ($start >= $end) { throw new \InvalidArgumentException('Select a period within the last 30 days.'); }
        $metrics = $api->request('GET', '/servers/' . $server['id'] . '/metrics', [], ['type' => 'network',
            'start' => gmdate('c', $start), 'end' => gmdate('c', $end), 'step' => max(60, (int) ceil(($end - $start) / 450))]);
        $series = $metrics['metrics']['time_series'] ?? []; $totals = [];
        foreach (['in', 'out'] as $direction) {
            $samples = $series['network.0.bandwidth.' . $direction]['values'] ?? [];
            for ($i = 1; $i < count($samples); $i++) {
                [$at, $rate] = $samples[$i - 1]; $until = min((float) $samples[$i][0], $end); $at = max((float) $at, $start);
                if (!is_numeric($rate) || $rate < 0 || $until <= $at) { continue; }
                while ($at < $until) {
                    $date = gmdate('Y-m-d', (int) $at); $boundary = min($until, strtotime($date . ' UTC') + 86400);
                    $totals[$date][$direction] = ($totals[$date][$direction] ?? 0) + ($boundary - $at) * (float) $rate / 1000000000;
                    $at = $boundary;
                }
            }
        }
        ksort($totals); $rows = [];
        foreach ($totals as $date => $usage) { $rows[] = ['date' => $date, 'in' => $usage['in'] ?? null, 'out' => $usage['out'] ?? null, 'total' => isset($usage['in'], $usage['out']) ? $usage['in'] + $usage['out'] : null]; }
        return ['rows' => $rows, 'summary' => self::summary($server), 'unit' => 'GB', 'from' => gmdate('Y-m-d', $start), 'to' => gmdate('Y-m-d', $end), 'estimated' => true];
    }
    public static function strings()
    {
        $language = strtolower((string) ($_SESSION['Language'] ?? $GLOBALS['CONFIG']['Language'] ?? 'english'));
        $fa = in_array($language, ['farsi', 'persian', 'fa'], true);
        $labels = require dirname(__DIR__) . '/lang/panel-' . ($fa ? 'fa' : 'en') . '.php';
        return array_merge($labels, ['title' => 'Hetzner Cloud',
            'firewall' => $fa ? 'فایروال' : 'Firewall',
            'shutdownWarning' => $fa ? 'این فرمان درخواست خاموشی آرام می‌فرستد؛ خاموش‌شدن سرور به پاسخ سیستم‌عامل بستگی دارد.' : 'Sends an ACPI shutdown request. The operating system must respond for the server to turn off.',
            'bandSuspend' => $fa ? 'خاموش‌سازی در سقف ترافیک' : 'Traffic quota power-off',
            'rescueEnable' => $fa ? 'فعال‌سازی Rescue برای راه‌اندازی بعدی' : 'Enable rescue for next boot',
            'periodNote' => $fa ? 'مصرف دورهٔ صورتحساب بر اساس ترافیک خروجی است. نمودار، تخمین مصرف از داده‌های ۳۰ روز اخیر است.' : 'Billing usage counts outbound traffic. Charts estimate usage from the last 30 days of metrics.',
            'providerDates' => 'UTC', 'rebootRequired' => $fa ? 'نام دلخواه خود را برای سرور وارد کنید.' : 'Enter the name you want to use for this server.',
            'sshNotice' => $fa ? 'کلیدهای ثبت‌شده در ساخت سرویس جدید اعمال می‌شوند، نه روی سیستم‌عامل فعلی.' : 'Registered SSH keys are used for new server creation, not injected into the current operating system.',
            'consoleUnavailable' => $fa ? 'اتصال به کنسول هتزنر برقرار نشد. اتصال مجدد را امتحان کنید.' : 'The Hetzner console could not connect. Reconnect to obtain a fresh session.',
            'rebuildAccepted' => $fa ? 'درخواست پذیرفته شد؛ منتظر تأیید تکمیل عملیات از هتزنر هستیم.' : 'Request accepted; waiting for Hetzner to confirm completion.',
            'rebuildInstalling' => $fa ? 'عملیات در هتزنر در حال اجراست.' : 'The operation is running at Hetzner.']);
    }
    private static function osAsset(array $image, $prefix)
    {
        $name = strtolower($image['os_flavor'] ?? '');
        return preg_match('/^[a-z0-9-]+$/D', $name) && is_file(dirname(__DIR__) . '/assets/img/' . $name . '.svg') ? $prefix . 'modules/servers/HetznerCloud/assets/img/' . $name . '.svg' : '';
    }
    private static function flagAsset($country, $prefix)
    {
        $country = strtolower($country);
        foreach (['flags/' . $country . '.svg', 'flags/' . $country . '.png'] as $file) {
            if (preg_match('/^[a-z]{2}$/D', $country) && is_file(dirname(__DIR__) . '/assets/img/' . $file)) { return $prefix . 'modules/servers/HetznerCloud/assets/img/' . $file; }
        }
        return '';
    }
    public static function render(array $params, $vmId, $admin)
    {
        $labels = self::strings(); $features = Runtime::features($params); $asset = ($admin ? '../' : '') . 'modules/servers/HetznerCloud/assets/';
        $url = $admin ? 'clientsservices.php?userid=' . (int) $params['userid'] . '&id=' . (int) $params['serviceid'] : 'clientarea.php?action=productdetails&id=' . (int) $params['serviceid'];
        $config = ['url' => $url, 'asset' => $asset, 'vmId' => $vmId, 'labels' => $labels, 'features' => $features, 'admin' => (bool) $admin, 'active' => ($params['status'] ?? '') === 'Active'];
        $icon = [PanelIcons::class, 'render']; $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
        ob_start(); try { include dirname(__DIR__) . '/templates/panel.php'; return ob_get_clean(); } catch (\Throwable $error) { ob_end_clean(); throw $error; }
    }
}
