<?php use Rts\Infrastructure\Http\Template as T;
$canEdit = isset($staffRole) && $staffRole->canConfigure(); ?>
<div class="page-head">
  <div>
    <span class="eyebrow">Setup</span>
    <h1>SMS templates</h1>
  </div>
  <p class="sub">The wording customers receive, one template per order status. Each edit is saved as a new version, so a text sent last month can still be explained.
    <?= $canEdit ? '' : 'Supervisors and admins can edit.' ?></p>
</div>

<?php if ($templates === []): ?>
  <div class="card"><div class="empty">No templates stored. Run <code>php bin/console install</code>.</div></div>
<?php else: ?>
  <?php foreach ($templates as $t): $p = $previews[$t->templateId] ?? null; ?>
    <div class="card">
      <div class="row-gap">
        <strong style="font-size:16px"><?= T::e($t->name) ?></strong>
        <span class="chip <?= $t->enabled ? 'ok' : 'mute' ?>" title="<?= $t->enabled ? 'Sent when its status is reached' : 'Never sent' ?>"><?= $t->enabled ? 'On' : 'Off' ?></span>
        <span class="muted tiny">v<?= (int) $t->version ?> · <?= T::e($t->language) ?> · <?= T::e($t->category->value) ?>
          · edited by <?= T::e($t->updatedBy) ?></span>
        <?php if ($canEdit): ?><a class="btn small" style="margin-left:auto" href="/templates/<?= T::e($t->templateId) ?>"><?= T::icon('edit') ?>Edit wording</a><?php endif; ?>
      </div>
      <p class="muted small" style="margin:6px 0"><?= T::e($t->description) ?></p>
      <?php if ($p !== null && $p['ok']): ?>
        <div class="bubble out" style="max-width:100%"><?= T::e($p['body']) ?><div class="meta">Example with a sample order · <?= (int) $p['segments'] ?> SMS part(s)</div></div>
      <?php endif; ?>
      <details class="more"><summary>Template text and variables</summary>
        <div>
          <div class="mono" style="white-space:pre-wrap"><?= T::e($t->body) ?></div>
          <p class="muted small" style="margin:8px 0 0">Variables: <code><?= T::e(implode('</code>, <code>', $t->requiredVariableNames())) ?></code><br>
            Reply it invites: <code><?= T::e($t->expectedReplyContext->value) ?></code><br>
            Purpose: <?= T::e($t->category->rtsPurpose()) ?></p>
        </div>
      </details>
    </div>
  <?php endforeach; ?>
<?php endif; ?>
