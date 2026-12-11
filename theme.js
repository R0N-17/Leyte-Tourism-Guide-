/* Theme switcher: Light | Dark.
   One saved choice (localStorage key leyteTheme) applies on every public page AND every admin page, across visits and tabs.
   A visitor who has never chosen starts in the theme their device is using (a one-time starting point, not a mode), and the
   switcher always shows Light or Dark, whichever is on screen. Older versions also saved "system" or "auto"; those saved values
   are converted once to the theme they were showing, so nobody's appearance changes unexpectedly.
   Buttons: data-theme-mode="light|dark" picks a theme; data-theme-toggle flips between Light and Dark. */

const Theme = (() => {
  const KEY = 'leyteTheme', MODES = ['light', 'dark'];
  const DAY_START = 6, DAY_END = 18;           // only used to convert an old saved "auto" choice
  const listeners = [];
  const deviceTheme = () => (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';

  function store(m) { try { localStorage.setItem(KEY, m); } catch (e) {} }

  // The saved choice ('light' | 'dark'), or null when this browser has none yet.
  function readSaved() {
    let m = null;
    try { m = localStorage.getItem(KEY); } catch (e) {}
    if (MODES.includes(m)) return m;
    let moved = null;                                  // an old "system" / "auto" value: keep what it was showing
    if (m === 'system') moved = deviceTheme();
    else if (m === 'auto') { const h = new Date().getHours(); moved = h >= DAY_START && h < DAY_END ? 'light' : 'dark'; }
    if (moved) store(moved);
    return moved;
  }
  let mode = readSaved() || deviceTheme();

  function paint() {
    document.documentElement.setAttribute('data-bs-theme', mode);
    document.querySelectorAll('[data-theme-mode]').forEach(b =>
      b.setAttribute('aria-pressed', String(b.dataset.themeMode === mode)));
    // The round buttons show the theme you are in right now: a sun in Light, a moon in Dark.
    document.querySelectorAll('.theme-fab-toggle i, [data-theme-toggle] i').forEach(i => { i.className = 'bi ' + (mode === 'dark' ? 'bi-moon-stars' : 'bi-sun'); });
    document.querySelectorAll('[data-theme-toggle]').forEach(b => {
      const next = mode === 'dark' ? 'light' : 'dark';
      b.setAttribute('aria-label', `Switch to ${next} mode`);
      b.setAttribute('title', `Switch to ${next} mode (now ${mode})`);
      b.setAttribute('aria-pressed', String(mode === 'dark'));
    });
  }

  // ---- Animation when the visitor switches theme ----
  // Chrome, Edge, Opera, Samsung Internet and recent Safari: the new theme grows out of the option / button you pressed as a circle that covers the whole page.
  // Other browsers: the colours fade over a fraction of a second. "Reduce motion" in the device settings: no animation, an instant switch.
  const reduceMotion = () => !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  function addAnimStyle() {
    if (document.getElementById('theme-anim-style')) return;
    const st = document.createElement('style');
    st.id = 'theme-anim-style';
    st.textContent =
      '::view-transition-old(root),::view-transition-new(root){animation:none;mix-blend-mode:normal}' +
      '::view-transition-old(root){z-index:1}::view-transition-new(root){z-index:2}' +
      'html.theme-fade,html.theme-fade *,html.theme-fade *::before,html.theme-fade *::after{' +
      'transition:background-color .4s ease,color .4s ease,border-color .4s ease,box-shadow .4s ease,fill .4s ease,stroke .4s ease !important}';
    document.head.appendChild(st);
  }
  // Runs paint() (the visible change) with an animation that starts at the button the visitor pressed. Never throws: any problem = instant switch.
  function swap(paintNow, origin) {
    if (!origin || reduceMotion()) { paintNow(); return; }
    try {
      addAnimStyle();
      const r = origin.getBoundingClientRect();
      const shown = r.width > 0 || r.height > 0;
      const x = shown ? r.left + r.width / 2 : window.innerWidth - 40, y = shown ? r.top + r.height / 2 : 40;
      if (typeof document.startViewTransition === 'function') {
        const end = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));
        const vt = document.startViewTransition(() => { paintNow(); });
        vt.ready.then(() => {
          document.documentElement.animate(
            { clipPath: ['circle(0px at ' + x + 'px ' + y + 'px)', 'circle(' + end + 'px at ' + x + 'px ' + y + 'px)'] },
            { duration: 750, easing: 'ease-in-out', pseudoElement: '::view-transition-new(root)' });
        }).catch(() => {});
        return;
      }
      const root = document.documentElement;
      root.classList.add('theme-fade');
      paintNow();
      setTimeout(() => root.classList.remove('theme-fade'), 500);
    } catch (e) { paintNow(); }
  }

  // silent = don't notify listeners (used when applying a theme that came from the server)
  // origin = the button that was pressed: only then is the change animated (a theme applied from the server or another tab switches instantly)
  function set(m, opts) {
    if (!MODES.includes(m)) return;                    // anything else (e.g. an old account value) is ignored
    const o = opts || {};
    const changed = m !== mode;
    mode = m;                                          // the choice is saved and readable (Theme.get) at once; only the repaint may wait for the animation
    store(m);
    if (changed && o.origin) swap(paint, o.origin); else paint();
    if (!o.silent) listeners.forEach(fn => fn(m));
  }

  // Another tab or page changed the theme: follow it.
  window.addEventListener('storage', e => { if (e.key === KEY) { mode = readSaved() || mode; paint(); } });

  // Pages without a theme menu (login, register, ...) get a small floating switcher:
  // one round button showing the current theme; hover it (or tap it on a phone) and Light / Dark drop down.
  // A page can opt out with <body data-no-theme-fab> (the admin console has its own sun/moon button).
  if (!document.querySelector('[data-theme-mode]') && !document.body.hasAttribute('data-no-theme-fab')) {
    const fab = document.createElement('div');
    fab.className = 'theme-fab';
    fab.innerHTML =
      '<button type="button" class="theme-fab-toggle" aria-haspopup="true" aria-label="Color theme" title="Color theme"><i class="bi"></i></button>' +
      '<div class="theme-fab-menu" role="group" aria-label="Color theme">' +
      '<button type="button" class="theme-fab-item" data-theme-mode="light"><i class="bi bi-sun"></i>Light Mode</button>' +
      '<button type="button" class="theme-fab-item" data-theme-mode="dark"><i class="bi bi-moon-stars"></i>Dark Mode</button>' +
      '</div>';
    document.body.appendChild(fab);
  }

  // Tap support for phones (mouse users just hover). Works for the floating switcher and for the one in the dashboard top bar.
  document.addEventListener('click', e => {
    const tog = e.target.closest('.theme-fab-toggle');
    const item = e.target.closest('.theme-fab-item');
    if (item) item.blur();                          // release focus so the menu folds up after you pick a theme
    document.querySelectorAll('.theme-fab.open').forEach(f => {
      if (item || !tog || !f.contains(tog)) f.classList.remove('open');
    });
    if (tog && !item && window.matchMedia('(hover: none)').matches) tog.closest('.theme-fab').classList.toggle('open');
  });

  document.addEventListener('click', e => {
    const b = e.target.closest('[data-theme-mode]');
    if (b) { set(b.dataset.themeMode, { origin: b }); return; }   // the animation starts at the option that was clicked ("Dark Mode" / "Light Mode")
    const t = e.target.closest('[data-theme-toggle]');           // simple sun/moon button: flips between Light and Dark
    if (t) set(mode === 'dark' ? 'light' : 'dark', { origin: t });
  });

  paint();
  // hasSaved: this browser already has an explicit choice. Logging in or out must not overwrite it with the account's older value.
  const hasSaved = () => !!readSaved();
  return { get: () => mode, resolved: () => mode, hasSaved, set, refresh: paint, onChange: fn => listeners.push(fn) };
})();
