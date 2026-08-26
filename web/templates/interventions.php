<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>Intervention queue</h1>
<p class="sub">The platform's actual product: a specific, tracked action on a specific at-risk order.
   Everything else — the scoring, the messaging, the classification — exists to decide which orders
   belong on this list.</p>

<div class="card">
  <p class="muted" style="margin-top:0">
    <?php foreach ($counts as $status => $n): ?>
      <span class="pill o-<?= $status === 'OPEN' ? 'FAILED' : ($status === 'RESOLVED' ? 'SUCCESS' : 'PARTIAL') ?>">
        <?= T::e($status) ?> <?= (int) $n ?></span>
    <?php endforeach; ?>
    <?php if ($counts === []): ?>No interventions recorded.<?php endif; ?>
  </p>
  <?php if ($queue === []): ?>
    <p class="muted">Nothing open. Either nothing is at risk, or nothing has reached the platform yet.</p>
  <?php else: ?>
    <table>
      <tr><th>Due</th><th>Type</th><th>Order</th><th>Risk at creation</th><th>Because</th><th>Status</th></tr>
      <?php foreach ($queue as $i): ?>
        <tr>
          <td class="muted">
            <?php if ($i->dueAtMillis === null): ?>—
            <?php elseif ($i->isOverdue($now)): ?>
              <span class="pill r-CRITICAL">overdue</span>
            <?php else: ?>
              <?= (int) round(($i->dueAtMillis - $now) / 60000) ?> min
            <?php endif; ?>
          </td>
          <td>
            <span class="state"><?= T::e($i->type->value) ?></span>
            <?php if ($i->mutatesOrderBook()): ?>
              <div class="muted" style="font-size:12px">needs approval — changes the order book</div>
            <?php endif; ?>
          </td>
          <td>
            <a class="row" href="/orders/<?= T::e($i->orderId) ?>"><?= T::e($i->orderId) ?></a>
            <div class="muted" style="font-size:12px"><?= T::e($customers[$i->customerId] ?? $i->customerId) ?></div>
          </td>
          <td><span class="pill r-<?= T::e($i->riskLevelAtCreation->value) ?>">
            <?= T::e($i->riskLevelAtCreation->value) ?></span></td>
          <td>
            <?php if ($i->classificationIntent !== null): ?>
              <div class="state"><?= T::e($i->classificationIntent) ?></div>
            <?php endif; ?>
            <?php foreach ($i->triggerReasons as $reason): ?>
              <div class="muted" style="font-size:12px"><?= T::e((string) $reason) ?></div>
            <?php endforeach; ?>
          </td>
          <td><span class="pill o-<?= $i->status->value === 'OPEN' ? 'FAILED' : 'PARTIAL' ?>">
            <?= T::e($i->status->value) ?></span></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>What this queue can and cannot do</h2>
  <p class="muted" style="margin-top:0">
    Opening a case changes nothing about the order — not its state, not its address, not whether it
    ships. <code>HOLD_DISPATCH</code> and <code>CANCEL_ORDER</code> mutate the order book, so they are
    gated, human-approved and audited; that write path does not exist yet, and no case here has taken
    it. A classified intent describes what the customer appears to want. It never, by itself, permits
    a consequential action.
  </p>
</div>
