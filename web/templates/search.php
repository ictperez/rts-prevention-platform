<?php use Rts\Infrastructure\Http\Template as T;
$orders = $found['orders'];
$shown = array_slice($orders['orders'], 0, 20);
$nothing = $q !== '' && $orders['total'] === 0 && $found['customers'] === [] && $found['stores'] === [];
?>
<div class="page-head">
  <div>
    <h1>Search</h1>
  </div>
</div>

<form method="get" action="/search" class="card search-big" role="search">
  <label class="sr-only" for="search-page-q">Search</label>
  <span class="search-field"><?= T::icon('search') ?>
    <input id="search-page-q" type="search" name="q" value="<?= T::e($q) ?>" list="search-suggest" autocomplete="off"
      placeholder="Order number, customer, store, page, product, city or tracking number" <?= $q === '' ? 'autofocus' : '' ?>>
  </span>
  <button class="btn primary" type="submit">Search</button>
</form>

<?php if ($q === ''): ?>
  <p class="muted">Start typing to see what is stored: suggestions appear under the box. An order number or J&amp;T tracking number opens the order straight away. To find a customer by phone, type the number or its last 4 digits.</p>
<?php elseif ($nothing): ?>
  <div class="card"><div class="empty"><strong>Nothing found for “<?= T::e($q) ?>”</strong>Try fewer letters, a last name, or the last 4 digits of a phone number.</div></div>
<?php else: ?>
  <?php if ($found['stores'] !== []): ?>
    <section class="card">
      <div class="card-top"><h2>Stores <span class="count-pill"><?= count($found['stores']) ?></span></h2></div>
      <ul class="result-list">
        <?php foreach ($found['stores'] as $s): ?>
          <li><a href="/orders?store=<?= T::e(rawurlencode($s['id'])) ?>"><?= T::icon('store') ?><span><strong><?= T::e($s['name']) ?></strong>
            <span class="muted tiny"><?= (int) $s['orders'] ?> order<?= $s['orders'] === 1 ? '' : 's' ?></span></span></a></li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <?php if ($found['customers'] !== []): ?>
    <section class="card">
      <div class="card-top"><h2>Customers <span class="count-pill"><?= count($found['customers']) ?></span></h2></div>
      <ul class="result-list">
        <?php foreach ($found['customers'] as $c): ?>
          <li><a href="/customers/<?= T::e(rawurlencode($c['id'])) ?>"><?= T::icon('users') ?><span><strong><?= T::e($c['name']) ?></strong>
            <span class="muted tiny"><?= T::e($c['phone']) ?> · <?= (int) $c['orders'] ?> order<?= $c['orders'] === 1 ? '' : 's' ?><?= $c['suppressed'] ? ' · asked not to be texted' : '' ?></span></span></a></li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <?php if ($orders['total'] > 0): ?>
    <section class="card flush">
      <div class="card-top pad"><h2>Orders <span class="count-pill"><?= (int) $orders['total'] ?></span></h2>
        <?php if ($orders['total'] > count($shown)): ?><a class="btn small" href="/orders?q=<?= T::e(rawurlencode($q)) ?>">See all <?= (int) $orders['total'] ?></a><?php endif; ?></div>
      <div class="table-wrap"><table class="rtable">
        <tr class="head"><th>Order</th><th>Customer</th><th>Store</th><th>Status</th><th>Risk</th><th>To collect</th></tr>
        <?php foreach ($shown as $o): $c = $orders['customers'][$o->orderId] ?? ['name' => '', 'phone' => '']; ?>
          <tr>
            <td class="lead"><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->pancakeOrderId ?? $o->orderId) ?></a>
              <div class="muted tiny"><?= T::e($o->itemSummary()) ?></div></td>
            <td data-label="Customer"><?= T::e($c['name']) ?> <span class="muted tiny"><?= T::e($c['phone']) ?></span>
              <div class="muted tiny"><?= T::e($o->shortAddress()) ?></div></td>
            <td data-label="Store"><?= isset($orders['storeNames'][$o->orderId]) ? T::e($orders['storeNames'][$o->orderId]) : '<span class="muted">—</span>' ?></td>
            <td data-label="Status"><span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span></td>
            <td data-label="Risk"><?= T::risk($o->riskLevel) ?></td>
            <td data-label="To collect" style="white-space:nowrap"><?= T::e($o->totalPayable()) ?></td>
          </tr>
        <?php endforeach; ?>
      </table></div>
    </section>
  <?php endif; ?>
<?php endif; ?>
