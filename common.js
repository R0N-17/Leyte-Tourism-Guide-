/* Shared by login.html and register.html */

/* Login sessions are handled by the PHP server (api/*.php). The browser only holds the session cookie.
   "Keep me logged in" makes that cookie last 30 days; otherwise it ends when the browser closes. */
const Session = {
  // replace() keeps the dashboard out of the Back button history
  toLogin() { window.location.replace('login.html'); }
};

/* A small note in this browser: "this browser is signed in" (only a hint to avoid a flash of the Log in page; the server always decides). */
function rememberSignedIn(endpoint, out) {
  try {
    if (!out || out.offline) return;
    if (out.ok && /^(login|register|me)\.php$/.test(endpoint)) localStorage.setItem('leyteIn', '1');
    else if (endpoint === 'logout.php' || (endpoint === 'me.php' && !out.ok)) localStorage.removeItem('leyteIn');
  } catch (e) {}
}

/* Calls api/<endpoint> with a JSON body. Always resolves to { ok, message, ...data }. */
async function api(endpoint, body) {
  let res;
  try {
    res = await fetch('api/' + endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify(body || {})
    });
  } catch (err) {
    return { ok: false, offline: true,
      message: "Can't reach the server. Start it with `php -S localhost:8000 router.php` in the project folder, then open http://localhost:8000/login.html (not as a file)." };
  }
  try {
    const out = await res.json();
    rememberSignedIn(endpoint, out);
    return out;
  } catch (err) {
    // The server answered, but not with JSON: PHP isn't running for this address (Live Server, XAMPP path, etc.) or PHP crashed.
    return { ok: false, offline: true,
      message: "The server answered, but PHP didn't run (HTTP " + res.status + "). Open the site through PHP, for example http://localhost:8000/login.html, not with Live Server." };
  }
}

const alertBox = document.getElementById('formAlert');

function showAlert(type, message) {
  alertBox.className = 'alert alert-' + type;
  alertBox.textContent = message;
}
function hideAlert() { alertBox.className = 'alert d-none'; }

/* Toggle a submit button between its normal label and a spinner, so a click feels like it did something. */
function setLoading(btn, loading, loadingText) {
  if (loading) {
    btn.dataset.label = btn.dataset.label || btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${loadingText}`;
  } else {
    btn.disabled = false;
    btn.innerHTML = btn.dataset.label || btn.innerHTML;
  }
}

// Show / hide password
document.querySelectorAll('.toggle-pw').forEach(btn => {
  btn.addEventListener('click', () => {
    const input = document.getElementById(btn.dataset.target);
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    btn.innerHTML = '<i class="bi bi-eye' + (show ? '-slash' : '') + '"></i>';
  });
});

/* ---------- Gmail detection ---------- */
document.querySelectorAll('input[type=email]').forEach(input => {
  const note = document.createElement('div');
  note.className = 'gmail-note small d-none';
  note.setAttribute('aria-live', 'polite');
  input.insertAdjacentElement('afterend', note);

  input.addEventListener('input', () => {
    const domain = input.value.includes('@') ? input.value.trim().split('@').pop().toLowerCase() : '';
    const isGmail = /^gmail(\.(c|co|com)?)?$/.test(domain);   // turns green as soon as "@gmail" is typed
    const complete = domain === 'gmail.com';
    input.classList.toggle('is-gmail', isGmail);
    note.classList.toggle('d-none', !isGmail);
    note.innerHTML = '<i class="bi bi-google"></i> ' + (complete ? 'Gmail address detected' : 'Gmail detected. Finish with @gmail.com');
    input.setCustomValidity(isGmail && !complete ? 'Finish typing @gmail.com' : '');
  });
});

/* ---------- Place slideshow ---------- */
if (document.getElementById('placeCarousel') && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {   // only the login/register pages have the slideshow
  bootstrap.Carousel.getOrCreateInstance('#placeCarousel').pause();   // no auto-advance for people who prefer less motion
}

/* Remove a slide photo if its file is missing, so the drawn scene shows instead */
document.querySelectorAll('.slide-photo').forEach(img => {
  if (img.complete && !img.naturalWidth) img.remove();
  else img.addEventListener('error', () => img.remove());
});

/* ---------- Royal UI interactions (visual only, safe on every page) ---------- */
// Ripple on any button click
document.addEventListener('click', e => {
  const btn = e.target.closest('.btn');
  if (!btn || btn.disabled) return;
  const r = btn.getBoundingClientRect();
  const size = Math.max(r.width, r.height);
  const dot = document.createElement('span');
  dot.className = 'ripple';
  dot.style.cssText = `width:${size}px;height:${size}px;left:${e.clientX - r.left - size / 2}px;top:${e.clientY - r.top - size / 2}px`;
  btn.appendChild(dot);
  dot.addEventListener('animationend', () => dot.remove());
});

// Spotlight that follows the mouse across cards
document.addEventListener('mousemove', e => {
  const card = e.target.closest('.place-card, .quick-card');
  if (!card) return;
  const r = card.getBoundingClientRect();
  card.style.setProperty('--mx', (e.clientX - r.left) + 'px');
  card.style.setProperty('--my', (e.clientY - r.top) + 'px');
});

// Nav gains a shadow once the page scrolls
const dashNav = document.querySelector('.dash-nav');
if (dashNav) {
  const onScroll = () => dashNav.classList.toggle('is-scrolled', window.scrollY > 8);
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();
}


/* Names: letters (accents included), spaces, hyphens, apostrophes and periods. Numbers and other symbols are rejected. */
const NAME_PATTERN = /^[\p{L}\p{M}][\p{L}\p{M} '\u2019.\-]*$/u;
function bindNameField(input, label) {
  const feedback = input.parentElement.querySelector('.invalid-feedback');
  const check = () => {
    const v = input.value.trim();
    let msg = '';
    if (v === '') msg = `Enter your ${label}.`;
    else if (/\d/.test(v)) msg = `Your ${label} can't contain numbers.`;
    else if (!NAME_PATTERN.test(v)) msg = `Your ${label} can only have letters, spaces, hyphens, apostrophes and periods.`;
    input.setCustomValidity(msg);
    if (feedback) feedback.textContent = msg || `Enter your ${label}.`;
    return !msg;
  };
  input.addEventListener('input', () => {
    check();
    // once the person has typed something, show the problem right away instead of waiting for submit
    input.classList.toggle('is-invalid', input.value !== '' && !input.checkValidity());
    input.classList.toggle('is-valid', input.value !== '' && input.checkValidity());
  });
  check();
  return check;
}

/* Signed in? Then the Log in, Create account and Forgot password pages are not for you: pressing Back (or opening one of them) sends you straight
   back to the dashboard instead of showing a sign-in form as if you were signed out. replace() keeps these pages out of the history, so Back never
   gets stuck. Not signed in: nothing changes. The server decides every time (api/me.php); the Reset password page (opened from an email) is left alone. */
(function () {
  if (!document.querySelector('.auth-row') || /reset-password/.test(window.location.pathname)) return;
  const main = document.querySelector('.auth-row > main');
  const hide = () => { if (main) main.style.visibility = 'hidden'; }, show = () => { if (main) main.style.visibility = ''; };
  async function guard() {
    let hint = false; try { hint = localStorage.getItem('leyteIn') === '1'; } catch (e) {}
    if (hint) hide();                                   // this browser was signed in: don't flash the form while the server is asked
    const timer = hint ? setTimeout(show, 1500) : 0;    // never keep the form hidden longer than this (slow server)
    const res = await api('me.php');
    clearTimeout(timer);
    if (res && res.ok && res.user) { window.location.replace('dashboard.html'); return; }
    show();
  }
  guard();
  window.addEventListener('pageshow', e => { if (e.persisted) guard(); });   // Back/Forward restored this page from memory
})();