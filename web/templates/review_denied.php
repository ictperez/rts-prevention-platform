<?php use Rts\Infrastructure\Http\Template as T; ?>
<?php /*
  One sentence, the same for every failure (§17.3). It names no token, no order
  and no reason: "expired" would tell a stranger the token had once been real,
  which is one bit more than they should get. The operator-facing reason is in
  the audit trail, not on this page.
*/ ?>
<div class="card">
  <h1>Link not available</h1>
  <p class="stop"><?= T::e($message) ?></p>
</div>
