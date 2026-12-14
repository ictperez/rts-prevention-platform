<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <h1>Corrections</h1>
  <p class="sub">What customers have asked us to fix. Every one is a <strong>proposal</strong> —
   nothing on an order changes until a person approves it and it is applied, and both of those
   are recorded.</p>
</div>

<div class="card">
  <p class="muted" style="margin-top:0">
    <?php foreach ($counts as $status => $n): ?>
      <span class="pill o-<?= $status === 'APPLIED' ? 'SUCCESS' : ($status === 'REJECTED' ? 'PARTIAL' : 'FAILED') ?>">
        <?= T::e($status) ?> <?= (int) $n ?></span>
    <?php endforeach; ?>
    <?php if ($counts === []): ?>No change requests recorded.<?php endif; ?>
  </p>
  <?php if ($queue === []): ?>
    <p class="muted">Nothing waiting. Either nobody has asked for a correction, or everything
       asked for has been dealt with.</p>
  <?php else: ?>
    <table class="rtable">
      <tr><th>Priority</th><th>Field</th><th>Order</th><th>From</th><th>To</th><th>Route</th><th>Status</th></tr>
      <?php foreach ($queue as $r): ?>
        <tr>
          <td><span class="pill <?= $r->priority === 'URGENT' ? 'r-CRITICAL' : ($r->priority === 'HIGH' ? 'r-HIGH' : 'r-NONE') ?>">
            <?= T::e($r->priority) ?></span></td>
          <td class="state"><?= T::e($r->field->value) ?></td>
          <td><a class="row" href="/orders/<?= T::e($r->orderId) ?>"><?= T::e($r->orderId) ?></a>
            <div class="muted" style="font-size:12px"><?= T::e($customers[$r->customerId] ?? $r->customerId) ?></div></td>
          <td class="muted"><?= T::e($r->currentValue === '' ? '(empty)' : $r->currentValue) ?></td>
          <td><strong><?= T::e($r->requestedValue) ?></strong></td>
          <td class="muted"><?= T::e($r->reviewRoute->value) ?>
            <?php if ($r->reviewRoute->value === 'AI_SAFE'): ?>
              <div style="font-size:12px">eligible later — a person approves today</div>
            <?php endif; ?>
          </td>
          <td><span class="pill o-<?= $r->status->value === 'PENDING' ? 'FAILED' : 'PARTIAL' ?>">
            <?= T::e($r->status->value) ?></span></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Applied changes</h2>
  <p class="muted" style="margin-top:0">Immutable. Every row records what the value was before,
     what it became, who approved it and who applied it — a correction never disappears into an
     ordinary update with no history.</p>
  <?php if ($audit === []): ?>
    <p class="muted">Nothing has been applied yet.</p>
  <?php else: ?>
    <table class="rtable">
      <tr><th>When</th><th>Result</th><th>Field</th><th>Order</th><th>Before</th><th>After</th><th>Who</th></tr>
      <?php foreach ($audit as $a): ?>
        <tr>
          <td class="muted"><?= T::e(date('Y-m-d H:i', intdiv($a->appliedAtMillis, 1000))) ?></td>
          <td><span class="pill o-<?= $a->result->value === 'SUCCESS' ? 'SUCCESS' : 'PARTIAL' ?>">
            <?= T::e($a->result->value) ?></span></td>
          <td class="state"><?= T::e($a->field->value) ?></td>
          <td><a class="row" href="/orders/<?= T::e($a->orderId) ?>"><?= T::e($a->orderId) ?></a></td>
          <td class="muted"><?= T::e($a->before === '' ? '(empty)' : $a->before) ?></td>
          <td><strong><?= T::e($a->after) ?></strong></td>
          <td class="muted"><?= T::e($a->actorId) ?>
            <?php if ($a->approvedBy !== '' && $a->approvedBy !== $a->actorId): ?>
              <div style="font-size:12px">approved by <?= T::e($a->approvedBy) ?></div>
            <?php endif; ?>
            <?php if ($a->error !== ''): ?>
              <div style="font-size:12px"><?= T::e($a->error) ?></div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
