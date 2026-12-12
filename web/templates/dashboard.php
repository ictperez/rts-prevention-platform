<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>Dashboard</h1>
<p class="sub">Orders likely to come back, and why — the only question this platform exists to answer.
   Risk is derived from each order's own data and recalculated on every relevant event.</p>

<div class="banner closed">
  <strong>SMS sending is <?= empty($gates['SMS_ALLOW_SEND']) ? 'CLOSED' : 'OPEN' ?>.</strong>
  Transport: <?= T::e($transport) ?>.
  <?php if (empty($gates['SMS_ALLOW_SEND'])): ?>
    Messages are written to the outbox and never transmitted.
  <?php endif; ?>
</div>

<div class="card">
  <h2>Orders by risk</h2>
  <div class="grid">
    <?php foreach (['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'NONE'] as $level): ?>
      <div class="tile">
        <div class="n"><?= (int) ($riskCounts[$level] ?? 0) ?></div>
        <div class="k"><span class="pill r-<?= T::e($level) ?>"><?= T::e($level) ?></span></div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="card">
  <h2>Needs attention — risk MEDIUM or above</h2>
  <?php if ($atRisk === []): ?>
    <p class="muted">No order is currently at MEDIUM or above.</p>
  <?php else: ?>
    <table>
      <tr><th>Order</th><th>Risk</th><th>Score</th><th>Lifecycle</th><th>COD</th></tr>
      <?php foreach ($atRisk as $o): ?>
        <tr>
          <td><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->orderId) ?></a></td>
          <td><span class="pill r-<?= T::e($o->riskLevel->value) ?>"><?= T::e($o->riskLevel->value) ?></span></td>
          <td><?= T::e(number_format($o->riskScore, 1)) ?></td>
          <td class="state"><?= T::e($o->lifecycleState->value) ?></td>
          <td><?= T::e($o->totalPayable()) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Orders by lifecycle state</h2>
  <?php if ($stateCounts === []): ?>
    <p class="muted">No orders yet. On a development copy, <code>php bin/console seed</code> loads demo data; never run it on the live server.</p>
  <?php else: ?>
    <table>
      <?php foreach ($stateCounts as $state => $n): ?>
        <tr><td class="state"><?= T::e($state) ?></td><td><?= (int) $n ?></td></tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Outbox</h2>
  <?php if ($messageCounts === []): ?>
    <p class="muted">Nothing queued.</p>
  <?php else: ?>
    <table>
      <?php foreach ($messageCounts as $status => $n): ?>
        <tr><td class="state"><?= T::e($status) ?></td><td><?= (int) $n ?></td></tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
