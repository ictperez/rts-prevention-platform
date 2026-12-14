<?php use Rts\Infrastructure\Http\Template as T; ?>
<div class="page-head">
  <h1>Not found</h1>
  <p class="sub">Nothing is served at <code><?= T::e($path ?? '') ?></code>.</p>
</div>
<div class="card"><a class="row" href="/">Back to the dashboard</a></div>
