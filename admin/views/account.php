<?php
$s=$abhPdo->prepare('SELECT email FROM admins WHERE id=?'); $s->execute([$_SESSION['admin']]); $email=(string)$s->fetchColumn();
$pending=$_SESSION['account_email_otp'] ?? null;
?>
<style>
.abmAcct91-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:20px;max-width:1100px}.abmAcct91-card{border:1px solid #64748b55;border-radius:14px;padding:20px;min-width:0}.abmAcct91-card h2{font-size:18px;margin:0 0 18px}.abmAcct91-card .abm-form{max-width:none}.abmAcct91-card input{width:100%;box-sizing:border-box}.abmAcct91-summary{max-width:1100px;overflow-wrap:anywhere}
</style>
<div class="abm-info abmAcct91-summary"><span><small>Current username</small><br><strong><?= abh_e($uname) ?></strong></span><span><small>Registered email</small><br><strong><?= abh_e($email) ?></strong></span><small>Passwords are securely hashed and cannot be displayed.</small></div>
<div class="abmAcct91-grid">
<?php foreach (['username'=>'Change username','email'=>'Change email','password'=>'Change password'] as $mode=>$title): ?>
<section class="abmAcct91-card"><h2><?= $title ?></h2>
<form class="abm-form" method="post"><input type="hidden" name="csrf" value="<?= $tok ?>">
<?php if ($mode==='username'): ?><label>Username<input name="username" value="<?= abh_e($uname) ?>" required maxlength="100"></label>
<?php elseif ($mode==='email'): ?><label>New email<input type="email" name="email" value="<?= abh_e($pending['email'] ?? $email) ?>" required maxlength="254"></label>
<?php if ($pending && $pending['expires']>=time()): ?><label>Verification OTP<input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"></label><?php endif; ?>
<?php endif; ?>
<label>Current password<span class="abm-pw"><input type="password" name="current" required autocomplete="current-password"><button type="button" class="abm-eye" data-eye>Show</button></span></label>
<?php if ($mode==='password'): foreach (['new'=>'New password (12+ characters)','confirm'=>'Confirm new password'] as $field=>$label): ?><label><?= $label ?><span class="abm-pw"><input type="password" name="<?= $field ?>" required minlength="12" autocomplete="new-password"><button type="button" class="abm-eye" data-eye>Show</button></span></label><?php endforeach; endif; ?>
<button class="abm-btn abm-btn-acc" name="account_mode" value="<?= $mode==='email'?'email_send':$mode ?>"><?= $mode==='email'?'Send OTP':'Save changes' ?></button>
<?php if ($mode==='email' && $pending && $pending['expires']>=time()): ?><button class="abm-btn abm-btn-acc" name="account_mode" value="email_verify">Verify OTP &amp; update email</button><?php endif; ?>
</form></section><?php endforeach; ?>
</div>
