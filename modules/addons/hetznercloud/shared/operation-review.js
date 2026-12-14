(() => {
  'use strict';
  document.querySelectorAll('[data-operation-review]').forEach(form => {
    if (form.dataset.ready) return;
    form.dataset.ready = '1';
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (form.dataset.busy || form.dataset.done || !form.reportValidity()) return;
      form.dataset.busy = '1';
      const button = form.querySelector('button'), result = form.querySelector('[data-review-result]');
      button.disabled = true;
      button.setAttribute('aria-busy','true');
      const fa = document.documentElement.lang?.startsWith('fa') || form.closest('[dir=rtl]');
      result.textContent = fa ? 'در حال بررسی وضعیت و بایگانی انتظار قبلی...' : 'Verifying current state and archiving the previous wait...';
      const controller = new AbortController(), timeout = setTimeout(() => controller.abort(), 30000);
      try {
        const body = new FormData(form); body.set('ajax','1');
        const response = await fetch(form.action, {method:'POST',body,credentials:'same-origin',signal:controller.signal,headers:{Accept:'application/json'}});
        let data;
        try { data = await response.json(); }
        catch (_) { throw new Error(fa ? 'پاسخ بررسی در دسترس نیست. دسترسی افزونه را بررسی کنید و دوباره وارد شوید؛ سپس سرویس و گزارش را تازه کنید.' : 'Review endpoint unavailable. Check addon access and sign in again, then refresh the service and report.'); }
        const message = typeof data?.message === 'string' ? data.message : '';
        if (!response.ok || data?.status !== 'success') throw new Error(message || (fa ? 'بررسی تأیید نشد. سرویس و گزارش را تازه کنید.' : 'Review was not confirmed. Refresh the service and report.'));
        result.textContent = message || (fa ? 'انتظار قبلی بایگانی شد. سرویس و گزارش را تازه کنید.' : 'Previous local wait archived. Refresh the service and report.');
        form.querySelectorAll('input').forEach(input => { input.disabled = true; });
        form.dataset.done = '1';
      } catch (error) {
        result.textContent = error.name === 'AbortError' ? (fa ? 'پاسخ دریافت نشد. صفحه سرویس و گزارش را تازه کنید؛ درخواست تکرار نشد.' : 'Response not received. Refresh the service and report; the request was not repeated.') : error.message;
      } finally {
        clearTimeout(timeout); delete form.dataset.busy;
        button.removeAttribute('aria-busy');
        button.disabled = form.dataset.done === '1';
      }
    });
  });
})();
