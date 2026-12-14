<?php
use WHMCS\Database\Capsule;
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsProviderInventoryV1', false)) {
    final class WhmcsProviderInventoryV1
    {
        private $adapter;
        private $table;
        public function __construct($adapter)
        {
            $this->adapter = $adapter;
            if (!in_array($adapter->module(), ['OneCloud', 'HetznerCloud', 'NetlenVps'], true)) { throw new RuntimeException('Unknown provider.'); }
            $this->table = 'mod_' . strtolower($adapter->module()) . '_inventory';
        }
        public function install()
        {
            if (!Capsule::schema()->hasTable($this->table)) {
                Capsule::schema()->create($this->table, function ($t) { $t->string('state_key', 100)->primary(); $t->longText('payload'); $t->unsignedInteger('updated_at'); });
            }
            Capsule::table($this->table)->insertOrIgnore(['state_key' => 'binding-lock', 'payload' => '{}', 'updated_at' => time()]);
        }
        private function read($key)
        {
            $value = Capsule::table($this->table)->where('state_key', $key)->value('payload');
            if ($value === null) { return []; }
            $data = json_decode($value, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($data)) { throw new RuntimeException('Inventory state is invalid.'); }
            return $data;
        }
        private function write($key, array $data)
        {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            if (strlen($json) > 8 * 1024 * 1024) { throw new RuntimeException('Inventory limit reached. Existing records were preserved.'); }
            Capsule::table($this->table)->updateOrInsert(['state_key' => $key], ['payload' => $json, 'updated_at' => time()]);
        }
        public static function authorize($editing = false)
        {
            $id = (int) ($_SESSION['adminid'] ?? 0);
            $name = $id > 0 ? Capsule::table('tbladmins')->where('id', $id)->value('username') : '';
            $details = $name ? localAPI('GetAdminDetails', [], $name) : [];
            $permissions = is_string($details['allowedpermissions'] ?? null) ? array_map('trim', explode(',', $details['allowedpermissions'])) : [];
            if (($details['result'] ?? '') !== 'success' || (int) ($details['adminid'] ?? 0) !== $id || !$id) { throw new RuntimeException('Administrator identity could not be verified.'); }
            foreach (array_merge(['Addon Modules', 'View Clients Products/Services'], $editing ? ['Edit Clients Products/Services'] : []) as $permission) {
                if (!in_array($permission, $permissions, true)) { throw new RuntimeException($permission . ' permission is required.'); }
            }
        }
        public function dispatch($action, array $input)
        {
            self::authorize(in_array($action, ['inventory_preview', 'inventory_attach'], true));
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !function_exists('check_token')) { throw new RuntimeException('POST with CSRF validation is required.'); }
            check_token('WHMCS.admin.default');
            $this->install();
            if ($action === 'inventory_snapshot') { return $this->snapshot(); }
            if ($action === 'inventory_start') { return $this->start(); }
            if ($action === 'inventory_step') { return $this->step($input); }
            if ($action === 'inventory_preview') { return $this->preview($input); }
            if ($action === 'inventory_attach') { return $this->attach($input); }
            throw new RuntimeException('Unknown inventory action.');
        }
        private function ownerKey($prefix) { return $prefix . '.' . (int) $_SESSION['adminid']; }
        private function snapshot()
        {
            $rows = []; $bindings = $this->adapter->bindings(); $accounts = $this->adapter->accounts(); $needsScan = false;
            foreach ($accounts as $account => $name) {
                $snapshot = $this->read('snapshot.' . hash('sha256', (string) $account));
                $needsScan = $needsScan || (int) ($snapshot['checkedAt'] ?? 0) < time() - 300;
                $accountRows = [];
                foreach ($snapshot['rows'] ?? [] as $row) {
                    $row['fresh'] = !empty($snapshot['completeScan']) && ($row['scan'] ?? '') === $snapshot['completeScan']
                        && (int) ($snapshot['completedAt'] ?? 0) >= time() - 300;
                    $accountRows[(string) $row['id']] = $row;
                }
                // Legacy cache is a bootstrap only, never a source that can resurrect a removed VM.
                if (!array_key_exists('rows', $snapshot) && method_exists($this->adapter, 'cachedRows')) {
                    foreach ($this->adapter->cachedRows((string) $account) as $row) {
                        $row['fresh'] = !empty($row['fresh']) && (int) ($row['observedAt'] ?? 0) >= time() - 300;
                        if (!isset($accountRows[$row['id']]) || $accountRows[$row['id']]['observedAt'] < $row['observedAt']) { $accountRows[$row['id']] = $row; }
                    }
                }
                foreach ($accountRows as $row) {
                    $row['account'] = (string) $account; $row['accountName'] = $name;
                    $row['bindings'] = $bindings[(string) $row['id']] ?? [];
                    $rows[] = $row;
                }
            }
            return ['rows' => $rows, 'accounts' => $accounts, 'needsScan' => $needsScan, 'job' => $this->read($this->ownerKey('job'))];
        }
        private function start()
        {
            $job = ['id' => bin2hex(random_bytes(16)), 'accounts' => array_map('strval', array_keys($this->adapter->accounts())), 'index' => 0,
                'cursor' => [], 'pages' => 0, 'count' => 0, 'errors' => [], 'revision' => 0, 'started' => time(), 'done' => false];
            if (!$job['accounts']) { throw new RuntimeException('No provider accounts are configured.'); }
            $key = $this->ownerKey('job');
            Capsule::table($this->table)->insertOrIgnore(['state_key'=>$key,'payload'=>'{}','updated_at'=>time()]);
            Capsule::connection()->transaction(function () use ($key, $job) {
                Capsule::table($this->table)->where('state_key',$key)->lockForUpdate()->first();
                $this->write($key, $job);
            });
            return ['job' => $job];
        }
        private function step(array $input)
        {
            $key = $this->ownerKey('job');
            return Capsule::connection()->transaction(function () use ($key, $input) {
                Capsule::table($this->table)->where('state_key', $key)->lockForUpdate()->first();
                $job = $this->read($key);
                if (!$job || !is_string($input['job'] ?? null) || !hash_equals($job['id'], $input['job'])) { throw new RuntimeException('The scan session has changed. Reload its progress.'); }
                if ($job['done'] || (int) ($input['revision'] ?? -1) !== $job['revision']) { return ['job' => $job]; }
                if ($job['pages'] >= 2000) { throw new RuntimeException('Scan page safety limit reached. Cached data is preserved.'); }
                $account = $job['accounts'][$job['index']];
                try {
                    $page = $this->adapter->page($account, $job['cursor']);
                    if (!is_array($page['rows'] ?? null) || !is_array($page['next'] ?? null) || !is_bool($page['done'] ?? null)) { throw new RuntimeException('Unverified inventory page.'); }
                    $snapshotKey = 'snapshot.' . hash('sha256', $account);
                    Capsule::table($this->table)->insertOrIgnore(['state_key'=>$snapshotKey,'payload'=>'{}','updated_at'=>time()]);
                    Capsule::table($this->table)->where('state_key',$snapshotKey)->lockForUpdate()->first();
                    $snapshot = $this->read($snapshotKey);
                    if (!$job['cursor']) {
                        $snapshot['scan'] = $job['id']; $snapshot['completeScan'] = '';
                    } elseif (($snapshot['scan'] ?? '') !== $job['id']) {
                        throw new RuntimeException('A newer account scan superseded this scan.');
                    }
                    $snapshot['rows'] = $snapshot['rows'] ?? [];
                    foreach ($page['rows'] as $row) {
                        if (!is_array($row) || !is_scalar($row['id'] ?? null) || (string) $row['id'] === '') { throw new RuntimeException('Unverified VM identity.'); }
                        $row['id'] = (string) $row['id']; $row['observedAt'] = time(); $row['scan'] = $job['id'];
                        if (isset($job['seen'][$row['id']])) { throw new RuntimeException('Duplicate VM across inventory pages.'); }
                        $job['seen'][$row['id']] = true;
                        foreach (['name','state','project','ipv4','ipv6','identity'] as $field) {
                            if (!is_scalar($row[$field] ?? '')) { throw new RuntimeException('Unverified VM field.'); }
                            $row[$field] = substr((string) ($row[$field] ?? ''), 0, 512);
                        }
                        $snapshot['rows'][$row['id']] = $row;
                    }
                    if ($page['done']) {
                        // Only a fully verified account listing may retire absent cached rows, never native services/bindings.
                        $snapshot['rows'] = array_filter($snapshot['rows'], fn($row) => ($row['scan'] ?? '') === $job['id']);
                        $snapshot['completeScan'] = $job['id']; $snapshot['completedAt'] = time();
                        $job['index']++; $job['cursor'] = []; $job['seen'] = [];
                    }
                    else { $job['cursor'] = $page['next']; }
                    $snapshot['checkedAt'] = time();
                    $this->write($snapshotKey, $snapshot); $job['count'] += count($page['rows']); $job['pages']++;
                } catch (Throwable $e) {
                    // Failure of one account cannot erase its snapshot or block the other accounts.
                    $snapshotKey = 'snapshot.' . hash('sha256', $account);
                    Capsule::table($this->table)->insertOrIgnore(['state_key'=>$snapshotKey,'payload'=>'{}','updated_at'=>time()]);
                    Capsule::table($this->table)->where('state_key',$snapshotKey)->lockForUpdate()->first();
                    $snapshot = $this->read($snapshotKey);
                    if (!$job['cursor'] || ($snapshot['scan'] ?? '') === $job['id']) {
                        $snapshot['completeScan'] = ''; $snapshot['checkedAt'] = time();
                        $this->write($snapshotKey, $snapshot);
                    }
                    $job['errors'][] = ['account' => $account, 'message' => 'Scan incomplete; previous records preserved.'];
                    $job['index']++; $job['cursor'] = []; $job['seen'] = [];
                }
                $job['done'] = $job['index'] >= count($job['accounts']); $job['revision']++;
                $this->write($key, $job); return ['job' => $job];
            });
        }
        private function service($id, $lock = false)
        {
            $query = Capsule::table('tblhosting')->where('id', $id);
            $row = ($lock ? $query->lockForUpdate() : $query)->first();
            if (!$row) { throw new RuntimeException('WHMCS service not found. Enter the service ID, not the product, order or provider VM ID.'); }
            if (Capsule::table('tblproducts')->where('id', $row->packageid)->value('servertype') !== $this->adapter->module()) {
                throw new RuntimeException('Set the WHMCS product Module Name to ' . $this->adapter->module() . ' before attaching. A provider plan mapping is not required. Changing service status will not fix the module selection.');
            }
            if (in_array($row->domainstatus, ['Terminated', 'Cancelled', 'Fraud'], true)) { throw new RuntimeException('This WHMCS service is terminated, cancelled or marked as fraud. Restore its intended status before attaching; no remote VM was changed.'); }
            return $row;
        }
        public function inspectService($id)
        {
            self::authorize(true);
            return $this->service((int) $id);
        }
        private function assertFree($service, $vm, $account)
        {
            $state = [];
            if (method_exists($this->adapter, 'attachmentState')) { $state = $this->adapter->attachmentState($service->id, $account, (string) $vm); }
            else { $this->adapter->assertUnbound($service->id, (string) $vm); }
            foreach ($this->adapter->bindings()[(string) $vm] ?? [] as $binding) {
                if (empty($binding['deleted']) || !in_array($binding['service'], $state['orphans'] ?? [], true)) {
                    throw new RuntimeException('This VM is already linked to a WHMCS service.');
                }
            }
            return $state;
        }
        private function attachmentLocks(array $ids, callable $fn)
        {
            if (!$ids) { return $fn(); }
            $sid = array_shift($ids);
            return $this->adapter->withBindingLock($sid, function () use ($ids, $fn) { return $this->attachmentLocks($ids, $fn); });
        }
        private function preview(array $input)
        {
            $sid = filter_var($input['service'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $account = is_scalar($input['account'] ?? null) ? (string) $input['account'] : '';
            $vm = is_string($input['vm'] ?? null) ? $input['vm'] : '';
            if (!$sid || !isset($this->adapter->accounts()[$account]) || !preg_match('/^[A-Za-z0-9_.:-]{1,120}$/D', $vm)) { throw new RuntimeException('Select a service, account and VM.'); }
            $service = $this->service($sid); $recovery = $this->assertFree($service, $vm, $account);
            $detail = $this->adapter->detail($account, $vm);
            if ((string) ($detail['id'] ?? '') !== $vm) { throw new RuntimeException('Provider ownership could not be verified.'); }
            $ticket = ['id' => bin2hex(random_bytes(24)), 'service' => $sid, 'account' => $account, 'vm' => $vm, 'client' => (int) $service->userid,
                'product' => (int) $service->packageid, 'identity' => $detail['identity'], 'detail' => $detail, 'recovery' => $recovery, 'expires' => time() + 600, 'used' => false];
            $this->write($this->ownerKey('preview'), $ticket);
            return ['preview' => $ticket];
        }
        private function attach(array $input)
        {
            $key = $this->ownerKey('preview'); $ticket = $this->read($key);
            if (!$ticket || !is_string($input['ticket'] ?? null) || !hash_equals($ticket['id'], $input['ticket']) || $ticket['expires'] < time()) { throw new RuntimeException('Preview expired. Verify the VM again.'); }
            if ((!empty($ticket['recovery']['rejected']) || !empty($ticket['recovery']['orphans'])) && ($input['recover'] ?? '') !== '1') {
                throw new RuntimeException('Confirm the recovery shown in the preview before attaching.');
            }
            $detail = $this->adapter->detail($ticket['account'], $ticket['vm']);
            if ((string) ($detail['id'] ?? '') !== $ticket['vm'] || !hash_equals($ticket['identity'], $detail['identity'])) { throw new RuntimeException('VM identity changed. Create a new preview.'); }
            $ids = array_values(array_unique(array_merge([$ticket['service']], $ticket['recovery']['orphans'] ?? []))); sort($ids, SORT_NUMERIC);
            return $this->attachmentLocks($ids, function () use ($ticket, $key, $detail) { return Capsule::connection()->transaction(function () use ($ticket, $key, $detail) {
                // One durable row serializes cross-account aliases and competing service attachments.
                Capsule::table($this->table)->where('state_key', 'binding-lock')->lockForUpdate()->first();
                $current = $this->read($key);
                if (($current['id'] ?? '') !== $ticket['id']) { throw new RuntimeException('Preview replaced. Verify again.'); }
                if (!empty($current['used'])) { return ['message' => 'This attachment was already recorded.']; }
                $service = $this->service($ticket['service'], true);
                if ((int) $service->userid !== $ticket['client'] || (int) $service->packageid !== $ticket['product']) { throw new RuntimeException('Service ownership or product changed.'); }
                $state = $this->assertFree($service, $ticket['vm'], $ticket['account']);
                if ($state !== ($ticket['recovery'] ?? [])) { throw new RuntimeException('Binding history changed. Verify and preview again.'); }
                if (method_exists($this->adapter, 'prepareAttachment')) { $this->adapter->prepareAttachment($service->id, $ticket['account'], $ticket['vm'], $state); }
                $this->adapter->bind($service, $ticket['account'], $detail);
                $current['used'] = true; $this->write($key, $current);
                return ['message' => 'VM attached. Billing, dates, credentials and remote server were not changed.'];
            }); });
        }
    }
}
