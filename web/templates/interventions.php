<?php use Rts\Infrastructure\Http\Template as T;
$canAct = isset($staffRole) && $staffRole->canAct(); ?>
<div class="page-head">
  <h1>Cases</h1>
  <p class="sub">Each case is one at-risk order and the thing to do about it. Overdue cases first.</p>
</div>

<div class="row-gap" style="margin-bottom:12px">
  <?php foreach ($counts as $status => $n): ?>
    <span class="pill o-<?= $status === 'OPEN' ? 'FAILED' : ($status === 'RESOLVED' ? 'SUCCESS' : 'PARTIAL') ?>"><?= T::e($status) ?> <?= (int) $n ?></span>
  <?php endforeach; ?>
  <?php if ($counts === []): ?><span class="muted small">No cases recorded yet.</span><?php endif; ?>
</div>

<?php if ($queue === []): ?>
  <div class="card"><div class="empty">Nothing open. Either nothing is at risk, or nothing has reached the platform yet.</div></div>
<?php else: ?>
  <?php foreach ($queue as $i): $o = $orders[$i->orderId] ?? null; ?>
    <div class="card">
      <div class="row-gap">
        <strong class="state" style="font-size:13px"><?= T::e($i->type->value) ?></strong>
        <span class="risk r-<?= T::e($i->riskLevelAtCreation->value) ?>">raised at <?= T::e(strtolower($i->riskLevelAtCreation->value)) ?></span>
        <?php if ($i->dueAtMillis !== null): ?>
          <?php if ($i->isOverdue($now)): ?><span class="risk r-CRITICAL">overdue</span>
          <?php else: ?><span class="chip">due in <?= (int) round(($i->dueAtMillis - $now) / 60000) ?> min</span><?php endif; ?>
        <?php endif; ?>
        <span class="pill o-<?= $i->status->value === 'OPEN' ? 'FAILED' : 'PARTIAL' ?>" style="margin-left:auto"><?= T::e($i->status->value) ?></span>
      </div>
      <p style="margin:8px 0 4px">
        <a class="row" href="/orders/<?= T::e($i->orderId) ?>">Order <?= T::e($o?->pancakeOrderId ?? $i->orderId) ?></a>
        · <?= T::e($customers[$i->customerId] ?? '') ?>
        <?php if ($o !== null): ?> · now <?= T::risk($o->riskLevel) ?> · <span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span><?php endif; ?>
      </p>
      <div class="muted small">
        <?php if ($i->classificationIntent !== null): ?><span class="state"><?= T::e($i->classificationIntent) ?></span> · <?php endif; ?>
        <?= T::e(implode(', ', array_map('strval', $i->triggerReasons))) ?>
        <?php if ($i->mutatesOrderBook()): ?><div>Needs approval: changes the order in Pancake, which this platform does not do yet. Do it in Pancake, then close the case.</div><?php endif; ?>
      </div>
      <?php if ($canAct): ?>
        <form method="post" action="/interventions/<?= T::e($i->interventionId) ?>/close" class="row-gap" style="margin-top:10px">
          <?= T::csrf() ?><input type="hidden" name="back" value="/interventions">
          <input type="text" name="note" placeholder="What happened (optional)" style="flex:1 1 220px">
          <button class="btn small good" name="outcome" value="resolved">Resolved</button>
          <button class="btn small danger" name="outcome" value="failed">Not resolved</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<div class="card">
  <h2>What a case can and cannot do</h2>
  <p class="muted small">Opening a case changes nothing about the order: not its state, not its address, not whether it ships.
    <code>HOLD_DISPATCH</code> and <code>CANCEL_ORDER</code> change the order book, so they are gated, human-approved and audited;
    that write path does not exist yet. A classified reply describes what the customer appears to want. It never, by itself, permits
    a consequential action.</p>
</div>
