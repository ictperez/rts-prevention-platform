<?php
/**
 * The recycle bin for texts or automations (owner, 2026-12-15). Shown at the
 * bottom of SMS templates and Automations.
 *
 * @var list<array<string,mixed>> $entries
 * @var string $back
 * @var bool $canEdit
 * @var int $forGood built-in ones deleted for good
 * @var string $restoreAction
 * @var string $noun "text" or "automation"
 */
use Rts\Infrastructure\Http\Template as T;
?>
<section class="card flush bin-card" id="recycle-bin">
  <div class="card-top pad"><h2><?= T::icon('trash') ?> Recycle bin · <?= count($entries) ?></h2></div>
  <?php if ($entries === []): ?>
    <div class="empty">Nothing here. A removed <?= T::e($noun) ?> waits here until you restore it or delete it for good.</div>
  <?php else: ?>
    <table class="rtable bin-table">
      <tr class="head"><th>Removed</th><th>Name</th><th>By</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr>
      <?php foreach ($entries as $e): ?>
        <tr>
          <td data-label="Removed" class="muted small"><?= T::e(T::time($e['removedAt'])) ?></td>
          <td data-label="Name"><strong><?= T::e($e['name']) ?></strong>
            <?php if ($e['kind'] === 'TEXT' && $e['automations'] > 0): ?><div class="muted tiny">with <?= (int) $e['automations'] ?> switched-off automation<?= $e['automations'] === 1 ? '' : 's' ?> that sent it</div><?php endif; ?></td>
          <td data-label="By" class="muted small"><?= T::e($e['removedBy']) ?></td>
          <?php if ($canEdit): ?>
          <td class="bin-actions">
            <form method="post" action="/recycle-bin/<?= T::e(rawurlencode($e['binId'])) ?>/restore"><?= T::csrf() ?>
              <input type="hidden" name="back" value="<?= T::e($back) ?>">
              <button class="btn small" type="submit">Restore</button></form>
            <details class="more"><summary>Delete for good</summary><div>
              <form method="post" action="/recycle-bin/<?= T::e(rawurlencode($e['binId'])) ?>/delete"><?= T::csrf() ?>
                <input type="hidden" name="back" value="<?= T::e($back) ?>">
                <label class="check"><input type="checkbox" name="confirm" value="yes"> Delete “<?= T::e($e['name']) ?>” for good. This cannot be undone.</label>
                <div style="margin-top:8px"><button class="btn small danger" type="submit">Delete for good</button></div></form>
            </div></details>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <?php if ($canEdit && $forGood > 0): ?>
    <form class="pad row-gap bin-foot" method="post" action="<?= T::e($restoreAction) ?>"><?= T::csrf() ?>
      <span class="muted small" style="flex:1"><?= $forGood ?> built-in <?= T::e($noun) ?><?= $forGood === 1 ? '' : 's' ?> deleted for good.</span>
      <button class="btn small" type="submit">Bring back as first shipped</button>
    </form>
  <?php endif; ?>
</section>
