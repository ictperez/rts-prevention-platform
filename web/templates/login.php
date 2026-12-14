<?php use Rts\Infrastructure\Http\Template as T; ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#0F172A">
<title>Sign in · Velotix</title>
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/assets/favicon-32.png" sizes="32x32" type="image/png">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png">
<style>
  @font-face { font-family: "Outfit"; font-style: normal; font-weight: 300 800; font-display: swap;
               src: url("/assets/outfit-latin.woff2") format("woff2"); }
  * { box-sizing: border-box; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #0F172A; color: #0F172A;
         font: 15px/1.55 "Outfit", -apple-system, "Segoe UI", Roboto, sans-serif; padding: 20px; }
  .wrap { width: 100%; max-width: 400px; }
  .brand { text-align: center; margin-bottom: 22px; }
  .brand img { height: 22px; width: auto; }
  form { background: #fff; border: 1px solid #1E293B; border-radius: 16px; padding: 28px; box-shadow: 0 1px 3px rgba(15,23,42,.06); }
  h1 { font-size: 24px; margin: 0 0 16px; letter-spacing: -.02em; }
  label { display: block; font-weight: 600; font-size: 14px; margin: 14px 0 6px; color: #334155; }
  input { width: 100%; font: inherit; padding: 11px 12px; min-height: 46px; border: 1.5px solid #CBD5E1; border-radius: 8px; }
  input:focus { outline: none; border-color: #00826F; box-shadow: 0 0 0 3px rgba(0,130,111,.16); }
  button { width: 100%; margin-top: 22px; padding: 13px; min-height: 48px; font: inherit; font-weight: 600; color: #fff;
           background: #0F172A; border: 0; border-radius: 8px; cursor: pointer; transition: background .15s; }
  button:hover, button:focus-visible { background: #00826F; }
  button:focus-visible { outline: 2px solid #00826F; outline-offset: 2px; }
  .error { background: #FEE2E2; color: #991B1B; border-radius: 8px; padding: 10px 12px; font-size: 14px; margin-bottom: 4px; }
  .foot { text-align: center; color: #94A3B8; font-size: 13px; margin-top: 16px; }
</style>
</head>
<body>
<div class="wrap">
  <div class="brand"><img src="/assets/velotix-logo-white.png" alt="Velotix" width="169" height="22"></div>
  <form method="post" action="/login">
    <h1>Sign in</h1>
    <?php if (($error ?? '') !== ''): ?>
      <div class="error" role="alert"><?= T::e($error) ?></div>
    <?php endif; ?>
    <label for="email">Email</label>
    <input id="email" name="email" type="email" autocomplete="username" required value="<?= T::e($email ?? '') ?>">
    <label for="password">Password</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required>
    <button type="submit">Sign in</button>
  </form>
  <p class="foot">Forgot your password? Ask an admin to reset it on Staff accounts.</p>
</div>
</body>
</html>
