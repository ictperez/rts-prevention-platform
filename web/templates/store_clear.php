<?php use Rts\Infrastructure\Http\Template as T;
$clearN = count($preview['clear']);
$keptN = count($preview['kept']); ?>
<div class="crumb"><a href="/stores"><?= T::icon('back') ?>Stores</a></div>
<div class="page-head">
  <div><h1>Clear orders from “<?= T::e(T::source($key)) ?>”</h1></div>
  <p class="sub">Use this for a checkout or page name that is no longer used. It removes the orders from this platform only.
    Pancake keeps every order as it is, and these orders are not brought back by the next sync.</p>
</div>

<div class="card <?= $clearN > 0 ? 'badline' : 'accent' ?>">
  <h2>What will happen</h2>
  <ul class="reasons">
    <li><strong><?= $clearN ?></strong> order<?= $clearN === 1 ? '' : 's' ?> removed from this platform, with their timeline, risk history, unsent texts and cases.</li>
    <?php if ($preview['stillMoving'] > 0): ?>
      <li><strong><?= (int) $preview['stillMoving'] ?></strong> of them are not delivered, returned or cancelled yet. Once cleared, nobody here watches them for return risk.</li>
    <?php endif; ?>
    <?php if ($keptN > 0): ?>
      <li><strong><?= $keptN ?></strong> order<?= $keptN === 1 ? '' : 's' ?> kept, because this platform was in touch with the customer about <?= $keptN === 1 ? 'it' : 'them' ?> (listed below).</li>
    <?php endif; ?>
    <li>The activity log and the correction history are never removed.</li>
    <li>Customers left with no order and no texts are removed too. Customers who asked to stop receiving texts are always kept.</li>
  </ul>

  <?php if ($clearN > 0): ?>
    <form method="post" action="/stores/clear" style="margin-top:12px"><?= T::csrf() ?>
      <input type="hidden" name="key" value="<?= T::e($key) ?>">
      <label class="check"><input type="checkbox" name="confirm" value="yes" required> Remove these <?= $clearN ?> order<?= $clearN === 1 ? '' : 's' ?> from this platform. This cannot be undone here.</label>
      <div class="row-gap" style="margin-top:10px">
        <button class="btn danger" type="submit">Clear <?= $clearN ?> order<?= $clearN === 1 ? '' : 's' ?></button>
        <a class="btn" href="/stores">Cancel</a>
      </div>
    </form>
  <?php else: ?>
    <p class="muted" style="margin:8px 0 0">Nothing can be cleared from this name.</p>
  <?php endif; ?>
</div>

<?php if ($keptN > 0): ?>
<div class="card flush">
  <h2>Kept</h2>
  <div class="table-wrap"><table class="rtable click">
    <tr class="head"><th>Order</th><th>Why it stays</th></tr>
    <?php foreach (array_slice($preview['kept'], 0, 50) as $k): ?>
      <tr><td class="lead"><a class="row" href="/orders/<?= T::e($k['orderId']) ?>"><?= T::e($k['pancakeOrderId'] ?? $k['orderId']) ?></a></td>
        <td data-label="Why it stays"><?= T::e(ucfirst($k['reason'])) ?></td></tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php endif; ?>

<?php if ($clearN > 0): ?>
<div class="card flush">
  <h2>To be cleared <span class="muted small">newest first<?= $clearN > 50 ? ', first 50 of ' . $clearN : '' ?></span></h2>
  <div class="table-wrap"><table class="rtable click">
    <tr class="head"><th>Order</th><th>Status</th><th>Created</th></tr>
    <?php foreach (array_slice($preview['clear'], 0, 50) as $o):
      $state = \Rts\Domain\Order\LifecycleState::tryFrom($o['state']); ?>
      <tr><td class="lead"><a class="row" href="/orders/<?= T::e($o['orderId']) ?>"><?= T::e($o['pancakeOrderId'] ?? $o['orderId']) ?></a></td>
        <td data-label="Status"><?= $state !== null ? T::e(T::status($state)) : T::e($o['state']) ?></td>
        <td data-label="Created" style="white-space:nowrap"><?= T::e(T::time($o['createdAt'], true)) ?></td></tr>
    <?php endforeach; ?>
  </table></div>
</div>
<?php endif; ?>
