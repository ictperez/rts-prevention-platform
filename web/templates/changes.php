<?php use Rts\Infrastructure\Http\Template as T;
$field = static fn (string $f): string => match ($f) {
    'ADDRESS_LINE' => 'Street line', 'BARANGAY' => 'Barangay', 'CITY_MUNICIPALITY' => 'City', 'PROVINCE' => 'Province',
    'CONTACT_NUMBER' => 'Contact number', 'RECIPIENT_NAME' => 'Recipient', 'ITEMS' => 'Items', 'CANCELLATION' => 'Cancel the order',
    default => T::words($f),
};
$tone = static fn (string $s): string => $s === 'APPLIED' ? 'SUCCESS' : ($s === 'REJECTED' ? 'PARTIAL' : 'FAILED'); ?>
<div class="page-head">
  <div>
    <span class="eyebrow">Daily work</span>
    <h1>Corrections</h1>
  </div>
  <p class="sub">What customers asked us to fix. Each one is only a <strong>request</strong>, never a change:
    nothing on an order changes until a person approves it, and every change is recorded. Make the change in Pancake.</p>
</div>

<div class="row-gap" style="margin-bottom:14px">
  <?php foreach ($counts as $status => $n): ?>
    <span class="pill o-<?= $tone((string) $status) ?>"><?= T::e(T::words((string) $status)) ?> · <?= (int) $n ?></span>
  <?php endforeach; ?>
</div>

<div class="card flush">
  <h2>Waiting for a decision</h2>
  <?php if ($queue === []): ?>
    <div class="empty"><strong>Nothing waiting</strong>When a customer replies with a new address, number or name, it shows up here.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>Priority</th><th>What</th><th>Order</th><th>Now</th><th>Asked for</th><th>Who decides</th><th>Status</th></tr>
      <?php foreach ($queue as $r): ?>
        <tr>
          <td class="lead"><span class="risk <?= $r->priority === 'URGENT' ? 'r-CRITICAL' : ($r->priority === 'HIGH' ? 'r-HIGH' : 'r-NONE') ?>"><?= T::e(T::words($r->priority)) ?></span>
            <strong style="margin-left:6px"><?= T::e($field($r->field->value)) ?></strong></td>
          <td data-label="What" class="state"><?= T::e($r->field->value) ?></td>
          <td data-label="Order"><a class="row" href="/orders/<?= T::e($r->orderId) ?>"><?= T::e($r->orderId) ?></a>
            <div class="muted tiny"><?= T::e($customers[$r->customerId] ?? $r->customerId) ?></div></td>
          <td data-label="Now" class="muted"><?= T::e($r->currentValue === '' ? '(empty)' : $r->currentValue) ?></td>
          <td data-label="Asked for"><strong><?= T::e($r->requestedValue) ?></strong></td>
          <td data-label="Who decides" class="muted small"><?= $r->reviewRoute->value === 'AI_SAFE' ? 'A person (could be automatic later)' : 'A person' ?></td>
          <td data-label="Status"><span class="pill o-<?= $tone($r->status->value) ?>"><?= T::e(T::words($r->status->value)) ?></span></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>

<div class="card flush">
  <h2>Changes made</h2>
  <p class="muted small">A permanent record: the value before, the value after, who approved it and who made it.</p>
  <?php if ($audit === []): ?>
    <div class="empty">Nothing has been changed through the platform yet.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>When</th><th>Result</th><th>What</th><th>Order</th><th>Before</th><th>After</th><th>Who</th></tr>
      <?php foreach ($audit as $a): ?>
        <tr>
          <td class="lead muted small"><?= T::e(T::time($a->appliedAtMillis, true)) ?></td>
          <td data-label="Result"><span class="pill o-<?= $a->result->value === 'SUCCESS' ? 'SUCCESS' : 'PARTIAL' ?>"><?= T::e(T::words($a->result->value)) ?></span></td>
          <td data-label="What"><?= T::e($field($a->field->value)) ?></td>
          <td data-label="Order"><a class="row" href="/orders/<?= T::e($a->orderId) ?>"><?= T::e($a->orderId) ?></a></td>
          <td data-label="Before" class="muted"><?= T::e($a->before === '' ? '(empty)' : $a->before) ?></td>
          <td data-label="After"><strong><?= T::e($a->after) ?></strong></td>
          <td data-label="Who" class="muted"><?= T::e($a->actorId) ?>
            <?php if ($a->approvedBy !== '' && $a->approvedBy !== $a->actorId): ?><div class="tiny">approved by <?= T::e($a->approvedBy) ?></div><?php endif; ?>
            <?php if ($a->error !== ''): ?><div class="tiny"><?= T::e($a->error) ?></div><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
