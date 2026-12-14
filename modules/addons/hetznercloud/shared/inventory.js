(() => {
    'use strict';
    document.querySelectorAll('[data-inventory], [data-attachment]').forEach(root => {
        if (root.dataset.ready) return; root.dataset.ready = '1';
        const config = JSON.parse(root.querySelector('[data-inventory-config]').textContent), q = s => root.querySelector(s);
        const tr = (en, fa) => config.fa ? fa : en;
        const standalone = root.hasAttribute('data-attachment');
        let job, rows = [], page = 0, scanning = false, paused = false, ticket = null, attaching = false, previewRevision = 0, needsScan = false;
        const calls = new Map();
        async function request(action, values = {}) {
            const key = action + JSON.stringify(values); if (calls.has(key)) return calls.get(key);
            const call = (async () => {
                const controller = new AbortController(), timer = setTimeout(() => controller.abort(), 35000);
                try {
                    const response = await fetch(config.url, {method:'POST', credentials:'same-origin', signal:controller.signal, headers:{Accept:'application/json'}, body:new URLSearchParams({token:config.token,ajax:'1',[config.actionField]:action,...values})});
                    let data;
                    try { data = await response.json(); }
                    catch (_) { throw new Error(tr('Attachment endpoint unavailable. Check the module activation and administrator addon access, then sign in again.','مسیر ماژول در دسترس نیست. فعال‌بودن افزونه و دسترسی نقش ادمین را بررسی کنید و دوباره وارد شوید.')); }
                    if (!response.ok || data.status !== 'success') throw new Error(data.message || tr('Request not confirmed.','درخواست تأیید نشد.'));
                    return data;
                } catch (e) {
                    if (e.name !== 'AbortError') throw e;
                    if (action === 'inventory_attach') throw new Error(tr('Attachment result not received. Verify and preview again before confirming; the request was not repeated.','نتیجه اتصال دریافت نشد. پیش از تأیید، دوباره بررسی و پیش‌نمایش کنید؛ درخواست تکرار نشد.'));
                    if (action === 'inventory_preview') throw new Error(tr('Verification timed out. Verify and preview again.','بررسی به پایان نرسید. دوباره بررسی و پیش‌نمایش کنید.'));
                    throw new Error(tr('Connection timed out. Resume to check progress.','ارتباط قطع شد؛ برای بررسی پیشرفت، ادامه را بزنید.'));
                }
                finally { clearTimeout(timer); }
            })(); calls.set(key,call);
            try { return await call; } finally { calls.delete(key); }
        }
        function status(text) { q('[data-scan-status]').textContent = text; }
        function progress() {
            if (!job) { q('[data-scan-progress]').hidden = true; q('[data-resume]').hidden = true; status(''); return; }
            q('[data-scan-progress]').hidden = false; q('[data-scan-progress]').max = job.accounts.length; q('[data-scan-progress]').value = job.index;
            status(`${job.count} ${tr('VMs received','VM دریافت شد')} / ${job.pages} ${tr('pages','صفحه')} · ${job.index}/${job.accounts.length} ${tr('accounts','حساب')} ${job.errors.length ? tr('· Incomplete accounts: ','· حساب‌های ناقص: ') + job.errors.map(e=>e.account).join(', ') : ''}`);
            q('[data-resume]').hidden = job.done || scanning;
        }
        function render() {
            const search = q('[data-inventory-search]').value.toLocaleLowerCase();
            const project = q('[data-inventory-project]').value;
            const filtered = rows.filter(r => (!project || r.project === project) && [r.id,r.name,r.accountName,r.project,r.ipv4,r.ipv6,...r.bindings.map(b=>b.service)].join(' ').toLocaleLowerCase().includes(search));
            page = Math.max(0,Math.min(page,Math.ceil(filtered.length/25)-1));
            q('[data-inventory-rows]').replaceChildren();
            filtered.slice(page*25,page*25+25).forEach(row => {
                const tr = document.createElement('tr');
                [row.id,row.name,`${row.accountName} / ${row.project || '-'}`,`${row.ipv4 || ''} ${row.ipv6 || ''}`,row.fresh ? row.state : (config.fa ? 'تأیید مجدد نشده' : 'Not reverified')].forEach((value,index) => { const td = document.createElement('td'); td.textContent = value; if (index === 0 || index === 3) td.dir = 'ltr'; tr.append(td); });
                if (!row.fresh) tr.lastElementChild.title = `${config.fa ? 'آخرین وضعیت دریافتی' : 'Last observed status'}: ${row.state || '-'}`;
                const linked = document.createElement('td');
                row.bindings.forEach(b => {
                    const a = document.createElement(b.deleted ? 'span' : 'a');
                    if (b.deleted) a.textContent = `#${b.service} (${config.fa ? 'سرویس حذف‌شده؛ اتصال باقی‌مانده' : 'deleted service; retained binding'})`;
                    else { a.href = `clientsservices.php?userid=${Number(b.client)}&id=${Number(b.service)}`; a.textContent = `#${b.service} / #${b.client}`; a.dir = 'ltr'; }
                    linked.append(a,document.createElement('br'));
                });
                if (!row.bindings.length) linked.textContent = config.fa ? 'بدون اتصال محلی' : 'No local binding';
                const at = document.createElement('td'); at.textContent = row.observedAt ? new Date(row.observedAt*1000).toLocaleString(config.fa?'fa-IR':'en-GB') : '-';
                if (!row.fresh) at.textContent += config.fa ? ' (تأیید مجدد نشده)' : ' (not reverified)';
                tr.append(linked,at); q('[data-inventory-rows]').append(tr);
            });
            q('[data-page-count]').textContent = `${page+1} / ${Math.max(1,Math.ceil(filtered.length/25))} (${filtered.length})`;
            q('[data-page-prev]').disabled = page===0; q('[data-page-next]').disabled = (page+1)*25>=filtered.length;
        }
        async function snapshot() {
            const data = await request('inventory_snapshot');
            if (!Array.isArray(data.rows)) throw new Error(tr('Inventory could not be verified.','فهرست سرورها تأیید نشد.'));
            rows = data.rows; job = data.job?.id ? data.job : null; needsScan = data.needsScan === true;
            const select = q('[data-inventory-project]'), selected = select.value;
            select.replaceChildren(new Option(tr('All projects','تمام پروژه‌ها'), ''));
            [...new Set(rows.map(r=>r.project).filter(Boolean))].sort().forEach(p=>select.add(new Option(p,p)));
            select.value = [...select.options].some(o=>o.value===selected) ? selected : '';
            render(); progress();
        }
        async function scan(restart) {
            if (scanning) return; scanning = true; paused = false;
            q('[data-scan]').disabled = true; q('[data-resume]').hidden = true; q('[data-pause]').hidden = false;
            status(tr('Checking inventory...','در حال بررسی فهرست سرورها...'));
            try {
                if (restart) job = (await request('inventory_start')).job;
                else await snapshot();
                while (job && !job.done && !paused) { job = (await request('inventory_step',{job:job.id,revision:job.revision})).job; progress(); }
                await snapshot();
            } catch (e) { status(e.message); }
            finally { scanning = false; q('[data-scan]').disabled = false; q('[data-pause]').hidden = true; q('[data-resume]').hidden = !job || job.done; }
        }
        if (!standalone) {
        q('[data-scan]').onclick = () => scan(true); q('[data-resume]').onclick = () => scan(false); q('[data-pause]').onclick = () => { paused = true; };
        q('[data-inventory-search]').oninput = () => { page = 0; render(); };
        q('[data-inventory-project]').onchange = () => { page = 0; render(); };
        q('[data-page-prev]').onclick = () => { page--; render(); }; q('[data-page-next]').onclick = () => { page++; render(); };
        }
        const editFields = ['service','account','vm'];
        editFields.forEach(name => q(`[data-attach-${name}]`).addEventListener('input',()=>{ previewRevision++; ticket = null; q('[data-attach-detail]').hidden = true; q('[data-attach-status]').textContent = ''; }));
        q('[data-attach-preview]').onclick = async () => {
            const button = q('[data-attach-preview]'); if (attaching) return; button.disabled = true; ticket = null; q('[data-attach-detail]').hidden = true;
            const revision = ++previewRevision;
            button.setAttribute('aria-busy','true');
            q('[data-attach-status]').textContent = tr('Verifying VM and service...','در حال بررسی VM و سرویس...');
            const values = Object.fromEntries(editFields.map(name=>[name,q(`[data-attach-${name}]`).value]));
            try {
                const data = await request('inventory_preview',values);
                if (revision !== previewRevision || editFields.some(name=>q(`[data-attach-${name}]`).value !== values[name])) return;
                ticket = data.preview; const dl = q('[data-attach-detail] dl'); dl.replaceChildren();
                [[tr('Service / Client','سرویس / مشتری'),`#${ticket.service} / #${ticket.client}`],['VM',`${ticket.vm} (${ticket.detail.name})`],[tr('Account / Project','حساب / پروژه'),`${ticket.account} / ${ticket.detail.project || '-'}`],['IP',`${ticket.detail.ipv4 || ''} ${ticket.detail.ipv6 || ''}`]].forEach(([name,value])=>{const dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=name;dd.textContent=value;dl.append(dt,dd);});
                const recovery = ticket.recovery || {}, recoveryRows = [];
                if (recovery.rejected) recoveryRows.push([tr('Rejected creation','ساخت ردشده'),tr('No VM allocated; history will be archived.','هیچ VM تخصیص نیافته؛ سابقه بایگانی می‌شود.')]);
                if (recovery.orphans?.length) recoveryRows.push([tr('Deleted WHMCS services','سرویس‌های حذف‌شده از WHMCS'),recovery.orphans.map(id=>`#${id}`).join(', ')]);
                recoveryRows.forEach(([name,value])=>{const dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=name;dd.textContent=value;dl.append(dt,dd);});
                q('[data-attach-recovery]').hidden = !recoveryRows.length; q('[data-attach-recover]').checked = false;
                q('[data-attach-confirm]').disabled = !!recoveryRows.length;
                q('[data-attach-detail]').hidden = false; q('[data-attach-status]').textContent = tr('Only the local VM binding is changed. Billing, dates and passwords are preserved.','فقط اتصال محلی VM ثبت می‌شود؛ صورتحساب، تاریخ‌ها و رمزها تغییر نمی‌کنند.');
            } catch(e) { if (revision === previewRevision) q('[data-attach-status]').textContent = e.message; }
            finally { button.disabled = false; button.removeAttribute('aria-busy'); }
        };
        q('[data-attach-recover]').onchange = () => { q('[data-attach-confirm]').disabled = attaching || (!q('[data-attach-recovery]').hidden && !q('[data-attach-recover]').checked); };
        q('[data-attach-confirm]').onclick = async () => {
            if (!ticket || attaching || (!q('[data-attach-recovery]').hidden && !q('[data-attach-recover]').checked)) return; attaching = true; q('[data-attach-confirm]').disabled = true;
            q('[data-attach-confirm]').setAttribute('aria-busy','true');
            q('[data-attach-status]').textContent = tr('Attaching VM...','در حال اتصال VM...');
            editFields.forEach(name => { q(`[data-attach-${name}]`).disabled = true; });
            try {
                await request('inventory_attach',{ticket:ticket.id,recover:q('[data-attach-recover]').checked?'1':'0'});
                q('[data-attach-status]').textContent = tr('VM attached. WHMCS status, billing, dates and passwords were not changed.','VM متصل شد. وضعیت WHMCS، صورتحساب، تاریخ‌ها و رمزها تغییر نکردند.');
                ticket = null; q('[data-attach-detail]').hidden = true;
                if (standalone) { q('[data-attach-reload]').hidden = false; q('[data-attach-preview]').disabled = true; }
                else await snapshot().catch(e => status(e.message));
            }
            catch(e) { ticket = null; q('[data-attach-detail]').hidden = true; q('[data-attach-status]').textContent = e.message; }
            finally {
                attaching = false; q('[data-attach-confirm]').disabled = false; q('[data-attach-confirm]').removeAttribute('aria-busy');
                editFields.forEach(name => { q(`[data-attach-${name}]`).disabled = false; });
            }
        };
        function select(view) { root.querySelectorAll('[data-inventory-tab]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.inventoryTab===view))); root.querySelectorAll('[data-inventory-view]').forEach(el=>{el.hidden=el.dataset.inventoryView!==view;}); }
        function refreshStaleInventory() {
            if (!needsScan || scanning || document.hidden || q('[data-inventory-view="remote"]').hidden) return;
            needsScan = false;
            scan(!job || job.done);
        }
        root.querySelectorAll('[data-inventory-tab]').forEach(button=>{button.onclick=()=>{ select(button.dataset.inventoryTab); refreshStaleInventory(); };});
        if (standalone) q('[data-attach-reload]').onclick = () => location.reload();
        else {
            if (location.hash==='#services' || ['inventory_view','search','list_page','service_page'].some(key=>new URL(location.href).searchParams.has(key))) select('services');
            snapshot().then(refreshStaleInventory).catch(e=>status(e.message));
        }
    });
})();
