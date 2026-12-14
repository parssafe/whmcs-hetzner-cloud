(() => {
    'use strict';
    const root = document.querySelector('.hc-admin'); if (!root) return;
    root.querySelectorAll('[data-confirm]').forEach(button => button.addEventListener('click', event => { if (!confirm(button.dataset.confirm)) event.preventDefault(); }));
    root.querySelector('.hc-catalog-account select')?.addEventListener('change', event => event.target.form.requestSubmit());
    root.querySelectorAll('form:not(.hc-import)').forEach(form => form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (form.dataset.submitting) { event.preventDefault(); return; }
        form.dataset.submitting = 'true'; form.setAttribute('aria-busy', 'true');
        form.querySelectorAll('button[type=submit]').forEach(button => { button.disabled = true; button.dataset.submitting = 'true'; button.setAttribute('aria-busy', 'true'); });
    }));
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        root.querySelectorAll('[data-submitting]').forEach(element => { delete element.dataset.submitting; element.removeAttribute('aria-busy'); if (element.tagName === 'BUTTON') element.disabled = false; });
    });
    const mapping = root.querySelector('.hc-mapping');
    if (mapping) {
        const locations = JSON.parse(root.querySelector('[data-plan-locations]').textContent);
        const type = mapping.querySelector('[name=type]'), location = mapping.querySelector('[name=location]');
        const filterLocations = () => {
            const available = locations[type.value] || [];
            for (const option of location.options) option.hidden = option.disabled = !!option.value && !available.includes(option.value);
            if (location.selectedOptions[0]?.disabled) location.value = '';
        };
        type.addEventListener('change', filterLocations); filterLocations();
    }
    const labels = {showRows:'Rows', search:'Search this table', pagination:'Table pages', first:'First page', previous:'Previous page', next:'Next page', last:'Last page', recordsRange:'{start}-{end} of {total}'};
    root.querySelectorAll('[data-local-table]').forEach(table => {
        const rows = Array.from(table.tBodies[0].rows).filter(row => !row.hasAttribute('data-empty'));
        if (!rows.length) return;
        const empty = table.tBodies[0].insertRow(); empty.hidden = true; empty.dataset.empty = '';
        const cell = empty.insertCell(); cell.colSpan = table.tHead.rows[0].cells.length; cell.textContent = 'No matching records.';
        const controls = new window.HetznerCloudTableControls(root, table.closest('.hc-scroll'), labels, render, 10);
        function render() {
            const query = controls.search.value.trim().toLocaleLowerCase();
            const matches = rows.filter(row => row.textContent.toLocaleLowerCase().includes(query));
            const range = controls.range(matches.length); const visible = new Set(matches.slice(range.start, range.end));
            rows.forEach(row => { row.hidden = !visible.has(row); }); empty.hidden = matches.length > 0;
        }
        render();
    });
    const form = root.querySelector('.hc-import'); if (!form) return;
    const rate = form.querySelector('[name=rate]'), markup = form.querySelector('[name=markup]'), currency = form.querySelector('[name=currency]');
    const amounts = new Intl.NumberFormat(document.documentElement.lang || 'en', {minimumFractionDigits:2, maximumFractionDigits:2});
    function previewPrices() {
        const valid = rate.value !== '' && markup.value !== '' && rate.validity.valid && markup.validity.valid && Number(rate.value) <= 1e12 && !!currency.value;
        const factor = Number(rate.value) * (1 + Number(markup.value) / 100), code = currency.selectedOptions[0]?.textContent || '';
        form.querySelectorAll('[data-base-cost]').forEach(row => {
            const base = Math.round(Number(row.dataset.baseCost) * factor * 100) / 100;
            const ipv4 = Math.round(Number(row.dataset.ipv4Cost) * factor * 100) / 100;
            const bounded = valid && Number.isFinite(base) && base < 1e12 && Number.isFinite(ipv4) && ipv4 < 1e12;
            row.querySelector('[data-price-base]').textContent = bounded ? amounts.format(base) + ' ' + code : '-';
            row.querySelector('[data-price-ipv4]').textContent = bounded ? amounts.format(base + ipv4) + ' ' + code : '-';
        });
    }
    [rate, markup, currency].forEach(input => input.addEventListener('input', previewPrices)); previewPrices();
    const progress = root.querySelector('.hc-progress'), retry = root.querySelector('[data-resume]');
    let job, busy = false;
    const selections = Array.from(form.querySelectorAll('[name="types[]"]')), selectAll = form.querySelector('[data-select-all]');
    function selectionCount() {
        const count = selections.filter(input => input.checked).length;
        root.querySelector('[data-selected-count]').textContent = count + ' plans selected';
        selectAll.checked = count > 0 && count === selections.length; selectAll.indeterminate = count > 0 && count < selections.length;
        if (!busy) form.querySelector('[type=submit]').disabled = count === 0;
    }
    selectAll.addEventListener('change', event => { selections.forEach(input => { input.checked = event.target.checked; }); selectionCount(); });
    selections.forEach(input => input.addEventListener('change', selectionCount)); selectionCount();
    async function send(body) {
        const controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), 90000);
        try {
            body.set('ajax', '1'); body.set('token', form.querySelector('[name=token]').value);
            const response = await fetch(form.action, {method:'POST', credentials:'same-origin', cache:'no-store', body, signal:controller.signal});
            if (!response.ok) throw new Error('HTTP ' + response.status + '. Resume this batch; completed products are preserved.');
            const data = await response.json(); if (data.status !== 'success') throw new Error(data.message || 'Import failed.');
            return data.job;
        } finally { clearTimeout(timeout); }
    }
    function render() { progress.hidden = false; progress.querySelector('progress').max = Math.max(1, job.total); progress.querySelector('progress').value = job.done; progress.querySelector('span').textContent = job.done + ' / ' + job.total + ' products synchronized'; }
    async function run() {
        if (busy || !job) return; busy = true; retry.hidden = true; form.querySelector('[type=submit]').disabled = true;
        try {
            while (job.done < job.total) { render(); const body = new FormData(); body.set('hc_action', 'import_batch'); body.set('job', job.id); job = await send(body); }
            render(); root.querySelector('.hc-resume')?.remove();
        } catch (e) { progress.querySelector('span').textContent = e.message; retry.hidden = false; }
        finally { busy = false; selectionCount(); }
    }
    form.addEventListener('submit', async event => {
        event.preventDefault(); if (busy) return;
        if (!form.querySelector('[name="types[]"]:checked')) return;
        const button = form.querySelector('[type=submit]'); button.disabled = true; busy = true; retry.hidden = true;
        try { job = await send(new FormData(form)); busy = false; await run(); }
        catch (e) { progress.hidden = false; progress.querySelector('span').textContent = e.message; }
        finally { busy = false; selectionCount(); }
    });
    retry.addEventListener('click', run);
    root.querySelector('[data-import-resume]')?.addEventListener('click', () => {
        const saved = root.querySelector('.hc-resume'); job = {id:saved.dataset.job, done:Number(saved.dataset.done), total:Number(saved.dataset.total)}; void run();
    });
})();

document.querySelectorAll('[data-os-policy]').forEach(field => {
    const mode = field.querySelector('[name="os_mode"]');
    const choices = [...field.querySelectorAll('[data-os-choice]')];
    function update() {
        choices.forEach(choice => {
            const eligible = ['x86', 'arm'].includes(choice.dataset.arch);
            choice.disabled = !eligible;
            if (!eligible) choice.checked = false;
            else if (mode.value === 'all') choice.checked = true;
        });
    }
    mode.addEventListener('change', update);
    choices.forEach(choice => choice.addEventListener('change', () => { mode.value = 'selected'; }));
    update();
});
