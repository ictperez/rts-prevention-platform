<?php use Rts\Infrastructure\Http\Template as T;
use Rts\Domain\Template\TextLanguage as L;
$body = $draft ?? $template->body;
$lang = $add ?? $template->language;
$action = $add !== null ? '/templates/' . rawurlencode($template->templateId) . '/wording' : '/templates/' . rawurlencode($template->templateId); ?>
<div class="crumb"><a href="/templates"><?= T::icon('back') ?>All SMS templates</a></div>
<div class="page-head">
  <div><h1><?= T::e($template->name) ?></h1></div>
  <p class="sub"><?= $add !== null ? 'Add the ' . T::e(L::label($add)) . ' wording.' : T::e(L::label($template->language)) . ' wording.' ?> <?= T::e($template->description) ?></p>
</div>

<div class="grid2">
  <form class="card" method="post" action="<?= T::e($action) ?>">
    <?= T::csrf() ?>
    <?php if ($add !== null): ?><input type="hidden" name="language" value="<?= T::e($add) ?>"><?php endif; ?>
    <label class="field" for="body"><?= T::e(L::label($lang)) ?> wording</label>
    <textarea id="body" name="body" rows="12"><?= T::e($body) ?></textarea>
    <p class="muted tiny" style="margin-top:6px">Write variables in double braces exactly as listed. Start with <code>{{store_name}}</code>, the name of the store the order came from: customers see only a mobile number.
      No links or web addresses. Up to <?= (int) $template->maxLength ?> characters after filling in.</p>
    <?php if ($add === null): ?>
      <label class="check" style="margin:6px 0 12px"><input type="checkbox" name="enabled" value="1" <?= $template->enabled ? 'checked' : '' ?>> On (both wordings)</label>
    <?php endif; ?>
    <div class="row-gap">
      <button class="btn" type="submit" name="do" value="preview">Check preview</button>
      <button class="btn primary" type="submit" name="do" value="save"><?= $add !== null ? 'Add wording' : 'Save' ?></button>
      <a class="btn" href="/templates">Cancel</a>
    </div>
  </form>

  <div>
    <div class="card">
      <h2>Preview with an example order</h2>
      <?php if ($preview['ok']): ?>
        <div class="bubble out" style="max-width:100%"><div class="sms"><?= T::e($preview['body']) ?></div><div class="meta"><?= mb_strlen($preview['body']) ?> characters · <?= (int) $preview['segments'] ?> SMS part(s)</div></div>
      <?php else: ?>
        <div class="flash err"><?= T::e($preview['message']) ?></div>
      <?php endif; ?>
      <?php foreach ($siblings as $s): if ($s->templateId === $template->templateId && $add === null) { continue; } ?>
        <div class="muted tiny" style="margin-top:10px">The <?= T::e(L::label($s->language)) ?> wording, for comparison</div>
        <div class="bubble" style="max-width:100%"><div class="sms"><?= T::e($s->body) ?></div></div>
      <?php endforeach; ?>
    </div>
    <div class="card">
      <h2>Variables you can use</h2>
      <ul class="reasons small">
        <?php foreach ($variables as $v): ?>
          <li><code>{{<?= T::e($v->name) ?>}}</code> <?= $v->required ? '' : '<span class="muted">(optional)</span>' ?> <span class="muted"><?= T::e($v->description) ?></span></li>
        <?php endforeach; ?>
      </ul>
      <p class="muted tiny">Reply it invites: <code><?= T::e($template->expectedReplyContext->value) ?></code>. That is what lets a "yes" back be understood.</p>
    </div>
  </div>
</div>
