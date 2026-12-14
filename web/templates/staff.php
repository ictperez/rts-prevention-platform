<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Staff\StaffRole; ?>
<div class="page-head">
  <h1>Staff accounts</h1>
  <p class="sub">Everyone who operates the platform has their own sign-in, so every action is recorded under their name.</p>
</div>

<form class="card" method="post" action="/staff">
  <?= T::csrf() ?>
  <h2>Add a person</h2>
  <div class="form-row cols">
    <div><label class="field" for="email">Email</label><input id="email" type="email" name="email" required autocomplete="off"></div>
    <div><label class="field" for="role">Role</label>
      <select id="role" name="role"><?php foreach (StaffRole::cases() as $r): ?><option value="<?= T::e($r->value) ?>" <?= $r === StaffRole::AGENT ? 'selected' : '' ?>><?= T::e($r->label()) ?></option><?php endforeach; ?></select></div>
    <div><label class="field" for="pw">Starting password</label><input id="pw" type="password" name="password" minlength="<?= (int) $minLength ?>" required autocomplete="new-password"></div>
  </div>
  <div class="row-gap"><span class="muted tiny">At least <?= (int) $minLength ?> characters. Tell them privately, not in a group chat; they can change it under "My account".</span>
    <button class="btn primary" type="submit" style="margin-left:auto">Add account</button></div>
</form>

<div class="card flush">
  <table class="rtable">
    <tr class="head"><th>Person</th><th>Role and access</th><th>Reset password</th></tr>
    <?php foreach ($staff as $u): ?>
      <tr>
        <td class="lead"><strong><?= T::e($u->email) ?></strong><?= $u->staffId === $me->staffId ? ' <span class="chip info">you</span>' : '' ?>
          <div class="muted tiny">last sign-in <?= T::e($u->lastLoginAtMillis === null ? 'never' : T::time($u->lastLoginAtMillis)) ?></div>
          <?php if (!$u->active): ?><span class="chip bad">disabled</span><?php endif; ?></td>
        <td data-label="Role">
          <form class="row-gap" method="post" action="/staff/<?= T::e($u->staffId) ?>"><?= T::csrf() ?>
            <select name="role" style="max-width:240px;min-height:34px;padding:4px 8px"><?php foreach (StaffRole::cases() as $r): ?><option value="<?= T::e($r->value) ?>" <?= $r === $u->role ? 'selected' : '' ?>><?= T::e($r->label()) ?></option><?php endforeach; ?></select>
            <label class="check small"><input type="checkbox" name="active" value="1" <?= $u->active ? 'checked' : '' ?>> active</label>
            <button class="btn small" type="submit">Save</button>
          </form>
        </td>
        <td data-label="Password">
          <form class="row-gap" method="post" action="/staff/<?= T::e($u->staffId) ?>/password"><?= T::csrf() ?>
            <input type="password" name="password" minlength="<?= (int) $minLength ?>" placeholder="New password" autocomplete="new-password" style="max-width:180px;min-height:34px;padding:4px 8px">
            <button class="btn small" type="submit">Reset</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
