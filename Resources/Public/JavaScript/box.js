/**
 * Mignuti SEO – page module box: renews an outdated traffic light in the background (AJAX route with CSRF token)
 * and replaces the box with the result. The page module itself never waits for the check.
 */
async function refresh(box) {
  box.removeAttribute('data-mseo-box-pending');
  try {
    const res = await fetch(box.dataset.mseoBox, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Mignuti-Seo-Token': box.dataset.token || '' },
      body: JSON.stringify({ uid: Number(box.dataset.uid), id: Number(box.dataset.id), returnUrl: box.dataset.returnUrl || '' }),
    });
    const data = await res.json();
    if (!res.ok || typeof data.html !== 'string') throw new Error(data.error || res.status);
    if (data.html === '') {
      box.remove();
      return;
    }
    const tpl = document.createElement('template');
    tpl.innerHTML = data.html;
    const fresh = tpl.content.firstElementChild;
    if (fresh) box.replaceWith(fresh);
  } catch (e) {
    box.removeAttribute('aria-busy');
    box.classList.remove('mseo-box--pending');
    const small = box.querySelector('.mseo-small') || box.querySelector('.mseo-box-title');
    if (small) small.textContent = box.dataset.failed || String(e);
  }
}

function init() {
  document.querySelectorAll('[data-mseo-box]:not([data-mseo-box-ready])').forEach((box) => {
    box.setAttribute('data-mseo-box-ready', '1');
    refresh(box);
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init);
} else {
  init();
}
