(() => {
  'use strict';
  window.HetznerFirewall = {mount(root, request, config) {
    const target = root.querySelector('[data-firewall-content]'), fa = config.labels.dir === 'rtl';
    const tr = (en, persian) => fa ? persian : en;
    let model, busy = false, pending = false, dirty = false, timer, observed = 0, pendingSince = 0;
    const element = (tag, text, className) => { const el = document.createElement(tag); if (text) el.textContent = text; if (className) el.className = className; return el; };
    const button = (text, icon, fn) => {
      const el = element('button', '', 'oc-fw-button'); el.type = 'button'; el.title = text; el.setAttribute('aria-label', text);
      const shape = root.querySelector('[data-firewall-icons]').content.querySelector(`[data-fw-icon="${icon}"]`);
      if (shape) el.append(shape.cloneNode(true)); if (text) el.append(document.createTextNode(text)); el.onclick = fn; return el;
    };
    const toolbar = element('div', '', 'oc-actions'), list = element('div', '', 'oc-fw-rules'), note = element('div', '', 'oc-fw-notice'), heading = element('h3', tr('Firewall rules','قوانین فایروال'));
    const retry = button(tr('Refresh','تازه‌سازی'), 'refresh-cw', () => load(true));
    const add = button(tr('Add rule','افزودن قانون'), 'plus', () => { dirty = true; row({direction:'in',protocol:'tcp',port:'22',source_ips:['0.0.0.0/0','::/0']}); });
    const save = button(tr('Save rules','ذخیره قوانین'), 'save', () => change('FirewallSave'));
    const toggle = button(tr('Enable','فعال‌سازی'), 'shield', () => change(model.enabled ? 'FirewallDisable' : 'FirewallEnable'));
    const remove = button(tr('Delete firewall','حذف فایروال'), 'trash-2', () => change('FirewallDelete'));
    remove.classList.add('oc-danger'); toolbar.append(add,save,toggle,remove,retry);
    const info = element('p', '', 'oc-muted'); note.setAttribute('role','status'); target.append(heading,info,toolbar,note,list);
    function controls() {
      [add,save,toggle,remove].forEach(el => { el.disabled = busy || pending || !model || !config.active; });
      retry.disabled = busy;
      toggle.hidden = !model?.exists; remove.hidden = !model?.exists || model.enabled;
      toggle.lastChild.textContent = model?.enabled ? tr('Disable','غیرفعال‌سازی') : tr('Enable','فعال‌سازی');
      toggle.title = toggle.lastChild.textContent; toggle.setAttribute('aria-label',toggle.title);
      list.querySelectorAll('input,select,button').forEach(el => { el.disabled = busy || pending || !config.active; });
    }
    function field(label, name, value, options) {
      const wrap = element('label',label), input = document.createElement(options ? 'select' : 'input');
      input.setAttribute('form',root.dataset.controlForm); input.dataset.field = name;
      if (options) options.forEach(([key,text]) => input.add(new Option(text,key)));
      else { input.type = 'text'; input.dir = 'ltr'; input.maxLength = name === 'ips' ? 6500 : name === 'description' ? 255 : 20; }
      input.value = value; input.oninput = () => { dirty = true; }; wrap.append(input); return wrap;
    }
    function row(rule) {
      const item = element('div','','oc-fw-rule');
      item.append(field(tr('Direction','جهت'),'direction',rule.direction,[['in',tr('Inbound','ورودی')],['out',tr('Outbound','خروجی')]]),
        field(tr('Protocol','پروتکل'),'protocol',rule.protocol,['tcp','udp','icmp','esp','gre'].map(v => [v,v.toUpperCase()])),
        field(tr('Port / range / any','پورت / بازه / any'),'port',rule.port || 'any'),
        field(tr('IP networks (CIDR)','شبکه‌های IP (CIDR)'),'ips',(rule.source_ips || rule.destination_ips || []).join(', ')),
        field(tr('Description','توضیحات'),'description',rule.description || ''));
      const del = button('', 'trash-2', () => { item.remove(); dirty = true; }); del.title = tr('Remove rule','حذف قانون'); del.setAttribute('aria-label',del.title); item.append(del);
      const protocol = item.querySelector('[data-field=protocol]'), port = item.querySelector('[data-field=port]');
      const portState = () => { port.parentElement.hidden = !['tcp','udp'].includes(protocol.value); };
      protocol.onchange = () => { dirty = true; portState(); }; portState(); list.append(item);
    }
    function collect() {
      return [...list.children].map(item => {
        const value = name => item.querySelector(`[data-field="${name}"]`).value.trim();
        const direction = value('direction'), protocol = value('protocol');
        const rule = {direction,protocol,[direction === 'in' ? 'source_ips' : 'destination_ips']:value('ips').split(/[\s,]+/).filter(Boolean)};
        if (['tcp','udp'].includes(protocol)) rule.port = value('port');
        if (value('description')) rule.description = value('description'); return rule;
      });
    }
    function confirm(action) {
      const dialog = element('dialog','','oc-dialog oc-fw-confirm');
      const title = element('h3',tr('Confirm firewall change','تأیید تغییر فایروال'));
      const warning = element('p',action === 'FirewallDelete' || action === 'FirewallDisable'
        ? tr('Removing this protection can expose server ports.','برداشتن این محافظت ممکن است پورت‌های سرور را در دسترس قرار دهد.')
        : tr('Only allowed inbound traffic can connect. Keep SSH/RDP access permitted. Empty inbound rules block all incoming connections.','فقط ترافیک ورودی مجاز می‌تواند متصل شود. دسترسی SSH یا RDP را مجاز نگه دارید. فهرست خالی قوانین ورودی همهٔ اتصال‌های ورودی را مسدود می‌کند.'));
      const label = element('label',tr('Enter server ID: ','شناسهٔ سرور را وارد کنید: ') + config.vmId), input = element('input');
      input.setAttribute('form',root.dataset.controlForm); input.autocomplete = 'off'; input.dir = 'ltr'; label.append(input);
      const actions = element('div','','oc-actions'), cancel = button(tr('Cancel','انصراف'),'x',() => dialog.close('cancel'));
      const apply = button(tr('Confirm','تأیید'),'shield',() => { if (input.value.trim() === String(config.vmId)) dialog.close('confirm'); });
      apply.disabled = true; input.oninput = () => { apply.disabled = input.value.trim() !== String(config.vmId); }; actions.append(cancel,apply); dialog.append(title,warning,label,actions); root.append(dialog); dialog.showModal(); input.focus();
      return new Promise(resolve => dialog.addEventListener('close',() => { const ok = dialog.returnValue === 'confirm'; dialog.remove(); resolve(ok); },{once:true}));
    }
    async function change(action) {
      if (busy || pending || !model || !config.active) return;
      const rules = action === 'FirewallSave' ? collect() : [];
      if (!await confirm(action)) return;
      busy = true; controls(); note.textContent = tr('Sending...','در حال ارسال...');
      const id = Array.from(crypto.getRandomValues(new Uint8Array(16)),v => v.toString(16).padStart(2,'0')).join('');
      try {
        await request(action,{request_id:id,confirmation:config.vmId,revision:model.revision,rules:JSON.stringify(rules)});
        pending = true; dirty = false; note.textContent = tr('Accepted. Verifying the result...','پذیرفته شد؛ در حال بررسی نتیجه...');
      } catch (error) {
        pending = true; note.textContent = tr('Result unconfirmed. Refresh to check; the request is not resent.','نتیجه تأیید نشده است. برای بررسی تازه‌سازی کنید؛ درخواست دوباره ارسال نمی‌شود.');
      } finally { busy = false; observed = 0; controls(); await load(true, true); root.querySelector('[data-refresh]').click(); }
    }
    async function load(force = false, keepDraft = false) {
      if (busy || (!force && model && !pending && Date.now() - observed < 60000)) return;
      clearTimeout(timer); busy = true; controls();
      try {
        const data = await request('FirewallList'); model = data.firewall; observed = Date.now();
        pending = ['sending','running','uncertain'].includes(data.operation?.state);
        pendingSince = pending ? (pendingSince || Date.now()) : 0;
        info.textContent = model.exists ? (model.enabled ? tr('Enabled','فعال') : tr('Disabled','غیرفعال')) : tr('No managed firewall','فایروال اختصاصی ایجاد نشده است');
        if (model.external) info.textContent += tr(' | Additional administrator-managed protection applies.',' | محافظت اضافی مدیریت‌شده توسط مدیر نیز وجود دارد.');
        note.textContent = pending ? tr('Operation pending. Checking without resending.','عملیات در حال بررسی است؛ بدون ارسال مجدد.') : data.operation?.state === 'rejected' ? tr('The operation was rejected. Review the rules before trying again.','عملیات رد شد. پیش از تلاش دوباره قوانین را بررسی کنید.') : '';
        if (!dirty && !keepDraft) { list.replaceChildren(); model.rules.forEach(row); }
      } catch (error) { note.textContent = error.message || tr('Unable to retrieve firewall.','دریافت فایروال انجام نشد.'); }
      finally { busy = false; controls(); if (pending && !document.hidden && !root.querySelector('[data-view=firewall]').hidden) timer = setTimeout(() => load(true),pendingSince && Date.now() - pendingSince > 120000 ? 60000 : 5000); }
    }
    controls(); return {load};
  }};
})();
