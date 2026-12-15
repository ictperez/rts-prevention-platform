<?php use Rts\Infrastructure\Http\Template as T;
// Who last changed a setting, from the newest of the rows behind it.
$changedBy = static function (string ...$names) use ($stored): string {
    $row = null;
    foreach ($names as $name) {
        if (isset($stored[$name]) && ($row === null || $stored[$name]['updated_at'] > $row['updated_at'])) {
            $row = $stored[$name];
        }
    }
    if ($row === null) {
        return 'From the setup file';
    }
    return 'Changed by ' . preg_replace('/^staff:/', '', $row['updated_by']) . ' · ' . T::time($row['updated_at']);
};
$deviceStatus = ['ACTIVE' => ['Active', 'ok'], 'REGISTERED' => ['Waiting to be activated', 'warm'], 'SUSPENDED' => ['Paused', 'bad'], 'REVOKED' => ['Removed', 'mute']];
$live = $sendingOn && $allCustomers;
$paused = !$sendingOn;
$connected = $transport === 'GATEWAY';
?>
<div class="page-head">
  <div>
    <h1>Safety switches</h1>
  </div>
  <span class="live-pill <?= !$connected ? 'off' : ($live ? 'on' : 'test') ?>"><span class="dot"></span><?=
    !$connected ? 'No SIM connected: no text leaves' : ($live ? 'Live: texting customers' : ($paused ? 'Test mode, not started' : 'Test mode: test phones only')) ?></span>
</div>

<section class="card mode-card">
  <div class="mode-grid">
    <div class="mode-option live <?= $live ? 'chosen' : '' ?>">
      <div class="mode-top">
        <span class="radio"></span>
        <h2>Live</h2>
        <?php if ($live): ?><span class="state-pill on">On now</span><?php endif; ?>
      </div>
      <p>Every customer gets the texts for their own orders.</p>
      <?php if (!$live && $canOpen): ?>
        <details class="go-live">
          <summary class="btn">Go live</summary>
          <div class="warn-box">
            <p><strong>Before you go live</strong></p>
            <ul>
              <li>SMART has not yet answered in writing how many texts a prepaid SIM may send.</li>
              <li>The legal review of customer texts is not done yet.</li>
              <li>Texts held back earlier are not sent. Only new texts go to customers.</li>
            </ul>
            <form method="post" action="/safety/mode"><?= T::csrf() ?>
              <input type="hidden" name="mode" value="LIVE">
              <label for="live-confirm" class="small">Type <strong>LIVE</strong> to confirm</label>
              <div class="row-gap">
                <input id="live-confirm" type="text" name="confirm_text" autocomplete="off" required>
                <button class="btn danger" type="submit">Go live</button>
              </div>
            </form>
          </div>
        </details>
      <?php elseif (!$live): ?>
        <p class="muted tiny"><?= T::icon('lock') ?> Only an admin can go live.</p>
      <?php endif; ?>
    </div>

    <div class="mode-option test <?= $live ? '' : 'chosen' ?>">
      <div class="mode-top">
        <span class="radio"></span>
        <h2>Test mode</h2>
        <?php if (!$live): ?><span class="state-pill on">On now</span><?php endif; ?>
      </div>
      <p>Texts go only to the staff test phones. Customers get nothing.</p>
      <?php if ($live && $canClose): ?>
        <form method="post" action="/safety/mode"><?= T::csrf() ?>
          <input type="hidden" name="mode" value="TEST">
          <button class="btn" type="submit">Switch to test mode</button>
        </form>
      <?php elseif ($paused): ?>
        <p class="note-warn small"><?= T::icon('clock') ?> Not started: no text is sent yet, not even to the test phones.</p>
        <?php if ($canOpen): ?>
          <form method="post" action="/safety/mode"><?= T::csrf() ?>
            <input type="hidden" name="mode" value="TEST">
            <button class="btn good" type="submit">Start test mode</button>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
  <?php if (!$connected): ?>
    <p class="note-bad"><?= T::icon('alert') ?> This installation is not connected to a phone, so no text can leave it.</p>
  <?php endif; ?>
  <div class="switch-foot"><?= T::e($changedBy('SMS_ALLOW_SEND', 'SMS_RECIPIENT_SCOPE')) ?></div>
</section>

<div class="grid-even">
  <section class="card">
    <div class="card-top"><h2>Test phones <span class="count-pill"><?= count($numbers) ?></span></h2></div>
    <p class="muted small">In test mode, texts go only to these phones.</p>
    <?php if ($numbers === []): ?>
      <p class="muted small">No test phone yet, so in test mode no text goes anywhere.</p>
    <?php else: ?>
      <ul class="number-list">
        <?php foreach ($numbers as $n): ?>
          <li>
            <span class="num"><?= T::icon('phone') ?><?= T::e($n['masked']) ?></span>
            <?php if ($canClose): ?>
              <form method="post" action="/safety/numbers"><?= T::csrf() ?>
                <input type="hidden" name="remove" value="<?= T::e($n['id']) ?>">
                <button class="btn small" type="submit">Remove</button>
              </form>
            <?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($canOpen): ?>
      <form method="post" action="/safety/numbers" class="add-number"><?= T::csrf() ?>
        <label class="sr-only" for="staff-number">Test phone number</label>
        <input id="staff-number" type="tel" name="number" inputmode="tel" autocomplete="off" placeholder="0917 123 4567" required>
        <button class="btn" type="submit">Add test phone</button>
      </form>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="card-top"><h2>SIMs <span class="count-pill"><?= count($devices) ?></span></h2></div>
    <p class="muted small">The phones that send the texts.</p>
    <?php if ($devices === []): ?>
      <p class="muted small">No SIM connected yet.</p>
    <?php else: ?>
      <ul class="device-list">
        <?php foreach ($devices as $d): [$statusWord, $tone] = $deviceStatus[$d['status']] ?? [T::words($d['status']), 'mute']; ?>
          <li>
            <span class="device-icon <?= $d['online'] ? 'online' : '' ?>"><?= T::icon('phone') ?></span>
            <div class="device-main">
              <div class="row-gap">
                <strong><?= T::e($d['number']) ?></strong>
                <span class="chip <?= $tone ?>"><?= T::e($statusWord) ?></span>
              </div>
              <div class="muted tiny">
                <?= T::e($d['label'] !== '' ? $d['label'] : 'Gateway phone') ?><?= $d['carrier'] !== '' ? ' · ' . T::e($d['carrier']) : '' ?><?= $d['app'] !== '' ? ' · app ' . T::e($d['app']) : '' ?>
              </div>
            </div>
            <div class="device-side">
              <span class="seen <?= $d['online'] ? 'online' : '' ?>"><span class="dot"></span><?= $d['lastSeen'] === null ? 'Never checked in' : ($d['online'] ? 'Online' : 'Last seen ' . T::e(T::ago($d['lastSeen'], $now))) ?></span>
              <span class="muted tiny"><?= (int) $d['waiting'] ?> waiting to send</span>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>

<div class="grid-even">
  <section class="card">
    <div class="pancake-row">
      <span class="switch-icon"><?= T::icon('download') ?></span>
      <div>
        <h2>Orders from Pancake</h2>
        <p class="muted small"><?= $readsOn ? 'New orders and status changes come in every few minutes. Nothing in Pancake is changed.' : 'No orders come in from Pancake.' ?></p>
        <div class="muted tiny"><?= T::e($changedBy('PANCAKE_ALLOW_READS')) ?></div>
      </div>
      <?= T::toggle($readsOn, '/safety', ['switch' => 'PANCAKE_ALLOW_READS', 'value' => $readsOn ? 'false' : 'true', 'confirm' => 'yes'], 'Orders from Pancake', $readsOn ? $canClose : $canOpen) ?>
    </div>
  </section>
  <section class="card">
    <div class="card-top"><h2>Recent changes</h2></div>
    <?php if ($history === []): ?>
      <p class="muted small">Nothing has been changed here yet.</p>
    <?php else: ?>
      <ul class="history-list">
        <?php foreach ($history as $h): ?>
          <li><span><?= T::e($h['detail']) ?></span><span class="muted tiny"><?= T::e($h['email']) ?> · <?= T::e(T::time($h['at'])) ?></span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>
