<?php

function opt_genrater(): string
{
    return str_pad(
        (string) random_int(0, 999999),
        6,
        '0',
        STR_PAD_LEFT
    );
}

function recovery_handle(PDO $pdo, string $ip): void
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');

    $adminId = null;
    $action = (string) ($_POST['recovery'] ?? '');

    $reply = function (
        $event,
        $detail,
        $success,
        $message
    ) use ($pdo, &$adminId) {

        abm_login_audit(
            $pdo,
            $event,
            $adminId,
            $detail
        );

        echo json_encode([
            'ok' => $success,
            'message' => $message
        ]);

        exit;
    };

    try {

        // CSRF protection
        if (!abh_csrf_ok()) {
            $reply(
                'fp_error',
                'Invalid CSRF token',
                false,
                'Session expired. Refresh the page.'
            );
        }

        // Existing IP blocking protection
        if (abm_security_remaining($pdo, $ip) > 0) {
            $reply(
                'fp_blocked',
                'IP blocked',
                false,
                'Too many attempts. Try again later.'
            );
        }

        /* =========================
           SEND OTP
        ========================= */

        if ($action === 'send') {

            $mode = $_POST['mode'] ?? '';
            $identity = trim((string) ($_POST['identity'] ?? ''));

            if (
                !in_array($mode, ['email', 'username'], true)
                || $identity === ''
                || strlen($identity) > 254
                || ($mode === 'email' &&
                    !filter_var($identity, FILTER_VALIDATE_EMAIL))
            ) {
                $reply(
                    'fp_error',
                    'Invalid recovery input',
                    false,
                    'Enter a valid email or username.'
                );
            }

            // Database-based resend limit
            $limit = function ($key) use ($pdo) {

                $stmt = $pdo->prepare(
                    'INSERT IGNORE INTO recovery_limits
                    (rate_key, last_at) VALUES (?, 0)'
                );

                $stmt->execute([$key]);

                $stmt = $pdo->prepare(
                    'UPDATE recovery_limits
                    SET last_at = UNIX_TIMESTAMP()
                    WHERE rate_key = ?
                    AND last_at <= UNIX_TIMESTAMP() - 60'
                );

                $stmt->execute([$key]);

                return $stmt->rowCount() === 1;
            };

            if (!$limit(hash('sha256', 'ip:' . $ip))) {
                $reply(
                    'fp_blocked',
                    'IP resend cooldown',
                    false,
                    'Please wait 60 seconds.'
                );
            }

            $column = $mode === 'email'
                ? 'email'
                : 'username';

            $stmt = $pdo->prepare(
                "SELECT id, email, password_hash
                 FROM admins WHERE $column = ? LIMIT 1"
            );

            $stmt->execute([$identity]);

            $admin = $stmt->fetch(PDO::FETCH_ASSOC);

            unset($_SESSION['fp']);

            $generic = 'If the account is eligible, an OTP will be sent to its registered email.';

            if (
                !$admin ||
                !filter_var($admin['email'], FILTER_VALIDATE_EMAIL)
            ) {
                $reply(
                    'fp_error',
                    'Account unavailable or registered email missing',
                    false,
                    'Unable to start recovery. Check your details and try again.'
                );
            }

            $adminId = (int) $admin['id'];

            if (!$limit(hash('sha256', 'account:' . $adminId))) {
                $reply(
                    'fp_blocked',
                    'Account resend cooldown',
                    true,
                    $generic
                );
            }

            $otp = opt_genrater();

            $config = require __DIR__
                . '/recovery_mail_config.php';

            $testing = !empty($config['testing_mode']);

            /* LOCAL TESTING MODE */

            if ($testing) {

                $local = in_array(
                    $_SERVER['REMOTE_ADDR'] ?? '',
                    ['127.0.0.1', '::1'],
                    true
                );

                if (
                    !$local ||
                    getenv('APP_ENV') !== 'local'
                ) {
                    $reply(
                        'fp_error',
                        'Testing mode rejected',
                        false,
                        'Recovery unavailable.'
                    );
                }

                // Only local PHP error log
                error_log('[LOCAL RECOVERY OTP] ' . $otp);
            } else {

                /* REAL EMAIL MODE */

                require_once __DIR__
                    . '/../../vendor/autoload.php';

                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);

                $mail->isSMTP();
                $mail->Host = $config['host'];
                $mail->SMTPAuth = true;
                $mail->Username = $config['username'];
                $mail->Password = $config['password'];
                $mail->SMTPSecure = $config['encryption'];
                $mail->Port = $config['port'];
                $mail->Timeout = 30;
                $mail->CharSet = 'UTF-8';

                $mail->setFrom(
                    $config['username'],
                    'Portfolio Admin'
                );

                $mail->addAddress($admin['email']);

                $mail->Subject = 'Password Recovery OTP';

                $mail->Body =
                    "Your OTP is: $otp\n\n" .
                    "Valid for 5 minutes.\n" .
                    "Ignore this email if you did not request it.";

                try {

                    $mail->send();
                } catch (\PHPMailer\PHPMailer\Exception $e) {

                    error_log(
                        '[RECOVERY SMTP ERROR] ' . $mail->ErrorInfo
                    );

                    $reply(
                        'fp_error',
                        'SMTP email delivery failed',
                        false,
                        'Unable to send OTP. Please try again later.'
                    );
                }
            }

            $_SESSION['fp'] = [
                'id' => $adminId,
                'hash' => password_hash($otp, PASSWORD_DEFAULT),
                'old' => $admin['password_hash'],
                'email' => $admin['email'],
                'expires' => time() + 300,
                'attempts' => 0,
                'verified' => false
            ];

            $reply(
                $testing ? 'fp_test_generated' : 'fp_sent',
                $testing ? 'Local test OTP generated' : 'OTP sent',
                true,
                $generic
            );
        }

        /* =========================
           CHECK RECOVERY SESSION
        ========================= */

        $recovery = $_SESSION['fp'] ?? null;
        $adminId = $recovery['id'] ?? null;

        if (!$recovery || $recovery['expires'] <= time()) {

            unset($_SESSION['fp']);

            $reply(
                'fp_error',
                'OTP expired or unavailable',
                false,
                'OTP expired or unavailable. Request a new OTP.'
            );
        }

        /* =========================
           VERIFY OTP
        ========================= */

        if ($action === 'verify') {

            if ($recovery['verified']) {
                $reply(
                    'fp_error',
                    'OTP already used',
                    false,
                    'OTP already used.'
                );
            }

            $otp = (string) ($_POST['otp'] ?? '');

            if (
                !preg_match('/^[0-9]{6}$/D', $otp) ||
                !password_verify($otp, $recovery['hash'])
            ) {

                $_SESSION['fp']['attempts']++;

                $left = 3 - $_SESSION['fp']['attempts'];

                if ($left <= 0) {

                    unset($_SESSION['fp']);

                    $reply(
                        'fp_blocked',
                        'OTP attempt limit reached',
                        false,
                        'Maximum attempts reached. Request a new OTP.'
                    );
                }

                $reply(
                    'fp_invalid',
                    'Incorrect OTP',
                    false,
                    "Invalid OTP. $left attempts remaining."
                );
            }

            $_SESSION['fp']['verified'] = true;
            $_SESSION['fp']['expires'] = time() + 300;

            unset($_SESSION['fp']['hash']);

            session_regenerate_id(true);

            $reply(
                'fp_verified',
                'OTP verified successfully',
                true,
                'OTP verified successfully.'
            );
        }

        /* =========================
           RESET PASSWORD
        ========================= */

        if ($action === 'reset') {

            if (!$recovery['verified']) {
                $reply(
                    'fp_error',
                    'Unverified password reset',
                    false,
                    'Verify your OTP first.'
                );
            }

            $password = (string) ($_POST['password'] ?? '');
            $confirm = (string) ($_POST['confirm'] ?? '');

            if (
                strlen($password) < 12 ||
                strlen($password) > 72 ||
                strpos($password, "\0") !== false ||
                $password !== $confirm
            ) {
                $reply(
                    'fp_error',
                    'Password validation failed',
                    false,
                    'Use 12–72 bytes and matching passwords.'
                );
            }

            $hash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            $stmt = $pdo->prepare(
                'UPDATE admins SET password_hash = ?
                 WHERE id = ?
                 AND BINARY password_hash = ?
                 AND email = ?'
            );

            $stmt->execute([
                $hash,
                $adminId,
                $recovery['old'],
                $recovery['email']
            ]);

            unset($_SESSION['fp']);

            if ($stmt->rowCount() !== 1) {
                $reply(
                    'fp_error',
                    'Account changed during recovery',
                    false,
                    'Please request a new OTP.'
                );
            }

            $reply(
                'fp_success',
                'Password reset successfully',
                true,
                'Password changed successfully. You can now log in.'
            );
        }

        $reply(
            'fp_error',
            'Invalid recovery action',
            false,
            'Invalid request.'
        );
    } catch (Throwable $e) {

        unset($_SESSION['fp']);

        error_log('Recovery error: ' . get_class($e));

        $reply(
            'fp_error',
            'Recovery operation failed: ' . $action,
            false,
            'Something went wrong. Please try again.'
        );
    }
}
