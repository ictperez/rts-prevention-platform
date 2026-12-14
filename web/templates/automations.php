<?php use Rts\Infrastructure\Http\Template as T;
use Rts\Application\AutomationRules as R;
$outcomeWords = ['SUCCESS' => ['Done', 'ok'], 'PARTIAL' => ['Partly done', 'warm'], 'FAILED' => ['Failed', 'bad'], 'SKIPPED_DUPLICATE' => ['Already done', 'mute'], 'SKIPPED_CONDITIONS' => ['Skipped: a rule did not match', 'mute'], 'SKIPPED_RATE_LIMIT' => ['Held: too many at once', 'warm'], 'DRY_RUN' => ['Test only', 'info']];
$names = [];
foreach ($automations as $a) { $names[$a->automationId] = $a->name; }
?>
<div class="page-head">
  <div>
    <h1>Automations</h1>
  </div>
</div>

<?php if ($automations === []): ?>
  <div class="card"><div class="empty">No automations stored. Run <code>php bin/console install</code>.</div></div>
<?php else: ?>
  <div class="auto-list">
  <?php foreach ($automations as $a):
      $c = $counts[$a->automationId] ?? [];
      $done = ($c['SUCCESS'] ?? 0) + ($c['PARTIAL'] ?? 0);
      $skipped = ($c['SKIPPED_CONDITIONS'] ?? 0) + ($c['SKIPPED_DUPLICATE'] ?? 0);
      $extra = array_values(array_filter($a->conditions, [R::class, 'isEditable'])); ?>
    <section class="card auto-card <?= $a->enabled ? 'is-on' : 'is-off' ?>">
      <div class="auto-flow">
        <span class="switch-icon"><?= T::icon('zap') ?></span>
        <div class="auto-main">
          <div class="auto-when"><span class="muted tiny">When</span> <?= T::e(R::when($a->trigger)) ?></div>
          <div class="auto-then"><?= T::icon('arrow') ?>
            <?php foreach ($a->actions as $i => $action): ?><?= $i > 0 ? ', then ' : '' ?><?= T::e(R::describeAction($action, $templateNames)) ?><?php endforeach; ?></div>
          <?php if ($extra !== []): ?>
            <div class="auto-rules"><?php foreach ($extra as $cond): ?><span class="chip teal"><?= T::e(R::describe($cond, $storeNames)) ?></span><?php endforeach; ?></div>
          <?php endif; ?>
        </div>
        <div class="auto-side">
          <span class="state-pill <?= $a->enabled ? 'on' : 'off' ?>"><?= $a->enabled ? 'On' : 'Off' ?></span>
          <span class="muted tiny"><?= $done ?> done · <?= $skipped ?> skipped · 30 days</span>
        </div>
      </div>
      <div class="auto-actions">
        <?php if ($canEdit): ?>
          <form method="post" action="/automations/<?= T::e(rawurlencode($a->automationId)) ?>"><?= T::csrf() ?>
            <input type="hidden" name="back" value="/automations">
            <input type="hidden" name="enabled" value="<?= $a->enabled ? '0' : '1' ?>">
            <button class="btn small <?= $a->enabled ? '' : 'good' ?>" type="submit"><?= T::icon('power') ?><?= $a->enabled ? 'Switch off' : 'Switch on' ?></button>
          </form>
        <?php endif; ?>
        <a class="btn small" href="/automations/<?= T::e(rawurlencode($a->automationId)) ?>"><?= T::icon($canEdit ? 'edit' : 'arrow') ?><?= $canEdit ? 'Rules and test' : 'Details' ?></a>
      </div>
    </section>
  <?php endforeach; ?>
  </div>
<?php endif; ?>

<section class="card flush">
  <div class="card-top pad"><h2>Recent runs</h2></div>
  <?php if ($runs === []): ?>
    <div class="empty">No runs recorded yet.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>When</th><th>Automation</th><th>Order</th><th>What happened</th></tr>
      <?php foreach ($runs as $run): [$word, $tone] = $outcomeWords[$run->outcome->value] ?? [T::words($run->outcome->value), 'mute']; ?>
        <tr>
          <td class="lead muted small" style="white-space:nowrap"><?= T::e(T::time($run->startedAtMillis)) ?></td>
          <td data-label="Automation"><?= T::e($names[$run->automationId] ?? $run->automationId) ?></td>
          <td data-label="Order"><a class="row" href="/orders/<?= T::e($run->orderId) ?>"><?= T::e($run->orderId) ?></a></td>
          <td data-label="What happened"><span class="chip <?= $tone ?>"><?= T::e($word) ?></span>
            <?php if ($run->error !== '' && $run->outcome->value === 'FAILED'): ?><div class="muted tiny"><?= T::e(mb_strimwidth($run->error, 0, 120, '…')) ?></div><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</section>
