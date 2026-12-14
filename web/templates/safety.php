<?php use Rts\Infrastructure\Http\Template as T;
$storedBy = static function (string $name) use ($stored): string {
    $row = $stored[$name] ?? null;
    if ($row === null) {
        return 'From the setup file';
    }
    return 'Changed by ' . preg_replace('/^staff:/', '', $row['updated_by']) . ' · ' . T::time($row['updated_at']);
};
$deviceStatus = ['ACTIVE' => ['Active', 'ok'], 'REGISTERED' => ['Waiting to be activated', 'warm'], 'SUSPENDED' => ['Paused', 'bad'], 'REVOKED' => ['Removed', 'mute']];
// [switch, title, icon, what "on" means, what "off" means, confirm sentence, is on]
$mains = [
    ['SMS_ALLOW_SEND', 'Sending texts', 'send', $allCustomers ? 'Texts leave the SIM and reach customers.' : 'Texts leave the SIM, to the test phones only (test mode).', 'Texts are written and kept here. None leave the phone.', $allCustomers ? 'I understand texts will reach customers.' : 'I understand texts will go to the test phones.', $sendingOn],
    ['PANCAKE_ALLOW_READS', 'Reading orders from Pancake', 'download', 'New orders and status changes come in from Pancake every few minutes.', 'No orders come in from Pancake. Nothing in Pancake is changed either way.', 'I understand the platform will read the shop\'s orders.', $readsOn],
];
?>
<div class="page-head">
  <div>
    <h1>Safety switches</h1>
  </div>
  <?php $live = $sendingOn && $transport === 'GATEWAY'; ?>
  <span class="live-pill <?= $live ? 'on' : 'off' ?>"><span class="dot"></span><?= $live ? ($allCustomers ? 'Texting customers' : 'Test mode: texts go to test phones') : ($sendingOn ? 'No SIM connected: no text leaves' : 'No texts are going out') ?></span>
</div>

<div class="switch-grid">
  <?php foreach ($mains as [$name, $title, $icon, $onText, $offText, $confirmText, $isOn]): ?>
    <section class="card switch-card <?= $isOn ? 'is-on' : 'is-off' ?>">
      <div class="switch-top">
        <span class="switch-icon"><?= T::icon($icon) ?></span>
        <h2><?= T::e($title) ?></h2>
        <span class="state-pill <?= $isOn ? 'on' : 'off' ?>"><?= $isOn ? 'On' : 'Off' ?></span>
      </div>
      <p class="switch-text"><?= T::e($isOn ? $onText : $offText) ?></p>
      <form method="post" action="/safety" class="switch-form">
        <?= T::csrf() ?>
        <input type="hidden" name="switch" value="<?= T::e($name) ?>">
        <?php if ($isOn): ?>
          <input type="hidden" name="value" value="false">
          <?php if ($canClose): ?>
            <button class="btn danger" type="submit"><?= T::icon('power') ?> Switch off</button>
          <?php else: ?>
            <span class="muted tiny">A supervisor or admin can switch this off.</span>
          <?php endif; ?>
        <?php else: ?>
          <input type="hidden" name="value" value="true">
          <?php if ($canOpen): ?>
            <label class="confirm"><input type="checkbox" name="confirm" value="yes" required> <?= T::e($confirmText) ?></label>
            <button class="btn good" type="submit"><?= T::icon('power') ?> Switch on</button>
          <?php else: ?>
            <span class="muted tiny"><?= T::icon('lock') ?> Only an admin can switch this on.</span>
          <?php endif; ?>
        <?php endif; ?>
      </form>
      <div class="switch-foot"><?= T::e($storedBy($name)) ?></div>
    </section>
  <?php endforeach; ?>
</div>

<section class="card send-card">
  <div class="card-top"><h2>How texts are sent</h2>
    <span class="switch-foot"><?= T::e($storedBy('SMS_RECIPIENT_SCOPE')) ?></span></div>
  <?php if ($transport !== 'GATEWAY'): ?>
    <p class="note-bad"><?= T::icon('alert') ?> This installation is not connected to a phone, so no text can leave it.</p>
  <?php endif; ?>
  <div class="options">
    <div class="option <?= $allCustomers ? 'chosen' : '' ?>">
      <span class="radio"></span>
      <div><strong>Customers</strong><span>Each customer gets the texts for their own orders.</span></div>
    </div>
    <div class="option <?= $allCustomers ? '' : 'chosen' ?>">
      <span class="radio"></span>
      <div><strong>Test mode</strong><span>Texts go only to the test phones. Customers get nothing.</span></div>
    </div>
  </div>

  <?php if ($allCustomers): ?>
    <?php if ($canClose): ?>
      <form method="post" action="/safety" class="mode-switch"><?= T::csrf() ?>
        <input type="hidden" name="switch" value="SMS_RECIPIENT_SCOPE">
        <input type="hidden" name="value" value="ALLOWLIST">
        <button class="btn" type="submit">Back to test mode</button>
      </form>
    <?php endif; ?>
  <?php elseif ($canOpen): ?>
    <details class="wide-open">
      <summary>Start texting customers</summary>
      <div class="warn-box">
        <p><strong>Before you do this</strong></p>
        <ul>
          <li>SMART has not yet answered in writing how many texts a prepaid SIM may send.</li>
          <li>The legal review of customer texts is not done yet.</li>
          <li>Texts held back earlier are not sent. Only new texts go to customers.</li>
        </ul>
        <form method="post" action="/safety"><?= T::csrf() ?>
          <input type="hidden" name="switch" value="SMS_RECIPIENT_SCOPE">
          <input type="hidden" name="value" value="ALL_CUSTOMERS">
          <label for="all-confirm" class="small">Type <strong>CUSTOMERS</strong> to confirm</label>
          <div class="row-gap">
            <input id="all-confirm" type="text" name="confirm_text" autocomplete="off" required>
            <button class="btn danger" type="submit">Start texting customers</button>
          </div>
        </form>
      </div>
    </details>
  <?php endif; ?>

  <div class="send-cols <?= $allCustomers ? 'one' : '' ?>">
    <div>
      <h3 class="sub-title">SIMs <span class="count-pill"><?= count($devices) ?></span></h3>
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
        <?php if (!$sendingOn): ?>
          <p class="muted tiny">Sending is off, so the SIMs are given nothing. Texts already waiting are held and expire.</p>
        <?php endif; ?>
      <?php endif; ?>
    </div>

    <?php if (!$allCustomers): ?>
      <div>
        <h3 class="sub-title">Test phones <span class="count-pill"><?= count($numbers) ?></span></h3>
        <?php if ($numbers === []): ?>
          <p class="muted small">No test phone yet. In test mode, texts go nowhere until one is added.</p>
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
      </div>
    <?php endif; ?>
  </div>
</section>

<div class="grid-even">
  <section class="card">
    <div class="card-top"><h2>Not built yet</h2></div>
    <ul class="locked-list">
      <li><?= T::icon('lock') ?><span>Changing orders in Pancake</span><span class="chip mute">Locked off</span></li>
      <li><?= T::icon('lock') ?><span>Booking J&amp;T pickups</span><span class="chip mute">Locked off</span></li>
      <li><?= T::icon('lock') ?><span>Actions by an AI assistant</span><span class="chip mute">Locked off</span></li>
    </ul>
  </section>
  <section class="card">
    <div class="card-top"><h2>Recent changes</h2></div>
    <?php if ($history === []): ?>
      <p class="muted small">No switch has been changed here yet.</p>
    <?php else: ?>
      <ul class="history-list">
        <?php foreach ($history as $h): ?>
          <li><span><?= T::e($h['detail']) ?></span><span class="muted tiny"><?= T::e($h['email']) ?> · <?= T::e(T::time($h['at'])) ?></span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>
