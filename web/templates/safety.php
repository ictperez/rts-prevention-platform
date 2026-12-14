<?php use Rts\Infrastructure\Http\Template as T;
// [what it controls in plain words, whether "on" is the safe value]
$guards = [
    'DRY_RUN' => ['Practice mode: actions are only simulated and logged', true],
    'SAFE_MODE' => ['Blocks connections to live services that were not approved', true],
    'SMS_ALLOW_SEND' => ['Texts actually leave the phone gateway', false],
    'PANCAKE_ALLOW_READS' => ['The platform reads orders from Pancake', false],
    'PANCAKE_ALLOW_WRITES' => ['The platform changes orders or customers in Pancake', false],
    'JNT_ALLOW_BOOKING' => ['The platform books J&T pickups or changes shipments', false],
    'AI_ALLOW_ACTIONS' => ['An AI assistant may take actions', false],
]; ?>
<div class="page-head">
  <div>
    <span class="eyebrow">Setup</span>
    <h1>Safety switches</h1>
  </div>
  <p class="sub">Everything that reaches outside the platform has a switch. Each one starts in its safe position, and if a setting is missing or
    unreadable it counts as safe. Only the owner changes them, in the server's settings file; this screen shows where they stand.</p>
</div>
<div class="card flush">
  <div class="table-wrap"><table class="rtable">
    <tr class="head"><th>What it controls</th><th>Now</th><th>Setting</th></tr>
    <?php foreach ($gates as $name => $open): [$what, $onIsSafe] = $guards[$name] ?? [T::words((string) $name), false];
      $safe = $onIsSafe ? (bool) $open : !$open; ?>
      <tr>
        <td class="lead"><?= T::e($what) ?></td>
        <td data-label="Now">
          <?php if ($onIsSafe): ?>
            <span class="chip <?= $safe ? 'ok' : 'bad' ?>"><?= $open ? 'On' : 'Off' ?><?= $safe ? ' (safe)' : '' ?></span>
          <?php else: ?>
            <span class="chip <?= $safe ? 'ok' : 'warm' ?>"><?= $open ? 'Allowed' : 'Not allowed' ?><?= $safe ? ' (safe)' : '' ?></span>
          <?php endif; ?>
        </td>
        <td data-label="Setting" class="state"><?= T::e($name) ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
</div>
<div class="grid2">
  <div class="card">
    <h2>Who texts can reach</h2>
    <p><?= T::e($recipientScope ?? '') ?></p>
    <p class="muted small">Set by <code>SMS_RECIPIENT_SCOPE</code> and <code>SMS_RECIPIENT_ALLOWLIST</code>. Until the owner deliberately sets the scope to
      <code>ALL_CUSTOMERS</code>, switching sending on reaches only the listed staff numbers.</p>
  </div>
  <div class="card">
    <h2>How texts are sent</h2>
    <p><?= T::e($transport) ?></p>
    <p class="muted small">Live texts go through the owner's Android phone gateway on the SMART SIM. Development and tests use a fake that sends nothing.</p>
  </div>
</div>
