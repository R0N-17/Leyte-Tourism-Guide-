/* Request status lookup: reference + email -> api/request-status.php. Shows only status, name and dates. */
(function () {
  const $ = id => document.getElementById(id);
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const when = iso => { const d = new Date(iso); return isNaN(d) ? '' : d.toLocaleDateString(undefined, { year: 'numeric', month: 'long', day: 'numeric' }); };
  const MSG = {
    pending: ['bi-hourglass-split', 'Waiting for review', 'Our team has not decided yet. Check again later.'],
    approved: ['bi-check2-circle', 'Accepted', 'Your destination was approved and is part of the guide.'],
    rejected: ['bi-x-circle', 'Not accepted', 'Your request was not accepted. You are welcome to send a new request with updated details.']
  };
  $('stForm').addEventListener('submit', async e => {
    e.preventDefault();
    const err = $('stError'), out = $('stResult'), btn = $('stBtn');
    err.classList.add('d-none'); out.classList.add('d-none');
    const ref = $('stRef').value.trim().toUpperCase(), email = $('stEmail').value.trim();
    if (!ref || !email) { err.textContent = 'Enter both the reference number and the email address.'; err.classList.remove('d-none'); return; }
    btn.disabled = true;
    try {
      const res = await fetch('api/request-status.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify({ ref, email }) });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) { err.textContent = data.message || 'Something went wrong. Try again.'; err.classList.remove('d-none'); return; }
      const r = data.request, m = MSG[r.status] || MSG.pending;
      out.innerHTML = `<div class="ad-confirm"><span class="ring"><i class="bi ${m[0]}" aria-hidden="true"></i></span><h2 class="h5">${esc(m[1])}</h2>
        <p class="mb-1"><strong>${esc(r.name)}</strong> · ${esc(r.ref)}</p>
        <p class="text-secondary small mb-0">Sent ${esc(when(r.submitted))}${r.decidedAt ? ' · Decided ' + esc(when(r.decidedAt)) : ''}<br>${esc(m[2])}</p></div>`;
      out.classList.remove('d-none'); out.focus();
    } catch (x) { err.textContent = 'Could not reach the server. Try again.'; err.classList.remove('d-none'); }
    finally { btn.disabled = false; }
  });
})();
