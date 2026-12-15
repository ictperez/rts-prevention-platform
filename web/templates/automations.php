<?php use Rts\Infrastructure\Http\Template as T;
use Rts\Application\AutomationRules as R;
use Rts\Domain\Inbound\KeywordMeaning;
$outcomeWords = ['SUCCESS' => ['Done', 'ok'], 'PARTIAL' => ['Partly done', 'warm'], 'FAILED' => ['Failed', 'bad'], 'SKIPPED_DUPLICATE' => ['Already done', 'mute'], 'SKIPPED_CONDITIONS' => ['Skipped: a rule did not match', 'mute'], 'SKIPPED_RATE_LIMIT' => ['Held: too many at once', 'warm'], 'DRY_RUN' => ['Test only', 'info']];
$names = [];
foreach ($automations as $a) { $names[$a->automationId] = $a->name; }
?>
<div class="page-head row-gap">
  <h1 style="flex:1">Automations</h1>
  <?php if ($canEdit): ?><a class="btn primary" href="/automations?new=1#new-automation"><?= T::icon('plus') ?>New automation</a><?php endif; ?>
</div>

<?php if ($canEdit):
  $sendable = array_values(array_filter($templates, static fn ($t): bool => $t->expectedReplyContext->value === 'NONE')); ?>
<details class="card new-card" id="new-automation" <?= $openNew ? 'open' : '' ?>>
  <summary><?= T::icon('plus') ?> New automation</summary>
  <form method="post" action="/automations/new" style="margin-top:12px">
    <?= T::csrf() ?>
    <div class="grid2">
      <div>
        <label class="field" for="na-name">Name</label>
        <input id="na-name" type="text" name="name" maxlength="60" required placeholder="e.g. Delivered thank-you">
      </div>
      <div>
        <label class="field" for="na-when">When</label>
        <select id="na-when" name="trigger">
          <?php foreach ($creatable as $tr): ?><option value="<?= T::e($tr) ?>"><?= T::e(R::WHEN[$tr] ?? $tr) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="field" for="na-text">Send this text</label>
        <select id="na-text" name="template_id">
          <?php foreach ($sendable as $t): ?><option value="<?= T::e($t->templateId) ?>"><?= T::e($t->name) ?><?= $t->enabled ? '' : ' (off)' ?></option><?php endforeach; ?>
        </select>
      </div>
      <div style="align-self:end">
        <label class="check"><input type="checkbox" name="enabled" value="1" checked> On</label>
      </div>
    </div>
    <p class="muted tiny" style="margin:10px 0">Every automation keeps the platform's own rules: never to a customer who asked us to stop, and after the first text only to orders that got it. Test mode or Live still decides who receives it. Add more rules and try it on an order on the next page. To write a new text first, use <a href="/templates?new=1#new-text">New text</a> under SMS templates.</p>
    <button class="btn primary" type="submit">Create automation</button>
  </form>
</details>
<?php endif; ?>

<?php if ($automations === []): ?>
  <div class="card"><div class="empty">No automations stored. Run <code>php bin/console install</code>.</div></div>
<?php else:
  $groups = ['On' => array_values(array_filter($automations, static fn ($a): bool => $a->enabled)), 'Off' => array_values(array_filter($automations, static fn ($a): bool => !$a->enabled))];
  foreach ($groups as $label => $list): ?>
  <h2 class="sub-title"><?= $label ?> · <?= count($list) ?></h2>
  <?php if ($list === []): ?><div class="card"><div class="empty"><?= $label === 'On' ? 'No automation is on. Nothing is sent on its own.' : 'Every automation is on.' ?></div></div><?php endif; ?>
  <div class="auto-list">
  <?php foreach ($list as $a):
      $c = $counts[$a->automationId] ?? [];
      $done = ($c['SUCCESS'] ?? 0) + ($c['PARTIAL'] ?? 0);
      $skipped = ($c['SKIPPED_CONDITIONS'] ?? 0) + ($c['SKIPPED_DUPLICATE'] ?? 0);
      $extra = array_values(array_filter($a->conditions, [R::class, 'isEditable'])); ?>
    <section class="card auto-card <?= $a->enabled ? 'is-on' : 'is-off' ?>">
      <span class="switch-icon"><?= T::icon('zap') ?></span>
      <div class="auto-main">
        <div class="auto-name muted tiny"><?= T::e($a->name) ?></div>
        <div class="auto-when"><span class="muted tiny">When</span> <?= T::e(R::when($a->trigger)) ?></div>
        <div class="auto-then"><?= T::icon('arrow') ?>
          <span><?php foreach ($a->actions as $i => $action): ?><?= $i > 0 ? ', then ' : '' ?><?= T::e(R::describeAction($action, $templateNames)) ?><?php endforeach; ?></span></div>
        <?php if ($extra !== []): ?>
          <div class="auto-rules"><?php foreach ($extra as $cond): ?><span class="chip teal"><?= T::e(R::describe($cond, $storeNames)) ?></span><?php endforeach; ?></div>
        <?php endif; ?>
        <div class="auto-meta muted tiny">
          <span><?= $done ?> done · <?= $skipped ?> skipped in 30 days</span>
          <a href="/automations/<?= T::e(rawurlencode($a->automationId)) ?>"><?= $canEdit ? 'Rules and test' : 'Details' ?> <?= T::icon('arrow') ?></a>
        </div>
        <?php if ($canEdit): ?>
          <details class="more"><summary>Remove</summary><div>
            <form method="post" action="/automations/<?= T::e(rawurlencode($a->automationId)) ?>/delete"><?= T::csrf() ?>
              <label class="check"><input type="checkbox" name="confirm" value="yes"> Move “<?= T::e($a->name) ?>” to the recycle bin at the bottom of this page. Its past runs stay in the log.</label>
              <div style="margin-top:8px"><button class="btn small danger" type="submit">Move to recycle bin</button></div></form>
          </div></details>
        <?php endif; ?>
      </div>
      <?= T::toggle($a->enabled, '/automations/' . rawurlencode($a->automationId), ['back' => '/automations', 'enabled' => $a->enabled ? '0' : '1'], $a->name, $canEdit) ?>
    </section>
  <?php endforeach; ?>
  </div>
<?php endforeach; endif; ?>


<h2 class="sub-title">Replies · always on</h2>
<section class="card auto-card is-on" style="margin-bottom:16px">
  <span class="switch-icon"><?= T::icon('zap') ?></span>
  <div class="auto-main">
    <div class="auto-name muted tiny">Replies that need no answer</div>
    <div class="auto-when"><span class="muted tiny">When</span> a customer answers an automatic text with only "Ok", "noted", "salamat po", "thank you" or the like (also "k", "oki", "nted", "tnx", "slmt", 👍)</div>
    <div class="auto-then"><?= T::icon('arrow') ?><span>File it as done: not in Needs reply or the to-do. It does not count as confirming the order.</span></div>
    <div class="auto-meta muted tiny"><span>A question ("kailan", "kln", "saan", "pano", "hm", "?") or anything else still goes to Needs reply. So does any new text after "Mark done".</span>
      <span><a href="#keywords">Reply keywords</a> below teach it more words.</span></div>
  </div>
</section>

<section class="card auto-card is-on" style="margin-bottom:16px">
  <span class="switch-icon"><?= T::icon('alert') ?></span>
  <div class="auto-main">
    <div class="auto-name muted tiny">Customer asks to cancel</div>
    <div class="auto-when"><span class="muted tiny">When</span> a customer texts that they want to cancel ("cancel", "ayaw ko na", "huwag na po"…) or that they did not order it</div>
    <div class="auto-then"><?= T::icon('arrow') ?><span>Urgent to-do on the dashboard: <strong>Cancel order … in Pancake POS</strong>, with the order raised to Critical risk.</span></div>
    <div class="auto-meta muted tiny"><span>The platform never cancels in Pancake itself. The to-do clears by itself once the sync reads the order as cancelled, or when someone presses Done on the order. Asked after it shipped: a to-do to call the customer.</span></div>
  </div>
</section>

<?php
$byMeaning = [];
foreach ($keywords as $k) { $byMeaning[$k['meaning']->value][] = $k; } ?>
<h2 class="sub-title" id="keywords">Reply keywords · <?= count($keywords) ?></h2>
<section class="card flush" style="margin-bottom:16px">
  <?php if ($canEdit): ?>
  <div style="padding:18px 18px 6px">
  <form method="post" action="/keywords" class="send-text-pick">
    <?= T::csrf() ?><input type="hidden" name="back" value="/automations">
    <label><span class="field">When a customer replies</span>
      <input type="text" name="phrase" maxlength="60" required placeholder="e.g. sge po, wla p ako, kelan dating"></label>
    <label><span class="field">It means</span>
      <select name="meaning">
        <?php foreach (KeywordMeaning::cases() as $m): ?><option value="<?= T::e($m->value) ?>"><?= T::e($m->label()) ?></option><?php endforeach; ?>
      </select></label>
    <button class="btn primary" type="submit"><?= T::icon('plus') ?>Add keyword</button>
  </form>
  <p class="field-hint">Capitals, accents and stretched letters do not matter. “Yes, the order is correct” and “Stop texting me” count only when they are the whole reply. Built-in words cannot be changed.</p>
  </div>
  <?php endif; ?>
  <?php if ($keywords === []): ?>
    <div class="empty">No words added yet. The platform uses its built-in words.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>Word or phrase</th><th>Means</th><th>Added</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr>
      <?php foreach (KeywordMeaning::cases() as $m): foreach ($byMeaning[$m->value] ?? [] as $k): ?>
        <tr>
          <td class="lead"><strong><?= T::e(mb_strtolower($k['phrase'])) ?></strong></td>
          <td data-label="Means"><span class="chip <?= in_array($m, [KeywordMeaning::OPT_OUT, KeywordMeaning::DID_NOT_ORDER, KeywordMeaning::CANCEL], true) ? 'bad' : ($m === KeywordMeaning::NO_REPLY_NEEDED ? 'ok' : 'info') ?>"><?= T::e($m->label()) ?></span></td>
          <td data-label="Added" class="muted small"><?= T::e(T::time($k['at'])) ?> · <?= T::e($k['by']) ?></td>
          <?php if ($canEdit): ?><td>
            <form method="post" action="/keywords/<?= T::e($k['id']) ?>/remove" class="inline">
              <?= T::csrf() ?><input type="hidden" name="back" value="/automations">
              <button class="btn small" type="submit"><?= T::icon('trash') ?>Remove</button>
            </form></td><?php endif; ?>
        </tr>
      <?php endforeach; endforeach; ?>
    </table></div>
  <?php endif; ?>
</section>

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
          <td data-label="Automation"><?= T::e($names[$run->automationId] ?? 'A removed automation') ?></td>
          <td data-label="Order"><a class="row" href="/orders/<?= T::e($run->orderId) ?>"><?= T::e($run->orderId) ?></a></td>
          <td data-label="What happened"><span class="chip <?= $tone ?>"><?= T::e($word) ?></span>
            <?php if ($run->error !== '' && $run->outcome->value === 'FAILED'): ?><div class="muted tiny"><?= T::e(mb_strimwidth($run->error, 0, 120, '…')) ?></div><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
  <?php endif; ?>
</section>

<?= T::render('recycle_bin', ['entries' => $bin, 'back' => '/automations', 'canEdit' => $canEdit, 'forGood' => (int) ($removed ?? 0), 'restoreAction' => '/automations/restore', 'noun' => 'automation']) ?>
