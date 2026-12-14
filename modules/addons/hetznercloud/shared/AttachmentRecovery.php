<?php
use WHMCS\Database\Capsule;
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsProviderAttachmentRecoveryV1', false)) {
    final class WhmcsProviderAttachmentRecoveryV1
    {
        public static function rejectedCreate(array $operation, $module)
        {
            if (($operation['action'] ?? '') !== 'CreateAccount' || ($operation['state'] ?? '') !== 'rejected'
                || !empty($operation['server']) || !empty($operation['provider_id']) || !empty($operation['accepted_status'])) { return false; }
            // Netlen's id is a provider operation; other adapters use id for a local request.
            return $module !== 'NetlenVps' || empty($operation['id']);
        }
        public static function fingerprint($value) { return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR)); }
        public static function audit($runtime, $sid, $target, $vm, array $operation)
        {
            $events = $runtime::read('attachment.audit.' . $sid);
            $events[] = ['at'=>time(), 'admin'=>(int) $_SESSION['adminid'], 'source'=>(int) $sid, 'target'=>(int) $target, 'vm'=>(string) $vm,
                'previous'=>array_intersect_key($operation, array_flip(['action','state','stage','at','account','server','code','provider_id']))];
            $runtime::write('attachment.audit.' . $sid, array_slice($events, -20));
        }
        private static function storage($module)
        {
            if (!in_array($module, ['NetlenVps','HetznerCloud'], true)) { throw new RuntimeException('Unsupported binding storage.'); }
            return ['mod_' . strtolower($module) . '_services', 'WHMCS\\Module\\Server\\' . $module . '\\Runtime'];
        }
        public static function tableState($module, $sid, $account, $vm, $lock = false)
        {
            [$table, $runtime] = self::storage($module);
            $query = Capsule::table($table)->where('service_id', $sid);
            $row = ($lock ? $query->lockForUpdate() : $query)->first();
            $operation = $runtime::read('operation.' . $sid);
            $rejected = self::rejectedCreate($operation, $module);
            if ($row || $operation) {
                if (!$rejected || ($row && ($row->server_id !== null || $row->terminated || !empty($row->credential)
                    || !empty($row->rescue_credential) || !empty($row->owned_ips)))) {
                    throw new RuntimeException('Existing or pending service binding preserved. Only a rejected CreateAccount with no allocated VM can be recovered.');
                }
                if (($row && (string) $row->account_id !== $account) || (isset($operation['account']) && (string) $operation['account'] !== $account)) {
                    throw new RuntimeException('Select the account already pinned to this service.');
                }
            }
            $orphans = []; $evidence = [$row, $operation];
            $query = Capsule::table($table)->where('server_id', $vm)->where('service_id', '<>', $sid)->orderBy('service_id');
            foreach (($lock ? $query->lockForUpdate() : $query)->get() as $old) {
                $hosting = Capsule::table('tblhosting')->where('id', $old->service_id);
                if (($lock ? $hosting->lockForUpdate() : $hosting)->first()) { throw new RuntimeException('This VM is already linked to a WHMCS service. Existing services are never replaced.'); }
                if ((string) $old->account_id !== $account || $old->terminated) { throw new RuntimeException('The old VM binding has a different account or is terminated. It was preserved.'); }
                $op = $runtime::read('operation.' . $old->service_id);
                if ($op && !in_array($op['state'] ?? '', ['success','rejected'], true)) { throw new RuntimeException('The deleted service has an unconfirmed operation. Check its result before recovering this VM.'); }
                $orphans[] = (int) $old->service_id; $evidence[] = [$old, $op];
            }
            return ['rejected'=>$rejected, 'orphans'=>$orphans, 'fingerprint'=>self::fingerprint($evidence)];
        }
        public static function prepareTable($module, $sid, $account, $vm, array $expected)
        {
            [$table, $runtime] = self::storage($module);
            $state = self::tableState($module, $sid, $account, $vm, true);
            if ($state !== $expected) { throw new RuntimeException('Binding history changed. Verify and preview again.'); }
            foreach ($state['orphans'] as $oldId) {
                self::audit($runtime, $oldId, $sid, $vm, $runtime::read('operation.' . $oldId));
                $fields = ['server_id'=>null, 'terminated'=>true, 'credential'=>null, 'updated_at'=>date('Y-m-d H:i:s')];
                if ($module === 'NetlenVps') { $fields['pending_credential'] = null; }
                else { $fields['rescue_credential'] = null; $fields['owned_ips'] = null; }
                // Keep a retired row: stale provisioning jobs must not recreate the deleted service.
                Capsule::table($table)->where('service_id', $oldId)->update($fields);
                $runtime::write('operation.' . $oldId, ['action'=>'BindingRecovered', 'state'=>'success', 'at'=>time(), 'target'=>$sid, 'native_done'=>true]);
            }
            if ($state['rejected']) {
                self::audit($runtime, $sid, $sid, $vm, $runtime::read('operation.' . $sid));
                // This row is verified empty, under service and transaction locks; bind() replaces it atomically.
                Capsule::table($table)->where('service_id', $sid)->whereNull('server_id')->delete();
                $runtime::write('operation.' . $sid, ['action'=>'AttachExistingVM', 'state'=>'success', 'stage'=>'completed', 'at'=>time(), 'native_done'=>true]);
            }
        }
    }
}
