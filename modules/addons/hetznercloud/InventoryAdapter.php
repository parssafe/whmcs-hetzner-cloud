<?php
namespace WHMCS\Module\Addon\HetznerCloud;
use WHMCS\Database\Capsule;
use WHMCS\Module\Server\HetznerCloud\Accounts;
use WHMCS\Module\Server\HetznerCloud\Runtime;
use WHMCS\Module\Server\HetznerCloud\NativeService;
use WHMCS\Module\Server\HetznerCloud\Network;
require_once __DIR__ . '/shared/AttachmentRecovery.php';

final class InventoryAdapter
{
    private $factory;
    public function __construct(callable $factory = null) { $this->factory = $factory; }
    private function api($account) { return $this->factory ? ($this->factory)($account) : Accounts::api((int) $account, false, 18); }
    public function module() { return 'HetznerCloud'; }
    public function operationReviewLive($sid, array $context)
    {
        $api = $this->api($context['account']); $row = \WHMCS\Module\Server\HetznerCloud\Store::binding($sid);
        if ($api->accountId !== (int)$context['account'] || (string)$row->server_id !== $context['vm']) { throw new \RuntimeException('Pinned account or VM mismatch.'); }
        $server = $api->request('GET','/servers/' . $context['vm'])['server'] ?? [];
        \WHMCS\Module\Server\HetznerCloud\Store::verifyServer($row,$server);
        if (!array_key_exists('locked',$server) || $server['locked'] !== false || !in_array($server['status'] ?? '',['running','off'],true)) { throw new \RuntimeException('The provider VM is busy or unverified.'); }
        $record = $context['record'];
        if (!empty($record['provider_id'])) {
            try {
                $op = $api->request('GET','/actions/' . (int)$record['provider_id'])['action'] ?? [];
                if ((int)($op['id'] ?? 0) !== (int)$record['provider_id'] || ($op['command'] ?? '') !== 'rebuild_server'
                    || ($op['resources'] ?? []) !== [['type'=>'server','id'=>(int)$context['vm']]]
                    || !in_array($op['status'] ?? '',['success','error'],true)) { throw new \RuntimeException('The provider action is still pending or unverified.'); }
            } catch (\WHMCS\Module\Server\HetznerCloud\ApiException $e) {
                if ($e->httpStatus !== 404 || $e->apiCode !== 'not_found' || $e->ambiguous) { throw $e; }
            }
        }
        return ['vm'=>$context['vm'],'stable'=>true,'state'=>$server['status']];
    }
    public function renderServices($url) { require_once __DIR__ . '/ServiceInventory.php'; ServiceInventory::render($url); }
    public function withBindingLock($sid, callable $fn) { return Runtime::locked('binding.' . $sid, function () use ($sid, $fn) { return Runtime::locked('service.' . $sid, $fn); }); }
    public function accounts() { $out = []; foreach (Accounts::all() as $a) { $out[(string) $a->id] = $a->name; } return $out; }
    public function page($account, array $cursor)
    {
        $page = (int) ($cursor['page'] ?? 1); $api = $this->api($account);
        $reply = $api->request('GET', '/servers', [], ['page' => $page, 'per_page' => 50]);
        $list = $reply['servers'] ?? null; $pagination = $reply['meta']['pagination'] ?? null;
        if (!is_array($list) || !array_is_list($list) || !is_array($pagination) || ($pagination['page'] ?? null) !== $page
            || !array_key_exists('next_page', $pagination)) { throw new \RuntimeException('Unverified inventory pagination.'); }
        $next = $pagination['next_page'];
        if ($next !== null && (!is_int($next) || $next !== $page + 1 || !$list)) { throw new \RuntimeException('Invalid next inventory page.'); }
        return ['rows' => array_map([$this, 'normalize'], $list), 'next' => ['page' => $page + 1], 'done' => $next === null];
    }
    public function normalize(array $s)
    {
        if (!is_numeric($s['id'] ?? null) || $s['id'] <= 0) { throw new \RuntimeException('Invalid server identity.'); }
        return ['id' => (string) $s['id'], 'name' => (string) ($s['name'] ?? ''), 'state' => (string) ($s['status'] ?? 'unknown'),
            'project' => 'Token project', 'ipv4' => $s['public_net']['ipv4']['ip'] ?? '', 'ipv6' => $s['public_net']['ipv6']['ip'] ?? '',
            'identity' => hash('sha256', $s['id'] . ':' . ($s['created'] ?? ''))];
    }
    public function detail($account, $vm)
    {
        if (!ctype_digit($vm) || (int) $vm < 1) { throw new \RuntimeException('Invalid VM ID.'); }
        $s = $this->api($account)->request('GET', '/servers/' . $vm)['server'] ?? [];
        if ((string) ($s['id'] ?? '') !== $vm || !is_string($s['created'] ?? null) || !strtotime($s['created'])) { throw new \RuntimeException('VM identity not verified.'); }
        foreach (array_keys($s['labels'] ?? []) as $key) {
            if (strpos($key, 'whmcs-') === 0) { throw new \RuntimeException('This VM has an existing WHMCS ownership label. Automatic reassignment is not allowed.'); }
        }
        if (!empty($s['locked']) || !in_array($s['status'] ?? '', ['running', 'off'], true)) { throw new \RuntimeException('Wait until the VM operation is complete.'); }
        return $this->normalize($s) + ['addresses' => Network::addresses($s)];
    }
    public function bindings()
    {
        $out = [];
        foreach (Capsule::table('mod_hetznercloud_services AS b')->leftJoin('tblhosting AS h', 'h.id', '=', 'b.service_id')->whereNotNull('b.server_id')
            ->select('b.server_id', 'b.account_id', 'b.service_id', 'h.id', 'h.userid', 'h.domainstatus')->get() as $s) {
            $out[(string) $s->server_id][] = ['service' => (int) $s->service_id, 'client' => (int) $s->userid, 'account' => (string) $s->account_id, 'status' => $s->domainstatus, 'deleted' => $s->id === null];
        }
        return $out;
    }
    public function assertUnbound($sid, $vm = '')
    {
        if (Capsule::table('mod_hetznercloud_services')->where('service_id', $sid)->exists() || Runtime::read('operation.' . $sid)) { throw new \RuntimeException('Existing or pending service binding preserved. Use a service without a provisioning history.'); }
        self::checkDisplayId($sid, $vm);
    }
    public function attachmentState($sid, $account, $vm)
    {
        self::checkDisplayId($sid, $vm);
        return \WhmcsProviderAttachmentRecoveryV1::tableState($this->module(), $sid, $account, $vm);
    }
    public function prepareAttachment($sid, $account, $vm, array $state)
    {
        \WhmcsProviderAttachmentRecoveryV1::prepareTable($this->module(), $sid, $account, $vm, $state);
    }
    private static function checkDisplayId($sid, $vm)
    {
        if (!Capsule::schema()->hasTable('tblcustomfields')) { return; }
        foreach (Capsule::table('tblcustomfieldsvalues AS v')->join('tblcustomfields AS f', 'f.id', '=', 'v.fieldid')->where('v.relid', $sid)->where('f.type', 'product')->select('f.fieldname', 'v.value')->get() as $f) {
            $value = trim((string) $f->value);
            if (in_array(strtolower(explode('|', $f->fieldname)[0]), ['vpsid','vmid'], true) && $value !== '' && $value !== $vm) { throw new \RuntimeException('The saved VM ID differs from this VM. Existing identity fields were preserved.'); }
        }
    }
    public function bind($service, $account, array $detail)
    {
        $now = date('Y-m-d H:i:s');
        Capsule::table('mod_hetznercloud_services')->insert(['service_id' => $service->id, 'account_id' => (int) $account, 'server_id' => (int) $detail['id'],
            'nonce' => bin2hex(random_bytes(16)), 'created_at' => $now, 'updated_at' => $now]);
        Runtime::write('attached.' . $service->id, ['account' => (int) $account, 'vm' => $detail['id'], 'identity' => $detail['identity'], 'admin' => (int) $_SESSION['adminid'], 'at' => time()]);
        NativeService::mirror($service->id);
        Network::save($service->id, $detail['addresses'] ?? []);
    }
}
