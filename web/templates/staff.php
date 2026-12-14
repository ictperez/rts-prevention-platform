<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Staff\StaffRole; ?>
<div class="page-head">
  <div>
    <span class="eyebrow">Setup</span>
    <h1>Staff accounts</h1>
  </div>
  <p class="sub">Everyone who works on the platform has their own sign-in, so every action is recorded under their name.</p>
</div>

<details class="help-box">
  <summary><?= T::icon('key') ?> What each role can do</summary>
  <ul class="small">
    <li><strong>Viewer</strong>: looks at everything, changes nothing.</li>
    <li><strong>Agent</strong>: works orders and conversations: asks customers to confirm, replies, records opt-outs, closes cases.</li>
    <li><strong>Supervisor</strong>: everything an agent does, plus SMS templates, stores and the activity log.</li>
    <li><strong>Admin</strong>: everything, plus staff accounts. Nobody can lower or disable their own account.</li>
  </ul>
</details>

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
  <div class="table-wrap"><table class="rtable">
    <tr class="head"><th>Person</th><th>Role and access</th><th>Reset password</th></tr>
    <?php foreach ($staff as $u): ?>
      <tr>
        <td class="lead"><strong><?= T::e($u->email) ?></strong><?= $u->staffId === $me->staffId ? ' <span class="chip info">you</span>' : '' ?>
          <div class="muted tiny">last sign-in <?= T::e($u->lastLoginAtMillis === null ? 'never' : T::time($u->lastLoginAtMillis)) ?></div>
          <?php if (!$u->active): ?><span class="chip bad">disabled</span><?php endif; ?></td>
        <td data-label="Role">
          <form class="row-gap" method="post" action="/staff/<?= T::e($u->staffId) ?>"><?= T::csrf() ?>
            <select name="role" aria-label="Role for <?= T::e($u->email) ?>" style="max-width:260px;min-height:38px;padding:4px 10px"><?php foreach (StaffRole::cases() as $r): ?><option value="<?= T::e($r->value) ?>" <?= $r === $u->role ? 'selected' : '' ?>><?= T::e($r->label()) ?></option><?php endforeach; ?></select>
            <label class="check small"><input type="checkbox" name="active" value="1" <?= $u->active ? 'checked' : '' ?>> active</label>
            <button class="btn small" type="submit">Save</button>
          </form>
        </td>
        <td data-label="Password">
          <form class="row-gap" method="post" action="/staff/<?= T::e($u->staffId) ?>/password"><?= T::csrf() ?>
            <input type="password" name="password" minlength="<?= (int) $minLength ?>" required placeholder="New password" aria-label="New password for <?= T::e($u->email) ?>" autocomplete="new-password" style="max-width:200px;min-height:38px;padding:4px 10px">
            <button class="btn small" type="submit">Reset</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>
