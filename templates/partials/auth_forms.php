<?php
declare(strict_types=1);
$authFormUid = $authFormUid ?? 'page';
$radioName = 'auth_section_' . $authFormUid;
$idLogin = $authFormUid . '-auth-login';
$idRegister = $authFormUid . '-auth-register';
?>
<div class="auth-tabs">
  <div class="segmented" role="tablist" aria-label="Auth sections">
    <input type="radio" name="<?= htmlspecialchars($radioName, ENT_QUOTES, 'UTF-8') ?>" id="<?= htmlspecialchars($idLogin, ENT_QUOTES, 'UTF-8') ?>" value="login" checked>
    <label for="<?= htmlspecialchars($idLogin, ENT_QUOTES, 'UTF-8') ?>"><?= __h('Вход') ?></label>
    <input type="radio" name="<?= htmlspecialchars($radioName, ENT_QUOTES, 'UTF-8') ?>" id="<?= htmlspecialchars($idRegister, ENT_QUOTES, 'UTF-8') ?>" value="register">
    <label for="<?= htmlspecialchars($idRegister, ENT_QUOTES, 'UTF-8') ?>"><?= __h('Регистрация') ?></label>
  </div>
</div>

<?php $oauthErr = (string) ($_GET['error'] ?? ''); $oauthErr = in_array($oauthErr, \Stain\Services\OAuthService::ERRORS, true) ? __($oauthErr) : ''; $oauthList = \Stain\Services\OAuthService::enabled(); $authBack = (string) ($authBack ?? ($_GET['back'] ?? '')); ?>
<?php if ($oauthErr !== '' && ($authFormUid ?? '') === 'page'): ?>
  <p class="form-error" role="alert"><?= htmlspecialchars($oauthErr, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if ($oauthList !== []): ?>
<div class="auth-social" aria-label="<?= __h('Быстрый вход') ?>">
  <?php foreach ($oauthList as $op): ?>
    <a class="btn btn-outline auth-social__btn auth-social__btn--<?= $op['code'] ?>" href="/auth/oauth/<?= $op['code'] ?>?back=<?= rawurlencode($authBack !== '' ? $authBack : '/game/new') ?>"><?= __h('Войти через {name}', ['name' => $op['title']]) ?></a>
  <?php endforeach; ?>
  <p class="form-hint"><?= __h('или по почте и паролю') ?></p>
</div>
<?php endif; ?>
<div class="auth-panels">
  <form method="post" action="/auth/login" class="quick-form auth-panel" data-panel="login">
    <?php if ($authBack !== ''): ?><input type="hidden" name="back" value="<?= htmlspecialchars($authBack, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
    <h2><?= __h('Вход') ?></h2>
    <input type="email" name="email" placeholder="Email" required autocomplete="email">
    <input type="password" name="password" placeholder="<?= __h('Пароль') ?>" required autocomplete="current-password">
    <button type="submit" class="btn btn-outline"><?= __h('Войти') ?></button>
  </form>

  <form method="post" action="/auth/register" class="quick-form auth-panel js-auth-register" data-panel="register" hidden autocomplete="off">
    <?php if ($authBack !== ''): ?><input type="hidden" name="back" value="<?= htmlspecialchars($authBack, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
    <h2><?= __h('Регистрация') ?></h2>
    <label class="sr-only" for="<?= htmlspecialchars($idRegister, ENT_QUOTES, 'UTF-8') ?>-nick"><?= __h('Никнейм') ?></label>
    <input id="<?= htmlspecialchars($idRegister, ENT_QUOTES, 'UTF-8') ?>-nick" type="text" name="nickname" placeholder="<?= __h('Никнейм') ?>" required maxlength="32" autocomplete="username" data-availability="nickname">
    <p class="form-hint form-error js-reg-nick-msg" hidden></p>
    <label class="sr-only" for="<?= htmlspecialchars($idRegister, ENT_QUOTES, 'UTF-8') ?>-email">Email</label>
    <input id="<?= htmlspecialchars($idRegister, ENT_QUOTES, 'UTF-8') ?>-email" type="email" name="email" placeholder="Email" required autocomplete="email" data-availability="email">
    <p class="form-hint form-error js-reg-email-msg" hidden></p>
    <input type="password" name="password" placeholder="<?= __h('Пароль') ?>" required minlength="8" autocomplete="new-password">
    <button type="submit" class="btn btn-outline"><?= __h('Зарегистрироваться') ?></button>
  </form>
</div>
