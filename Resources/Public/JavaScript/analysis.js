/**
 * Mignuti SEO – traffic light and snippet preview in the page properties.
 * Reads the form fields, updates the Google preview while typing and asks the backend (AJAX route with CSRF token)
 * for the checks. All text is set with textContent; no inline styles (backend CSP).
 */
import { renderLinking } from '@mignuti/seo/linking.js'; // WORD-171 (Pro)

const STATUS_ICON = { good: '✓', ok: '!', bad: '✕', info: 'i', none: '–', skip: '–', checking: '…', error: '?' };

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = String(text);
  return node;
}

class SeoAnalysis {
  constructor(root) {
    this.root = root;
    this.url = root.dataset.url;
    this.uid = root.dataset.uid || '';
    this.fields = JSON.parse(root.dataset.fields || '{}');
    this.widths = JSON.parse(root.dataset.widths || '{}');
    this.settings = JSON.parse(root.dataset.settings || '{}');
    this.l = JSON.parse(root.dataset.labels || '{}');
    this.base = root.dataset.base || '';
    this.siteName = root.dataset.siteName || '';
    this.saved = /^\d+$/.test(this.uid);
    this.prefix = '';
    this.suffix = '';
    this.mode = 'desktop';
    this.last = '';
    this.timer = null;
    this.request = 0;
    this.build();
    this.updateSnippet();
    this.last = this.signature();
    if (this.saved) {
      this.analyze(true, false);
    } else {
      this.renderUnsaved();
    }
    // Poll the form: FormEngine updates hidden fields without events (slug, checkboxes).
    window.setInterval(() => this.poll(), 600);
    document.addEventListener('input', () => this.poll(), true);
  }

  t(key) {
    return this.l[key] || key;
  }

  value(field) {
    const name = this.fields[field];
    if (!name) return '';
    const visible = document.querySelector('[data-formengine-input-name="' + CSS.escape(name) + '"]');
    if (visible && visible.type !== 'checkbox' && visible.type !== 'hidden') return visible.value;
    const hidden = document.querySelector('[name="' + CSS.escape(name) + '"]');
    if (hidden) return hidden.value;
    return visible ? (visible.checked ? '1' : '0') : '';
  }

  values() {
    const out = {};
    for (const f of Object.keys(this.fields)) {
      const name = this.fields[f];
      if (document.querySelector('[name="' + CSS.escape(name) + '"]') || document.querySelector('[data-formengine-input-name="' + CSS.escape(name) + '"]')) {
        out[f] = this.value(f);
      }
    }
    return out;
  }

  signature() {
    return JSON.stringify(this.values());
  }

  poll() {
    const sig = this.signature();
    if (sig === this.last) return;
    this.last = sig;
    this.updateSnippet();
    if (!this.saved) return;
    window.clearTimeout(this.timer);
    this.timer = window.setTimeout(() => this.analyze(false, false), 700);
  }

  // Same widths as PixelWidth.php: table, wide characters (emoji, CJK) one em, joiners / variation selectors none.
  width(ch) {
    if (this.widths[ch] !== undefined) return this.widths[ch];
    const cp = ch.codePointAt(0);
    if (cp === 0x200D || cp === 0x200B || (cp >= 0xFE00 && cp <= 0xFE0F) || (cp >= 0x1F3FB && cp <= 0x1F3FF)) return 0;
    return cp >= 0x2E80 ? (this.widths._wide || 1000) : this.widths._fallback;
  }

  measure(text, px) {
    let units = 0;
    for (const ch of text) units += this.width(ch);
    return Math.round(units * px / 1000);
  }

  truncate(text, maxPx, px) {
    if (this.measure(text, px) <= maxPx) return text;
    let out = '';
    let units = this.measure(' ...', px) * 1000 / px;
    const limit = maxPx * 1000 / px;
    for (const ch of text) {
      const w = this.width(ch);
      if (units + w > limit) break;
      units += w;
      out += ch;
    }
    return out.replace(/\s+\S*$/, '').trimEnd() + ' ...';
  }

  build() {
    const r = this.root;
    r.textContent = '';
    const head = el('div', 'mseo-head');
    this.light = el('div', 'mseo-light mseo-light--checking');
    this.light.setAttribute('aria-hidden', 'true');
    ['bad', 'ok', 'good'].forEach((s) => this.light.appendChild(el('span', 'mseo-lamp mseo-lamp--' + s)));
    head.appendChild(this.light);
    const txt = el('div', 'mseo-headtext');
    this.statusEl = el('strong', 'mseo-status', this.t('status.checking'));
    this.summaryEl = el('span', 'mseo-summary', '');
    txt.appendChild(this.statusEl);
    txt.appendChild(this.summaryEl);
    head.appendChild(txt);
    this.refreshBtn = el('button', 'btn btn-default btn-sm mseo-refresh', this.t('ui.refresh'));
    this.refreshBtn.type = 'button';
    this.refreshBtn.addEventListener('click', () => this.analyze(true, true));
    if (!this.saved) this.refreshBtn.disabled = true;
    head.appendChild(this.refreshBtn);
    r.appendChild(head);
    this.live = el('div', 'visually-hidden sr-only');
    this.live.setAttribute('aria-live', 'polite');
    r.appendChild(this.live);

    // Snippet preview
    const snip = el('div', 'mseo-snippet');
    const bar = el('div', 'mseo-snippet-bar');
    bar.appendChild(el('span', 'mseo-snippet-label', this.t('ui.preview')));
    const group = el('div', 'btn-group btn-group-sm');
    group.setAttribute('role', 'group');
    this.modeBtns = {};
    for (const mode of ['desktop', 'mobile']) {
      const b = el('button', 'btn btn-default', this.t('ui.' + mode));
      b.type = 'button';
      b.setAttribute('aria-pressed', mode === this.mode ? 'true' : 'false');
      b.addEventListener('click', () => {
        this.mode = mode;
        for (const [k, btn] of Object.entries(this.modeBtns)) btn.setAttribute('aria-pressed', k === mode ? 'true' : 'false');
        this.updateSnippet();
      });
      this.modeBtns[mode] = b;
      group.appendChild(b);
    }
    bar.appendChild(group);
    snip.appendChild(bar);
    this.card = el('div', 'mseo-serp mseo-serp--desktop');
    this.card.setAttribute('role', 'img');
    const site = el('div', 'mseo-serp-site');
    site.appendChild(el('span', 'mseo-serp-favicon', (this.siteName || 'W').trim().charAt(0).toUpperCase()));
    const siteText = el('span', 'mseo-serp-sitetext');
    this.serpName = el('span', 'mseo-serp-name', this.siteName);
    this.serpUrl = el('span', 'mseo-serp-url', '');
    siteText.appendChild(this.serpName);
    siteText.appendChild(this.serpUrl);
    site.appendChild(siteText);
    this.card.appendChild(site);
    this.serpTitle = el('div', 'mseo-serp-title', '');
    this.serpDesc = el('div', 'mseo-serp-desc', '');
    this.card.appendChild(this.serpTitle);
    this.card.appendChild(this.serpDesc);
    snip.appendChild(this.card);

    const meters = el('div', 'mseo-meters');
    this.titleMeter = this.meter(meters, this.t('ui.titleMeter'), this.settings.titleMaxPixels);
    this.descMeter = this.meter(meters, this.t('ui.descriptionMeter'), this.settings.descriptionMaxPixels);
    snip.appendChild(meters);
    r.appendChild(snip);

    this.results = el('div', 'mseo-results');
    r.appendChild(this.results);
    this.notes = el('div', 'mseo-notes');
    r.appendChild(this.notes);
  }

  meter(parent, label, max) {
    const wrap = el('div', 'mseo-meter');
    const id = 'mseo-m-' + Math.random().toString(36).slice(2);
    const lab = el('label', 'mseo-meter-label', label);
    lab.htmlFor = id;
    const m = document.createElement('meter');
    m.id = id;
    m.min = 0;
    m.max = Math.round(max * 1.2);
    m.low = Math.round(max * 0.55);
    m.high = max;
    m.optimum = Math.round(max * 0.85);
    const info = el('span', 'mseo-meter-info', '');
    wrap.appendChild(lab);
    wrap.appendChild(m);
    wrap.appendChild(info);
    parent.appendChild(wrap);
    return { meter: m, info, max };
  }

  updateSnippet() {
    const v = this.values();
    const raw = (v.seo_title || '').trim() || (v.title || '').trim();
    const full = this.prefix + raw + this.suffix;
    const desc = (v.description || '').trim();
    const titlePx = this.measure(full, 20);
    const descPx = this.measure(desc, 14);
    const maxDesc = this.mode === 'mobile' ? this.settings.descriptionMaxPixelsMobile : this.settings.descriptionMaxPixels;
    this.card.className = 'mseo-serp mseo-serp--' + this.mode;
    this.serpTitle.textContent = full ? this.truncate(full, this.mode === 'mobile' ? Math.round(this.settings.titleMaxPixels * 1.1) : this.settings.titleMaxPixels, 20) : this.t('ui.untitled');
    this.serpDesc.textContent = desc ? this.truncate(desc, maxDesc, 14) : this.t('ui.noDescription');
    this.serpDesc.classList.toggle('mseo-serp-desc--empty', !desc);
    const slug = (v.slug || '').replace(/^\/+|\/+$/g, '');
    let host = this.base;
    try {
      host = new URL(this.base || 'https://example.org').host;
    } catch (e) { /* keep */ }
    this.serpUrl.textContent = host + (slug ? ' › ' + slug.split('/').join(' › ') : '');
    this.card.setAttribute('aria-label', this.t('ui.previewOf') + ': ' + this.serpTitle.textContent + '. ' + this.serpDesc.textContent);
    this.setMeter(this.titleMeter, titlePx, full.length, this.settings.titleMaxPixels);
    this.descMeter.meter.max = Math.round(maxDesc * 1.2);
    this.descMeter.meter.high = maxDesc;
    this.descMeter.meter.optimum = Math.round(maxDesc * 0.85);
    this.setMeter(this.descMeter, descPx, desc.length, maxDesc);
  }

  setMeter(m, px, chars, max) {
    m.meter.value = Math.min(px, m.meter.max);
    m.info.textContent = chars + ' · ' + px + ' / ' + max + ' px';
    m.info.classList.toggle('mseo-meter-info--over', px > max);
  }

  setStatus(status, text, summary) {
    this.light.className = 'mseo-light mseo-light--' + status;
    this.root.dataset.status = status;
    this.statusEl.textContent = STATUS_ICON[status] ? text : text;
    this.summaryEl.textContent = summary || '';
  }

  renderUnsaved() {
    this.setStatus('none', this.t('status.none'), this.t('ui.unsaved'));
    this.results.textContent = '';
  }

  async analyze(persist, refresh) {
    const id = ++this.request;
    this.root.setAttribute('aria-busy', 'true');
    if (refresh) this.setStatus('checking', this.t('status.checking'), '');
    let data;
    try {
      const res = await fetch(this.url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Mignuti-Seo-Token': this.root.dataset.token || '' },
        body: JSON.stringify({ uid: Number(this.uid), fields: this.values(), persist: persist ? 1 : 0, refresh: refresh ? 1 : 0 }),
      });
      data = await res.json();
      if (!res.ok || data.error) throw new Error(data.message || data.error || res.status);
    } catch (e) {
      if (id !== this.request) return;
      this.root.removeAttribute('aria-busy');
      this.setStatus('error', this.t('status.error'), String(e.message || e));
      return;
    }
    if (id !== this.request) return;
    this.root.removeAttribute('aria-busy');
    this.render(data);
  }

  render(data) {
    this.results.textContent = '';
    this.notes.textContent = '';
    if (data.siteName) {
      this.siteName = data.siteName;
      this.serpName.textContent = data.siteName;
    }
    if (data.slugBase) this.base = data.slugBase;
    if (data.skip) {
      this.setStatus('skip', data.statusLabel, data.note || '');
      this.updateSnippet();
      return;
    }
    this.prefix = data.prefix || '';
    this.suffix = data.suffix || '';
    this.updateSnippet();
    const label = data.statusLabel + ' – ' + data.score + '/100';
    this.setStatus(data.status, label, data.summary);
    this.live.textContent = this.t('ui.region') + ': ' + label + '. ' + data.summary;

    for (const g of data.groups || []) {
      const section = el('section', 'mseo-group');
      const h = el('h4', 'mseo-group-title', g.title);
      section.appendChild(h);
      const list = el('ul', 'mseo-checks');
      for (const c of g.checks) {
        const li = el('li', 'mseo-check mseo-check--' + c.status);
        li.dataset.check = c.id;
        const icon = el('span', 'mseo-icon mseo-icon--' + c.status, STATUS_ICON[c.status] || '');
        icon.setAttribute('aria-hidden', 'true');
        li.appendChild(icon);
        const body = el('div', 'mseo-check-body');
        const title = el('span', 'mseo-check-title');
        title.appendChild(el('span', 'visually-hidden sr-only', this.t('icon.' + c.status) + ': '));
        title.appendChild(document.createTextNode(c.title + ': '));
        body.appendChild(title);
        body.appendChild(el('span', 'mseo-check-text', c.text));
        if (c.hint) body.appendChild(el('span', 'mseo-check-hint', c.hint));
        li.appendChild(body);
        list.appendChild(li);
      }
      section.appendChild(list);
      this.results.appendChild(section);
    }
    for (const n of data.notes || []) this.notes.appendChild(el('p', 'mseo-note', n));
    if (data.linking) renderLinking(this.results, data.linking, data.stats); // WORD-171 (Pro)
  }
}

function init() {
  document.querySelectorAll('[data-mseo]:not([data-mseo-ready])').forEach((root) => {
    root.setAttribute('data-mseo-ready', '1');
    try {
      new SeoAnalysis(root);
    } catch (e) {
      root.textContent = 'Mignuti SEO: ' + e;
    }
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', init);
} else {
  init();
}
