<?php use Rts\Infrastructure\Http\Template as T;
use Rts\Application\AutomationRules as R;
$a = $automation;
$fixed = array_values(array_filter($a->conditions, static fn ($c): bool => !R::isEditable($c)));
$riskChoices = ['' => 'Any risk', 'NONE' => 'No risk only', 'LOW' => 'Low or no risk', 'MEDIUM' => 'Medium or lower', 'HIGH' => 'High or lower'];
?>
<div class="crumb"><a href="/automations"><?= T::icon('back') ?> Automations</a></div>
<div class="page-head">
  <div>
    <h1><?= T::e($a->name) ?></h1>
    <div class="row-gap head-chips">
      <span class="chip"><?= T::e(R::when($a->trigger)) ?></span>
      <?php foreach ($a->actions as $action): ?><span class="chip teal"><?= T::e(R::describeAction($action, $templateNames)) ?></span><?php endforeach; ?>
    </div>
  </div>
  <?= T::toggle($a->enabled, '/automations/' . rawurlencode($a->automationId), ['back' => '/automations/' . rawurlencode($a->automationId), 'enabled' => $a->enabled ? '0' : '1'], $a->name, $canEdit) ?>
</div>

<div class="grid2">
  <form class="card" method="post" action="/automations/<?= T::e(rawurlencode($a->automationId)) ?>">
    <?= T::csrf() ?>
    <input type="hidden" name="rules" value="1">
    <h2>Rules</h2>
    <p class="muted small">Runs every time: <?= T::e(lcfirst(R::when($a->trigger))) ?>.<?= $a->enabled ? '' : ' It is off now, so it runs on nothing.' ?></p>

    <h3 class="sub-title">Always checked</h3>
    <ul class="rule-list fixed">
      <?php foreach ($fixed as $c): ?><li><?= T::icon('lock') ?><?= T::e(R::describe($c, $storeNames)) ?></li><?php endforeach; ?>
      <?php if ($fixed === []): ?><li class="muted"><?= T::icon('lock') ?>Nothing: it runs for every order.</li><?php endif; ?>
    </ul>

    <h3 class="sub-title">Only when</h3>
    <div class="rule-grid">
      <label class="field" for="min_amount">Amount at least (₱)</label>
      <input id="min_amount" type="text" name="min_amount" inputmode="numeric" value="<?= T::e($form['minAmount']) ?>" placeholder="Any" <?= $canEdit ? '' : 'disabled' ?>>
      <label class="field" for="max_amount">Amount at most (₱)</label>
      <input id="max_amount" type="text" name="max_amount" inputmode="numeric" value="<?= T::e($form['maxAmount']) ?>" placeholder="Any" <?= $canEdit ? '' : 'disabled' ?>>
      <label class="field" for="max_risk">Risk</label>
      <select id="max_risk" name="max_risk" <?= $canEdit ? '' : 'disabled' ?>>
        <?php foreach ($riskChoices as $value => $label): ?><option value="<?= T::e($value) ?>" <?= $form['maxRisk'] === $value ? 'selected' : '' ?>><?= T::e($label) ?></option><?php endforeach; ?>
      </select>
    </div>
    <label class="check" style="margin:12px 0"><input type="checkbox" name="complete_address" value="1" <?= $form['completeAddress'] ? 'checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?>> Only when the address is complete</label>
    <?php if ($stores !== []): ?>
      <fieldset class="store-pick">
        <legend class="field">Stores <span class="muted tiny">(none ticked: every store)</span></legend>
        <?php foreach ($stores as $s): ?>
          <label class="check"><input type="checkbox" name="stores[]" value="<?= T::e($s->storeId) ?>" <?= in_array($s->storeId, $form['stores'], true) ? 'checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?>> <?= T::e($s->name) ?></label>
        <?php endforeach; ?>
      </fieldset>
    <?php endif; ?>
    <?php if ($canEdit): ?>
      <div class="row-gap" style="margin-top:16px">
        <button class="btn primary" type="submit">Save</button>
        <a class="btn" href="/automations">Cancel</a>
      </div>
    <?php endif; ?>
  </form>

  <div>
    <section class="card">
      <h2>Try it on an order</h2>
      <form method="get" action="/automations/<?= T::e(rawurlencode($a->automationId)) ?>" class="row-gap">
        <label class="sr-only" for="test-q">Order number</label>
        <input id="test-q" type="search" name="test" value="<?= T::e($testQuery) ?>" data-suggest="search-suggest" autocomplete="off" placeholder="Order number" style="flex:1 1 160px; width:auto">
        <button class="btn" type="submit">Check</button>
      </form>
      <?php if ($test !== null): ?>
        <?php if (!$test['found']): ?>
          <p class="muted small" style="margin-top:12px">No order with that number or tracking number.</p>
        <?php else: $all = array_reduce($test['results'], static fn (bool $c, $r): bool => $c && $r->passed, true); ?>
          <div class="verdict <?= $all ? 'yes' : 'no' ?>"><?= T::icon($all ? 'check' : 'alert') ?>
            <span>Order <a href="/orders/<?= T::e($test['order']->orderId) ?>"><?= T::e($test['order']->pancakeOrderId ?? $test['order']->orderId) ?></a>
            <?= $all ? 'matches every rule.' : 'does not match every rule.' ?></span></div>
          <ul class="rule-list">
            <?php foreach ($a->conditions as $i => $cond): $r = $test['results'][$i] ?? null; ?>
              <li class="<?= $r !== null && $r->passed ? 'pass' : 'fail' ?>"><?= T::icon($r !== null && $r->passed ? 'check' : 'alert') ?><?= T::e(R::describe($cond, $storeNames)) ?></li>
            <?php endforeach; ?>
          </ul>
          <p class="muted tiny">Nothing is sent when you check. Whether a text then leaves also depends on the safety switches.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>
    <?php if ($canEdit): ?>
      <details class="more card"><summary>Remove this automation</summary><div>
        <form method="post" action="/automations/<?= T::e(rawurlencode($a->automationId)) ?>/delete"><?= T::csrf() ?>
          <label class="check"><input type="checkbox" name="confirm" value="yes"> Remove “<?= T::e($a->name) ?>”.<?= str_starts_with($a->automationId, 'auto_c_') ? '' : ' It is built in: it can be brought back on the Automations page.' ?> Its past runs stay in the log.</label>
          <div style="margin-top:8px"><button class="btn small danger" type="submit">Remove automation</button></div></form>
      </div></details>
    <?php endif; ?>
  </div>
</div>
