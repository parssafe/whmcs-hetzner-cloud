<?php
use WHMCS\Database\Capsule;
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsPaidResumeV1', false)) {
    final class WhmcsPaidResumeV1
    {
        private static $dispatch = [];
        private static function runtime($m)
        {
            if (!in_array($m, ['NetlenVps', 'HetznerCloud', 'OneCloud'], true)) { throw new RuntimeException('Invalid provider.'); }
            return 'WHMCS\\Module\\Server\\' . $m . '\\Runtime';
        }
        private static function prefix($m) { return $m . ($m === 'OneCloud' ? 'V4.' : 'V1.') . 'paidresume.'; }
        private static function pending($op)
        {
            return in_array($op['state'] ?? '', ['running','sending','uncertain'], true)
                || (($op['action'] ?? '') === 'Rebuild' && in_array($op['stage'] ?? '', ['installing','accepted'], true));
        }
        private static function identity($m, $op)
        {
            return (string) ($m === 'NetlenVps' ? ($op['request_id'] ?? '') : ($op['id'] ?? ''));
        }
        private static function billing($reason)
        {
            return in_array(strtolower(trim((string) $reason)), ['overdue on payment','overdue payment'], true);
        }
        private static function snapshot($m, $sid)
        {
            $s = Capsule::table('tblhosting')->where('id', $sid)->first();
            if (!$s || $s->domainstatus !== 'Suspended' || !self::billing($s->suspendreason ?? '')
                || empty($s->nextduedate)) { return null; }
            $ctx = WhmcsProviderWaitRecoveryV1::context($m, $sid);
            if (!$ctx) { return null; }
            $bill = Capsule::table('tblinvoiceitems as it')->join('tblinvoices as i','i.id','=','it.invoiceid')
                ->where('it.type','Hosting')->where('it.relid',$sid)->where('i.userid',$ctx['client']);
            if ((clone $bill)->whereIn('i.status',['Unpaid','Payment Pending','Collections'])->where('i.duedate','<=',date('Y-m-d'))->exists()) { return null; }
            $invoice = $bill->whereIn('i.status',['Paid','Refunded','Chargeback'])->orderBy('i.id','desc')->first(['i.id','i.status']);
            return $invoice && $invoice->status === 'Paid' ? ['ctx'=>$ctx,'invoice'=>(int)$invoice->id,'cycle'=>(string)$s->billingcycle,
                'due'=>(string)$s->nextduedate,'reason'=>(string)$s->suspendreason] : null;
        }
        private static function current($m, $sid, $job)
        {
            $s = self::snapshot($m,$sid);
            if (!$s || $s['due'] < date('Y-m-d') || $s['due'] < $job['snapshot']['due']) { return false; }
            // WHMCS may advance the due date after the native callback returns.
            $s['due'] = $job['snapshot']['due'];
            return $s === $job['snapshot'];
        }
        private static function capture($m,$sid)
        {
            try { return self::snapshot($m,$sid); }
            catch (Throwable $e) {
                $rt=self::runtime($m); $rt::audit($sid,'PaidUnsuspend','billing_evidence_unavailable');
                return null;
            }
        }
        private static function row($m,$sid)
        {
            return Capsule::table('tblconfiguration')->where('setting',self::prefix($m) . $sid);
        }
        public static function beforeStart($m,$sid)
        {
            $job = self::$dispatch[$m . ':' . $sid] ?? null;
            if (!$job) { return; }
            $rt = self::runtime($m);
            if ($job['action'] === 'UnsuspendAccount' || !self::current($m,$sid,$job)
                || self::identity($m,$rt::read('operation.' . $sid)) !== $job['id']) {
                throw new RuntimeException('Automatic reopening cannot issue another start for this service.');
            }
        }
        public static function request($m, array $params, callable $native)
        {
            $sid = (int)$params['serviceid']; $rt = self::runtime($m);
            $key = $m . ':' . $sid;
            if (isset(self::$dispatch[$key])) {
                if (!self::current($m,$sid,self::$dispatch[$key])) { return 'Billing or service identity changed. No start was sent.'; }
                return $native();
            }
            return $rt::locked('paidresume.' . $sid, function () use ($m,$params,$sid,$rt,$native) {
                $op = $rt::read('operation.' . $sid);
                $id = self::identity($m,$op);
                if ($id !== '' && self::pending($op) && !in_array($op['action'] ?? '', ['TerminateAccount','CreateAccount'],true)) {
                    $snapshot = self::capture($m,$sid);
                    if ($snapshot && (!isset($params['userid']) || (int)$params['userid'] === $snapshot['ctx']['client'])
                        && (!isset($params['pid']) || (int)$params['pid'] === $snapshot['ctx']['product'])
                        && (($op['action'] ?? '') !== 'SuspendAccount' || self::billingStop($m,$op,$snapshot))) {
                        $rt::write('paidresume.' . $sid,['snapshot'=>$snapshot,'id'=>$id,'action'=>$op['action'],'at'=>time()]);
                    }
                }
                $result = $native();
                if ($result === 'success') { self::row($m,$sid)->delete(); }
                elseif ($m === 'OneCloud') {
                    // This adapter verifies power but leaves the native status change to WHMCS.
                    $sent = $rt::read('operation.' . $sid);
                    if (($sent['action'] ?? '') === 'UnsuspendAccount' && self::pending($sent)
                        && self::identity($m,$sent) !== '' && ($snapshot = self::capture($m,$sid))) {
                        $rt::write('paidresume.' . $sid,['snapshot'=>$snapshot,'id'=>self::identity($m,$sent),
                            'action'=>'UnsuspendAccount','at'=>time()]);
                    }
                }
                if ($result === 'The previous operation is pending. Refresh its status before another request.'
                    && $rt::read('paidresume.' . $sid)) {
                    return 'Paid reopening queued. WHMCS will check the previous operation automatically; no duplicate command was sent.';
                }
                return $result;
            });
        }
        private static function billingStop($m,$op,$snapshot)
        {
            $ctx = $snapshot['ctx'];
            $guard = $m === 'OneCloud' ? ($op['native_guard'] ?? []) : ($op['native']['guard'] ?? []);
            $product = $m === 'OneCloud' ? ($guard['packageid'] ?? 0) : ($op['native']['product'] ?? 0);
            return ($m === 'OneCloud' ? ($op['cause'] ?? '') === 'billing' : self::billing($op['native']['reason'] ?? ''))
                && (int)($guard['userid'] ?? 0) === $ctx['client'] && (int)$product === $ctx['product']
                && (string)($op['account'] ?? '') === (string)$ctx['binding']['account']
                && (string)($op['vm'] ?? $op['server'] ?? '') === (string)$ctx['binding']['server'];
        }
        /** Called under the provider journal lock, only with bound, fresh VM evidence. */
        public static function obsoleteStop($m,$sid,$op,$power,$idle,$terminalReceipt = false)
        {
            if (($op['action'] ?? '') !== 'SuspendAccount' || !self::pending($op)) { return false; }
            $rt = self::runtime($m); $job = $rt::read('paidresume.' . $sid);
            if (!$job || $job['id'] !== self::identity($m,$op) || $job['action'] !== 'SuspendAccount'
                || !$idle || !self::current($m,$sid,$job) || !self::billingStop($m,$op,$job['snapshot'])) { return false; }
            $guard = $op['native_guard'] ?? $op['native']['guard'] ?? [];
            $due = Capsule::table('tblhosting')->where('id',$sid)->value('nextduedate');
            if (empty($guard['nextduedate']) || $due <= $guard['nextduedate'] || ($guard['billingcycle'] ?? null) !== $job['snapshot']['cycle']) { return false; }
            // Running alone does not disprove a delayed shutdown, however old the request is.
            if ($power !== 'stopped' && !($power === 'running' && $terminalReceipt)) { return false; }
            if ($rt::read('operation.' . $sid) !== $op) { return false; }
            $op['state'] = 'rejected'; $op['stage'] = 'superseded_by_paid_renewal';
            $op['outcome'] = $power === 'stopped' ? 'stop_observed' : 'terminal_receipt';
            $rt::write('operation.' . $sid,$op);
            $rt::audit($sid,'SuspendAccount','superseded_by_paid_renewal');
            return true;
        }
        public static function drain($m, ?callable $dispatch = null)
        {
            $rt = self::runtime($m); $prefix = self::prefix($m);
            $cursor = $rt::read('paidresumeCursor')['key'] ?? '';
            $rows = Capsule::table('tblconfiguration')->where('setting','like',$prefix . '%')->where('setting','>',$cursor)
                ->orderBy('setting')->limit(12)->pluck('setting');
            $deadline = microtime(true)+8; $last = '';
            foreach ($rows as $name) {
                if (microtime(true)>$deadline) { break; }
                $last=$name; $sid=(int)substr($name,strlen($prefix));
                try { $rt::locked('paidresume.' . $sid,function () use ($m,$sid,$rt,$dispatch) {
                    $job=$rt::read('paidresume.' . $sid); if (!$job) { return; }
                    $row=self::row($m,$sid);
                    if ($job['at'] < time()-7*86400 || !self::current($m,$sid,$job)) {
                        $rt::audit($sid,'PaidUnsuspend','expired_or_billing_changed'); $row->delete(); return;
                    }
                    $op=$rt::read('operation.' . $sid);
                    $id=self::identity($m,$op);
                    if ($id !== $job['id'] || (($op['action'] ?? '') !== $job['action']
                        && !(($op['action'] ?? '') === 'OperationRecovery' && ($op['previous_action'] ?? '') === $job['action']))) { $row->delete(); return; }
                    if (self::pending($op)) { return; }
                    if (!in_array($op['state'] ?? '',['success','rejected'],true)
                        || ($job['action'] === 'UnsuspendAccount' && $op['state'] !== 'success')) { $row->delete(); return; }
                    if (($job['next_check'] ?? 0) > time()) { return; }
                    $job['tries']=min(6,1+(int)($job['tries'] ?? 0));
                    $job['next_check']=time()+min(3600,60*(2**$job['tries']));
                    $rt::write('paidresume.' . $sid,$job);
                    $key=$m . ':' . $sid; self::$dispatch[$key]=$job;
                    try {
                        $reply=$dispatch ? $dispatch($sid) : localAPI('ModuleUnsuspend',['serviceid'=>$sid]);
                        $after=$rt::read('operation.' . $sid);
                        if (($reply['result'] ?? '') === 'success') { $row->delete(); }
                        elseif (self::identity($m,$after) !== $job['id']) {
                            if ($m === 'OneCloud' && ($after['action'] ?? '') === 'UnsuspendAccount' && self::pending($after)) {
                                $job['id']=self::identity($m,$after); $job['action']='UnsuspendAccount';
                                $rt::write('paidresume.' . $sid,$job);
                            } else { $row->delete(); }
                        }
                        $rt::audit($sid,'PaidUnsuspend',($reply['result'] ?? '') === 'success' ? 'completed' : 'not_confirmed');
                    } finally { unset(self::$dispatch[$key]); }
                }); } catch (Throwable $e) { $rt::audit($sid,'PaidUnsuspend','deferred'); }
            }
            if ($last !== '' || $cursor !== '') { $rt::write('paidresumeCursor',['key'=>count($rows) < 12 && $last === $rows->last() ? '' : $last]); }
        }
    }
}
