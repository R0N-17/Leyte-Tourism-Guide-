/* Guide bot: a small friendly helper (the frog mascot, images/guide-bot.png) that tells visitors what to do on the page they are on.
   - Works by itself: add <script src="js/guide-bot.js" defer></script> to a page. It injects its own styles and shows the mascot picture images/guide-bot.png (found relative to this script, so it also works in a sub-folder).
   - ON / OFF: the switch inside the bubble ("Guide: On") and the small "?" button that stays when it is off. The choice is remembered in this browser (localStorage key leyteGuide).
   - Tips depend on the screen: login, register, request form, status page, and on the dashboard on the tab (Destinations, Trip Planner, ...), including the planner sub-tab.
   - It never changes or submits anything on the page; it only shows text. Tips live in TIPS below: edit them freely.
   - Page can opt out with <body data-no-guide>. */
(function () {
  'use strict';
  var KEY = 'leyteGuide', SEEN = 'leyteGuideSeen';

  /* ---------- tips: [title, [steps...]] per screen ---------- */
  var TIPS = {
    login: ['Welcome back!', [
      'Type your email and password, then press Log in.',
      'No account yet? Choose "Create an account" under the form. It takes about a minute.',
      'Forgot your password? Use the "Forgot password" link and we will help you reset it.',
      'Own a resort, café or tourist spot? Use "Request a destination listing" to ask us to add it.']],
    register: ['Let\'s make your account', [
      'Fill in your name, email and a password. A longer password is safer.',
      'Next we ask what kind of places you like, so we can suggest Leyte spots that fit you.',
      'You can change these choices later.',
      'Already registered? Go back to log in from the link at the bottom.']],
    request: ['List your place', [
      'Start with the basics: the name, town and a short description of your place.',
      'Choose the opening and closing time from the lists. Tick "Open 24 hours" if you never close, and tick any closed days.',
      'Tap the map to pin the exact location. Zoom in so the pin is on your entrance.',
      'Choose at least one category. If none fits, press "My category isn\'t listed" and type a new one.',
      'Add a clear photo, then send. You will get a reference code. Keep it: you can check your request later on the "Check request status" page.']],
    status: ['Check your request', [
      'Type the reference code you received (it looks like BDR-20261104-A1B2C3).',
      'Then type the same email address you used on the request.',
      'You will see Waiting, Accepted or Not accepted. Decisions can take a little time.']],
    dashboard: ['Your dashboard', [
      'Use the menu to move between Destinations, Trip Planner, Trip Plans and History Log.',
      'Destinations: browse places and tap the heart to save your favourites.',
      'Trip Planner: get a route to a place, or let us build a one-day trip.',
      'Trip Plans: your saved plans. History Log: trips you finished, where you can leave a review.']],
    browse: ['Find a place to visit', [
      'Use the category buttons to narrow the list, for example beaches or food.',
      'Tap a place to see photos, opening hours, fees, the weather and reviews.',
      'Tap the heart to save a place to your favourites.',
      'Not seeing anything? Press "Show all destinations" to clear the filter.']],
    planner: ['Trip planner', [
      'Point to point: choose where you start and where you want to go. The swap button reverses the trip.',
      'One-day trip: we pick places for you. Choose your start, the day and what you like, then build it.',
      'Distances and times are estimates. Check Google Maps for the real route before you leave.']],
    'planner/route': ['Point to point', [
      'Pick "From" and "To", then press the button to see the distance and time.',
      'Use the swap button to reverse the trip, for example from Tacloban to a beach and back again. "To" can also be a city center or your current location.',
      'Check the weather advice shown for the place before you go.']],
    'planner/trip': ['One-day trip builder', [
      'Choose where you start, the date and your departure time.',
      'Set your preferences, such as the entrance fee you accept and whether to include a lunch break.',
      'Press the build button and we will fit places into your day. Save it, and it appears under "Trip Plans".']],
    trips: ['Your trip plans', [
      'Open a plan to see the stops, times and notes.',
      'After you actually go, press the green button to mark the plan as completed. That unlocks reviews for its places.',
      'You can edit or delete a plan you no longer need.']],
    trip: ['Trip details', [
      'Here are the stops in order, with times and weather advice.',
      'Went on this trip? Mark it as completed so you can review the places.']],
    history: ['History log & reviews', [
      'Left: places you recently viewed. Right: your favourites.',
      'Below: trips you completed. Press the review button on a place you visited.',
      'Choose the stars yourself, then write a short note about your visit. Reviews need a completed trip.']]
  };
  var FALLBACK = ['Need a hand?', ['I can show you what to do on this page. Press "Next tip", or turn me off if you don\'t need me.']];

  /* ---------- storage (never trust it to be there) ---------- */
  function get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function put(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  var on = get(KEY) !== 'off';

  /* ---------- which screen are we on? ---------- */
  function screen() {
    var p = location.pathname.split('/').pop().replace(/\.html$/, '') || 'login';
    if (p === 'login' || p === 'index') return 'login';
    if (p === 'register') return 'register';
    if (p === 'business-request') return 'request';
    if (p === 'request-status') return 'status';
    if (p === 'dashboard') {
      var h = location.hash.slice(1) || 'dashboard', parts = h.split('/'), name = parts[0];
      if (name === 'planner') {
        var act = document.querySelector('[data-ptab].active'), tab = parts[1] || (act && act.dataset.ptab);
        if (tab === 'route' || tab === 'trip') return 'planner/' + tab;
      }
      return TIPS[name] ? name : 'dashboard';
    }
    return null;
  }

  /* ---------- the mascot picture: images/guide-bot.png, located next to the js folder ---------- */
  var SCRIPT = document.currentScript, IMG_URL = 'images/guide-bot.png';
  try { if (SCRIPT && SCRIPT.src) IMG_URL = new URL('../images/guide-bot.png', SCRIPT.src).href; } catch (e) {}
  var DIZZY_URL = IMG_URL.replace('guide-bot.png', 'guide-bot-dizzy.png'), dizzyOk = false, mascotPic = null;   // dizzy face: images/guide-bot-dizzy.png (optional: without it only the stars show)

  var CSS = '' +
    '.gb{position:fixed;right:1rem;bottom:1rem;z-index:1040;font-family:inherit;display:flex;flex-direction:column;align-items:flex-end;gap:.5rem;max-width:calc(100vw - 2rem)}' +
    '.gb *{box-sizing:border-box}' +
    '.gb-bubble{width:19rem;max-width:100%;background:var(--gb-bg,#fff);color:var(--gb-ink,#231F3B);border:1px solid var(--gb-line,#DAD3F5);border-radius:18px;box-shadow:0 12px 34px rgba(35,20,90,.22);padding:.9rem 1rem .75rem;position:relative}' +
    '.gb-bubble::after{content:"";position:absolute;right:1.7rem;bottom:-8px;width:14px;height:14px;background:inherit;border-right:1px solid var(--gb-line,#DAD3F5);border-bottom:1px solid var(--gb-line,#DAD3F5);transform:rotate(45deg)}' +
    '.gb-title{font-weight:700;font-size:1rem;margin:0 1.6rem .35rem 0}' +
    '.gb-text{font-size:.92rem;line-height:1.45;margin:0 0 .6rem;min-height:3.9em}' +
    '.gb-row{display:flex;align-items:center;justify-content:space-between;gap:.5rem}' +
    '.gb-dots{display:flex;gap:4px}.gb-dots i{width:7px;height:7px;border-radius:50%;background:var(--gb-line,#DAD3F5)}.gb-dots i.is{background:#6B4FE0}' +
    '.gb button{font:inherit;cursor:pointer}' +
    '.gb-next{border:0;background:#6B4FE0;color:#fff;border-radius:999px;padding:.3rem .85rem;font-size:.85rem;font-weight:600}' +
    '.gb-next:hover{background:#5B3FD0}' +
    '.gb-x{position:absolute;top:.45rem;right:.5rem;border:0;background:transparent;color:inherit;width:1.8rem;height:1.8rem;border-radius:50%;font-size:1.15rem;line-height:1;opacity:.7}' +
    '.gb-x:hover{background:rgba(107,79,224,.12);opacity:1}' +
    '.gb-off{border:0;background:transparent;color:inherit;opacity:.75;font-size:.78rem;text-decoration:underline;padding:.2rem 0;margin-top:.45rem}' +
    '.gb-off:hover{opacity:1}' +
    '.gb-mascot{width:5.6rem;border:0;background:transparent;padding:0;filter:drop-shadow(0 6px 10px rgba(35,20,90,.35));transition:transform .15s;line-height:0}'+
    '.gb-mascot img{width:100%;height:auto;display:block;pointer-events:none;-webkit-user-drag:none}'+
    '.gb-mascot.no-img{width:auto;line-height:1.2;background:#6B4FE0;color:#fff;border-radius:999px;padding:.5rem .9rem;font-weight:700}' +
    '.gb-mascot:hover{transform:translateY(-2px) scale(1.04)}' +
    '.gb button:focus-visible{outline:3px solid #F5B82E;outline-offset:2px}' +
    '.gb-wake{width:2.6rem;height:2.6rem;border-radius:50%;border:1px solid var(--gb-line,#DAD3F5);background:var(--gb-bg,#fff);color:#6B4FE0;font-weight:800;font-size:1.15rem;box-shadow:0 6px 16px rgba(35,20,90,.2)}' +
    '.gb-wake:hover{background:#6B4FE0;color:#fff}' +
    '.gb-bob .gb-mascot{animation:gb-bob 1.1s ease-in-out 3}' +
    '@keyframes gb-bob{0%,100%{transform:translateY(0)}50%{transform:translateY(-7px)}}' +
    '' +
    '.gb-mascot{transform-origin:50% 100%}' +
    '.gb-mascot img{transform-origin:50% 100%;animation:gb-float 3.4s ease-in-out infinite}' +
    '@keyframes gb-float{0%,100%{transform:translateY(0) scale(1,1)}45%{transform:translateY(-4px) scale(.98,1.03)}70%{transform:translateY(0) scale(1.02,.98)}}' +
    '.gb-mascot:hover img{animation:gb-wiggle .6s ease-in-out}' +
    '@keyframes gb-wiggle{0%,100%{transform:rotate(0)}20%{transform:rotate(-7deg)}45%{transform:rotate(6deg)}70%{transform:rotate(-4deg)}}' +
    '.gb-mascot.gb-hop{animation:gb-hop .85s ease-out}' +
    '@keyframes gb-hop{0%{transform:translateY(0) scale(1,1)}15%{transform:translateY(0) scale(1.1,.88)}40%{transform:translateY(-22px) scale(.94,1.08)}65%{transform:translateY(0) scale(1.08,.92)}82%{transform:translateY(-5px) scale(.99,1.01)}100%{transform:translateY(0) scale(1,1)}}' +
    '.gb-bubble:not([hidden]){animation:gb-pop .25s ease-out;transform-origin:88% 100%}' +
    '@keyframes gb-pop{0%{opacity:0;transform:scale(.85) translateY(6px)}100%{opacity:1;transform:scale(1) translateY(0)}}' +
    '@media (prefers-reduced-motion:reduce){.gb-mascot img,.gb-mascot.gb-hop,.gb-bubble:not([hidden]){animation:none}}' +
    '.gb-mascot{position:relative}' +
    '.gb-stars{position:absolute;left:50%;top:10%;width:0;height:0;pointer-events:none;display:none}' +
    '.gb-stars i{position:absolute;left:0;top:0;margin:-.55rem 0 0 -.55rem;font-style:normal;font-size:1.1rem;line-height:1;color:#F5B82E;text-shadow:0 0 6px rgba(245,184,46,.8),0 1px 0 rgba(120,70,0,.5);animation:gb-orbit 1.3s linear infinite}' +
    '.gb-stars i:nth-child(2){animation-delay:-.43s}.gb-stars i:nth-child(3){animation-delay:-.87s}' +
    '.gb-dizzy .gb-stars{display:block}' +
    '.gb-mascot.gb-dizzy img{animation:gb-sway 1.4s ease-in-out infinite}' +
    '@keyframes gb-sway{0%,100%{transform:rotate(-6deg)}50%{transform:rotate(6deg)}}' +
    '@keyframes gb-orbit{0%{transform:translate(2.1rem,0) scale(1)}12.5%{transform:translate(1.48rem,.35rem) scale(1.08)}25%{transform:translate(0,.5rem) scale(1.15)}37.5%{transform:translate(-1.48rem,.35rem) scale(1.08)}50%{transform:translate(-2.1rem,0) scale(1)}62.5%{transform:translate(-1.48rem,-.35rem) scale(.9)}75%{transform:translate(0,-.5rem) scale(.8)}87.5%{transform:translate(1.48rem,-.35rem) scale(.9)}100%{transform:translate(2.1rem,0) scale(1)}}' +
    '.gb[hidden],.gb-bubble[hidden]{display:none}' +
    '[data-bs-theme="dark"] .gb{--gb-bg:#27223F;--gb-ink:#F1EEFB;--gb-line:#4A4270}' +
    '@media (prefers-reduced-motion:reduce){.gb-bob .gb-mascot{animation:none}.gb-mascot{transition:none}}' +
    '@media (max-width:575px){.gb{right:.6rem;bottom:.6rem}.gb-bubble{width:16.5rem}.gb-mascot{width:4.6rem}}' +
    '@media print{.gb{display:none}}';

  /* ---------- build ---------- */
  var root, bubble, mascot, wake, titleEl, textEl, dotsEl, key = null, step = 0, open = false;
  var calm = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  function hop() {   // a little frog jump
    if (calm || !mascot || mascot.hidden) return;
    mascot.classList.remove('gb-hop'); void mascot.offsetWidth; mascot.classList.add('gb-hop');
  }
  var clicks = [], dizzyTimer = null;
  function tally() {   // click it too many times, too fast, and it gets dizzy (stars circle its head)
    var now = Date.now();
    clicks = clicks.filter(function (t) { return now - t < 2000; });
    clicks.push(now);
    if (clicks.length >= 5 && !calm) {
      clicks = [];
      mascot.classList.add('gb-dizzy');
      if (dizzyOk && mascotPic) mascotPic.src = DIZZY_URL;
      clearTimeout(dizzyTimer);
      dizzyTimer = setTimeout(function () { mascot.classList.remove('gb-dizzy'); if (mascotPic) mascotPic.src = IMG_URL; }, 3200);
    }
  }
  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }

  function build() {
    var s = document.createElement('style'); s.textContent = CSS; document.head.appendChild(s);
    root = el('div', 'gb'); root.setAttribute('role', 'complementary'); root.setAttribute('aria-label', 'Guide');
    bubble = el('div', 'gb-bubble'); bubble.id = 'gbBubble'; bubble.hidden = true; bubble.setAttribute('role', 'dialog'); bubble.setAttribute('aria-labelledby', 'gbTitle');
    titleEl = el('h2', 'gb-title'); titleEl.id = 'gbTitle';
    textEl = el('p', 'gb-text'); textEl.setAttribute('aria-live', 'polite');
    dotsEl = el('div', 'gb-dots'); dotsEl.setAttribute('aria-hidden', 'true');
    var next = el('button', 'gb-next', 'Next tip'); next.type = 'button';
    var x = el('button', 'gb-x', '&times;'); x.type = 'button'; x.setAttribute('aria-label', 'Close the guide bubble');
    var off = el('button', 'gb-off', 'Turn the guide off'); off.type = 'button';
    var row = el('div', 'gb-row'); row.appendChild(dotsEl); row.appendChild(next);
    [x, titleEl, textEl, row, off].forEach(function (n) { bubble.appendChild(n); });
    mascot = el('button', 'gb-mascot');
    var pic = new Image(); pic.alt = ''; pic.src = IMG_URL; pic.draggable = false;
    pic.onerror = function () { mascot.classList.add('no-img'); mascot.textContent = 'Guide'; };   // picture missing: still show a usable button
    var stars = el('span', 'gb-stars', '<i>&#9733;</i><i>&#9733;</i><i>&#9733;</i>'); stars.setAttribute('aria-hidden', 'true');
    mascotPic = pic; var pre = new Image(); pre.onload = function () { dizzyOk = true; }; pre.src = DIZZY_URL;   // preload the dizzy face so the swap is instant
    mascot.appendChild(pic); mascot.appendChild(stars); mascot.type = 'button'; mascot.setAttribute('aria-controls', 'gbBubble'); mascot.setAttribute('aria-expanded', 'false'); mascot.setAttribute('aria-label', 'Guide: show tips for this page');
    wake = el('button', 'gb-wake', '?'); wake.type = 'button'; wake.setAttribute('aria-label', 'Turn the guide on'); wake.title = 'Turn the guide on';
    root.appendChild(bubble); root.appendChild(mascot); root.appendChild(wake);
    document.body.appendChild(root);

    mascot.addEventListener('click', function () { tally(); hop(); setOpen(!open); });
    mascot.addEventListener('animationend', function (e) { if (e.animationName === 'gb-hop') mascot.classList.remove('gb-hop'); });
    setInterval(function () { if (on && !open && !document.hidden && !root.hidden && !mascot.classList.contains('gb-dizzy')) hop(); }, 9000);   // hops now and then while idle
    x.addEventListener('click', function () { setOpen(false); mascot.focus(); });
    next.addEventListener('click', function () { step++; draw(); });
    off.addEventListener('click', function () { setOn(false); });
    wake.addEventListener('click', function () { setOn(true); setOpen(true); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) { setOpen(false); mascot.focus(); } });
    window.addEventListener('hashchange', refresh);
    window.addEventListener('popstate', refresh);
    // The dashboard changes tab with history.pushState (no event), so watch the tab panels and planner tab buttons themselves.
    if (window.MutationObserver) {
      var mo = new MutationObserver(function () { refresh(); });
      document.querySelectorAll('.dash-view, [data-ptab]').forEach(function (n) { mo.observe(n, { attributes: true, attributeFilter: ['class'] }); });
    }
    document.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('[data-ptab]')) setTimeout(refresh, 0); });   // planner sub-tab buttons
    window.addEventListener('storage', function (e) { if (e.key === KEY) { on = get(KEY) !== 'off'; paintState(); } });
    paintState(); refresh();
  }

  function draw() {
    var t = TIPS[key] || FALLBACK, list = t[1];
    if (step >= list.length) step = 0;
    titleEl.textContent = t[0];
    textEl.textContent = list[step];
    dotsEl.innerHTML = list.map(function (_, i) { return '<i class="' + (i === step ? 'is' : '') + '"></i>'; }).join('');
  }
  function setOpen(v) {
    open = !!v && on; bubble.hidden = !open; mascot.setAttribute('aria-expanded', String(open));
    if (open) draw();
  }
  function paintState() {
    mascot.hidden = !on; wake.hidden = on;
    if (!on) { open = false; bubble.hidden = true; }
  }
  function setOn(v) { on = v; put(KEY, v ? 'on' : 'off'); paintState(); }

  // The screen changed (dashboard tab, planner tab): start that screen's tips from the beginning.
  function refresh() {
    var k = screen();
    if (!k) { root.hidden = true; return; }
    root.hidden = false;
    if (k !== key) {
      var firstScreen = key === null;
      key = k; step = 0;
      if (!firstScreen && on) hop();   // a hop when you move to another tab
      if (open) draw();
      if (on && !open) {   // first time on this screen: gently wave, and open the tips once
        var seen = (get(SEEN) || '').split(',');
        if (seen.indexOf(k) < 0) {
          seen.push(k); put(SEEN, seen.filter(Boolean).slice(-30).join(','));
          root.classList.add('gb-bob'); setTimeout(function () { root.classList.remove('gb-bob'); }, 3600);
          if (k === 'login' || k === 'register' || k === 'request' || k === 'status' || k === 'dashboard') setOpen(true);
        }
      }
    }
  }

  function start() { if (document.body && !document.body.hasAttribute('data-no-guide')) build(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
  window.GuideBot = { on: function () { setOn(true); }, off: function () { setOn(false); }, isOn: function () { return on; }, open: function () { setOn(true); setOpen(true); } };
})();