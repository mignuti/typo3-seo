/**
 * Mignuti SEO – list editing of meta data in the module „SEO-Ampel“ (WORD-169, Pro).
 * „Edit“ opens a form row below the page: SEO title, description, focus keyword, noindex, OG title/description with
 * live width meters (same pixel table as the page properties). Saving goes to the AJAX route (CSRF token header),
 * which writes through the DataHandler and returns the new traffic light; the row is updated in place.
 * All text via textContent; no inline styles (backend CSP).
 */
const STATUS_ICON = { good: '✓', ok: '!', bad: '✕', none: '–', skip: '–' };
const TEXTAREAS = ['description', 'og_description'];

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = String(text);
  return node;
}

class ListEdit {
  constructor(cfgNode) {
    this.url = cfgNode.dataset.url;
    this.token = cfgNode.dataset.token;
    this.cfg = JSON.parse(cfgNode.dataset.config || '{}');
    this.l = this.cfg.labels || {};
    this.widths = this.cfg.widths || {};
    this.s = this.cfg.settings || {};
    document.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-mseo-edit]');
      if (btn) this.toggle(btn);
    });
  }

  t(key) {
    return this.l[key] || key;
  }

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

  toggle(btn) {
    const tr = btn.closest('tr');
    const next = tr.nextElementSibling;
    if (next && next.classList.contains('mseo-edit-row')) {
      this.close(next, btn);
      return;
    }
    this.open(tr, btn);
  }

  close(row, btn) {
    row.remove();
    btn.setAttribute('aria-expanded', 'false');
    btn.focus();
  }

  open(tr, btn) {
    const meta = JSON.parse(tr.dataset.mseoMeta || '{}');
    const uid = tr.dataset.uid;
    const lang = String(meta.language || 0);
    const affix = (this.cfg.affixes || {})[lang] || ['', ''];
    const row = el('tr', 'mseo-edit-row');
    const td = el('td');
    td.colSpan = tr.children.length;
    const form = el('form', 'mseo-le');
    form.noValidate = true;
    form.setAttribute('aria-label', this.t('edit.region') + ': ' + (meta.title || ''));
    const grid = el('div', 'mseo-le-grid');
    const inputs = {};
    const editable = meta.editable || [];
    for (const field of Object.keys(this.cfg.fields || {})) {
      const id = 'mseo-le-' + uid + '-' + field;
      const wrap = el('div', 'mseo-le-field mseo-le-field--' + field);
      const value = (meta.values || {})[field] ?? '';
      const canEdit = editable.includes(field);
      let input;
      if (field === 'no_index') {
        wrap.classList.add('form-check');
        input = el('input', 'form-check-input');
        input.type = 'checkbox';
        input.checked = value === '1';
        const lab = el('label', 'form-check-label', this.cfg.fields[field]);
        lab.htmlFor = id;
        input.id = id;
        wrap.appendChild(input);
        wrap.appendChild(lab);
        const hint = el('span', 'mseo-small mseo-le-hint', this.t('edit.noindexHint'));
        hint.id = id + '-hint';
        input.setAttribute('aria-describedby', hint.id);
        wrap.appendChild(hint);
      } else {
        const lab = el('label', 'form-label', this.cfg.fields[field]);
        lab.htmlFor = id;
        wrap.appendChild(lab);
        input = el(TEXTAREAS.includes(field) ? 'textarea' : 'input', 'form-control');
        if (input.tagName === 'INPUT') input.type = 'text';
        else input.rows = 3;
        input.id = id;
        input.value = value;
        if ((this.cfg.max || {})[field]) input.maxLength = this.cfg.max[field];
        if (field === 'seo_title') input.placeholder = meta.title || '';
        wrap.appendChild(input);
      }
      input.name = field;
      if (!canEdit) {
        input.disabled = true;
        const ro = el('span', 'mseo-small mseo-le-hint', field === 'no_index' && meta.language > 0 ? this.t('edit.readonlyL10n') : this.t('edit.readonly'));
        ro.id = id + '-ro';
        input.setAttribute('aria-describedby', ((input.getAttribute('aria-describedby') || '') + ' ' + ro.id).trim());
        wrap.appendChild(ro);
      }
      if (field === 'seo_title' || field === 'description') {
        wrap.appendChild(this.meter(id, field, input, meta, affix));
      }
      inputs[field] = input;
      grid.appendChild(wrap);
    }
    form.appendChild(grid);
    const bar = el('div', 'mseo-le-actions');
    const save = el('button', 'btn btn-sm mseo-btn-main', this.t('edit.save'));
    save.type = 'submit';
    const cancel = el('button', 'btn btn-default btn-sm', this.t('edit.cancel'));
    cancel.type = 'button';
    const status = el('p', 'mseo-le-status');
    status.setAttribute('role', 'status');
    const alert = el('p', 'mseo-le-error');
    alert.setAttribute('role', 'alert');
    bar.appendChild(save);
    bar.appendChild(cancel);
    bar.appendChild(status);
    form.appendChild(bar);
    form.appendChild(alert);
    td.appendChild(form);
    row.appendChild(td);
    tr.after(row);
    btn.setAttribute('aria-expanded', 'true');
    cancel.addEventListener('click', () => this.close(row, btn));
    form.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        this.close(row, btn);
      }
    });
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      this.save(tr, form, inputs, editable, save, status, alert);
    });
    const first = Object.values(inputs).find((i) => !i.disabled);
    if (first) first.focus();
  }

  meter(id, field, input, meta, affix) {
    const title = field === 'seo_title';
    const box = el('div', 'mseo-meter');
    const lab = el('label', 'mseo-meter-label', this.t(title ? 'ui.titleMeter' : 'ui.descriptionMeter'));
    const m = document.createElement('meter');
    m.id = id + '-meter';
    lab.htmlFor = m.id;
    const max = title ? this.s.titleMaxPixels : this.s.descriptionMaxPixels;
    m.min = 0;
    m.max = Math.round(max * 1.2);
    m.low = Math.round(max * 0.55);
    m.high = max;
    m.optimum = Math.round(max * 0.85);
    const info = el('span', 'mseo-meter-info');
    info.id = id + '-info';
    input.setAttribute('aria-describedby', ((input.getAttribute('aria-describedby') || '') + ' ' + info.id).trim());
    box.appendChild(lab);
    box.appendChild(m);
    box.appendChild(info);
    const update = () => {
      let text = input.value.trim();
      if (title) text = affix[0] + (text || meta.title || '') + affix[1];
      const px = this.measure(text, title ? 20 : 14);
      const min = title ? this.s.titleMinChars : this.s.descriptionMinChars;
      const maxChars = title ? this.s.titleMaxChars : this.s.descriptionMaxChars;
      m.value = Math.min(px, m.max);
      let state = '';
      if (px > max || text.length > maxChars) state = this.t('edit.over');
      else if (text.length < min) state = this.t('edit.under');
      info.textContent = this.t('edit.chars').replace('%1$s', text.length).replace('%2$s', px).replace('%3$s', max) + (state ? ' – ' + state : '');
      info.classList.toggle('mseo-meter-info--over', state !== '');
    };
    input.addEventListener('input', update);
    update();
    return box;
  }

  async save(tr, form, inputs, editable, saveBtn, status, alert) {
    const values = {};
    for (const f of editable) {
      const i = inputs[f];
      if (!i) continue;
      values[f] = i.type === 'checkbox' ? (i.checked ? '1' : '0') : i.value;
    }
    // No `disabled` while saving: that would drop the keyboard focus (Escape, Tab would start at the page top).
    if (form.dataset.busy === '1') return;
    form.dataset.busy = '1';
    alert.textContent = '';
    status.textContent = this.t('edit.saving');
    saveBtn.setAttribute('aria-disabled', 'true');
    form.setAttribute('aria-busy', 'true');
    let data = null;
    try {
      const res = await fetch(this.url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-Mignuti-Seo-Token': this.token },
        body: JSON.stringify({ uid: Number(tr.dataset.uid), values }),
      });
      data = await res.json().catch(() => null);
      if (!res.ok || !data || !data.ok) {
        status.textContent = '';
        alert.textContent = (data && data.message) || this.t('edit.error.network');
        return;
      }
    } catch (e) {
      status.textContent = '';
      alert.textContent = this.t('edit.error.network');
      return;
    } finally {
      saveBtn.removeAttribute('aria-disabled');
      delete form.dataset.busy;
      form.removeAttribute('aria-busy');
    }
    const meta = JSON.parse(tr.dataset.mseoMeta || '{}');
    meta.values = Object.assign(meta.values || {}, data.values || {});
    tr.dataset.mseoMeta = JSON.stringify(meta);
    this.updateRow(tr, data);
    status.textContent = data.message || '';
  }

  updateRow(tr, data) {
    if (data.status) {
      tr.dataset.status = data.status;
      const cell = tr.querySelector('.mseo-cell-status');
      if (cell) {
        cell.textContent = '';
        const badge = el('span', 'mseo-badge mseo-badge--' + data.status);
        const icon = el('span', '', STATUS_ICON[data.status] || '');
        icon.setAttribute('aria-hidden', 'true');
        badge.appendChild(icon);
        badge.appendChild(document.createTextNode(' ' + data.statusLabel + (data.score !== null && data.score !== undefined ? ' (' + data.score + ')' : '')));
        cell.appendChild(badge);
      }
      const issues = tr.querySelector('.mseo-cell-issues');
      if (issues && Array.isArray(data.issues)) {
        issues.textContent = '';
        const ul = el('ul', 'mseo-issues');
        for (const i of data.issues) {
          const li = el('li');
          const ic = el('span', 'mseo-icon mseo-icon--' + i.status, STATUS_ICON[i.status] || '');
          ic.setAttribute('aria-hidden', 'true');
          const txt = el('span');
          txt.appendChild(el('span', 'visually-hidden', i.statusLabel + ': '));
          txt.appendChild(document.createTextNode(i.text));
          li.appendChild(ic);
          li.appendChild(txt);
          ul.appendChild(li);
        }
        issues.appendChild(ul);
        if (data.moreIssues > 0) issues.appendChild(el('span', 'mseo-small', this.t('edit.more').replace('%s', data.moreIssues)));
      }
      const analyzed = tr.querySelector('.mseo-cell-analyzed');
      if (analyzed && data.analyzed) analyzed.textContent = data.analyzed;
    }
    const kw = tr.querySelector('.mseo-cell-keyword');
    if (kw && data.values && data.values.tx_mignutiseo_keyword !== undefined) kw.textContent = data.values.tx_mignutiseo_keyword;
  }
}

const cfgNode = document.getElementById('mseo-le');
if (cfgNode) new ListEdit(cfgNode);
