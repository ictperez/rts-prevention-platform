<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head"><div><span class="eyebrow">Signed in</span><h1>My account</h1></div>
  <p class="sub"><?= T::e($me->email) ?> · <?= T::e($me->role->label()) ?></p></div>
<form class="card" method="post" action="/account/password" style="max-width:460px">
  <?= T::csrf() ?>
  <h2>Change my password</h2>
  <div class="form-row">
    <div><label class="field" for="cur">Current password</label><input id="cur" type="password" name="current" required autocomplete="current-password"></div>
    <div><label class="field" for="new">New password</label><input id="new" type="password" name="new" minlength="<?= (int) $minLength ?>" required autocomplete="new-password"></div>
    <div><label class="field" for="rep">New password again</label><input id="rep" type="password" name="repeat" minlength="<?= (int) $minLength ?>" required autocomplete="new-password"></div>
  </div>
  <p class="muted tiny">At least <?= (int) $minLength ?> characters. You will be signed out everywhere and sign in again.</p>
  <button class="btn primary" type="submit">Change password</button>
</form>
