<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

final class NativeService
{
    public static function intent($sid, $action, array $params = [])
    {
        $transitions = ['CreateAccount' => ['Pending', 'Active'], 'SuspendAccount' => ['Active', 'Suspended'],
            'UnsuspendAccount' => ['Suspended', 'Active']];
        $service = Capsule::table('tblhosting')->where('id', $sid)->first();
        if ($action === 'TerminateAccount' && $service && in_array($service->domainstatus, ['Pending', 'Active', 'Suspended'], true)) {
            $transitions[$action] = [$service->domainstatus, 'Terminated'];
        }
        if (!isset($transitions[$action])) { return []; }
        [$from, $to] = $transitions[$action];
        if (!$service || $service->domainstatus !== $from) { return []; }
        $guard = ['userid' => $service->userid];
        $reason = '';
        if (in_array($action, ['SuspendAccount', 'UnsuspendAccount'], true)) {
            self::assertPower(['serviceid' => $sid] + $params, $action);
            if (property_exists($service, 'suspendreason')) { $guard['suspendreason'] = $service->suspendreason; }
            $reason = (string) ($params['suspendreason'] ?? $service->suspendreason ?? '');
            // Only an explicit non-billing hold survives a payment/date change.
            if ($action === 'SuspendAccount' && (trim($reason) === '' || self::billingReason($reason))) {
                foreach (['nextduedate', 'billingcycle'] as $field) {
                    if (property_exists($service, $field)) { $guard[$field] = $service->$field; }
                }
            }
            if ($action === 'SuspendAccount' && trim($reason) === '') { $reason = 'Suspension reason not supplied; administrator review required'; }
        }
        return ['product' => (int) $service->packageid, 'from' => $from, 'to' => $to, 'guard' => $guard, 'reason' => $reason];
    }
    public static function complete($sid, array $record)
    {
        $intent = $record['native'] ?? [];
        if (($record['state'] ?? '') !== 'success' || !$intent || !empty($record['native_done'])) { return; }
        $valid = ['CreateAccount' => ['Pending', 'Active'], 'SuspendAccount' => ['Active', 'Suspended'], 'UnsuspendAccount' => ['Suspended', 'Active']];
        if (($record['action'] ?? '') === 'TerminateAccount' && in_array($intent['from'] ?? '', ['Pending', 'Active', 'Suspended'], true)) {
            $valid['TerminateAccount'] = [$intent['from'], 'Terminated'];
        }
        if (($valid[$record['action'] ?? ''] ?? null) !== [$intent['from'] ?? '', $intent['to'] ?? '']) { return; }
        // Compare-and-set preserves cancellations, product changes and other admin decisions.
        $next = $record; $next['native_done'] = true;
        Runtime::updateIfCurrent('operation.' . $sid, $record, $next, function () use ($sid, $record, $next) {
            $next['native']['applied'] = self::apply($sid, $record);
            return $next;
        });
    }
    private static function billingReason($reason)
    {
        return in_array(strtolower(trim((string) $reason)), ['overdue on payment', 'overdue payment'], true);
    }
    public static function assertPower(array $params, $action)
    {
        if (!in_array($action, ['SuspendAccount', 'UnsuspendAccount'], true)) { return; }
        $service = Capsule::table('tblhosting')->where('id', (int) $params['serviceid'])->first();
        if (!$service || !in_array($service->domainstatus, ['Active', 'Suspended'], true)
            || (isset($params['userid']) && (int) $params['userid'] !== (int) $service->userid)
            || (isset($params['pid']) && (int) $params['pid'] !== (int) $service->packageid)
            || (isset($params['packageid']) && (int) $params['packageid'] !== (int) $service->packageid)) {
            throw new \RuntimeException('The native service status or ownership changed. No power request was sent.');
        }
        // An admin session can also be paying an invoice; it is not proof of a manual override.
        $reason = trim((string) ($service->suspendreason ?? ''));
        if ($action === 'UnsuspendAccount' && $reason !== '' && !self::billingReason($reason)) {
            throw new \RuntimeException('This service has a non-billing suspension reason. An administrator must review and clear the reason before unsuspending.');
        }
    }
    private static function apply($sid, array $record)
    {
        $intent = $record['native'];
        $power = in_array($record['action'], ['SuspendAccount', 'UnsuspendAccount'], true);
        // Older pending power journals lack the reason/payment snapshot and cannot safely change native state.
        if ($power && !isset($intent['guard'])) { return false; }
        $query = Capsule::table('tblhosting')->where('id', $sid)->where('packageid', $intent['product'])
            ->where('domainstatus', $intent['from']);
        foreach ($intent['guard'] ?? [] as $field => $value) { $query->where($field, $value); }
        $update = ['domainstatus' => $intent['to']];
        if ($power && array_key_exists('suspendreason', $intent['guard'])) {
            $update['suspendreason'] = $record['action'] === 'SuspendAccount' ? $intent['reason'] : '';
        }
        return $query->update($update) === 1;
    }
    public static function assertPowerRequest($sid, $action)
    {
        if (!in_array($action, ['SuspendAccount', 'UnsuspendAccount'], true)) { return; }
        $record = Runtime::read('operation.' . $sid);
        $intent = $record['native'] ?? [];
        if (($record['action'] ?? '') === $action && ($record['state'] ?? '') === 'success'
            && ($record['native_done'] ?? false) === true && ($intent['applied'] ?? false) === true) {
            $service = (array) Capsule::table('tblhosting')->where('id', $sid)->first();
            $binding = Store::binding($sid);
            // A completed native transition can precede a fresh billing cycle, unlike a lost CAS.
            if (($service['domainstatus'] ?? '') === ($intent['from'] ?? null)
                && (int) ($service['packageid'] ?? 0) === (int) ($intent['product'] ?? -1)
                && (string) ($service['userid'] ?? '') === (string) ($intent['guard']['userid'] ?? '-')
                && (int) ($record['account'] ?? 0) === (int) $binding->account_id
                && (string) ($record['server'] ?? '') === (string) $binding->server_id) { return; }
        }
        self::assertPowerCompletion($sid, $action);
    }
    public static function assertPowerCompletion($sid, $action)
    {
        if (!in_array($action, ['SuspendAccount', 'UnsuspendAccount'], true)) { return; }
        $record = Runtime::read('operation.' . $sid);
        if (($record['action'] ?? '') !== $action || empty($record['native'])) { return; }
        $intent = $record['native'];
        $service = (array) Capsule::table('tblhosting')->where('id', $sid)->first();
        $matches = isset($intent['guard']) && ($service['domainstatus'] ?? '') === $intent['to']
            && (int) ($service['packageid'] ?? 0) === (int) $intent['product'];
        foreach ($intent['guard'] ?? [] as $field => $value) {
            $expected = $field === 'suspendreason' ? ($action === 'SuspendAccount' ? $intent['reason'] : '') : $value;
            if (($service[$field] ?? null) !== $expected) { $matches = false; }
        }
        if (!$matches) {
            throw new \RuntimeException('The provider power operation completed but the native service changed meanwhile. Administrator reconciliation is required; no request was repeated.');
        }
    }
    public static function mirror($sid)
    {
        $row = Store::binding($sid);
        if (!$row->server_id || !Capsule::schema()->hasTable('tblcustomfields')) { return; }
        $service = Capsule::table('tblhosting')->where('id', $sid)->first();
        if (!$service || !Capsule::table('tblproducts')->where(['id' => $service->packageid, 'servertype' => 'HetznerCloud'])->exists()) { return; }
        Runtime::locked('identity-field.' . $service->packageid, function () use ($sid, $service, $row) {
            Capsule::connection()->transaction(function () use ($sid, $service, $row) {
                $fields = Capsule::table('tblcustomfields')->where(['type' => 'product', 'relid' => $service->packageid])->get();
                $fieldId = 0;
                foreach ($fields as $field) {
                    if (strtolower(explode('|', $field->fieldname, 2)[0]) === 'vpsid') { $fieldId = (int) $field->id; break; }
                }
                if (!$fieldId) {
                    $fieldId = Capsule::table('tblcustomfields')->insertGetId(['type' => 'product', 'relid' => $service->packageid,
                        'fieldname' => 'vpsid', 'fieldtype' => 'text', 'description' => 'Provider server ID (managed by the module)',
                        'fieldoptions' => '', 'regexpr' => '', 'adminonly' => 'on', 'required' => '', 'showorder' => '', 'showinvoice' => '', 'sortorder' => 0]);
                }
                // Display-only mirror. Authorization always uses the pinned module binding.
                $key = ['fieldid' => $fieldId, 'relid' => $sid];
                if ((string) Capsule::table('tblcustomfieldsvalues')->where($key)->value('value') !== (string) $row->server_id) {
                    Capsule::table('tblcustomfieldsvalues')->updateOrInsert($key, ['value' => (string) $row->server_id]);
                }
            });
        });
    }
}
