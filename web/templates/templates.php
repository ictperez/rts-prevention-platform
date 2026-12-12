<?php use Rts\Infrastructure\Http\Template as T; ?>
<h1>SMS templates</h1>
<p class="sub">Templates are data, not code — edited as records so a message can change without a deploy,
   and versioned so a message sent months ago can still be explained.</p>

<div class="card">
<?php if ($templates === []): ?>
  <p class="muted">No templates stored. Run <code>php bin/console install</code>.</p>
<?php else: ?>
  <?php foreach ($templates as $t): ?>
    <div style="border-bottom:1px solid var(--line); padding-bottom:14px; margin-bottom:14px">
      <div>
        <strong><?= T::e($t->name) ?></strong>
        <span class="pill <?= $t->enabled ? 'r-LOW' : 'r-HIGH' ?>"><?= $t->enabled ? 'enabled' : 'DISABLED' ?></span>
        <span class="muted">v<?= (int) $t->version ?> · <?= T::e($t->language) ?> ·
          <?= T::e($t->category->value) ?> · <?= T::e($t->messageClass->value) ?></span>
      </div>
      <p class="muted" style="margin:6px 0"><?= T::e($t->description) ?></p>
      <p style="background:#f2f4f7;padding:10px;border-radius:6px;font-size:13px"><?= T::e($t->body) ?></p>
      <p class="muted" style="font-size:13px">
        Required: <code><?= T::e(implode('</code>, <code>', $t->requiredVariableNames())) ?></code><br>
        Invites: <code><?= T::e($t->expectedReplyContext->value) ?></code> —
        what makes a later "yes" resolvable to a meaning.<br>
        RTS purpose: <?= T::e($t->category->rtsPurpose()) ?>
      </p>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
</div>
