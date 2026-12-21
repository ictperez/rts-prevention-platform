<?php use Rts\Infrastructure\Http\Template as T;
$finished = $stats['delivered'] + $stats['returned'];
?>
<div class="crumb"><a href="/customers"><?= T::icon('back') ?> Customers</a></div>
<div class="page-head">
  <div>
    <h1><?= T::e(\Rts\Application\Controllers::customerLabel($customer)) ?></h1>
    <div class="row-gap head-chips">
      <span class="chip"><?= T::icon('phone') ?> <?= T::e($customer->maskedPhone()) ?></span>
      <?= $customer->suppressed ? '<span class="chip bad">Asked not to be texted</span>' : '<span class="chip ok">Can be texted</span>' ?>
      <span class="chip mute">Customer since <?= T::e(T::date($stats['since'])) ?></span>
    </div>
  </div>
  <?= T::render('_priority', ['priority' => $priority, 'customerId' => $customer->customerId, 'back' => '/customers/' . rawurlencode($customer->customerId), 'canAct' => $canAct]) ?>
</div>

<div class="tiles five">
  <div class="tile"><span class="n"><?= (int) $stats['orders'] ?></span><span class="k">Orders</span></div>
  <div class="tile"><span class="n"><?= (int) $stats['open'] ?></span><span class="k">Not delivered yet</span></div>
  <div class="tile"><span class="n"><?= (int) $stats['delivered'] ?></span><span class="k">Received</span></div>
  <div class="tile"><span class="n<?= $stats['returned'] > 0 ? ' bad' : '' ?>"><?= (int) $stats['returned'] ?></span><span class="k">Returned<?= $finished > 0 ? ' · ' . (int) round(100 * $stats['returned'] / $finished) . '%' : '' ?></span></div>
  <div class="tile"><span class="n"><?= T::e(T::money($stats['collected'], $stats['currency'])) ?></span><span class="k">Paid in total</span></div>
</div>

<div class="grid2">
  <section class="card flush">
    <div class="card-top pad"><h2>Orders</h2></div>
    <?php if ($orders === []): ?>
      <div class="empty">No orders stored.</div>
    <?php else: ?>
      <div class="table-wrap"><table class="rtable click">
        <tr class="head"><th>Order</th><th>Store</th><th>Status</th><th>Risk</th><th>To collect</th><th>Placed</th></tr>
        <?php foreach ($orders as $o): ?>
          <tr>
            <td class="lead"><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->pancakeOrderId ?? $o->orderId) ?></a>
              <div class="muted tiny"><?= T::e($o->itemSummary()) ?></div></td>
            <td data-label="Store"><?= isset($storeNames[$o->orderId]) ? T::e($storeNames[$o->orderId]) : '<span class="muted">—</span>' ?></td>
            <td data-label="Status"><span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span></td>
            <td data-label="Risk"><?= T::risk($o->riskLevel) ?></td>
            <td data-label="To collect" style="white-space:nowrap"><?= T::e($o->totalPayable()) ?></td>
            <td data-label="Placed" class="muted small" style="white-space:nowrap"><?= T::e(T::time($o->createdAtMillis)) ?></td>
          </tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </section>

  <div>
    <section class="card">
      <div class="card-top"><h2>Conversations</h2></div>
      <?php if ($conversations === []): ?>
        <p class="muted small">This customer has not texted us.</p>
      <?php else: ?>
        <ul class="result-list">
          <?php foreach ($conversations as $cv): ?>
            <li><a href="<?= T::e(\Rts\Application\Controllers::threadLink($cv->customerId, $cv->conversationId)) ?>"><?= T::icon('chat') ?><span>
              <strong><?= T::e(['PENDING_STAFF' => 'Needs a reply', 'PENDING_CUSTOMER' => 'Waiting on the customer', 'RESOLVED' => 'Done', 'OPEN' => 'Open'][$cv->state->value] ?? T::words($cv->state->value)) ?></strong>
              <span class="muted tiny"><?= $cv->lastInboundAtMillis !== null ? 'Last reply ' . T::e(T::ago($cv->lastInboundAtMillis, $now)) : 'No reply yet' ?></span></span></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-top"><h2>Texts</h2></div>
      <?php if ($texts === []): ?>
        <p class="muted small">No text written to this customer yet.</p>
      <?php else: ?>
        <ul class="history-list">
          <?php foreach (array_slice($texts, 0, 8) as $m): ?>
            <li><span class="small"><?= T::e(mb_strimwidth((string) $m['body'], 0, 110, '…')) ?></span>
              <span class="muted tiny"><?= T::e(T::words((string) $m['status'])) ?> · <?= T::e(T::time((int) $m['created_at'])) ?></span></li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-top"><h2>Language of texts</h2></div>
      <p class="small" style="margin:0 0 8px"><strong><?= T::e(\Rts\Domain\Template\TextLanguage::label($textLanguage['language'])) ?></strong>
        <span class="muted">· <?= T::e($textLanguage['reason']) ?></span></p>
      <?php if ($canAct): ?>
        <form class="row-gap" method="post" action="/customers/<?= T::e(rawurlencode($customer->customerId)) ?>/language"><?= T::csrf() ?>
          <input type="hidden" name="back" value="/customers/<?= T::e(rawurlencode($customer->customerId)) ?>">
          <label class="sr-only" for="text-language">Language of texts</label>
          <select id="text-language" name="language" style="max-width:240px">
            <option value="" <?= $customer->textLanguage === null ? 'selected' : '' ?>>By their province</option>
            <option value="fil-PH" <?= $customer->textLanguage === 'fil-PH' ? 'selected' : '' ?>>Always Tagalog</option>
            <option value="en-PH" <?= $customer->textLanguage === 'en-PH' ? 'selected' : '' ?>>Always English</option>
          </select>
          <button class="btn small" type="submit">Save</button>
        </form>
        <p class="muted tiny" style="margin-top:6px">For a customer who replied in the other language. Applies to texts made from now on.</p>
      <?php endif; ?>
    </section>

    <?php if ($canAct && !$customer->suppressed): ?>
      <details class="more card">
        <summary>Customer asked to stop receiving texts</summary>
        <form method="post" action="/customers/<?= T::e(rawurlencode($customer->customerId)) ?>/opt-out">
          <?= T::csrf() ?><input type="hidden" name="back" value="/customers/<?= T::e(rawurlencode($customer->customerId)) ?>">
          <label class="check"><input type="checkbox" name="confirm" value="yes" required> Yes, the customer asked us to stop. Staff cannot undo this.</label>
          <div style="margin-top:8px"><button class="btn danger small" type="submit">Opt out this customer</button></div>
        </form>
      </details>
    <?php endif; ?>
  </div>
</div>
