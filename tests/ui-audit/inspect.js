() => {
    const W = window.innerWidth;
    const out = { overflow: document.documentElement.scrollWidth - W, wide: [], spill: [], clipped: [], tiny: [], small: [], wrap: [], broken: [] };
    const hidden = (el) => el.closest('.sr-only,[aria-hidden=true],[hidden]');
    const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.opacity !== '0' && !hidden(el); };
    const desc = (el) => { const t = (el.innerText || el.getAttribute('aria-label') || el.value || el.getAttribute('placeholder') || el.getAttribute('src') || '').trim().replace(/\s+/g, ' ').slice(0, 50); return `${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 5).join('.')} "${t}"`; };
    const inScroller = (el) => { for (let p = el.parentElement; p; p = p.parentElement) { if (getComputedStyle(p).overflowX !== 'visible') return true; } return false; };
    const push = (k, v, max = 8) => { if (out[k].length < max && !out[k].includes(v)) out[k].push(v); };
    for (const img of document.querySelectorAll('img')) { if (img.complete && img.naturalWidth === 0 && img.getAttribute('src')) push('broken', `img "${img.getAttribute('src').slice(0, 90)}"`); }
    for (const el of document.body.querySelectorAll('*')) {
        if (!visible(el)) continue;
        const r = el.getBoundingClientRect(); const cs = getComputedStyle(el);
        if (r.right > W + 1 && !inScroller(el)) push('wide', `${desc(el)} right=${Math.round(r.right)}`);
        const ownText = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim());
        if (!ownText) continue;
        const fs = parseFloat(cs.fontSize);
        if (fs < 12 && !(fs >= 11 && cs.textTransform === 'uppercase')) push('tiny', `${desc(el)} ${cs.fontSize}`);
        if (cs.display === 'inline' || el.closest('svg')) continue;
        const over = el.scrollWidth - el.clientWidth;
        if (over > 1 && el.clientWidth > 0) { if (cs.overflowX === 'visible') push('spill', `${desc(el)} +${over}px`); else if (cs.textOverflow !== 'ellipsis' && !['auto', 'scroll'].includes(cs.overflowX)) push('clipped', desc(el)); }
    }
    for (const el of document.querySelectorAll('button, a.btn, [role=tab]')) {
        if (!visible(el)) continue;
        const tw = document.createTreeWalker(el, NodeFilter.SHOW_TEXT); let lines = new Set(); let n;
        while ((n = tw.nextNode())) { if (!n.textContent.trim() || hidden(n.parentElement)) continue; const rg = document.createRange(); rg.selectNodeContents(n); const ls = new Set([...rg.getClientRects()].filter((q) => q.width > 1 && q.height > 4).map((q) => Math.round(q.top / 4))); if (ls.size > lines.size) lines = ls; }
        if (lines.size > 1) push('wrap', `${desc(el)} ${lines.size} lines`);
    }
    if (W <= 430) {
        for (const el of document.querySelectorAll('a[href],button,input:not([type=hidden]),select,textarea,[role=button],[role=tab],summary')) {
            if (!visible(el) || el.classList.contains('sr-only')) continue;
            if (el.matches('input[type=checkbox],input[type=radio]') && el.closest('label')) continue;
            const r = el.getBoundingClientRect(); const tap = el.classList.contains('tap') || el.closest('.tap');
            const w = tap ? Math.max(r.width, 44) : r.width, h = tap ? Math.max(r.height, 44) : r.height;
            const cs = getComputedStyle(el);
            const inline = cs.display === 'inline' && el.parentElement && el.parentElement.innerText.trim().length > el.innerText.trim().length + 3;
            if (inline || getComputedStyle(el, '::after').position === 'absolute') continue;
            if (Math.min(w, h) < 43.5) push('small', `${desc(el)} ${Math.round(r.width)}x${Math.round(r.height)}`, 12);
        }
    }
    return out;
}
