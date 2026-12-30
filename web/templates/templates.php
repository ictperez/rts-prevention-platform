<?php use Rts\Infrastructure\Http\Template as T;
use Rts\Domain\Template\TemplateCategory;
use Rts\Domain\Template\TextLanguage as L;
$canEdit = $canEdit ?? (isset($staffRole) && $staffRole->canConfigure());
$on = array_values(array_filter($groups, static fn ($g): bool => $g['enabled']));
$off = array_values(array_filter($groups, static fn ($g): bool => !$g['enabled']));
// Which areas get each wording, as switched below.
$where = [];
foreach (L::ALL as $lang => $label) {
    $list = array_keys(array_filter($areas, static fn (string $l): bool => $l === $lang));
    $where[$lang] = $list === [] ? 'no area' : implode(' and ', $list);
}
$card = static function (array $g) use ($canEdit, $where): void {
    $first = $g['first'];
    $custom = $g['category'] === TemplateCategory::CUSTOM;
    $by = $g['category']->sentByButton() !== null
        ? 'the “' . $g['category']->sentByButton() . '” button on an order'
        : implode(', ', array_map(static fn (string $n): string => '“' . $n . '”', $g['usedBy']));
    $both = count($g['wordings']) === 2; ?>
    <section class="card tpl-card <?= $g['enabled'] ? 'is-on' : 'is-off' ?>">
      <div class="tpl-head">
        <div class="tpl-title">
          <strong><?= T::e($g['name']) ?></strong>
          <span class="muted tiny"><?= $by !== '' ? 'Sent by ' . T::e($by) : ($custom ? 'Not sent yet: make an automation that uses it' : 'Nothing sends it right now') ?></span>
        </div>
        <?= T::toggle($g['enabled'], '/templates/' . rawurlencode($first->templateId), ['enabled' => $g['enabled'] ? '0' : '1'], $g['name'], $canEdit) ?>
      </div>
      <div class="wordings">
        <?php foreach (L::ALL as $lang => $label): $t = $g['wordings'][$lang] ?? null; $p = $g['previews'][$lang] ?? null; ?>
          <div class="wording">
            <div class="wording-head"><strong class="small"><?= T::e($label) ?></strong> <span class="muted tiny"><?= T::e($where[$lang]) ?></span></div>
            <?php if ($t === null): ?>
              <div class="empty small" style="padding:10px 0">No <?= T::e($label) ?> wording: customers in the <?= T::e($where[$lang]) ?> get the <?= T::e(L::label(L::other($lang))) ?> one.</div>
              <?php if ($canEdit): ?><a class="small" href="/templates/<?= T::e(rawurlencode($first->templateId)) ?>?add=<?= T::e($lang) ?>"><?= T::icon('plus') ?>Add <?= T::e($label) ?> wording</a><?php endif; ?>
            <?php else: ?>
              <?php if ($p !== null && $p['ok']): ?>
                <div class="bubble out" style="max-width:100%"><div class="sms"><?= T::e($p['body']) ?></div><div class="meta">Example with a sample order · <?= (int) $p['segments'] ?> SMS part(s)</div></div>
              <?php elseif ($p !== null): ?>
                <div class="flash err small"><?= T::e($p['message']) ?></div>
              <?php endif; ?>
              <div class="auto-meta muted tiny">
                <span>Last edited by <?= T::e(preg_replace('/^staff:/', '', $t->updatedBy)) ?></span>
                <?php if ($canEdit): ?><a href="/templates/<?= T::e(rawurlencode($t->templateId)) ?>"><?= T::icon('edit') ?>Edit</a><?php endif; ?>
              </div>
              <?php if ($canEdit && $both): ?>
                <details class="more"><summary>Remove the <?= T::e($label) ?> wording</summary><div>
                  <form method="post" action="/templates/<?= T::e(rawurlencode($t->templateId)) ?>/delete-wording"><?= T::csrf() ?>
                    <label class="check"><input type="checkbox" name="confirm" value="yes"> Every customer then gets the <?= T::e(L::label(L::other($lang))) ?> wording.</label>
                    <div style="margin-top:8px"><button class="btn small danger" type="submit">Remove wording</button></div></form>
                </div></details>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if ($canEdit): ?>
        <details class="more"><summary>Remove this text</summary><div>
          <form method="post" action="/templates/<?= T::e(rawurlencode($first->templateId)) ?>/delete"><?= T::csrf() ?>
            <label class="check"><input type="checkbox" name="confirm" value="yes"> Move “<?= T::e($g['name']) ?>”, both wordings, to the recycle bin at the bottom of this page. Texts already sent are kept.</label>
            <?php if ($g['usedByOn'] !== []): ?><p class="muted tiny">Switched on and sent by <?= T::e('“' . implode('”, “', $g['usedByOn']) . '”') ?>: switch that automation off first.</p>
            <?php elseif ($g['usedBy'] !== []): ?><p class="muted tiny">The switched-off automation <?= T::e('“' . implode('”, “', $g['usedBy']) . '”') ?> that sends it goes to the recycle bin with it.</p><?php endif; ?>
            <div style="margin-top:8px"><button class="btn small danger" type="submit">Move to recycle bin</button></div></form>
        </div></details>
      <?php endif; ?>
    </section>
<?php }; ?>
<div class="page-head row-gap">
  <h1 style="flex:1">SMS templates</h1>
  <?php if ($canEdit): ?><a class="btn primary" href="/templates?new=1#new-text"><?= T::icon('plus') ?>New text</a><?php endif; ?>
</div>
<section class="card">
  <h2>Which wording each area gets</h2>
  <div class="area-rows">
    <?php foreach ($areas as $area => $lang): ?>
      <div class="area-row">
        <strong style="flex:1"><?= T::e($area) ?></strong>
        <?php if ($canEdit): ?>
          <div class="seg">
            <?php foreach (L::ALL as $opt => $label): ?>
              <form method="post" action="/templates/areas"><?= T::csrf() ?>
                <input type="hidden" name="area" value="<?= T::e($area) ?>"><input type="hidden" name="language" value="<?= T::e($opt) ?>">
                <button class="btn small <?= $opt === $lang ? 'primary' : '' ?>" type="submit" <?= $opt === $lang ? 'aria-pressed="true"' : '' ?>><?= T::e($label) ?></button>
              </form>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <span><?= T::e(L::label($lang)) ?></span>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
  <p class="muted tiny" style="margin-top:8px">Always: Palawan Tagalog; Romblon, Marinduque and Masbate English; no province, or one not on the list, English. A language set on a customer's page wins over all of these.</p>
</section>

<?php if ($canEdit): ?>
<details class="card new-card" id="new-text" <?= $draft['open'] ? 'open' : '' ?>>
  <summary><?= T::icon('plus') ?> New text</summary>
  <div class="grid2" style="margin-top:12px">
    <form method="post" action="/templates/new">
      <?= T::csrf() ?>
      <label class="field" for="nt-name">Name</label>
      <input id="nt-name" type="text" name="name" maxlength="60" required value="<?= T::e($draft['name']) ?>" placeholder="e.g. Out for delivery reminder">
      <label class="field" for="nt-fil" style="margin-top:10px">Tagalog wording <span class="muted tiny">(Luzon)</span></label>
      <textarea id="nt-fil" name="tagalog" rows="5"><?= T::e($draft['tagalog']) ?></textarea>
      <label class="field" for="nt-en" style="margin-top:10px">English wording <span class="muted tiny">(Visayas and Mindanao)</span></label>
      <textarea id="nt-en" name="english" rows="5"><?= T::e($draft['english']) ?></textarea>
      <p class="muted tiny" style="margin-top:6px">Start each with <code>{{store_name}}</code>. No links or web addresses. Up to 480 characters after filling in. Leave one box as it is to have only the other wording; then everyone gets that one.</p>
      <label class="check" style="margin:6px 0 12px"><input type="checkbox" name="enabled" value="1" <?= $draft['enabled'] ? 'checked' : '' ?>> On</label>
      <div class="row-gap">
        <button class="btn" type="submit" name="do" value="preview">Check preview</button>
        <button class="btn primary" type="submit" name="do" value="save">Add text</button>
      </div>
    </form>
    <div>
      <?php if ($draftPreview !== []): ?>
        <h2>Preview</h2>
        <?php foreach ($draftPreview as $lang => $dp): ?>
          <div class="muted tiny" style="margin-top:8px"><?= T::e(L::label($lang)) ?></div>
          <?php if ($dp['ok']): ?>
            <div class="bubble out" style="max-width:100%"><div class="sms"><?= T::e($dp['body']) ?></div><div class="meta"><?= mb_strlen($dp['body']) ?> characters · <?= (int) $dp['segments'] ?> SMS part(s)</div></div>
          <?php else: ?>
            <div class="flash err"><?= T::e($dp['message']) ?></div>
          <?php endif; ?>
        <?php endforeach; ?>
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

<?php if ($groups === []): ?>
  <div class="card"><div class="empty">No texts stored. Run <code>php bin/console install</code>, or bring the built-in ones back below.</div></div>
<?php else: ?>
  <h2 class="sub-title">On · <?= count($on) ?></h2>
  <?php if ($on === []): ?><div class="card"><div class="empty">No text is on. Customers get no texts.</div></div><?php endif; ?>
  <div class="auto-list"><?php foreach ($on as $g) { $card($g); } ?></div>
  <h2 class="sub-title">Off · <?= count($off) ?></h2>
  <?php if ($off === []): ?><div class="card"><div class="empty">Every text is on.</div></div><?php endif; ?>
  <div class="auto-list"><?php foreach ($off as $g) { $card($g); } ?></div>
<?php endif; ?>

<?= T::render('recycle_bin', ['entries' => $bin, 'back' => '/templates', 'canEdit' => $canEdit, 'forGood' => (int) $removed, 'restoreAction' => '/templates/restore', 'noun' => 'text']) ?>
