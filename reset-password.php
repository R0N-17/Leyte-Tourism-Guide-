<?php
// Forgot password, step 2: the page opened from the e-mail link sends the token and the new password.
//   {token, check:true}      -> {valid: bool}  (the page asks first, so an old link is explained before anyone types a password)
//   {token, password}        -> sets the password, spends the token, signs the account out everywhere
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/passwordreset.php';
api_handle(function (array $in) {
    $token = str_in($in, 'token');
    try {
        if (!empty($in['check'])) return ['valid' => pwr_token_valid($token)];
        $job = pwr_reset($token, str_in($in, 'password'));
    } catch (ApiError $e) { throw $e; }
    catch (Throwable $e) {
        error_log('[pwreset] reset failed: ' . $e->getMessage());
        throw new ApiError('Password reset is not available right now. Please try again later.', 503);
    }
    $result = ['message' => 'Your password has been changed. You can log in now.'];
    if (pwr_ready()) pwr_after_response($result, function () use ($job) { pwr_send_changed_mail($job); });
    return $result;
});
