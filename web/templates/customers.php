<?php use Rts\Infrastructure\Http\Template as T;
use Rts\Infrastructure\Persistence\CustomerDirectory as D;
$rows = $list['rows'];
$pages = max(1, (int) ceil($list['total'] / D::PER_PAGE));
$link = static function (array $over) use ($filter, $search): string {
    $qs = http_build_query(array_filter(array_merge(['show' => $filter, 'q' => $search], $over), static fn ($v): bool => $v !== '' && $v !== null && $v !== 1));
    return '/customers' . ($qs === '' ? '' : '?' . $qs);
};
?>
<div class="page-head">
  <div>
    <h1>Customers</h1>
  </div>
</div>

<form method="get" action="/customers" class="filter-row" role="search">
  <?php if ($filter !== ''): ?><input type="hidden" name="show" value="<?= T::e($filter) ?>"><?php endif; ?>
  <span class="search-field"><?= T::icon('search') ?>
    <label class="sr-only" for="cust-q">Find a customer</label>
    <input id="cust-q" type="search" name="q" value="<?= T::e($search) ?>" data-suggest="search-suggest" autocomplete="off" placeholder="Name, or the last 4 digits of the number">
  </span>
  <button class="btn" type="submit">Find</button>
  <?php if ($search !== ''): ?><a class="btn" href="<?= T::e($link(['q' => ''])) ?>">Clear</a><?php endif; ?>
</form>

<nav class="tabs" aria-label="Show">
  <?php foreach (D::FILTERS as $key => $label): ?>
    <a class="<?= $filter === $key ? 'on' : '' ?>" <?= $filter === $key ? 'aria-current="page"' : '' ?> href="<?= T::e($link(['show' => $key])) ?>"><?= T::e($label) ?><span class="n"><?= (int) ($list['counts'][$key] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<div class="card flush">
<?php if ($rows === []): ?>
  <div class="empty"><strong><?= $list['counts'][''] === 0 && $search === '' ? 'No customers yet' : 'Nobody here' ?></strong><?= $list['counts'][''] === 0 && $search === '' ? 'Customers appear with their first order from Pancake.' : 'Try another filter or name.' ?></div>
<?php else: ?>
  <div class="table-wrap"><table class="rtable click">
    <tr class="head"><th>Customer</th><th>Orders</th><th>History</th><th>Last order</th><th>Risk now</th><th>Texts</th></tr>
    <?php foreach ($rows as $c): ?>
      <tr>
        <td class="lead"><a class="row" href="/customers/<?= T::e(rawurlencode($c['id'])) ?>"><?= T::e(trim($c['name']) !== '' ? $c['name'] : 'No name on record') ?></a>
          <?php if ($c['priority']): ?><span class="prio" title="Priority customer"><?= T::icon('star') ?>Priority</span><?php endif; ?>
          <div class="muted tiny"><?= T::e($c['phone']) ?></div></td>
        <td data-label="Orders">
          <?php
            $notYet = $c['open'] === 0 ? '' : ($c['open'] === $c['orders'] ? 'Not delivered yet' : $c['open'] . ' not delivered yet');
            $owed = $c['toCollect'] > 0 ? T::money($c['toCollect'], $c['currency']) . ' to collect' : '';
            $sub = implode(' · ', array_filter([$notYet, $owed]));
          ?>
          <strong><?= (int) $c['orders'] ?> order<?= $c['orders'] === 1 ? '' : 's' ?></strong>
          <?php if ($sub !== ''): ?><div class="muted tiny"><?= T::e($sub) ?></div><?php endif; ?>
        </td>
        <td data-label="History">
          <?php if ($c['delivered'] + $c['returned'] + $c['cancelled'] === 0): ?>
            <span class="muted small">No finished orders yet</span>
          <?php else: ?>
            <span class="history">
              <?php if ($c['delivered'] > 0): ?><span class="h-ok"><?= (int) $c['delivered'] ?> received</span><?php endif; ?>
              <?php if ($c['returned'] > 0): ?><span class="h-bad"><?= (int) $c['returned'] ?> returned</span><?php endif; ?>
              <?php if ($c['cancelled'] > 0): ?><span class="h-mute"><?= (int) $c['cancelled'] ?> cancelled</span><?php endif; ?>
            </span>
            <?php if ($c['collected'] > 0): ?><div class="muted tiny"><?= T::e(T::money($c['collected'], $c['currency'])) ?> paid in total</div><?php endif; ?>
          <?php endif; ?>
        </td>
        <td data-label="Last order" class="small"><?= $c['lastOrderAt'] === null ? '<span class="muted">—</span>' : T::e(T::ago($c['lastOrderAt'], $now)) ?></td>
        <td data-label="Risk now"><?= $c['open'] > 0 ? T::risk(\Rts\Domain\Order\RiskLevel::from($c['riskNow'])) : '<span class="muted">—</span>' ?></td>
        <td data-label="Texts"><?= $c['suppressed'] ? '<span class="chip bad">Not texted</span>' : '<span class="chip ok">Can be texted</span>' ?></td>
      </tr>
    <?php endforeach; ?>
  </table></div>
  <?php if ($pages > 1): ?>
    <div class="pager">
      <span class="muted small"><?= (int) $list['total'] ?> customers · page <?= (int) $page ?> of <?= $pages ?></span>
      <span class="row-gap">
        <?php if ($page > 1): ?><a class="btn small" href="<?= T::e($link(['page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="btn small" href="<?= T::e($link(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
      </span>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>
