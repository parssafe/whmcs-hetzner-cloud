<?php
namespace WHMCS\Module\Server\HetznerCloud;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) { exit; }

final class OsPolicy
{
    private const PROVIDER = 'HetznerCloud';
    private const KIND = 'OS Image';
    private const LOCK = 'shared-os';
    private const STRICT_ARCH = true;
    private const ID = 'id';
    private const LABEL = 'description';

    public static function rules()
    {
        // Architecture is determined by the ordered plan or the bound server, never a global x86 switch.
        return array_merge(Runtime::read('os.policy') + ['mode' => 'all', 'selected' => []], ['x86_only' => false]);
    }
    public static function architecture(array $image)
    {
        $raw = $image['architecture'] ?? $image['arch'] ?? '';
        if (!is_string($raw)) { return 'unknown'; }
        $raw = strtolower(trim($raw));
        if (in_array($raw, ['x86', 'x86_64', 'amd64', 'i386', 'i686'], true)) { return 'x86'; }
        if (in_array($raw, ['arm', 'arm64', 'aarch64'], true)) { return 'arm'; }
        if ($raw !== '') { return 'other'; }
        $label = (string) ($image[self::LABEL] ?? $image['name'] ?? '');
        if (preg_match('/\b(?:arm64|aarch64|arm)\b/i', $label)) { return 'arm'; }
        if (preg_match('/\b(?:x86(?:_64)?|amd64|i386|i686)\b/i', $label)) { return 'x86'; }
        return 'unknown';
    }
    private static function accepts($id, $arch, array $rules)
    {
        if (!in_array($arch, ['x86', 'arm'], true)) { return false; }
        return $rules['mode'] === 'all' || in_array((string) $id, $rules['selected'], true);
    }
    public static function allowed(array $image, $rules = null)
    {
        return self::accepts($image[self::ID] ?? '', self::architecture($image), $rules ?? self::rules());
    }
    public static function filter(array $images)
    {
        $rules = self::rules();
        return array_values(array_filter($images, function ($image) use ($rules) { return self::allowed($image, $rules); }));
    }
    private static function verify($id)
    {
        $option = Capsule::table('tblproductconfigoptions')->where('id', $id)->first();
        if (!$option || explode('|', $option->optionname)[0] !== self::KIND
            || Capsule::table('tblproductconfiglinks')->join('tblproducts AS p', 'p.id', '=', 'tblproductconfiglinks.pid')
                ->where('tblproductconfiglinks.gid', $option->gid)->where('p.servertype', '!=', self::PROVIDER)->exists()) {
            throw new \RuntimeException('OS option ownership could not be verified. No changes were made.');
        }
    }
    private static function options()
    {
        $ids = [];
        $groups = Capsule::table('tblproductconfiglinks')->join('tblproducts AS p', 'p.id', '=', 'tblproductconfiglinks.pid')
            ->where('p.servertype', self::PROVIDER)->pluck('tblproductconfiglinks.gid')->all();
        foreach (Capsule::table('tblproductconfigoptions')->whereIn('gid', $groups)->get() as $option) {
            if (explode('|', $option->optionname)[0] === self::KIND) { $ids[] = (int) $option->id; }
        }
        $shared = Runtime::read('shared.os'); $global = Runtime::read('shared.os.global');
        foreach ($shared['architectures'] ?? [] as $id) { if ($id) { $ids[] = (int) $id; } }
        foreach ([$shared['id'] ?? 0, $global['option'] ?? 0] as $id) { if ($id) { $ids[] = (int) $id; } }
        return array_values(array_unique($ids));
    }
    public static function choices()
    {
        $choices = [];
        foreach (self::options() as $id) {
            self::verify($id); $metadata = Runtime::read('os.catalog.' . $id);
            foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->orderBy('sortorder')->get() as $sub) {
                [$value, $label] = array_pad(explode('|', $sub->optionname, 2), 2, '');
                $choices[$value] = ['name' => $label ?: $value, 'arch' => $metadata[$value]['arch'] ?? self::architecture([self::LABEL => $label])];
            }
        }
        foreach (self::rules()['selected'] as $id) { if (!isset($choices[$id])) { $choices[$id] = ['name' => 'Saved image #' . $id, 'arch' => 'unknown']; } }
        return $choices;
    }
    // Called inside the existing option synchronization lock/transaction, after provider visibility is written.
    public static function synced($id, array $images)
    {
        self::verify($id); $metadata = [];
        foreach ($images as $image) { $metadata[(string) $image[self::ID]] = ['arch' => self::architecture($image)]; }
        Runtime::write('os.catalog.' . $id, $metadata); self::apply($id, true);
    }
    private static function apply($id, $fresh = false)
    {
        self::verify($id); $rules = self::rules(); $metadata = Runtime::read('os.catalog.' . $id);
        $groupArch = Runtime::read('os.arch.' . $id)['architecture'] ?? null;
        $blocked = Runtime::read('os.blocked.' . $id); $next = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->lockForUpdate()->get() as $sub) {
            [$value, $label] = array_pad(explode('|', $sub->optionname, 2), 2, '');
            $previous = $blocked[$sub->id] ?? null;
            if ($previous && ($previous['value'] ?? null) !== $value) { $previous = null; }
            $arch = $metadata[$value]['arch'] ?? self::architecture([self::LABEL => $label]);
            if (!self::accepts($value, $arch, $rules) || ($groupArch !== null && $arch !== $groupArch)) {
                $next[$sub->id] = ['value' => $value, 'hidden' => !$fresh && $previous ? $previous['hidden'] : (int) $sub->hidden];
                if ((int) $sub->hidden !== 1) { Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['hidden' => 1]); }
            } elseif (!$fresh && $previous) {
                Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['hidden' => $previous['hidden']]);
            }
        }
        Runtime::write('os.blocked.' . $id, $next);
    }
    public static function save(array $input)
    {
        return Runtime::locked(self::LOCK, function () use ($input) {
            return Capsule::connection()->transaction(function () use ($input) {
                $mode = $input['os_mode'] ?? ''; $selected = $input['os_selected'] ?? [];
                if (!in_array($mode, ['all', 'selected'], true) || !is_array($selected) || count($selected) > 2000
                    || !in_array($input['os_x86_only'] ?? '', ['', '1'], true)) { throw new \InvalidArgumentException('Invalid operating system policy.'); }
                $choices = self::choices(); $ids = [];
                foreach ($selected as $id) {
                    if (!is_string($id) || strlen($id) > 120 || !isset($choices[$id])) { throw new \InvalidArgumentException('Unknown operating system selection. Refresh the OS options.'); }
                    $ids[] = $id;
                }
                Runtime::write('os.policy', ['mode' => $mode, 'selected' => array_values(array_unique($ids)), 'x86_only' => false]);
                foreach (self::options() as $id) { self::apply($id); }
                return ['message' => 'Operating system policy saved across all products and accounts. Existing service selections and prices were preserved.'];
            });
        });
    }
    public static function enforce()
    {
        return Runtime::locked(self::LOCK, function () {
            return Capsule::connection()->transaction(function () {
                foreach (self::options() as $id) { self::apply($id); }
            });
        });
    }
    public static function render()
    {
        $rules = self::rules(); $choices = self::choices();
        $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
        $html = '<fieldset data-os-policy data-strict-arch="' . (int) self::STRICT_ARCH . '"><legend>Allowed operating systems</legend><label>OS availability<select name="os_mode"><option value="all"' . ($rules['mode'] === 'all' ? ' selected' : '') . '>All eligible images</option><option value="selected"' . ($rules['mode'] === 'selected' ? ' selected' : '') . '>Selected images only</option></select></label>';
        $html .= '<div style="max-height:340px;overflow:auto"><table><thead><tr><th>Allowed</th><th>Operating system</th><th>Arch</th><th>ID</th></tr></thead><tbody>';
        foreach ($choices as $id => $choice) {
            $checked = self::accepts($id, $choice['arch'], $rules);
            $html .= '<tr><td><input type="checkbox" name="os_selected[]" value="' . $e($id) . '" data-os-choice data-arch="' . $e($choice['arch']) . '" aria-label="' . $e($choice['name']) . '"' . ($checked ? ' checked' : '') . '></td><td>' . $e($choice['name']) . '</td><td>' . $e($choice['arch']) . '</td><td>' . $e($id) . '</td></tr>';
        }
        if (!$choices) { $html .= '<tr><td colspan="4">No synchronized OS options.</td></tr>'; }
        return $html . '</tbody></table></div></fieldset>';
    }
}
