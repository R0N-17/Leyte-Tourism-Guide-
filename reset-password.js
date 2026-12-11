/* reset-password.html only. Step 2 of the reset: the link in the email is  reset-password.html#t=<token>.
   The token is in the part after # on purpose: the browser never sends that part to any server, and it is removed from the address bar below. */

const steps = ['checkingStep', 'invalidStep', 'resetStep', 'doneStep'];
function showStep(id) { steps.forEach(s => document.getElementById(s).classList.toggle('d-none', s !== id)); }

const resetForm = document.getElementById('resetForm');
const newPassword = document.getElementById('newPassword');
const newConfirm = document.getElementById('newConfirm');
let resetToken = '';

function rulesOk(pw) { return pw.length >= 8 && /[a-z]/i.test(pw) && /\d/.test(pw); }
function checkFields() {
  newPassword.setCustomValidity(rulesOk(newPassword.value) ? '' : 'invalid');
  const mismatch = newConfirm.value !== '' && newConfirm.value !== newPassword.value;
  newConfirm.setCustomValidity(mismatch ? 'mismatch' : '');
  document.getElementById('confirmFeedback').textContent = mismatch ? "The passwords don't match." : 'Confirm your new password.';
}
newPassword.addEventListener('input', checkFields);
newConfirm.addEventListener('input', checkFields);

resetForm.addEventListener('submit', async e => {
  e.preventDefault();
  hideAlert();
  checkFields();
  resetForm.classList.add('was-validated');
  if (!resetForm.checkValidity()) return;
  const btn = resetForm.querySelector('button[type=submit]');
  setLoading(btn, true, 'Saving…');
  const res = await api('reset-password.php', { token: resetToken, password: newPassword.value });
  setLoading(btn, false);
  if (res.ok) { resetToken = ''; newPassword.value = newConfirm.value = ''; showStep('doneStep'); return; }
  if (res.status === 400 || /invalid or has expired/i.test(res.message || '')) { showStep('invalidStep'); return; }
  showAlert('danger', res.message || 'Something went wrong. Try again.');
});

(async function start() {
  const m = /^#t=([0-9a-f]{64})$/.exec(window.location.hash);
  history.replaceState(null, '', window.location.pathname);   // the token no longer sits in the address bar or the history entry
  if (!m) { showStep('invalidStep'); return; }
  resetToken = m[1];
  const res = await api('reset-password.php', { token: resetToken, check: true });
  if (res.ok && res.valid) showStep('resetStep');
  else if (res.ok) showStep('invalidStep');
  else { showStep('resetStep'); showAlert('danger', res.message || 'Could not check the link. Reload the page.'); }
})();
