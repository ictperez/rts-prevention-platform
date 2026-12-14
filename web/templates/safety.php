<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <h1>Safety gates</h1>
  <p class="sub">Every outbound side effect sits behind a flag that defaults to the safe value and fails closed.</p>
</div>
<div class="card">
  <table class="rtable">
    <tr><th>Gate</th><th>State</th><th>Guards</th></tr>
    <?php
    $guards = [
        'DRY_RUN' => 'All side effects simulated and logged',
        'SAFE_MODE' => 'Blocks production hostnames at the HTTP layer',
        'SMS_ALLOW_SEND' => 'Real SMS delivery',
        'PANCAKE_ALLOW_WRITES' => 'Order and customer mutations',
        'JNT_ALLOW_BOOKING' => 'Courier bookings and shipment mutations',
        'AI_ALLOW_ACTIONS' => 'AI action tools',
    ];
    foreach ($gates as $name => $open): ?>
      <tr>
        <td class="state"><?= T::e($name) ?></td>
        <td>
          <?php if ($name === 'DRY_RUN' || $name === 'SAFE_MODE'): ?>
            <span class="pill <?= $open ? 'r-LOW' : 'r-HIGH' ?>"><?= $open ? 'ON (safe)' : 'OFF' ?></span>
          <?php else: ?>
            <span class="pill <?= $open ? 'r-HIGH' : 'r-LOW' ?>"><?= $open ? 'OPEN' : 'CLOSED (safe)' ?></span>
          <?php endif; ?>
        </td>
        <td class="muted"><?= T::e($guards[$name] ?? '') ?></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<div class="card">
  <h2>Who an open SMS gate can reach</h2>
  <p class="state"><?= T::e($recipientScope ?? '') ?></p>
  <p class="muted">Set by <code>SMS_RECIPIENT_SCOPE</code> and <code>SMS_RECIPIENT_ALLOWLIST</code>.
     Until the scope is deliberately set to <code>ALL_CUSTOMERS</code>, opening
     <code>SMS_ALLOW_SEND</code> reaches only the listed staff numbers.</p>
</div>
<div class="card">
  <h2>SMS transport</h2>
  <p><?= T::e($transport) ?></p>
  <p class="muted">The production transport is the owner-operated Android gateway. Nothing in this
     application talks to it directly — it talks to the SmsTransport port, and the fake is what
     development and tests use.</p>
</div>
