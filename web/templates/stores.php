<?php use Rts\Infrastructure\Http\Template as T;
$canEdit = isset($staffRole) && $staffRole->canConfigure();
$canClear = isset($staffRole) && $staffRole->canAdminister();
$clearLink = static fn (string $key): string => '<a class="small danger-link" href="/stores/clear?key=' . T::e(rawurlencode($key)) . '">Clear its orders</a>';
$describe = static fn (string $key): string => T::source($key); ?>
<div class="page-head">
  <div>
    <h1>Stores</h1>
  </div>
</div>

<details class="help-box" <?= $stores === [] ? 'open' : '' ?>>
  <summary><?= T::icon('store') ?> How to set up stores (2 steps)</summary>
  <ol class="steps" style="margin-top:8px">
    <li><strong>Add a store</strong> for each brand, with the name customers should see in texts.</li>
    <li>Under <strong>Pages not linked to a store</strong>, pick the store each page sells for and press <strong>Link</strong>. New orders from that page get the store on their own.</li>
  </ol>
</details>

<?php if ($canEdit): ?>
<form class="card" method="post" action="/stores">
  <?= T::csrf() ?>
  <h2>Add a store</h2>
  <div class="row-gap">
    <input type="text" name="name" maxlength="40" required aria-label="Store name" placeholder="e.g. VELOTIX" style="flex:1 1 240px">
    <button class="btn primary" type="submit">Add store</button>
  </div>
  <p class="muted tiny" style="margin-top:6px">The name customers see at the start of each text. Letters, numbers and spaces. No dots: a name like "shop.ph" would put a web address in every text.</p>
</form>
<?php endif; ?>

<?php foreach ($stores as $s): ?>
  <div class="card">
    <div class="row-gap">
      <strong style="font-size:16px"><?= T::e($s->name) ?></strong>
      <a class="small" href="/orders?store=<?= T::e($s->storeId) ?>">See its orders →</a>
      <?php if ($canEdit): ?>
        <form class="inline row-gap" method="post" action="/stores">
          <?= T::csrf() ?><input type="hidden" name="store_id" value="<?= T::e($s->storeId) ?>">
          <input type="text" name="name" value="<?= T::e($s->name) ?>" maxlength="40" required aria-label="New name for <?= T::e($s->name) ?>" style="width:180px;min-height:38px;padding:4px 10px">
          <button class="btn small" type="submit">Rename</button>
        </form>
      <?php endif; ?>
    </div>
    <div class="private-row">
      <div>
        <strong class="small">Hide product names in texts</strong>
        <p class="muted tiny"><?= $s->hideItems
          ? 'Texts say "1 item" or "2 items" instead of the product. Staff screens still show it.'
          : 'Texts name the product. Switch on for products a customer may not want named on their phone.' ?></p>
      </div>
      <?= T::toggle($s->hideItems, '/stores/' . rawurlencode($s->storeId) . '/private', ['hide' => $s->hideItems ? '0' : '1'], 'Hide product names in ' . $s->name . ' texts', $canEdit) ?>
    </div>
    <?php if ($s->sourceKeys === []): ?>
      <p class="muted small" style="margin-top:8px">No page linked yet. Link one from the list below.</p>
    <?php else: ?>
      <ul class="reasons small" style="margin-top:8px">
        <?php foreach ($s->sourceKeys as $key): ?>
          <li><?= T::e($describe($key)) ?> <span class="muted">(<?= $n = (int) ($keyCounts[$key] ?? 0) ?> order<?= $n === 1 ? '' : 's' ?>)</span>
            <?php if ($canEdit): ?>
              <form class="inline" method="post" action="/stores/link"><?= T::csrf() ?>
                <input type="hidden" name="key" value="<?= T::e($key) ?>"><input type="hidden" name="store_id" value="">
                <button class="btn small danger" type="submit">Unlink</button></form>
            <?php endif; ?>
            <?php if ($canClear): ?><?= $clearLink($key) ?><?php endif; ?></li>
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
  <h2>Pages not linked to a store</h2>
  <p class="muted small">Most orders first. Pick the store each page sells for, then press Link.<?= $canClear ? ' A checkout name that is no longer used can have its orders cleared from here.' : '' ?></p>
  <?php if ($unassigned === []): ?>
    <div class="empty"><strong>All linked</strong>Every page seen so far is linked to a store<?= $keyCounts === [] ? ' (no page names yet: run the store backfill on the server once)' : '' ?>.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>Page / account</th><th>Orders</th><th><?= $canEdit ? 'Link to' : '' ?></th></tr>
      <?php foreach ($unassigned as $u): ?>
        <tr>
          <td class="lead"><?= T::e($describe($u['key'])) ?></td>
          <td data-label="Orders"><a href="/orders?q=&amp;store=none"><?= (int) $u['orders'] ?></a></td>
          <td>
            <?php if ($canEdit && $stores !== []): ?>
              <form class="row-gap" method="post" action="/stores/link"><?= T::csrf() ?>
                <input type="hidden" name="key" value="<?= T::e($u['key']) ?>">
                <select name="store_id" aria-label="Store for this page" style="max-width:220px;min-height:38px;padding:4px 10px">
                  <?php foreach ($stores as $s): ?><option value="<?= T::e($s->storeId) ?>"><?= T::e($s->name) ?></option><?php endforeach; ?>
                </select>
                <button class="btn small primary" type="submit">Link</button>
              </form>
            <?php elseif ($canEdit): ?><span class="muted small">Add a store first</span><?php endif; ?>
            <?php if ($canClear): ?><div style="margin-top:6px"><?= $clearLink($u['key']) ?></div><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</div>
