<?php
/**
 * games.hokata.net – Übersicht über die Spiele.
 *
 * Besucher sehen nur die statischen Kopien unter /play/<slug>.html.
 * Die Quell-URLs der Claude-Artefakte stehen ausschließlich in _data/games.json
 * (per .htaccess gesperrt) und werden nur im Admin-Modus angezeigt.
 *
 * Admin-Modus: /?admin  (Passwort aus der Umgebungsvariable GAMES_ADMIN_PASSWORD)
 *   - "Neu laden": lädt die HTML-Datei serverseitig von der Quell-URL herunter
 *   - "Hochladen": HTML-Datei hochladen oder einfügen (Fallback, z. B. für claude.ai,
 *     das serverseitige Abrufe per Cloudflare-Challenge blockiert)
 */
declare(strict_types=1);

const DATA_FILE = __DIR__ . '/_data/games.json';
const PLAY_DIR  = __DIR__ . '/play';
const MAX_BYTES = 15 * 1024 * 1024;

// ---------------------------------------------------------------- Helfer

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function load_games(): array
{
    $raw  = @file_get_contents(DATA_FILE);
    $data = $raw === false ? null : json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function save_games(array $games): void
{
    $json = json_encode(array_values($games), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    atomic_write(DATA_FILE, $json . "\n");
}

function atomic_write(string $file, string $content): void
{
    $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $content, LOCK_EX) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Datei konnte nicht geschrieben werden (Schreibrechte prüfen).');
    }
}

function find_index(array $games, string $slug): ?int
{
    foreach ($games as $i => $g) {
        if (($g['slug'] ?? null) === $slug) {
            return $i;
        }
    }
    return null;
}

function play_file(string $slug): string
{
    if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
        throw new InvalidArgumentException('Ungültiger Slug.');
    }
    return PLAY_DIR . '/' . $slug . '.html';
}

function looks_like_html(string $body): bool
{
    $head = strtolower(substr(ltrim($body, "\xEF\xBB\xBF \t\r\n"), 0, 4096));
    return str_contains($head, '<!doctype html') || str_contains($head, '<html')
        || str_contains($head, '<head') || str_contains($head, '<body');
}

/** Liefert eine Fehlermeldung, wenn statt des Spiels eine Hülle/Challenge zurückkam. */
function blocked_reason(string $body): ?string
{
    if (str_contains($body, 'cdn-cgi/challenge-platform') || str_contains($body, '<title>Just a moment...</title>')) {
        return 'Die Quelle antwortet mit einer Cloudflare-Challenge (Bot-Schutz) statt mit dem Spiel.';
    }
    if (str_contains($body, 'data-frame-uuid') || str_contains($body, 'frame-shell')) {
        return 'Die Quelle liefert nur die claude.ai-Anzeigehülle, nicht den HTML-Code des Artefakts.';
    }
    return null;
}

function extract_title(string $html): ?string
{
    if (preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m)) {
        $t = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $t !== '' ? mb_substr($t, 0, 120) : null;
    }
    return null;
}

/** @return array{0:int,1:string} [HTTP-Status, Body] */
function http_get(string $url): array
{
    if (!preg_match('~^https?://~i', $url)) {
        throw new RuntimeException('Nur http(s)-URLs sind erlaubt.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP-Erweiterung curl fehlt.');
    }
    $body = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_USERAGENT      => 'games.hokata.net-updater/1.0',
        CURLOPT_HTTPHEADER     => ['Accept: text/html,*/*;q=0.8'],
        CURLOPT_ENCODING       => '',
        CURLOPT_WRITEFUNCTION  => function ($ch, string $chunk) use (&$body): int {
            $body .= $chunk;
            return strlen($body) > MAX_BYTES ? 0 : strlen($chunk); // 0 bricht ab
        },
    ]);
    $ok     = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err    = curl_error($ch);
    curl_close($ch);
    if (strlen($body) > MAX_BYTES) {
        throw new RuntimeException('Datei ist größer als ' . (MAX_BYTES >> 20) . ' MB.');
    }
    if ($ok === false) {
        throw new RuntimeException('Download fehlgeschlagen: ' . $err);
    }
    return [$status, $body];
}

function store_game(array &$games, int $i, string $html): string
{
    if (!looks_like_html($html)) {
        throw new RuntimeException('Der Inhalt sieht nicht nach einer HTML-Datei aus.');
    }
    if ($reason = blocked_reason($html)) {
        throw new RuntimeException($reason);
    }
    $slug = $games[$i]['slug'];
    if (!is_dir(PLAY_DIR) && !mkdir(PLAY_DIR, 0775, true)) {
        throw new RuntimeException('Verzeichnis play/ fehlt und kann nicht angelegt werden.');
    }
    atomic_write(play_file($slug), $html);

    if ($title = extract_title($html)) {
        $games[$i]['title'] = $title;
    }
    $games[$i]['updated'] = date('c');
    save_games($games);
    return $games[$i]['title'] ?? $slug;
}

function flash(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function redirect_self(): never
{
    header('Location: ./?admin', true, 303);
    exit;
}

// ---------------------------------------------------------------- Session / Admin

$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$adminPassword = (string)getenv('GAMES_ADMIN_PASSWORD');
$wantsAdmin = isset($_GET['admin']) || $_SERVER['REQUEST_METHOD'] === 'POST';

// Normale Besucher bekommen keine Session (und kein Cookie)
if ($wantsAdmin || isset($_COOKIE['games_admin'])) {
    session_name('games_admin');
    session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
}
$isAdmin = !empty($_SESSION['admin']) && $adminPassword !== '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        flash('error', 'Sitzung abgelaufen – bitte erneut versuchen.');
        redirect_self();
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'login') {
        if ($adminPassword !== '' && hash_equals($adminPassword, (string)($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
        } else {
            sleep(2);
            flash('error', 'Falsches Passwort.');
        }
        redirect_self();
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: ./', true, 303);
        exit;
    }

    if (!$isAdmin) {
        redirect_self();
    }

    $games = load_games();
    $i = find_index($games, (string)($_POST['slug'] ?? ''));
    try {
        if ($i === null) {
            throw new RuntimeException('Unbekanntes Spiel.');
        }
        if ($action === 'fetch') {
            $src = (string)($games[$i]['source'] ?? '');
            if ($src === '') {
                throw new RuntimeException('Für dieses Spiel ist keine Quell-URL hinterlegt.');
            }
            [$status, $body] = http_get($src);
            if ($reason = blocked_reason($body)) {
                throw new RuntimeException($reason . ' Bitte die HTML-Datei manuell hochladen.');
            }
            if ($status !== 200) {
                throw new RuntimeException("Quelle antwortet mit HTTP $status.");
            }
            $title = store_game($games, $i, $body);
            flash('ok', "„{$title}“ wurde neu vom Quell-Server geladen.");
        } elseif ($action === 'upload') {
            $html = '';
            $f = $_FILES['html_file'] ?? null;
            if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if ($f['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Upload fehlgeschlagen (Fehlercode ' . (int)$f['error'] . ').');
                }
                if ($f['size'] > MAX_BYTES) {
                    throw new RuntimeException('Datei ist zu groß.');
                }
                $html = (string)file_get_contents($f['tmp_name']);
            } else {
                $html = (string)($_POST['html_text'] ?? '');
            }
            if (trim($html) === '') {
                throw new RuntimeException('Bitte eine HTML-Datei auswählen oder den HTML-Code einfügen.');
            }
            $title = store_game($games, $i, $html);
            flash('ok', "„{$title}“ wurde aktualisiert.");
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect_self();
}

// ---------------------------------------------------------------- Ansicht

$games = load_games();
foreach ($games as &$g) {
    $file = PLAY_DIR . '/' . $g['slug'] . '.html';
    $g['available'] = is_file($file);
    $g['mtime'] = $g['available'] ? filemtime($file) : null;
}
unset($g);
$visible = $isAdmin ? $games : array_values(array_filter($games, fn($g) => $g['available']));
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$showLogin = isset($_GET['admin']) && !$isAdmin;
header('X-Robots-Tag: ' . ($wantsAdmin ? 'noindex' : 'all'));
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Spiele · hokata</title>
<meta name="description" content="Kleine Browserspiele – direkt im Browser spielbar, ohne Installation.">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>🎮</text></svg>">
<style>
:root{
  --bg:#f4f1ea; --bg2:#e9e3d6; --card:#fffdf8; --ink:#1f1b16; --muted:#6b6257; --line:#ddd4c4;
  --accent:#2f6fde; --ok:#1f8a4c; --err:#c0392b; --shadow:0 1px 2px rgba(0,0,0,.06),0 8px 24px rgba(0,0,0,.06);
  color-scheme:light;
}
@media (prefers-color-scheme:dark){
  :root{--bg:#12141a; --bg2:#1a1d26; --card:#1d212b; --ink:#eceef3; --muted:#9aa1b2; --line:#2c3140;
        --accent:#6ea0ff; --ok:#4ccb83; --err:#ff7b6b; --shadow:0 1px 2px rgba(0,0,0,.3),0 8px 24px rgba(0,0,0,.25); color-scheme:dark}
}
*{box-sizing:border-box}
body{margin:0;background:radial-gradient(1200px 500px at 50% -200px,var(--bg2),var(--bg));background-color:var(--bg);color:var(--ink);
  font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;min-height:100vh}
.wrap{max-width:1080px;margin:0 auto;padding:48px 16px 64px}
header{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:32px}
h1{font-size:clamp(28px,5vw,44px);line-height:1.1;margin:0;letter-spacing:-.02em}
.sub{color:var(--muted);margin:6px 0 0}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:20px}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;overflow:hidden;box-shadow:var(--shadow);
  display:flex;flex-direction:column;transition:transform .15s ease,box-shadow .15s ease}
.card:has(a.play:hover){transform:translateY(-2px)}
.cover{height:120px;display:grid;place-items:center;font-size:56px;
  background:linear-gradient(135deg,var(--c),color-mix(in srgb,var(--c) 45%,#000));text-shadow:0 4px 12px rgba(0,0,0,.25)}
.body{padding:18px;display:flex;flex-direction:column;gap:10px;flex:1}
.body h2{margin:0;font-size:20px;line-height:1.25}
.body p{margin:0;color:var(--muted);font-size:15px}
.actions{margin-top:auto;padding-top:6px;display:flex;gap:8px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:42px;padding:8px 16px;border-radius:10px;
  border:1px solid transparent;font:inherit;font-weight:600;font-size:15px;text-decoration:none;cursor:pointer}
.btn.primary{background:var(--accent);color:#fff}
.btn.primary:hover{filter:brightness(1.08)}
.btn.ghost{background:transparent;border-color:var(--line);color:var(--ink)}
.btn.ghost:hover{background:var(--bg2)}
.btn:focus-visible,input:focus-visible,textarea:focus-visible,summary:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.meta{font-size:13px;color:var(--muted)}
.meta code{font-size:12px;word-break:break-all}
.badge{display:inline-block;font-size:12px;font-weight:600;padding:2px 8px;border-radius:99px;border:1px solid var(--line)}
.badge.ok{color:var(--ok);border-color:currentColor}.badge.missing{color:var(--err);border-color:currentColor}
details{border-top:1px solid var(--line);padding-top:10px}
summary{cursor:pointer;font-weight:600;font-size:14px}
form.up{display:grid;gap:8px;margin-top:10px}
input[type=file]{font:inherit;font-size:14px;max-width:100%}
textarea,input[type=password]{width:100%;font:13px/1.4 ui-monospace,Consolas,monospace;padding:8px;border-radius:8px;border:1px solid var(--line);
  background:var(--bg);color:var(--ink)}
input[type=password]{font:inherit;padding:10px}
textarea{min-height:70px;resize:vertical}
.flash{padding:12px 16px;border-radius:10px;margin-bottom:24px;border:1px solid currentColor;background:var(--card)}
.flash.ok{color:var(--ok)}.flash.error{color:var(--err)}
.login{max-width:360px;background:var(--card);border:1px solid var(--line);border-radius:16px;padding:24px;box-shadow:var(--shadow);display:grid;gap:12px}
.empty{color:var(--muted);text-align:center;padding:48px 0}
footer{margin-top:48px;color:var(--muted);font-size:13px;text-align:center}
footer a{color:inherit}
</style>
</head>
<body>
<div class="wrap">
  <header>
    <div>
      <h1>Spiele</h1>
      <p class="sub">Kleine Browserspiele – direkt spielbar, ohne Installation.</p>
    </div>
    <?php if ($isAdmin): ?>
      <form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <button class="btn ghost" name="action" value="logout">Admin abmelden</button></form>
    <?php endif; ?>
  </header>

  <?php if ($flash): ?>
    <div class="flash <?= h($flash['type']) ?>" role="status"><?= h($flash['msg']) ?></div>
  <?php endif; ?>

  <?php if ($showLogin): ?>
    <?php if ($adminPassword === ''): ?>
      <div class="flash error">Admin-Modus ist deaktiviert: Umgebungsvariable <code>GAMES_ADMIN_PASSWORD</code> ist nicht gesetzt.</div>
    <?php else: ?>
      <form class="login" method="post">
        <strong>Admin-Anmeldung</strong>
        <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
        <input type="password" name="password" placeholder="Passwort" autocomplete="current-password" required autofocus>
        <button class="btn primary" name="action" value="login">Anmelden</button>
      </form>
    <?php endif; ?>
  <?php else: ?>

    <?php if (!$visible): ?>
      <p class="empty">Hier gibt es bald etwas zu spielen.</p>
    <?php endif; ?>

    <div class="grid">
    <?php foreach ($visible as $g): ?>
      <article class="card" style="--c:<?= h($g['color'] ?? '#2f6fde') ?>">
        <div class="cover" aria-hidden="true"><?= h($g['icon'] ?? '🎮') ?></div>
        <div class="body">
          <h2><?= h($g['title'] ?? $g['slug']) ?></h2>
          <?php if (!empty($g['description'])): ?><p><?= h($g['description']) ?></p><?php endif; ?>

          <?php if ($isAdmin): ?>
            <div class="meta">
              <?php if ($g['available']): ?>
                <span class="badge ok">online</span> Stand: <?= h(date('d.m.Y H:i', $g['mtime'])) ?>
              <?php else: ?>
                <span class="badge missing">noch keine Datei</span>
              <?php endif; ?>
              <br>Quelle: <code><?= h($g['source'] ?? '–') ?></code>
            </div>
          <?php endif; ?>

          <div class="actions">
            <?php if ($g['available']): ?>
              <a class="btn primary play" href="play/<?= h($g['slug']) ?>.html?v=<?= (int)$g['mtime'] ?>">▶ Spielen</a>
            <?php endif; ?>
            <?php if ($isAdmin): ?>
              <form method="post">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="slug" value="<?= h($g['slug']) ?>">
                <button class="btn ghost" name="action" value="fetch" title="HTML serverseitig von der Quell-URL herunterladen">⟳ Neu laden</button>
              </form>
            <?php endif; ?>
          </div>

          <?php if ($isAdmin): ?>
            <details>
              <summary>HTML-Datei hochladen</summary>
              <form class="up" method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                <input type="hidden" name="slug" value="<?= h($g['slug']) ?>">
                <input type="file" name="html_file" accept=".html,.htm,text/html">
                <textarea name="html_text" placeholder="… oder HTML-Code hier einfügen"></textarea>
                <button class="btn primary" name="action" value="upload">Hochladen &amp; ersetzen</button>
              </form>
            </details>
          <?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <footer><a href="https://www.hokata.de">hokata.de</a></footer>
</div>
</body>
</html>
