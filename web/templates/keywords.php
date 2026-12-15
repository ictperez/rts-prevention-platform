<?php use Rts\Infrastructure\Http\Template as T; use Rts\Domain\Inbound\KeywordMeaning;
$byMeaning = [];
foreach ($keywords as $k) { $byMeaning[$k['meaning']->value][] = $k; } ?>
<div class="crumb"><a href="/automations"><?= T::icon('back') ?>Automations</a></div>
<div class="page-head"><h1>Reply keywords</h1></div>

<?php if ($canConfigure): ?>
<section class="card">
  <h2>Add a word or phrase</h2>
  <form method="post" action="/keywords" class="send-text-pick">
    <?= T::csrf() ?><input type="hidden" name="back" value="/keywords">
    <label><span class="field">When a customer replies</span>
      <input type="text" name="phrase" maxlength="60" required placeholder="e.g. sge po, wla p ako, kelan dating"></label>
    <label><span class="field">It means</span>
      <select name="meaning">
        <?php foreach (KeywordMeaning::cases() as $m): ?><option value="<?= T::e($m->value) ?>"><?= T::e($m->label()) ?></option><?php endforeach; ?>
      </select></label>
    <button class="btn primary" type="submit"><?= T::icon('plus') ?>Add</button>
  </form>
  <p class="field-hint">Capitals, accents and stretched letters do not matter. A phrase counts wherever it appears in a reply, except “Yes, the order is correct” and “Stop texting me”, which count only when they are the whole reply.
    Words the platform already understands cannot be changed here. “No answer needed” applies to replies to an automatic text.</p>
</section>
<?php endif; ?>

<section class="card flush">
  <div class="card-top pad"><h2>Added by staff <span class="muted small"><?= count($keywords) ?></span></h2></div>
  <?php if ($keywords === []): ?>
    <div class="empty">None yet. The platform uses its built-in words only.</div>
  <?php else: ?>
    <div class="table-wrap"><table class="rtable">
      <tr class="head"><th>Word or phrase</th><th>Means</th><th>Added</th><?php if ($canConfigure): ?><th></th><?php endif; ?></tr>
      <?php foreach (KeywordMeaning::cases() as $m): foreach ($byMeaning[$m->value] ?? [] as $k): ?>
        <tr>
          <td class="lead"><strong><?= T::e(mb_strtolower($k['phrase'])) ?></strong></td>
          <td data-label="Means"><span class="chip <?= in_array($m, [KeywordMeaning::OPT_OUT, KeywordMeaning::DID_NOT_ORDER, KeywordMeaning::CANCEL], true) ? 'bad' : ($m === KeywordMeaning::NO_REPLY_NEEDED ? 'ok' : 'info') ?>"><?= T::e($m->label()) ?></span></td>
          <td data-label="Added" class="muted small"><?= T::e(T::time($k['at'])) ?> · <?= T::e($k['by']) ?></td>
          <?php if ($canConfigure): ?><td>
            <form method="post" action="/keywords/<?= T::e($k['id']) ?>/remove" class="inline">
              <?= T::csrf() ?><input type="hidden" name="back" value="/keywords">
              <button class="btn small" type="submit"><?= T::icon('trash') ?>Remove</button>
            </form></td><?php endif; ?>
        </tr>
      <?php endforeach; endforeach; ?>
    </table></div>
  <?php endif; ?>
</section>
