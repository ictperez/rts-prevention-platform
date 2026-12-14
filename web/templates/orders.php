<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Order\OrderQuery;
/** @var OrderQuery $query */
$tabs = ['' => 'All'] + array_map(static fn (array $t): string => $t['label'], OrderQuery::TABS);
$pages = max(1, (int) ceil($result['total'] / OrderQuery::PER_PAGE)); ?>
<div class="page-head">
  <h1>Orders</h1>
  <p class="sub">Synced from Pancake POS. Tap an order to see why it is flagged and to act on it.</p>
</div>

<nav class="tabs" aria-label="Status">
  <?php foreach ($tabs as $key => $label): ?>
    <a class="<?= $query->tab === $key ? 'on' : '' ?>" href="<?= T::e($query->link(['tab' => $key])) ?>"><?= T::e($label) ?><span class="n"><?= (int) ($result['tabCounts'][$key] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<form class="card" method="get" action="/orders">
  <input type="hidden" name="tab" value="<?= T::e($query->tab) ?>">
  <div class="form-row cols">
    <div style="grid-column: 1 / -1">
      <label class="field" for="q">Search</label>
      <input id="q" type="search" name="q" value="<?= T::e($query->search) ?>" placeholder="Order no., customer name, last digits of phone, waybill">
    </div>
    <div>
      <label class="field" for="store">Store</label>
      <select id="store" name="store">
        <option value="">All stores</option>
        <?php foreach ($stores as $s): ?>
          <option value="<?= T::e($s->storeId) ?>" <?= $query->store === $s->storeId ? 'selected' : '' ?>><?= T::e($s->name) ?></option>
        <?php endforeach; ?>
        <option value="none" <?= $query->store === 'none' ? 'selected' : '' ?>>No store yet</option>
      </select>
    </div>
    <div>
      <label class="field" for="risk">Risk</label>
      <select id="risk" name="risk[]">
        <option value="">Any risk</option>
        <?php foreach (['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'NONE'] as $level): ?>
          <option value="<?= T::e($level) ?>" <?= $query->risk === [$level] ? 'selected' : '' ?>><?= T::e(ucfirst(strtolower($level))) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label class="field" for="from">From</label>
      <input id="from" type="date" name="from" value="<?= T::e($query->from) ?>">
    </div>
    <div>
      <label class="field" for="to">To</label>
      <input id="to" type="date" name="to" value="<?= T::e($query->to) ?>">
    </div>
    <div>
      <label class="field" for="sort">Sort</label>
      <select id="sort" name="sort">
        <?php foreach (OrderQuery::SORTS as $key => $label): ?>
          <option value="<?= T::e($key) ?>" <?= $query->sort === $key ? 'selected' : '' ?>><?= T::e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>
  <div class="row-gap">
    <label class="check"><input type="checkbox" name="attention" value="1" <?= $query->needsAction ? 'checked' : '' ?>> Only orders needing attention</label>
    <span style="margin-left:auto" class="row-gap">
      <?php if ($query->isFiltered()): ?><a class="btn" href="<?= T::e((new OrderQuery(tab: $query->tab))->link()) ?>">Clear</a><?php endif; ?>
      <button class="btn primary" type="submit">Apply</button>
    </span>
  </div>
</form>

<div class="card flush">
  <?php if ($result['orders'] === []): ?>
    <div class="empty">No orders match.<?php if ($query->isFiltered()): ?> Try clearing the filters.<?php endif; ?></div>
  <?php else: ?>
    <table class="rtable">
      <tr class="head"><th>Order</th><th>Customer</th><th>Store</th><th>Status</th><th>Risk</th><th>COD</th><th>Placed</th></tr>
      <?php foreach ($result['orders'] as $o): $c = $result['customers'][$o->orderId] ?? ['name' => '', 'phone' => '']; ?>
        <tr>
          <td class="lead"><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->pancakeOrderId ?? $o->orderId) ?></a>
            <?php if ($o->waybillNo !== null): ?><div class="muted tiny">J&amp;T <?= T::e($o->waybillNo) ?></div><?php endif; ?></td>
          <td data-label="Customer"><?= T::e($c['name']) ?> <span class="muted tiny"><?= T::e($c['phone']) ?></span>
            <div class="muted tiny"><?= T::e($o->shortAddress()) ?></div></td>
          <td data-label="Store"><?= isset($result['storeNames'][$o->orderId]) ? T::e($result['storeNames'][$o->orderId]) : '<span class="muted">—</span>' ?></td>
          <td data-label="Status"><span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span></td>
          <td data-label="Risk"><?= T::risk($o->riskLevel) ?></td>
          <td data-label="COD"><?= T::e($o->totalPayable()) ?></td>
          <td data-label="Placed" class="muted small"><?= T::e(T::time($o->createdAtMillis)) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <div class="pager">
      <span class="muted small"><?= (int) $result['total'] ?> order<?= $result['total'] === 1 ? '' : 's' ?> · page <?= (int) $query->page ?> of <?= $pages ?></span>
      <span class="row-gap">
        <?php if ($query->page > 1): ?><a class="btn small" href="<?= T::e($query->link(['page' => $query->page - 1])) ?>">← Previous</a><?php endif; ?>
        <?php if ($query->page < $pages): ?><a class="btn small" href="<?= T::e($query->link(['page' => $query->page + 1])) ?>">Next →</a><?php endif; ?>
      </span>
    </div>
  <?php endif; ?>
</div>
