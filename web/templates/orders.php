<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Order\OrderQuery;
/** @var OrderQuery $query */
$tabs = ['' => 'All'] + array_map(static fn (array $t): string => $t['label'], OrderQuery::TABS);
$pages = max(1, (int) ceil($result['total'] / OrderQuery::PER_PAGE));
$moreFilters = $query->risk !== [] || $query->store !== '' || $query->from !== '' || $query->to !== '' || $query->needsAction || $query->priority || $query->sort !== 'newest';
$storeLabel = '';
foreach ($stores as $s) { if ($s->storeId === $query->store) { $storeLabel = $s->name; } }
$active = [];
if ($query->search !== '') { $active[] = ['Search: “' . $query->search . '”', ['q' => '']]; }
if ($query->needsAction) { $active[] = ['Needs attention', ['attention' => '']]; }
if ($query->priority) { $active[] = ['Priority customers', ['prio' => '']]; }
foreach ($query->risk as $lvl) { $active[] = [T::words($lvl) . ' risk', ['risk' => array_values(array_diff($query->risk, [$lvl]))]]; }
if ($query->store !== '') { $active[] = ['Store: ' . ($query->store === 'none' ? 'not linked' : $storeLabel), ['store' => '']]; }
if ($query->from !== '') { $active[] = ['From ' . $query->from, ['from' => '']]; }
if ($query->to !== '') { $active[] = ['To ' . $query->to, ['to' => '']]; } ?>
<div class="page-head">
  <div>
    <h1>Orders</h1>
  </div>
</div>

<nav class="tabs" aria-label="Order status">
  <?php foreach ($tabs as $key => $label): ?>
    <a class="<?= $query->tab === $key ? 'on' : '' ?>" <?= $query->tab === $key ? 'aria-current="page"' : '' ?> href="<?= T::e($query->link(['tab' => $key])) ?>"><?= T::e($label) ?><span class="n"><?= (int) ($result['tabCounts'][$key] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<form class="card" method="get" action="/orders" role="search">
  <input type="hidden" name="tab" value="<?= T::e($query->tab) ?>">
  <label class="field" for="q">Find an order</label>
  <div class="row-gap" style="flex-wrap:nowrap">
    <input id="q" type="search" name="q" data-suggest="search-suggest" autocomplete="off" value="<?= T::e($query->search) ?>" placeholder="Search orders" aria-describedby="q-hint">
    <button class="btn primary" type="submit"><?= T::icon('search') ?>Search</button>
  </div>
  <p class="field-hint" id="q-hint">Order no., customer name, last 4 digits of the phone, or J&amp;T waybill.</p>
  <details class="more" <?= $moreFilters ? 'open' : '' ?>>
    <summary>Filter and sort</summary>
    <div style="background:none;border:0;padding:12px 0 0">
      <div class="form-row cols">
        <div>
          <label class="field" for="store">Store</label>
          <select id="store" name="store">
            <option value="">All stores</option>
            <?php foreach ($stores as $s): ?>
              <option value="<?= T::e($s->storeId) ?>" <?= $query->store === $s->storeId ? 'selected' : '' ?>><?= T::e($s->name) ?></option>
            <?php endforeach; ?>
            <option value="none" <?= $query->store === 'none' ? 'selected' : '' ?>>Not linked to a store yet</option>
          </select>
        </div>
        <div>
          <label class="field" for="from">Placed from</label>
          <input id="from" type="date" name="from" value="<?= T::e($query->from) ?>">
        </div>
        <div>
          <label class="field" for="to">Placed until</label>
          <input id="to" type="date" name="to" value="<?= T::e($query->to) ?>">
        </div>
        <div>
          <label class="field" for="sort">Sort by</label>
          <select id="sort" name="sort">
            <?php foreach (OrderQuery::SORTS as $key => $label): ?>
              <option value="<?= T::e($key) ?>" <?= $query->sort === $key ? 'selected' : '' ?>><?= T::e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <fieldset style="border:0;padding:0;margin:0 0 12px">
        <legend class="field" style="font-size:13.5px;font-weight:600;color:var(--ink-3);margin-bottom:6px">Risk (pick any)</legend>
        <div class="row-gap">
          <?php foreach (['CRITICAL', 'HIGH', 'MEDIUM', 'LOW', 'NONE'] as $level): ?>
            <label class="check"><input type="checkbox" name="risk[]" value="<?= T::e($level) ?>" <?= in_array($level, $query->risk, true) ? 'checked' : '' ?>> <span class="risk r-<?= T::e($level) ?>"><?= T::e(T::words($level)) ?></span></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <div class="row-gap">
        <label class="check"><input type="checkbox" name="attention" value="1" <?= $query->needsAction ? 'checked' : '' ?>> Only open orders at Medium risk or above</label>
        <label class="check"><input type="checkbox" name="prio" value="1" <?= $query->priority ? 'checked' : '' ?>> <span class="prio-label"><?= T::icon('star') ?>Priority customers only</span></label>
        <span style="margin-left:auto" class="row-gap">
          <?php if ($query->isFiltered() || $query->sort !== 'newest'): ?><a class="btn" href="<?= T::e((new OrderQuery(tab: $query->tab))->link()) ?>">Clear all</a><?php endif; ?>
          <button class="btn primary" type="submit">Show orders</button>
        </span>
      </div>
    </div>
  </details>
</form>

<?php if ($active !== []): ?>
  <div class="row-gap" style="margin:-4px 0 14px" aria-label="Active filters">
    <span class="muted small">Showing:</span>
    <?php foreach ($active as [$label, $change]): ?>
      <a class="chip teal" href="<?= T::e($query->link($change)) ?>" title="Remove this filter"><?= T::e($label) ?> ✕</a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="card flush">
  <?php if ($result['orders'] === []): ?>
    <div class="empty"><strong>No orders here</strong>
      <?php if ($query->isFiltered()): ?>Nothing matches these filters. <a href="<?= T::e((new OrderQuery(tab: $query->tab))->link()) ?>">Clear them</a> to see more.
      <?php else: ?>New orders appear a few minutes after they are created in Pancake.<?php endif; ?></div>
  <?php else: ?>
    <?php $arrow = static fn (string $state): string => match ($state) { 'first' => '↓', 'second' => '↑', default => '↕' }; ?>
    <nav class="sort-bar" aria-label="Sort orders">
      <?php foreach (['risk' => 'Risk', 'order' => 'Order', 'placed' => 'Date', 'amount' => 'Amount'] as $col => $label): $c = $query->columnSort($col); ?>
        <a class="chip<?= $c['state'] !== '' ? ' on' : '' ?>" href="<?= T::e($c['href']) ?>"><?= T::e($label) ?> <span aria-hidden="true"><?= $arrow($c['state']) ?></span></a>
      <?php endforeach; ?>
    </nav>
    <div class="table-wrap"><table class="rtable click">
      <?php $th = static function (string $column, string $label) use ($query): string {
          $c = $query->columnSort($column);
          $aria = $c['state'] === '' ? 'none' : ($c['state'] === 'first' ? 'descending' : 'ascending');
          $hint = $c['state'] === 'first' ? 'reverse' : 'sort by ' . strtolower($label);

          return '<th aria-sort="' . $aria . '"><a class="th-sort' . ($c['state'] !== '' ? ' on' : '') . '" href="' . T::e($c['href']) . '" title="Click to ' . T::e($hint) . '">'
              . T::e($label) . '<span class="th-arrow" aria-hidden="true">' . match ($c['state']) { 'first' => '↓', 'second' => '↑', default => '↕' } . '</span></a></th>';
      }; ?>
      <tr class="head"><?= $th('order', 'Order') ?><th>Customer</th><th>Store</th><th>Status</th><?= $th('risk', 'Risk') ?><?= $th('amount', 'To collect') ?><?= $th('placed', 'Placed') ?></tr>
      <?php foreach ($result['orders'] as $o): $c = $result['customers'][$o->orderId] ?? ['name' => '', 'phone' => '']; ?>
        <tr>
          <td class="lead"><a class="row" href="/orders/<?= T::e($o->orderId) ?>"><?= T::e($o->pancakeOrderId ?? $o->orderId) ?></a>
            <?php if ($o->waybillNo !== null): ?><div class="muted tiny">J&amp;T <?= T::e($o->waybillNo) ?></div><?php endif; ?></td>
          <td data-label="Customer"><?= T::e(trim($c['name']) !== '' ? $c['name'] : 'No name on record') ?> <span class="muted tiny"><?= T::e($c['phone']) ?></span>
            <?php if (!empty($c['priority'])): ?><span class="prio" title="Priority customer"><?= T::icon('star') ?>Priority</span><?php endif; ?>
            <div class="muted tiny"><?= T::e($o->shortAddress()) ?></div></td>
          <td data-label="Store"><?= isset($result['storeNames'][$o->orderId]) ? T::e($result['storeNames'][$o->orderId]) : '<span class="muted">—</span>' ?></td>
          <td data-label="Status"><span class="chip <?= T::statusTone($o->lifecycleState) ?>"><?= T::e(T::status($o->lifecycleState)) ?></span></td>
          <td data-label="Risk"><?= T::risk($o->riskLevel) ?></td>
          <td data-label="To collect" style="white-space:nowrap"><?= T::e($o->totalPayable()) ?></td>
          <td data-label="Placed" class="muted small" style="white-space:nowrap"><?= T::e(T::time($o->createdAtMillis)) ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
    <div class="pager">
      <span class="muted small"><?= (int) $result['total'] ?> order<?= $result['total'] === 1 ? '' : 's' ?> · page <?= (int) $query->page ?> of <?= $pages ?></span>
      <span class="row-gap">
        <?php if ($query->page > 1): ?><a class="btn small" href="<?= T::e($query->link(['page' => $query->page - 1])) ?>">← Previous</a><?php endif; ?>
        <?php if ($query->page < $pages): ?><a class="btn small" href="<?= T::e($query->link(['page' => $query->page + 1])) ?>">Next →</a><?php endif; ?>
      </span>
    </div>
  <?php endif; ?>
</div>
