<?php use Rts\Infrastructure\Http\Template as T;
use Rts\Domain\Template\TemplateCategory;
$canEdit = $canEdit ?? (isset($staffRole) && $staffRole->canConfigure());
$on = array_values(array_filter($templates, static fn ($t): bool => $t->enabled));
$off = array_values(array_filter($templates, static fn ($t): bool => !$t->enabled));
$sentBy = static function ($t) use ($usedBy): string {
    if ($t->category === TemplateCategory::ORDER_REVIEW) {
        return 'the “Ask customer to confirm” button on an order';
    }
    $list = array_merge($usedBy[$t->templateId] ?? [], $t->category === TemplateCategory::CUSTOM ? [] : ($usedBy['cat:' . $t->category->value] ?? []));
    if ($list === []) {
        return '';
    }

    return implode(', ', array_map(static fn ($a): string => '“' . $a->name . '”' . ($a->enabled ? '' : ' (off)'), $list));
};
$card = static function ($t) use ($previews, $canEdit, $sentBy): void {
    $p = $previews[$t->templateId] ?? null;
    $by = $sentBy($t);
    $custom = $t->category === TemplateCategory::CUSTOM; ?>
    <section class="card tpl-card <?= $t->enabled ? 'is-on' : 'is-off' ?>">
      <div class="tpl-head">
        <div class="tpl-title">
          <strong><?= T::e($t->name) ?></strong>
          <span class="muted tiny"><?= $by !== '' ? 'Sent by ' . T::e($by) : ($custom ? 'Not sent yet: make an automation that uses it' : 'Nothing sends it right now') ?></span>
        </div>
        <?= T::toggle($t->enabled, '/templates/' . rawurlencode($t->templateId), ['enabled' => $t->enabled ? '0' : '1'], $t->name, $canEdit) ?>
      </div>
      <?php if ($p !== null && $p['ok']): ?>
        <div class="bubble out" style="max-width:100%"><?= T::e($p['body']) ?><div class="meta">Example with a sample order · <?= (int) $p['segments'] ?> SMS part(s)</div></div>
      <?php endif; ?>
      <div class="auto-meta muted tiny">
        <span>Last edited by <?= T::e(preg_replace('/^staff:/', '', $t->updatedBy)) ?></span>
        <?php if ($canEdit): ?><a href="/templates/<?= T::e(rawurlencode($t->templateId)) ?>"><?= T::icon('edit') ?>Edit wording</a><?php endif; ?>
      </div>
      <?php if ($canEdit && $custom): ?>
        <details class="more"><summary>Remove this text</summary><div>
          <form method="post" action="/templates/<?= T::e(rawurlencode($t->templateId)) ?>/delete"><?= T::csrf() ?>
            <label class="check"><input type="checkbox" name="confirm" value="yes"> Remove “<?= T::e($t->name) ?>”. Texts already sent are kept.</label>
            <div style="margin-top:8px"><button class="btn small danger" type="submit">Remove text</button></div></form>
        </div></details>
      <?php endif; ?>
    </section>
<?php }; ?>
<div class="page-head row-gap">
  <h1 style="flex:1">SMS templates</h1>
  <?php if ($canEdit): ?><a class="btn primary" href="/templates?new=1#new-text"><?= T::icon('plus') ?>New text</a><?php endif; ?>
</div>

<?php if ($canEdit): ?>
<details class="card new-card" id="new-text" <?= $draft['open'] ? 'open' : '' ?>>
  <summary><?= T::icon('plus') ?> New text</summary>
  <div class="grid2" style="margin-top:12px">
    <form method="post" action="/templates/new">
      <?= T::csrf() ?>
      <label class="field" for="nt-name">Name</label>
      <input id="nt-name" type="text" name="name" maxlength="60" required value="<?= T::e($draft['name']) ?>" placeholder="e.g. Out for delivery reminder">
      <label class="field" for="nt-lang" style="margin-top:10px">Language</label>
      <select id="nt-lang" name="language">
        <option value="fil-PH" <?= $draft['language'] === 'fil-PH' ? 'selected' : '' ?>>Filipino / Taglish</option>
        <option value="en-PH" <?= $draft['language'] === 'en-PH' ? 'selected' : '' ?>>English</option>
      </select>
      <label class="field" for="nt-body" style="margin-top:10px">Wording</label>
      <textarea id="nt-body" name="body" rows="6" required><?= T::e($draft['body']) ?></textarea>
      <p class="muted tiny" style="margin-top:6px">Start with <code>{{store_name}}</code>. No links or web addresses. Up to 480 characters after filling in.</p>
      <label class="check" style="margin:6px 0 12px"><input type="checkbox" name="enabled" value="1" <?= $draft['enabled'] ? 'checked' : '' ?>> On</label>
      <div class="row-gap">
        <button class="btn" type="submit" name="do" value="preview">Check preview</button>
        <button class="btn primary" type="submit" name="do" value="save">Add text</button>
      </div>
    </form>
    <div>
      <?php if ($draftPreview !== null): ?>
        <h2>Preview</h2>
        <?php if ($draftPreview['ok']): ?>
          <div class="bubble out" style="max-width:100%"><?= T::e($draftPreview['body']) ?><div class="meta"><?= mb_strlen($draftPreview['body']) ?> characters · <?= (int) $draftPreview['segments'] ?> SMS part(s)</div></div>
        <?php else: ?>
          <div class="flash err"><?= T::e($draftPreview['message']) ?></div>
        <?php endif; ?>
      <?php endif; ?>
      <h2>Variables you can use</h2>
      <ul class="reasons small">
        <?php foreach ($variables as $name => $what): ?><li><code>{{<?= T::e($name) ?>}}</code> <span class="muted"><?= T::e($what) ?></span></li><?php endforeach; ?>
      </ul>
      <p class="muted tiny">A new text is sent only by an automation that uses it. Make one under Automations.</p>
    </div>
  </div>
</details>
<?php endif; ?>

<?php if ($templates === []): ?>
  <div class="card"><div class="empty">No templates stored. Run <code>php bin/console install</code>.</div></div>
<?php else: ?>
  <h2 class="sub-title">On · <?= count($on) ?></h2>
  <?php if ($on === []): ?><div class="card"><div class="empty">No text is on. Customers get no texts.</div></div><?php endif; ?>
  <div class="auto-list"><?php foreach ($on as $t) { $card($t); } ?></div>
  <h2 class="sub-title">Off · <?= count($off) ?></h2>
  <?php if ($off === []): ?><div class="card"><div class="empty">Every text is on.</div></div><?php endif; ?>
  <div class="auto-list"><?php foreach ($off as $t) { $card($t); } ?></div>
<?php endif; ?>
