<?php use Rts\Infrastructure\Http\Template as T;
$canEdit = isset($staffRole) && $staffRole->canConfigure();
$describe = static function (string $key): string {
    [$field, $value] = array_pad(explode(':', $key, 2), 2, '');
    $label = [
        'order_sources' => 'Order source id', 'order_sources_name' => 'Order source name', 'page_id' => 'Page id',
        'account' => 'Account id', 'account_name' => 'Account / page name', 'ads_source' => 'Ads source',
        'p_utm_source' => 'UTM source', 'p_utm_campaign' => 'UTM campaign',
    ][$field] ?? $field;

    return $label . ': ' . $value;
}; ?>
<div class="page-head">
  <h1>Stores</h1>
  <p class="sub">Each order remembers where Pancake says it came from (page, landing source, account). Link those sources to a store,
    and that store's name starts every text to its customers instead of the default name. Orders can then be filtered and sorted by store.</p>
</div>

<?php if ($canEdit): ?>
<form class="card" method="post" action="/stores">
  <?= T::csrf() ?>
  <h2>Add a store</h2>
  <div class="row-gap">
    <input type="text" name="name" maxlength="40" placeholder="Name as customers should see it, e.g. VELOTIX" style="flex:1 1 240px">
    <button class="btn primary" type="submit">Add store</button>
  </div>
  <p class="muted tiny" style="margin-top:6px">Letters, numbers and spaces. No dots: a name like "shop.ph" would put a web address in every text.</p>
</form>
<?php endif; ?>

<?php foreach ($stores as $s): ?>
  <div class="card">
    <div class="row-gap">
      <strong style="font-size:16px"><?= T::e($s->name) ?></strong>
      <a class="small" href="/orders?store=<?= T::e($s->storeId) ?>">see orders →</a>
      <?php if ($canEdit): ?>
        <form class="inline row-gap" method="post" action="/stores">
          <?= T::csrf() ?><input type="hidden" name="store_id" value="<?= T::e($s->storeId) ?>">
          <input type="text" name="name" value="<?= T::e($s->name) ?>" maxlength="40" style="width:180px;min-height:34px;padding:4px 8px">
          <button class="btn small" type="submit">Rename</button>
        </form>
      <?php endif; ?>
    </div>
    <?php if ($s->sourceKeys === []): ?>
      <p class="muted small" style="margin-top:8px">No source linked yet. Link one from the list below.</p>
    <?php else: ?>
      <ul class="reasons small" style="margin-top:8px">
        <?php foreach ($s->sourceKeys as $key): ?>
          <li><?= T::e($describe($key)) ?> <span class="muted">(<?= (int) ($keyCounts[$key] ?? 0) ?> orders)</span>
            <?php if ($canEdit): ?>
              <form class="inline" method="post" action="/stores/link"><?= T::csrf() ?>
                <input type="hidden" name="key" value="<?= T::e($key) ?>"><input type="hidden" name="store_id" value="">
                <button class="btn small danger" type="submit">Unlink</button></form>
            <?php endif; ?></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($canEdit): ?>
      <details class="more"><summary>Remove this store</summary><div>
        <form method="post" action="/stores/<?= T::e($s->storeId) ?>/delete"><?= T::csrf() ?>
          <label class="check"><input type="checkbox" name="confirm" value="yes"> Remove "<?= T::e($s->name) ?>". Its orders go back to "no store".</label>
          <div style="margin-top:8px"><button class="btn small danger" type="submit">Remove store</button></div></form>
      </div></details>
    <?php endif; ?>
  </div>
<?php endforeach; ?>

<div class="card flush">
  <h2>Sources not linked to a store</h2>
  <p class="muted small" style="padding:0 16px">Most common first. Open one of its orders in Pancake to see which store it is, then link it.</p>
  <?php if ($unassigned === []): ?>
    <div class="empty">Every source seen so far is linked<?= $keyCounts === [] ? ' (no Pancake order has been read since this feature was installed; run the backfill on the server)' : '' ?>.</div>
  <?php else: ?>
    <table class="rtable">
      <tr class="head"><th>Source</th><th>Orders</th><th><?= $canEdit ? 'Link to' : '' ?></th></tr>
      <?php foreach ($unassigned as $u): ?>
        <tr>
          <td class="lead"><?= T::e($describe($u['key'])) ?><div class="muted tiny mono"><?= T::e($u['key']) ?></div></td>
          <td data-label="Orders"><a href="/orders?q=&amp;store=none"><?= (int) $u['orders'] ?></a></td>
          <td>
            <?php if ($canEdit && $stores !== []): ?>
              <form class="row-gap" method="post" action="/stores/link"><?= T::csrf() ?>
                <input type="hidden" name="key" value="<?= T::e($u['key']) ?>">
                <select name="store_id" style="max-width:200px;min-height:34px;padding:4px 8px">
                  <?php foreach ($stores as $s): ?><option value="<?= T::e($s->storeId) ?>"><?= T::e($s->name) ?></option><?php endforeach; ?>
                </select>
                <button class="btn small primary" type="submit">Link</button>
              </form>
            <?php elseif ($canEdit): ?><span class="muted small">Add a store first</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
</div>
