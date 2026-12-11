/* forgot-password.html only. Step 1 of the reset: email + reCAPTCHA -> api/forgot-password.php (the answer is the same whether or not the email has an account). */

const forgotForm = document.getElementById('forgotForm');
const requestStep = document.getElementById('requestStep');
const sentStep = document.getElementById('sentStep');
const captchaError = document.getElementById('captchaError');
let captchaWidget = null;
let captchaReady = false;

/* The reCAPTCHA SITE key is public (the browser needs it to draw the checkbox). The secret key never leaves the server. */
async function loadCaptcha() {
  const submitBtn = forgotForm.querySelector('button[type=submit]');
  let res;
  try { res = await fetch('api/recaptcha-site-key.php', { credentials: 'same-origin' }).then(r => r.json()); }
  catch (e) { res = null; }
  if (!res || !res.ok || !res.siteKey) {
    showAlert('danger', 'Password reset is not available right now. Please try again later.');
    submitBtn.disabled = true;
    return;
  }
  window.onRecaptchaLoaded = () => {
    const dark = (document.documentElement.getAttribute('data-bs-theme') || document.documentElement.getAttribute('data-theme')) === 'dark';
    captchaWidget = grecaptcha.render('captchaBox', { sitekey: res.siteKey, theme: dark ? 'dark' : 'light', callback: () => captchaError.classList.add('d-none') });
    captchaReady = true;
  };
  const s = document.createElement('script');
  s.src = 'https://www.google.com/recaptcha/api.js?onload=onRecaptchaLoaded&render=explicit';
  s.async = true; s.defer = true;
  s.onerror = () => { showAlert('danger', "We couldn't load the reCAPTCHA. Check your connection and reload the page."); submitBtn.disabled = true; };
  document.head.appendChild(s);
}

function resetCaptcha() { if (captchaReady && captchaWidget !== null) grecaptcha.reset(captchaWidget); }

forgotForm.addEventListener('submit', async e => {
  e.preventDefault();
  hideAlert();
  const form = e.target;
  form.classList.add('was-validated');
  if (!form.checkValidity()) return;

  const token = captchaReady && captchaWidget !== null ? grecaptcha.getResponse(captchaWidget) : '';
  if (!token) { captchaError.classList.remove('d-none'); return; }
  captchaError.classList.add('d-none');

  const email = document.getElementById('forgotEmail').value.trim();
  const submitBtn = form.querySelector('button[type=submit]');
  setLoading(submitBtn, true, 'Sending…');
  const res = await api('forgot-password.php', { email, captcha: token });
  setLoading(submitBtn, false);
  if (res.ok) { showSent(email); return; }
  resetCaptcha();   // a reCAPTCHA answer works once
  showAlert('danger', res.message || 'Something went wrong. Try again.');
});

function showSent(email) {
  document.getElementById('sentToEmail').textContent = email;
  requestStep.classList.add('d-none');
  sentStep.classList.remove('d-none');
}

/* "Send it again" needs a fresh reCAPTCHA (each answer works once), so it goes back to the form with the email kept. */
document.getElementById('resendBtn').addEventListener('click', () => {
  sentStep.classList.add('d-none');
  requestStep.classList.remove('d-none');
  forgotForm.classList.remove('was-validated');
  resetCaptcha();
  showAlert('info', 'Tick "I\'m not a robot" again to send the link once more.');
});

loadCaptcha();
