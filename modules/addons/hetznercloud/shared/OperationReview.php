<?php
use WHMCS\Database\Capsule;
if (!defined('WHMCS')) { exit; }
if (!class_exists('WhmcsProviderOperationReviewV1', false)) {
    final class WhmcsProviderOperationReviewV1
    {
        private $adapter;
        private $module;
        private $runtime;
        public function __construct($adapter)
        {
            $this->adapter = $adapter; $this->module = $adapter->module();
            if (!in_array($this->module, ['OneCloud','HetznerCloud','NetlenVps'], true)) { throw new RuntimeException('Unknown provider.'); }
            $this->runtime = 'WHMCS\\Module\\Server\\' . $this->module . '\\Runtime';
        }
        public static function authorize()
        {
            $id = (int) ($_SESSION['adminid'] ?? 0);
            $name = $id ? Capsule::table('tbladmins')->where('id',$id)->value('username') : '';
            $details = $name && function_exists('localAPI') ? localAPI('GetAdminDetails', [], $name) : [];
            $permissions = is_string($details['allowedpermissions'] ?? null) ? array_map('trim',explode(',',$details['allowedpermissions'])) : [];
            if (!$id || ($details['result'] ?? '') !== 'success' || (int) ($details['adminid'] ?? 0) !== $id) { throw new RuntimeException('Verified administrator required.'); }
            foreach (['Addon Modules','View Clients Products/Services','Edit Clients Products/Services'] as $required) {
                if (!in_array($required,$permissions,true)) { throw new RuntimeException($required . ' permission is required.'); }
            }
            if (!in_array('Perform Module Command Operations',$permissions,true) && !in_array('Perform Server Operations',$permissions,true)) { throw new RuntimeException('Module operation permission is required.'); }
        }
        private static function eligible(array $record)
        {
            return ($record['action'] ?? '') === 'Rebuild' && (int) ($record['at'] ?? 0) > 0 && (int) $record['at'] <= time()-300
                && (in_array($record['state'] ?? '',['sending','running','uncertain'],true)
                    || (($record['state'] ?? '') === 'success' && in_array($record['stage'] ?? '',['accepted','installing'],true)));
        }
        private function context($sid, $locked = false)
        {
            $query = Capsule::table('tblhosting')->where('id',$sid);
            if ($locked) { $query->lockForUpdate(); }
            $service = $query->first();
            $product = $service ? Capsule::table('tblproducts')->where('id',$service->packageid) : null;
            if ($locked && $product) { $product->lockForUpdate(); }
            if (!$service || !in_array($service->domainstatus,['Active','Suspended'],true)
                || $product->value('servertype') !== $this->module) { throw new RuntimeException('Provider service identity is not valid.'); }
            if ($locked) {
                $prefix = $this->module === 'OneCloud' ? 'OneCloudV4.' : $this->module . 'V1.';
                Capsule::table('tblconfiguration')->where('setting',$prefix.'operation.'.$sid)->lockForUpdate()->first();
            }
            $runtime = $this->runtime; $record = $runtime::read('operation.' . $sid);
            if (!self::eligible($record)) { throw new RuntimeException('No old pending reinstall is eligible for review.'); }
            if ($this->module === 'OneCloud') {
                if ($locked) {
                    Capsule::table('tblconfiguration')->where('setting','OneCloudV4.binding.'.$sid)->lockForUpdate()->first();
                    Capsule::table('tblcustomfieldsvalues')->where('relid',$sid)->lockForUpdate()->get();
                }
                $binding = $runtime::read('binding.' . $sid);
                $vm = OneCloud_serviceVmId(['serviceid'=>$sid,'pid'=>$service->packageid]);
                $account = $binding['account'] ?? 'legacy';
                if ($vm === '' || !is_string($account)) { throw new RuntimeException('Pinned service identity is missing.'); }
                if (isset($record['vm']) && $record['vm'] !== $vm) { throw new RuntimeException('Operation VM identity differs.'); }
            } else {
                $query = Capsule::table('mod_' . strtolower($this->module) . '_services')->where('service_id',$sid);
                if ($locked) { $query->lockForUpdate(); }
                $row = $query->first();
                if (!$row || $row->terminated || !$row->server_id) { throw new RuntimeException('Pinned service identity is missing.'); }
                $account = (string) $row->account_id; $vm = (string) $row->server_id;
                $binding = ['account'=>$account,'vm'=>$vm,'nonce'=>$row->nonce ?? ''];
                if ((isset($record['account']) && (string) $record['account'] !== $account)
                    || (!empty($record['server']) && (string) $record['server'] !== $vm)) { throw new RuntimeException('Operation account or VM differs.'); }
            }
            $native = ['id'=>(int)$service->id,'client'=>(int)$service->userid,'product'=>(int)$service->packageid,'status'=>$service->domainstatus];
            return ['service'=>$native,'binding'=>$binding,'account'=>$account,'vm'=>$vm,'record'=>$record,
                'fingerprint'=>hash('sha256',json_encode([$this->module,$native,$binding,$record],JSON_THROW_ON_ERROR))];
        }
        public function close(array $input)
        {
            self::authorize();
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !function_exists('check_token')) { throw new RuntimeException('POST with CSRF validation required.'); }
            check_token('WHMCS.admin.default');
            $sid = filter_var($input['service_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$sid || ($input['external_verified'] ?? '') !== '1' || !is_string($input['vm_confirmation'] ?? null)
                || !is_string($input['fingerprint'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D',$input['fingerprint'])) { throw new RuntimeException('Verify completion in the provider panel and explicitly confirm the displayed VM.'); }
            return $this->adapter->withBindingLock($sid,function () use ($sid,$input) {
                $context = $this->context($sid);
                if (!hash_equals($context['fingerprint'],$input['fingerprint']) || !hash_equals($context['vm'],trim($input['vm_confirmation']))) { throw new RuntimeException('The service or operation changed. Reload the review before confirming.'); }
                // Provider adapters perform only authenticated reads. A live, busy VM cannot be reviewed away.
                $observation = $this->adapter->operationReviewLive($sid,$context);
                if (($observation['vm'] ?? '') !== $context['vm'] || ($observation['stable'] ?? false) !== true) { throw new RuntimeException('Provider completion is not ready for administrator review.'); }
                $runtime = $this->runtime;
                Capsule::connection()->transaction(function () use ($sid,$context,$runtime,$observation) {
                    $current = $this->context($sid,true);
                    if (!hash_equals($current['fingerprint'],$context['fingerprint'])) { throw new RuntimeException('Review became stale. Existing records were preserved.'); }
                    $archive = $runtime::read('review.archive.' . $sid);
                    $archive[] = ['operation'=>$current['record'],'reviewed_by'=>(int)$_SESSION['adminid'],'at'=>time(),
                        'vm'=>$current['vm'],'account'=>$current['account'],'observed_state'=>$observation['state']];
                    $archive = array_slice($archive,-4);
                    while (count($archive)>1 && strlen(json_encode($archive,JSON_THROW_ON_ERROR))>50000) { array_shift($archive); }
                    $runtime::write('review.archive.' . $sid,$archive);
                    if ($this->module === 'OneCloud') { $runtime::write('credential.' . $sid,[]); }
                    else {
                        $changes = ['credential'=>null];
                        if ($this->module === 'NetlenVps') { $changes['pending_credential']=null; }
                        else { $runtime::write('credential.pending.' . $sid,[]); }
                        Capsule::table('mod_' . strtolower($this->module) . '_services')->where('service_id',$sid)->update($changes);
                    }
                    Capsule::table('tblhosting')->where('id',$sid)->update(['password'=>'']);
                    $runtime::write('operation.' . $sid,['action'=>'OperationReview','state'=>'success','stage'=>'reviewed','at'=>time(),
                        'id'=>is_string($current['record']['id'] ?? null) && $current['record']['id'] !== '' ? $current['record']['id'] : bin2hex(random_bytes(16)),
                        'request_id'=>is_string($current['record']['request_id'] ?? null) ? $current['record']['request_id'] : '',
                        'account'=>$current['account'],'server'=>$current['vm'],
                        'reviewed_by'=>(int)$_SESSION['adminid'],'prior_fingerprint'=>$current['fingerprint']]);
                });
                $runtime::audit($sid,'OperationReview','closed_locally');
                return ['message'=>self::text('Previous local wait archived. No reinstall or password request was sent. Refresh the service and set a fresh password.',
                    'انتظار قبلی بایگانی شد. هیچ درخواست نصب یا تغییر رمزی ارسال نشد. صفحه سرویس را تازه و رمز جدید تعیین کنید.')];
            });
        }
        private static function text($en,$fa) { return in_array(strtolower($_SESSION['Language'] ?? ''),['fa','farsi','persian'],true) ? $fa : $en; }
        public function render($url,$token,$actionField)
        {
            try { self::authorize(); } catch (Throwable $e) { return; }
            $prefix = $this->module === 'OneCloud' ? 'OneCloudV4.' : $this->module . 'V1.';
            $e = fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $t = fn($en,$fa)=>$e(self::text($en,$fa));
            $icon = ['WHMCS\\Module\\Server\\' . $this->module . '\\PanelIcons','render'];
            foreach (Capsule::table('tblconfiguration')->where('setting','like',$prefix.'operation.%')->limit(200)->get() as $saved) {
                $candidate = json_decode($saved->value,true);
                if (!is_array($candidate) || !self::eligible($candidate)) { continue; }
                $id = substr($saved->setting,strlen($prefix.'operation.'));
                if (!ctype_digit($id)) { continue; }
                try { $context = $this->context((int)$id); } catch (Throwable $e) { continue; }
                echo '<details class="oc-management-section"><summary>' . $icon('shield-check') . $t('Review recovered reinstall','بررسی نصب بازیابی‌شده') . ' #' . (int)$id . ' / VM ' . $e($context['vm']) . '</summary>';
                echo '<form method="post" action="' . $e($url) . '" data-operation-review><input type="hidden" name="token" value="' . $e($token) . '"><input type="hidden" name="' . $e($actionField) . '" value="operation_review"><input type="hidden" name="service_id" value="' . (int)$id . '"><input type="hidden" name="fingerprint" value="' . $e($context['fingerprint']) . '">';
                echo '<p>' . $t('Only after independently verifying completion in the provider panel. This archives the old local wait, not proof of success of the original request. Saved passwords are cleared. No VM operation is sent.',
                    'فقط پس از بررسی پایان کار در پنل ارائه‌دهنده تأیید کنید. انتظار محلی قبلی بایگانی می‌شود، نه اینکه موفقیت درخواست قبلی اعلام شود. رمزهای ذخیره‌شده پاک می‌شوند؛ هیچ عملیاتی روی VM ارسال نمی‌شود.') . '</p>';
                echo '<label>' . $t('Type the VM ID','شناسه VM را وارد کنید') . '<input name="vm_confirmation" required maxlength="120" dir="ltr" autocomplete="off"></label><label><input type="checkbox" name="external_verified" value="1" required> ' . $t('I verified completion and authorize closing only the previous local wait.', 'پایان کار را بررسی کرده‌ام و بستن فقط انتظار محلی قبلی را تأیید می‌کنم.') . '</label><button type="submit">' . $icon('check') . $t('Archive previous wait','بایگانی انتظار قبلی') . '</button><p data-review-result role="status"></p></form></details>';
            }
            $addon = $this->module === 'OneCloud' ? $this->module : strtolower($this->module);
            echo '<script src="../modules/addons/' . $addon . '/shared/operation-review.js?v=2" defer></script>';
        }
    }
}
