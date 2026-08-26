<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>Order <?= T::e($order->orderId) ?></h1>
<p class="sub">
  <span class="pill r-<?= T::e($order->riskLevel->value) ?>"><?= T::e($order->riskLevel->value) ?></span>
  &nbsp;score <?= T::e(number_format($order->riskScore, 1)) ?>
  &nbsp;·&nbsp; <span class="state"><?= T::e($order->lifecycleState->value) ?></span>
</p>

<div class="card">
  <h2>Why this order is scored as it is</h2>
  <p class="muted" style="margin-top:-6px">Derived from this order's own data — address, contact
     number, delivery receipts and its timeline. Nothing here was entered by hand.</p>
  <?php if ($assessment === null || $assessment->reasons === []): ?>
    <p class="muted">No active risk signals.</p>
  <?php else: ?>
    <ul class="reasons">
      <?php foreach ($assessment->reasons as $r): ?>
        <li>
          <?= T::e($r['explain']) ?>
          <?php if (($r['detail'] ?? '') !== ''): ?>
            — <?= T::e($r['detail']) ?>
          <?php endif; ?>
          <span class="muted">(<?= T::e($r['code']) ?>, +<?= T::e($r['points']) ?>)</span>
        </li>
      <?php endforeach; ?>
    </ul>
    <p class="muted">Model <code><?= T::e($assessment->modelVersion) ?></code> — placeholder weights, not calibrated.</p>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Order</h2>
  <table>
    <tr><td class="muted">Customer</td><td><?= T::e($customer?->name ?? $order->customerId) ?>
        <?php if ($customer !== null): ?><span class="muted"><?= T::e($customer->maskedPhone()) ?></span><?php endif; ?></td></tr>
    <tr><td class="muted">Payable on delivery</td><td><?= T::e($order->totalPayable()) ?></td></tr>
    <tr><td class="muted">Items</td><td><?= T::e($order->itemSummary()) ?></td></tr>
    <tr><td class="muted">Address</td><td><?= T::e($order->addressLine) ?>, <?= T::e($order->shortAddress()) ?></td></tr>
    <tr><td class="muted">Waybill</td><td><?= T::e($order->waybillNo ?? 'not dispatched') ?></td></tr>
  </table>
</div>

<div class="card">
  <h2>Timeline</h2>
  <?php if ($events === []): ?>
    <p class="muted">No events recorded.</p>
  <?php else: ?>
    <table>
      <tr><th>When</th><th>Outcome</th><th>Detail</th><th>Source</th></tr>
      <?php foreach ($events as $e): ?>
        <tr>
          <td class="muted"><?= T::e(date('Y-m-d H:i', (int) ($e->occurredAtMillis / 1000))) ?></td>
          <td class="state"><?= T::e($e->type) ?></td>
          <td><?= T::e($e->detail) ?></td>
          <td class="muted"><?= T::e($e->source) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Messages for this order</h2>
  <?php if ($outbox === []): ?>
    <p class="muted">Nothing queued for this order.</p>
  <?php else: ?>
    <table>
      <tr><th>Status</th><th>Template</th><th>Body</th><th>Segments</th></tr>
      <?php foreach ($outbox as $m): ?>
        <tr>
          <td class="state"><?= T::e($m['status']) ?></td>
          <td class="muted">
            <?php if (($m['template_id'] ?? null) !== null): ?>
              <?= T::e($m['template_id']) ?> v<?= T::e($m['template_version']) ?>
            <?php else: ?>
              —
            <?php endif; ?>
          </td>
          <td><?= T::e($m['body']) ?></td>
          <td><?= T::e($m['segments']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Automation runs for this order</h2>
  <p class="muted" style="margin-top:0">Why this order was — or was not — messaged.</p>
  <?php if ($runs === []): ?>
    <p class="muted">No automation has run against this order.</p>
  <?php else: ?>
    <table>
      <tr><th>When</th><th>Outcome</th><th>Automation</th><th>Trigger</th><th>Detail</th></tr>
      <?php foreach ($runs as $run): ?>
        <tr>
          <td class="muted"><?= T::e(date('Y-m-d H:i', intdiv($run->startedAtMillis, 1000))) ?></td>
          <td><span class="pill o-<?= T::e($run->outcome->value) ?>"><?= T::e($run->outcome->value) ?></span></td>
          <td class="state"><?= T::e($run->automationId) ?> v<?= (int) $run->automationVersion ?></td>
          <td class="state"><?= T::e($run->trigger->value) ?></td>
          <td>
            <?php foreach ($run->conditionResults as $c): ?>
              <div class="state"><?= T::e($c->describe()) ?></div>
            <?php endforeach; ?>
            <?php foreach ($run->actionResults as $r): ?>
              <div class="state"><?= T::e($r->type) ?>: <?= T::e($r->detail) ?></div>
            <?php endforeach; ?>
            <?php if ($run->error !== ''): ?>
              <div class="muted"><?= T::e($run->error) ?></div>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2>Interventions</h2>
  <?php if ($interventions === []): ?>
    <p class="muted">No intervention has been raised for this order.</p>
  <?php else: ?>
    <table>
      <tr><th>Type</th><th>Status</th><th>Raised at</th><th>Because</th><th>Approval</th></tr>
      <?php foreach ($interventions as $i): ?>
        <tr>
          <td class="state"><?= T::e($i->type->value) ?></td>
          <td><span class="pill o-<?= $i->status->value === 'RESOLVED' ? 'SUCCESS' : 'FAILED' ?>">
            <?= T::e($i->status->value) ?></span></td>
          <td class="muted"><?= T::e(date('Y-m-d H:i', intdiv($i->createdAtMillis, 1000))) ?>
            · <span class="pill r-<?= T::e($i->riskLevelAtCreation->value) ?>">
              <?= T::e($i->riskLevelAtCreation->value) ?></span></td>
          <td class="muted"><?= T::e($i->classificationIntent ?? implode(', ', array_map('strval', $i->triggerReasons))) ?></td>
          <td class="muted"><?= $i->requiresHumanApproval ? 'human required' : 'automatic' ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <?php if ($conversation !== null): ?>
    <p style="margin-bottom:0"><a class="row" href="/conversations/<?= T::e($conversation->conversationId) ?>">
      Open the conversation →</a></p>
  <?php endif; ?>
</div>
