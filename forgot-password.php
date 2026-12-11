<?php
// Forgot password, step 1: the visitor enters an email and ticks reCAPTCHA. The answer is the SAME whether or not the email has an account.
// The e-mail itself is sent after the answer has gone to the browser (includes/passwordreset.php).
require __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/passwordreset.php';
api_handle(function (array $in) {
    if (!pwr_ready()) {
        error_log('[pwreset] forgot-password called but the feature is not configured (see FORGOT-PASSWORD-SETUP.md)');
        throw new ApiError('Password reset is not available right now. Please try again later.', 503);
    }
    $email = clean_email(str_in($in, 'email'));                                   // 422 for something that is not an email address
    $ip = pwr_client_ip();
    if (!pwr_verify_captcha(str_in($in, 'captcha'), $ip)) throw new ApiError('Please tick "I\'m not a robot" and try again.', 422);
    try { $job = pwr_request($email, $ip); }
    catch (ApiError $e) { throw $e; }
    catch (Throwable $e) {   // for example the password_resets table does not exist yet (migration 007 not applied)
        error_log('[pwreset] could not record the request: ' . $e->getMessage());
        throw new ApiError('Password reset is not available right now. Please try again later.', 503);
    }
    $result = ['message' => PWR_GENERIC];
    pwr_after_response($result, function () use ($job) { if ($job) pwr_send_reset_mail($job); });
    return $result;
});
