<?php
function admin_account_update(PDO $pdo, int $adminId, array $post): array {
    $reply = function($ok, $msg, $event, $detail) use ($pdo, $adminId) {
        try {
            admin_logs_ensure($pdo);
            $ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
            $pdo->prepare('INSERT INTO terminal_log (event, admin_id, detail, ip_hash, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?)')->execute([$event,$adminId,$detail,hash('sha256',($ip ?: '0').'|abh-term'),$ip,substr($_SERVER['HTTP_USER_AGENT'] ?? '',0,255)]);
        } catch (Throwable $e) { error_log('Account audit failed'); }
        return ['ok'=>$ok,'msg'=>$msg];
    };
    $fail = fn($msg) => $reply(false,$msg,'account_failed',$msg);
    $s=$pdo->prepare('SELECT username,email,password_hash FROM admins WHERE id=?');
    $s->execute([$adminId]); $a=$s->fetch(PDO::FETCH_ASSOC);
    $cur=(string)($post['current'] ?? '');
    if (!$a || !password_verify($cur,$a['password_hash'])) return $fail('Current password is incorrect.');
    $mode=$post['account_mode'] ?? '';
    try {
        if ($mode==='username') {
            $u=trim((string)($post['username'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_.@+-]{3,100}$/D',$u)) return $fail('Invalid username.');
            $s=$pdo->prepare('SELECT id FROM admins WHERE username=? AND id<>?'); $s->execute([$u,$adminId]);
            if ($s->fetchColumn()) return $fail('Username already in use.');
            $pdo->prepare('UPDATE admins SET username=? WHERE id=?')->execute([$u,$adminId]);
            session_regenerate_id(true); return $reply(true,'Username updated.','usermod','Username updated');
        }
        if ($mode==='email_send' || $mode==='email_verify') {
            $email=trim((string)($post['email'] ?? ''));
            if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254) return $fail('Invalid email address.');
            $s=$pdo->prepare('SELECT id FROM admins WHERE email=? AND id<>?'); $s->execute([$email,$adminId]);
            if ($s->fetchColumn()) return $fail('Email already in use.');
            if ($email===$a['email']) return $fail('Email is unchanged.');
            if ($mode==='email_send') {
                $key=hash('sha256','account-email:'.$adminId);
                $pdo->prepare('INSERT IGNORE INTO recovery_limits (rate_key,last_at) VALUES (?,0)')->execute([$key]);
                $s=$pdo->prepare('UPDATE recovery_limits SET last_at=UNIX_TIMESTAMP() WHERE rate_key=? AND last_at<=UNIX_TIMESTAMP()-60'); $s->execute([$key]);
                if (!$s->rowCount()) return $fail('Please wait 60 seconds.');
                unset($_SESSION['account_email_otp']);
                $otp=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
                $config=require __DIR__.'/recovery_mail_config.php';
                if (!empty($config['testing_mode'])) return $fail('Real SMTP must be enabled for email verification.');
                require_once __DIR__.'/../../vendor/autoload.php';
                $mail=new \PHPMailer\PHPMailer\PHPMailer(true);
                $mail->isSMTP(); $mail->Host=$config['host']; $mail->SMTPAuth=true; $mail->Username=$config['username']; $mail->Password=$config['password']; $mail->SMTPSecure=$config['encryption']; $mail->Port=$config['port']; $mail->Timeout=30;
                $mail->setFrom($config['username'],'Portfolio Admin'); $mail->addAddress($email); $mail->Subject='Verify your new email'; $mail->Body="Your verification code is: $otp. Valid for 5 minutes."; $mail->send();
                $_SESSION['account_email_otp']=['id'=>$adminId,'email'=>$email,'old'=>$a['email'],'password'=>$a['password_hash'],'hash'=>password_hash($otp,PASSWORD_DEFAULT),'expires'=>time()+300,'attempts'=>0];
                return $reply(true,'OTP sent to your new email.','email_otp_sent','New email verification requested');
            }
            $v=$_SESSION['account_email_otp'] ?? null;
            if (!$v || $v['id']!==$adminId || $v['email']!==$email || $v['old']!==$a['email'] || $v['password']!==$a['password_hash'] || $v['expires']<time() || $v['attempts']>=3) { unset($_SESSION['account_email_otp']); return $fail('OTP expired or unavailable.'); }
            $_SESSION['account_email_otp']['attempts']++;
            if (!password_verify((string)($post['otp'] ?? ''),$v['hash'])) return $fail('Incorrect OTP.');
            unset($_SESSION['account_email_otp'],$_SESSION['fp']);
            $pdo->prepare('UPDATE admins SET email=? WHERE id=?')->execute([$email,$adminId]);
            session_regenerate_id(true); return $reply(true,'Email updated.','email_changed','Verified email updated');
        }
        if ($mode==='password') {
            $new=(string)($post['new'] ?? '');
            if (strlen($new)<12 || strlen($new)>72 || $new!==($post['confirm'] ?? '') || $new===$cur) return $fail('Use a different password of 12–72 bytes and confirm it correctly.');
            $pdo->prepare('UPDATE admins SET password_hash=? WHERE id=?')->execute([password_hash($new,PASSWORD_DEFAULT),$adminId]);
            unset($_SESSION['account_email_otp'],$_SESSION['fp']); session_regenerate_id(true);
            return $reply(true,'Password updated.','passwd','Password updated');
        }
        return $fail('Invalid account action.');
    } catch (Throwable $e) { error_log('Account update failed: '.$e->getMessage()); return $fail('Unable to complete account update. Check server logs.'); }
}
