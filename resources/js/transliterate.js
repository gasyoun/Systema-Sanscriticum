/**
 * H1463 — /transliterate playground (vanilla JS, no React/Alpine).
 * Ports the live convert path from csl-guides Transliterator.js:
 *   slp1 = to_slp1(text);  devanagari = slp1_to_devanagari(slp1)
 * Never use iast_to_devanagari (display-only, wrong abugida).
 *
 * Grok 4.5 (grok-4.5) via xAI — Claude/Opus verify transcoder path after.
 */
import { to_slp1, slp1_to_devanagari } from './vendor/sanskrit-util.js';

const DIACRITICS = ['ā', 'ī', 'ū', 'ṛ', 'ṝ', 'ḷ', 'ḹ', 'ṃ', 'ḥ', 'ṅ', 'ñ', 'ṭ', 'ḍ', 'ṇ', 'ś', 'ṣ'];

function $(id) {
  return document.getElementById(id);
}

function showUnsupported(input, letters) {
  const id = 'hub-transliterate-error';
  let status = $(id);
  if (!letters.length && !status) return;
  if (!status) {
    status = document.createElement('p');
    status.id = id;
    status.className = 'mt-2 text-sm text-red-400';
    status.setAttribute('role', 'alert');
    input.insertAdjacentElement('afterend', status);
  }
  const ids = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter(value => value && value !== id);
  if (letters.length) {
    status.textContent = 'Символы ' + letters.join(', ') + ' не входят в IAST. Уточните написание.';
    status.hidden = false;
    input.setAttribute('aria-invalid', 'true');
    ids.push(id);
  } else {
    status.textContent = '';
    status.hidden = true;
    input.removeAttribute('aria-invalid');
  }
  if (ids.length) input.setAttribute('aria-describedby', ids.join(' '));
  else input.removeAttribute('aria-describedby');
}

function forwardSlp1(text, normalized, unsupported) {
  // The playground accepts IAST m + combining candrabindu as SLP1 nasalization.
  // Keep the normal IAST path and shared vendor converter unchanged.
  if (text && !unsupported.length && /m\u0310/.test(normalized)) {
    return to_slp1(normalized.replace(/m\u0310/g, '~'));
  }
  const slp1 = text && !unsupported.length ? to_slp1(normalized) : '';
  return slp1;
}

function update() {
  const input = $('hub-transliterate-input');
  const text = input ? input.value : '';
  // Input is IAST: uppercase SLP1 letters encode different sounds.
  // Curly and modifier apostrophes also represent avagraha in IAST input.
  // IAST m + combining candrabindu is the nasalization mark ~ in SLP1.
  const normalized = text.toLowerCase().normalize('NFC')
    .replace(/[’ʼ]/g, "'")
    .replace(/m\u0310/g, '~');
  // These unsupported IAST letters are meaningful SLP1 tokens. Passing them
  // through would silently invent Sanskrit sounds in otherwise Latin input.
  const unsupported = [...new Set(normalized.match(/[fqwxz]/g) || [])];
  if (input) showUnsupported(input, unsupported);
  const slp1 = forwardSlp1(text, normalized, unsupported);
  const devanagari = slp1 ? slp1_to_devanagari(slp1) : '';

  const elDeva = $('hub-result-deva');
  const elIast = $('hub-result-iast');
  const elSlp1 = $('hub-result-slp1');
  if (elDeva) elDeva.textContent = devanagari || '—';
  if (elIast) elIast.textContent = text || '—';
  if (elSlp1) elSlp1.textContent = slp1 || '—';
}

function insertDiacritic(mark) {
  const input = $('hub-transliterate-input');
  if (!input) return;
  const start = input.selectionStart ?? input.value.length;
  const end = input.selectionEnd ?? start;
  const before = input.value.slice(0, start);
  const after = input.value.slice(end);
  input.value = before + mark + after;
  const pos = start + mark.length;
  input.focus();
  input.setSelectionRange(pos, pos);
  update();
}

document.addEventListener('DOMContentLoaded', () => {
  const input = $('hub-transliterate-input');
  if (input) {
    input.addEventListener('input', update);
    update();
  }

  const bar = $('hub-diacritics');
  if (bar) {
    DIACRITICS.forEach((d) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className =
        'px-2 py-1 text-sm rounded-md bg-gray-800 text-gray-200 hover:bg-gray-700 hover:text-[#E85C24] border border-gray-700';
      btn.textContent = d;
      btn.addEventListener('click', () => insertDiacritic(d));
      bar.appendChild(btn);
    });
  }
});

// Export for manual/DOM assertion smoke (optional window hook in tests).
if (typeof window !== 'undefined') {
  window.__hubTransliterate = { to_slp1, slp1_to_devanagari };
}
