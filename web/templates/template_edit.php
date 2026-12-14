<?php use Rts\Infrastructure\Http\Template as T;
$body = $draft ?? $template->body; ?>
<div class="crumb"><a href="/templates"><?= T::icon('back') ?>All SMS templates</a></div>
<div class="page-head">
  <div><span class="eyebrow">Edit template</span>
  <h1><?= T::e($template->name) ?></h1></div>
  <p class="sub"><?= T::e($template->description) ?></p>
</div>

<div class="grid2">
  <form class="card" method="post" action="/templates/<?= T::e($template->templateId) ?>">
    <?= T::csrf() ?>
    <label class="field" for="body">Wording</label>
    <textarea id="body" name="body" rows="7"><?= T::e($body) ?></textarea>
    <p class="muted tiny" style="margin-top:6px">Write variables in double braces exactly as listed. Start with <code>{{brand_name}}</code>: the customer sees a mobile number, not a sender name.
      No links or web addresses. Up to <?= (int) $template->maxLength ?> characters after filling in.</p>
    <label class="check" style="margin:6px 0 12px"><input type="checkbox" name="enabled" value="1" <?= $template->enabled ? 'checked' : '' ?>> On (sent when its status is reached)</label>
    <div class="row-gap">
      <button class="btn" type="submit" name="do" value="preview">Check preview</button>
      <button class="btn primary" type="submit" name="do" value="save">Save as version <?= (int) $template->version + 1 ?></button>
      <a class="btn" href="/templates">Cancel</a>
    </div>
  </form>

  <div>
    <div class="card">
      <h2>Preview with an example order</h2>
      <?php if ($preview['ok']): ?>
        <div class="bubble out" style="max-width:100%"><?= T::e($preview['body']) ?><div class="meta"><?= mb_strlen($preview['body']) ?> characters · <?= (int) $preview['segments'] ?> SMS part(s)</div></div>
      <?php else: ?>
        <div class="flash err"><?= T::e($preview['message']) ?></div>
      <?php endif; ?>
    </div>
    <div class="card">
      <h2>Variables you can use</h2>
      <ul class="reasons small">
        <?php foreach ($template->variables as $v): ?>
          <li><code>{{<?= T::e($v->name) ?>}}</code> <?= $v->required ? '' : '<span class="muted">(optional)</span>' ?> <span class="muted"><?= T::e($v->description) ?></span></li>
        <?php endforeach; ?>
      </ul>
      <p class="muted tiny">Reply it invites: <code><?= T::e($template->expectedReplyContext->value) ?></code>. That is what lets a "yes" back be understood.</p>
    </div>
  </div>
</div>
