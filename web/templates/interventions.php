<?php use Rts\Infrastructure\Http\Template as T;
$canAct = isset($staffRole) && $staffRole->canAct();
$tone = static fn (string $s): string => $s === 'OPEN' ? 'FAILED' : ($s === 'RESOLVED' ? 'SUCCESS' : 'PARTIAL'); ?>
<div class="page-head">
  <div>
    <span class="eyebrow">Daily work</span>
    <h1>Cases</h1>
  </div>
  <p class="sub">A case is one at-risk order and the one thing to do about it. Overdue cases come first. When you have dealt with it, close it and say what happened.</p>
</div>

<div class="row-gap" style="margin-bottom:14px">
  <?php foreach ($counts as $status => $n): ?>
    <span class="pill o-<?= $tone((string) $status) ?>"><?= T::e(T::words((string) $status)) ?> · <?= (int) $n ?></span>
  <?php endforeach; ?>
  <?php if ($counts === []): ?><span class="muted small">No cases recorded yet.</span><?php endif; ?>
</div>

<?php if ($queue === []): ?>
  <div class="card"><div class="empty"><strong>No open cases</strong>A case opens on its own when an order is at High risk or a customer's reply needs a person.</div></div>
<?php else: ?>
  <?php foreach ($queue as $i): $o = $orders[$i->orderId] ?? null; $overdue = $i->dueAtMillis !== null && $i->isOverdue($now); ?>
    <div class="card <?= $overdue ? 'badline' : 'warnline' ?>">
      <div class="row-gap">
        <strong style="font-size:16px"><?= T::e($i->type->describe()) ?></strong>
        <?php if ($i->dueAtMillis !== null): ?>
          <?php if ($overdue): ?><span class="risk r-CRITICAL">Overdue</span>
          <?php else: ?><span class="chip"><?= T::icon('clock') ?>due in <?= (int) round(($i->dueAtMillis - $now) / 60000) ?> min</span><?php endif; ?>
        <?php endif; ?>
        <span class="pill o-<?= $tone($i->status->value) ?>" style="margin-left:auto"><?= T::e(T::words($i->status->value)) ?></span>
      </div>
      <p style="margin:8px 0 4px">
        <a class="row" href="/orders/<?= T::e($i->orderId) ?>">Order <?= T::e($o?->pancakeOrderId ?? $i->orderId) ?></a>
        · <?= T::e($customers[$i->customerId] ?? '') ?>
        <?php if ($o !== null): ?> · <?= T::risk($o->riskLevel) ?> now · <span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span><?php endif; ?>
      </p>
      <div class="muted small">
        Opened at <?= T::e(strtolower($i->riskLevelAtCreation->value)) ?> risk because:
        <?= T::e($i->classificationIntent !== null ? T::words($i->classificationIntent) : '') ?><?= $i->classificationIntent !== null && $i->triggerReasons !== [] ? ', ' : '' ?>
        <?= T::e(implode(', ', array_map(static fn ($r): string => T::words((string) $r), $i->triggerReasons))) ?>
        <span class="state">(<?= T::e($i->type->value) ?>)</span>
        <?php if ($i->mutatesOrderBook()): ?><div class="notice warn" style="margin:8px 0 0;padding:8px 12px">This needs a change in Pancake (hold or cancel). The platform does not change Pancake orders: do it there, then close this case.</div><?php endif; ?>
      </div>
      <?php if ($canAct): ?>
        <form method="post" action="/interventions/<?= T::e($i->interventionId) ?>/close" class="row-gap" style="margin-top:12px">
          <?= T::csrf() ?><input type="hidden" name="back" value="/interventions">
          <input type="text" name="note" placeholder="What happened (optional)" aria-label="What happened" style="flex:1 1 240px">
          <button class="btn small good" name="outcome" value="resolved"><?= T::icon('check') ?>Done, sorted</button>
          <button class="btn small danger" name="outcome" value="failed">Could not sort it</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<details class="help-box">
  <summary><?= T::icon('shield') ?> What a case can and cannot do</summary>
  <p class="muted small" style="margin:0">Opening or closing a case changes nothing about the order: not its status, not its address, not whether it ships.
    Holding or cancelling an order (<code>HOLD_DISPATCH</code>, <code>CANCEL_ORDER</code>) changes Pancake, so it needs a person's approval and is recorded;
    the platform cannot do that yet. A customer's reply tells us what they seem to want. It never, by itself, allows an action with consequences.</p>
</details>
