<?php use Rts\Infrastructure\Http\Template as T; ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign in — RTS Prevention Platform</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f6f7f9; color: #16191d;
         font: 15px/1.5 -apple-system, "Segoe UI", Roboto, sans-serif; padding: 20px; }
  form { width: 100%; max-width: 360px; background: #fff; border: 1px solid #e3e6ea; border-radius: 10px; padding: 26px; }
  h1 { font-size: 20px; margin: 0 0 4px; }
  p.sub { color: #666e7a; margin: 0 0 20px; font-size: 14px; }
  label { display: block; font-weight: 600; font-size: 14px; margin: 14px 0 6px; }
  input { width: 100%; font: inherit; padding: 11px 12px; border: 1px solid #c5cad1; border-radius: 6px; }
  input:focus { outline: 2px solid #0b57d0; outline-offset: 1px; }
  button { width: 100%; margin-top: 20px; padding: 12px; font: inherit; font-weight: 600; color: #fff;
           background: #16191d; border: 0; border-radius: 6px; cursor: pointer; }
  .error { background: #fdeaea; color: #b71c1c; border-radius: 6px; padding: 10px 12px; font-size: 14px; margin-bottom: 4px; }
</style>
</head>
<body>
<form method="post" action="/login">
  <h1>RTS Prevention Platform</h1>
  <p class="sub">Staff sign-in</p>
  <?php if (($error ?? '') !== ''): ?>
    <div class="error" role="alert"><?= T::e($error) ?></div>
  <?php endif; ?>
  <label for="email">Email</label>
  <input id="email" name="email" type="email" autocomplete="username" required value="<?= T::e($email ?? '') ?>">
  <label for="password">Password</label>
  <input id="password" name="password" type="password" autocomplete="current-password" required>
  <button type="submit">Sign in</button>
</form>
</body>
</html>
