<?php use Rts\Infrastructure\Http\Template as T;
/** @var array{on:bool,chosen:?bool,delivered:int} $priority */
$action = '/customers/' . rawurlencode($customerId) . '/priority';
$why = match (true) {
    $priority['chosen'] !== null => 'set by staff',
    $priority['delivered'] > 0 => 'automatic: ' . $priority['delivered'] . ' delivered order' . ($priority['delivered'] === 1 ? '' : 's'),
    default => 'automatic: no delivered order yet',
}; ?>
<div class="prio-box">
  <span class="prio-label"><?= T::icon('star') ?>Priority</span>
  <?= T::toggle($priority['on'], $action, ['choice' => $priority['on'] ? 'off' : 'on', 'back' => $back], 'Priority customer', $canAct) ?>
  <span class="muted tiny"><?= T::e($why) ?></span>
  <?php if ($canAct && $priority['chosen'] !== null): ?>
    <form class="inline" method="post" action="<?= T::e($action) ?>"><?= T::csrf() ?>
      <input type="hidden" name="choice" value="auto"><input type="hidden" name="back" value="<?= T::e($back) ?>">
      <button class="linkish tiny" type="submit">Use automatic</button></form>
  <?php endif; ?>
</div>
