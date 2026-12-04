/**
 * Mignuti SEO Pro (WORD-171) – linking box in the SEO tab: incoming links / orphaned page, suggestions to link from
 * this page and to this page, most frequent terms. Text via textContent only; no inline styles (backend CSP).
 */
function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== null) node.textContent = String(text);
  return node;
}

function list(items, l) {
  const ul = el('ul');
  for (const it of items) {
    const li = el('li');
    const a = el('a', '', it.title);
    a.href = it.editUrl;
    a.title = l.edit;
    li.appendChild(a);
    li.appendChild(document.createTextNode(' '));
    li.appendChild(el('span', 'mseo-reason', '[' + it.uid + '] – ' + it.reason));
    const btn = el('button', 'btn btn-default btn-sm mseo-copy', l.copy);
    btn.type = 'button';
    btn.setAttribute('aria-label', l.copy + ': ' + it.link);
    btn.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(it.link);
        btn.textContent = '✓';
        window.setTimeout(() => { btn.textContent = l.copy; }, 1500);
      } catch (e) {
        window.prompt(l.copy, it.link);
      }
    });
    li.appendChild(btn);
    ul.appendChild(li);
  }
  return ul;
}

export function renderLinking(container, data, stats) {
  if (!data || !data.l) return;
  const l = data.l;
  const box = el('section', 'mseo-linking-box');
  box.appendChild(el('h4', 'mseo-group-title', l.title));
  if (data.orphan) {
    box.appendChild(el('p', 'mseo-orphan', l.orphan));
    box.appendChild(el('p', 'mseo-reason', l.orphanHint));
  } else {
    box.appendChild(el('p', '', l.incoming));
  }

  box.appendChild(el('strong', '', l.toHere));
  if (!data.hasPhrase) {
    box.appendChild(el('p', 'mseo-reason', l.noPhrase));
  } else if ((data.toHere || []).length) {
    box.appendChild(list(data.toHere, l));
  } else {
    box.appendChild(el('p', 'mseo-reason', l.none));
  }

  box.appendChild(el('strong', '', l.outgoing));
  if ((data.outgoing || []).length) {
    box.appendChild(list(data.outgoing, l));
  } else {
    box.appendChild(el('p', 'mseo-reason', data.analyzed ? l.none : l.notAnalyzed));
  }

  const terms = (stats && stats.topTerms) || [];
  if (terms.length) {
    box.appendChild(el('strong', '', l.terms));
    const ul = el('ul', 'mseo-terms');
    for (const [term, n] of terms) ul.appendChild(el('li', '', term + ' · ' + n));
    box.appendChild(ul);
  }
  container.appendChild(box);
}
