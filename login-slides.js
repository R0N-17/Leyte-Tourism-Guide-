/* Login, register and forgot-password pages: shows the slideshow the admin set up in Settings.
   What you see while the page opens:
   - The slideshow stays invisible (plain dark background) until its FIRST PHOTO is ready, then fades in. The drawn pictures written in the page's HTML
     are only shown when the admin has no custom slideshow, or when the server can't be reached (never as a stand-in while a photo loads).
   - The admin's slides and their small photos are remembered in this browser (localStorage "leyteSlides1" and "leyteSlidePhotos1"), so after the first
     visit moving between Log in, Create account and Forgot password shows the slideshow at once. The server is still asked every time; the slideshow
     only changes when its answer is different from what is already showing.
   - First photo: loaded eagerly at high priority (waits 2 s at most), the others lazily and warmed in the background. Slide interval: 5.5 s.
   Needs the small CSS rule in css/theme.css (".scene .carousel" hidden until ".is-ready", with a CSS timer that shows it anyway). */
(async function () {
  const carousel = document.getElementById('placeCarousel');
  if (!carousel) return;
  const KEY = 'leyteSlides1', FIRST_PHOTO_MS = 2000, SHOW_ANYWAY_MS = 2200, INTERVAL_MS = 5500;
  const inner = carousel.querySelector('.carousel-inner'), dots = carousel.querySelector('.carousel-indicators');
  const origInner = inner.innerHTML, origDots = dots.innerHTML;                                       // the slideshow written in the page, kept to go back to
  const art = [...inner.querySelectorAll('.carousel-item')].map(i => i.querySelector('.slide-art'));  // the 4 drawn scenes, reused for slides without a photo
  const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text) n.textContent = text; return n; };
  let revealed = false;
  const reveal = () => { revealed = true; carousel.classList.add('is-ready'); };   // css keeps the slideshow invisible until this (and shows it by itself after 2.5 s if this never runs)
  setTimeout(reveal, SHOW_ANYWAY_MS);                                              // never keep the page empty longer than this
  const usable = r => !!(r && r.ok && r.custom && Array.isArray(r.slides) && r.slides.length);
  const readCache = () => { try { const c = JSON.parse(localStorage.getItem(KEY) || 'null'); return c && c.data && c.data.ok ? c.data : null; } catch (e) { return null; } };
  const writeCache = d => { try { localStorage.setItem(KEY, JSON.stringify({ t: Date.now(), data: d })); } catch (e) {} };

  // Small photos kept in this browser: { "<photo address>": "data:image/jpeg;base64,..." }
  const PKEY = 'leyteSlidePhotos1', PHOTO_MAX = 400 * 1024;
  let photos = {};
  try { const p = JSON.parse(localStorage.getItem(PKEY) || '{}'); if (p && typeof p === 'object') photos = p; } catch (e) {}
  const src = u => (photos[u] && /^data:image\//.test(photos[u])) ? photos[u] : u;   // the remembered copy if there is one, else the server address
  const savePhotos = () => { try { localStorage.setItem(PKEY, JSON.stringify(photos)); return true; } catch (e) { return false; } };
  const keepPhoto = async u => {   // after a photo has loaded: remember a copy (the browser cache answers this request, the server is not asked again)
    if (photos[u] || !u) return;
    try {
      const r = await fetch(u); if (!r.ok) return;
      const b = await r.blob(); if (!b.size || b.size > PHOTO_MAX || !/^image\//.test(b.type)) return;
      photos[u] = await new Promise((ok, no) => { const f = new FileReader(); f.onload = () => ok(f.result); f.onerror = no; f.readAsDataURL(b); });
      if (!savePhotos()) { delete photos[u]; }
    } catch (e) {}
  };
  const prunePhotos = list => {   // drop remembered photos that are no longer in the slideshow
    const keep = new Set(list.map(x => x.image).filter(Boolean)); let changed = false;
    Object.keys(photos).forEach(k => { if (!keep.has(k)) { delete photos[k]; changed = true; } });
    if (changed) savePhotos();
  };

  // Loads a photo into the browser's cache. Resolves when it has loaded, failed, or (if ms > 0) when ms have passed; never rejects.
  const warm = [];   // keeps the preloading images referenced until they finish
  const preload = (u, priority, ms) => new Promise(done => {
    const i = new Image(), t = ms > 0 ? setTimeout(done, ms) : 0;
    i.onload = i.onerror = () => { clearTimeout(t); done(); };
    try { i.decoding = 'async'; i.fetchPriority = priority; } catch (e) {}
    i.src = u; warm.push(i);
  });
  // Resolves when the first slide's photo on screen has loaded (or failed, or ms have passed). No photo = resolves at once.
  const photoReady = ms => new Promise(done => {
    const img = inner.querySelector('.slide-photo');
    if (!img || (img.complete && img.naturalWidth)) return done();
    const t = setTimeout(done, ms), f = () => { clearTimeout(t); done(); };
    img.addEventListener('load', f, { once: true }); img.addEventListener('error', f, { once: true });
  });
  const restart = () => {
    if (!window.bootstrap) return;
    const old = bootstrap.Carousel.getInstance(carousel); if (old) old.dispose();
    new bootstrap.Carousel(carousel, { ride: 'carousel', interval: INTERVAL_MS, pause: 'hover' });
  };

  // the drawn scene a slide falls back to (its chosen built-in scene, or a plain gradient)
  const artFor = s => {
    if (s.builtin !== null && art[s.builtin]) return art[s.builtin].cloneNode(true);
    const a = el('div', 'slide-art'); a.style.background = 'linear-gradient(160deg,#3A2388,#150C34)'; return a;
  };

  let shown = null;   // signature of the custom slides on screen (null = the page's own slideshow)
  function build(res) {
    inner.textContent = ''; dots.textContent = '';
    res.slides.forEach((s, i) => {
      const item = el('div', 'carousel-item' + (i === 0 ? ' active' : ''));
      item.appendChild(artFor(s));          // always there underneath: shows if a photo is slow or missing, and is the whole picture for slides without a photo
      if (s.image) {
        const img = el('img', 'slide-photo'); img.alt = ''; img.decoding = 'async';
        if (i === 0) { img.loading = 'eager'; try { img.fetchPriority = 'high'; } catch (e) {} } else img.loading = 'lazy';   // first photo now, the others when needed
        img.addEventListener('error', () => img.remove());   // missing photo: the drawn scene underneath shows instead
        img.src = src(s.image); item.appendChild(img);
      }
      const cap = el('div', 'slide-caption');
      cap.appendChild(el('strong', '', s.title));
      if (s.place) cap.appendChild(el('span', '', s.place));
      if (s.text) cap.appendChild(el('small', '', s.text));
      item.appendChild(cap);
      inner.appendChild(item);
      const b = el('button'); b.type = 'button'; b.dataset.bsTarget = '#placeCarousel'; b.dataset.bsSlideTo = String(i); b.setAttribute('aria-label', s.title);
      if (i === 0) { b.className = 'active'; b.setAttribute('aria-current', 'true'); }
      dots.appendChild(b);
    });
    dots.classList.toggle('d-none', res.slides.length < 2);
    shown = JSON.stringify(res.slides);
    restart();
  }

  let latest = 0;   // a newer answer replaces an older one that is still waiting for its first photo
  async function show(res) {
    const mine = ++latest, first = res.slides[0];
    if (revealed) {   // a slideshow is already visible: swap only once the new first photo is ready, so nothing flashes
      if (first && first.image) await preload(src(first.image), 'high', FIRST_PHOTO_MS);
      if (mine !== latest) return;
      build(res);
    } else {          // nothing visible yet: build it hidden, show it when its first photo is ready
      build(res);
      await photoReady(FIRST_PHOTO_MS);
      if (mine !== latest) return;
      reveal();
    }
    prunePhotos(res.slides);
    res.slides.forEach((s, i) => { if (!s.image) return; (i === 0 ? Promise.resolve() : preload(src(s.image), 'low', 0)).then(() => keepPhoto(s.image)); });   // the rest in the background, then remember small ones
  }
  function backToPageSlides() {   // the admin removed the custom slideshow
    latest++; inner.innerHTML = origInner; dots.innerHTML = origDots; dots.classList.remove('d-none'); shown = null; restart();
  }

  // ask the server straight away; meanwhile use what this browser remembers
  const fresh = (async () => {
    try {
      const r = await fetch('api/login-slides.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: '{}' });
      return await r.json();
    } catch (e) { return null; }
  })();

  const cached = readCache();
  if (cached && !usable(cached)) reveal();            // last time there was no custom slideshow: the page's own slideshow, right away
  else if (usable(cached)) await show(cached);        // remembered slides and photos: on screen at once

  const res = await fresh;
  if (!res || !res.ok) { reveal(); return; }          // server unreachable or refused: whatever is on screen stays (the page's own slideshow if nothing else)
  writeCache(res);
  if (usable(res)) { if (JSON.stringify(res.slides) !== shown) await show(res); else reveal(); }
  else { if (shown !== null) backToPageSlides(); reveal(); }
})();
