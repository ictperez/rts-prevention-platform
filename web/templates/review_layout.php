<?php use Rts\Infrastructure\Http\Template as T; ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php /*
  Referrer policy is a security control here, not a nicety: the token is in the
  URL, and a referrer header would hand it to any host the page links to
  (CLAUDE.md §17.3). noindex keeps the page out of search results.
*/ ?>
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow, noarchive">
<title><?= T::e($title) ?></title>
<?php /*
  All CSS is inline. §17.2 wants this to work as a pasted custom-HTML block on
  WebCake, on a low-end phone, on mobile data - and §17.5 forbids third-party
  scripts, trackers and externally hosted fonts. A system font stack costs
  nothing to download and renders on every device the customer might have.
*/ ?>
<style>
  :root {
    --ink: #1a1d21; --muted: #5b6570; --line: #d9dee4; --bg: #f6f7f9;
    --brand: #0b57d0; --ok: #1e7a34; --warn: #8a5a00; --bad: #b3261e;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; background: var(--bg); color: var(--ink);
    font: 16px/1.55 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
    -webkit-text-size-adjust: 100%;
  }
  .wrap { max-width: 560px; margin: 0 auto; padding: 16px 16px 48px; }
  .card { background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 18px; margin-bottom: 16px; }
  h1 { font-size: 21px; margin: 0 0 6px; }
  h2 { font-size: 16px; margin: 0 0 10px; text-transform: uppercase; letter-spacing: .4px; color: var(--muted); }
  p { margin: 0 0 12px; }
  .muted { color: var(--muted); font-size: 14px; }
  .row { display: flex; justify-content: space-between; gap: 12px; padding: 9px 0; border-bottom: 1px solid var(--line); }
  .row:last-child { border-bottom: 0; }
  .row dt { color: var(--muted); font-size: 14px; margin: 0; flex: 0 0 38%; }
  .row dd { margin: 0; text-align: right; flex: 1; word-break: break-word; }
  dl { margin: 0; }
  .total { font-size: 20px; font-weight: 700; }
  label { display: block; font-weight: 600; font-size: 14px; margin: 14px 0 5px; }
  input[type=text], input[type=tel], textarea {
    width: 100%; padding: 12px; font-size: 16px; /* 16px stops iOS zooming on focus */
    border: 1px solid var(--line); border-radius: 8px; background: #fff; color: var(--ink);
  }
  input:focus, textarea:focus, button:focus { outline: 3px solid #9ec3ff; outline-offset: 1px; }
  textarea { min-height: 84px; resize: vertical; }
  .err { color: var(--bad); font-size: 14px; margin: 5px 0 0; }
  input.bad, textarea.bad { border-color: var(--bad); }
  button {
    width: 100%; padding: 15px; font-size: 17px; font-weight: 600; border-radius: 8px;
    border: 0; cursor: pointer; min-height: 48px; /* a comfortable tap target */
  }
  .primary { background: var(--brand); color: #fff; }
  .secondary { background: #fff; color: var(--brand); border: 1px solid var(--brand); }
  .check { display: flex; gap: 10px; align-items: flex-start; margin: 16px 0 0; font-weight: 400; }
  .check input { width: 22px; height: 22px; margin: 2px 0 0; flex: 0 0 auto; }
  .note { background: #eef4ff; border: 1px solid #cfe0ff; border-radius: 8px; padding: 12px; font-size: 14px; }
  .good { background: #eaf5ec; border: 1px solid #bfe0c7; border-radius: 8px; padding: 12px; }
  .stop { background: #fdeeee; border: 1px solid #f2c9c6; border-radius: 8px; padding: 12px; }
  details { margin-top: 12px; }
  summary { cursor: pointer; font-weight: 600; padding: 10px 0; min-height: 44px; }
</style>
</head>
<body>
<div class="wrap">
<?= $content ?>
<p class="muted" style="text-align:center; margin-top:22px">
  You can also just reply to our text message — we read every reply.
</p>
</div>
</body>
</html>
