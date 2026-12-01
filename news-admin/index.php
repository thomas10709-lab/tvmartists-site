<?php
declare(strict_types=1);

/**
 * News-Verwaltung für tvmartists.com
 * - Bilder hochladen, Kategorien (Hauptseite / Künstlerseiten) wählen, ändern, löschen
 * - Speichert nach ../news-data/ (news.json + img/). Dieser Ordner liegt NICHT im Repo.
 * - Zugang: Passwort (Hash in ../news-data/config.php, siehe Hinweis unten)
 */

require __DIR__ . '/lib.php';
const ARTICLE_URL    = 'https://tvmartists.com/news-article.php?id=';   // eigene Seite je Text-News
const MAX_FAILS      = 8;                  // Fehlversuche ...
const FAIL_WINDOW    = 900;                // ... innerhalb von 15 Minuten

$PAGES = news_pages();

$ROOT = dirname(__DIR__);
$DATA = $ROOT . '/news-data';
$IMG  = $DATA . '/img';
$JSON = $DATA . '/news.json';

@ini_set('memory_limit', '512M');
date_default_timezone_set('Europe/Berlin');

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$https = !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('tvm_news');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

/** gespeicherte UTC-Zeit -> Wert für <input type=datetime-local> (Berliner Zeit) */
function ts_to_input(string $ts): string
{
    try { return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d\TH:i'); }
    catch (Throwable $e) { return ''; }
}

/** Eingabe aus <input type=datetime-local> (Berliner Zeit) -> UTC-ISO oder null */
function input_to_ts(string $v): ?string
{
    $d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', trim($v), new DateTimeZone('Europe/Berlin'));
    if (!$d) { return null; }
    return $d->setTimezone(new DateTimeZone('UTC'))->format('c');
}

function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function flash(string $type, string $msg): void { $_SESSION['flash'][] = [$type, $msg]; }

function client_key(): string
{
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return hash('sha256', $ip);
}

function fails(string $data): array
{
    $f = $data . '/attempts.json';
    $all = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $now = time();
    foreach ($all as $k => $times) {
        $all[$k] = array_values(array_filter($times, fn($t) => $now - (int)$t < FAIL_WINDOW));
        if (!$all[$k]) { unset($all[$k]); }
    }
    return $all;
}

function register_fail(string $data): void
{
    $all = fails($data);
    $all[client_key()][] = time();
    file_put_contents($data . '/attempts.json', json_encode($all), LOCK_EX);
}

function valid_cats($in, array $pages): array
{
    $out = [];
    foreach ((array)$in as $c) { if (is_string($c) && isset($pages[$c])) { $out[$c] = $c; } }
    return array_values($out);
}

function clean_link(string $s): string
{
    $s = trim($s);
    if ($s === '') { return ''; }
    if (!filter_var($s, FILTER_VALIDATE_URL)) { return ''; }
    $scheme = strtolower((string)parse_url($s, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true) ? $s : '';
}

// ---------------------------------------------------------------- Setup prüfen
try { ensure_dirs($DATA, $IMG); } catch (Throwable $ex) { $setupError = $ex->getMessage(); }
$cfgFile = $DATA . '/config.php';
$cfg = is_file($cfgFile) ? (require $cfgFile) : null;
$hasPassword = is_array($cfg) && !empty($cfg['hash']);

$authed = !empty($_SESSION['authed']);
$postTooBig = $_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;

// ---------------------------------------------------------------- Aktionen
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($postTooBig) {
        flash('err', 'Die Dateien sind zusammen zu groß für den Server (Limit ' . e((string)ini_get('post_max_size')) . '). Bitte weniger Bilder auf einmal hochladen.');
    } elseif (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        flash('err', 'Die Sitzung ist abgelaufen. Bitte noch einmal versuchen.');
    } else {
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'login') {
            $k = client_key();
            $recent = fails($DATA)[$k] ?? [];
            if (count($recent) >= MAX_FAILS) {
                flash('err', 'Zu viele Fehlversuche. Bitte in 15 Minuten noch einmal probieren.');
            } elseif ($hasPassword && password_verify((string)($_POST['password'] ?? ''), (string)$cfg['hash'])) {
                session_regenerate_id(true);
                $_SESSION['authed'] = true;
                $_SESSION['csrf'] = bin2hex(random_bytes(16));
                $authed = true;
            } else {
                register_fail($DATA);
                sleep(1);
                flash('err', 'Das Passwort stimmt nicht.');
            }
        } elseif ($authed) {
            try {
                if ($action === 'logout') {
                    $_SESSION = [];
                    session_destroy();
                    header('Location: ./');
                    exit;
                }

                if ($action === 'upload') {
                    $cats = valid_cats($_POST['cats'] ?? [], $PAGES);
                    $alt  = clean_text((string)($_POST['alt'] ?? ''), 200);
                    $link = clean_link((string)($_POST['link'] ?? ''));
                    $files = $_FILES['images'] ?? null;
                    if (!$cats) {
                        flash('err', 'Bitte mindestens eine Seite auswählen (zum Beispiel Hauptseite).');
                    } elseif (!$files || !is_array($files['name']) || (count($files['name']) === 1 && $files['name'][0] === '')) {
                        flash('err', 'Bitte mindestens ein Bild auswählen.');
                    } else {
                        $ok = 0;
                        for ($i = 0; $i < count($files['name']); $i++) {
                            $name = (string)$files['name'][$i];
                            $err  = (int)$files['error'][$i];
                            if ($err !== UPLOAD_ERR_OK) {
                                flash('err', $name . ': Upload fehlgeschlagen (Fehler ' . $err . ', evtl. zu groß).');
                                continue;
                            }
                            if ((int)$files['size'][$i] > MAX_FILE_BYTES) {
                                flash('err', $name . ': Datei ist größer als 25 MB.');
                                continue;
                            }
                            $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
                            $res = process_image((string)$files['tmp_name'][$i], $IMG . '/' . $id);
                            if (!is_array($res)) {
                                flash('err', $name . ': ' . $res);
                                continue;
                            }
                            $labels = implode(', ', array_map(fn($c) => $PAGES[$c], $cats));
                            $item = [
                                'id'    => $id,
                                'ts'    => gmdate('c'),
                                'alt'   => $alt !== '' ? $alt : 'News – ' . $labels,
                                'link'  => $link,
                                'image' => 'news-data/img/' . $id . '.jpg',
                                'webp'  => $res['webp'] ? 'news-data/img/' . $id . '.webp' : '',
                                'w'     => $res['w'],
                                'h'     => $res['h'],
                                'cats'  => $cats,
                            ];
                            with_lock($DATA, function () use ($JSON, $item) {
                                $all = load_news($JSON);
                                $all[] = $item;
                                save_news($JSON, $all);
                            });
                            $ok++;
                        }
                        if ($ok > 0) { flash('ok', $ok . ($ok === 1 ? ' Bild wurde' : ' Bilder wurden') . ' veröffentlicht.'); }
                    }
                }

                if ($action === 'add_article') {
                    $cats  = valid_cats($_POST['cats'] ?? [], $PAGES);
                    $title = clean_text((string)($_POST['title'] ?? ''), 200);
                    $body  = clean_body((string)($_POST['body'] ?? ''), 20000);
                    $dateIn = (string)($_POST['date'] ?? '');
                    $when = $dateIn !== '' ? input_to_ts($dateIn) : null;
                    $file = $_FILES['image'] ?? null;
                    if (!$cats) {
                        flash('err', 'Bitte mindestens eine Seite auswählen.');
                    } elseif ($title === '' || $body === '') {
                        flash('err', 'Bitte Titel und Text eingeben.');
                    } elseif (!$file || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                        flash('err', 'Bitte ein Bild auswählen.');
                    } elseif ((int)$file['error'] !== UPLOAD_ERR_OK) {
                        flash('err', 'Upload fehlgeschlagen (Fehler ' . (int)$file['error'] . ', evtl. zu groß).');
                    } elseif ((int)$file['size'] > MAX_FILE_BYTES) {
                        flash('err', 'Das Bild ist größer als 25 MB.');
                    } else {
                        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
                        $res = process_image((string)$file['tmp_name'], $IMG . '/' . $id);
                        if (!is_array($res)) {
                            flash('err', $res);
                        } else {
                            $item = [
                                'id'    => $id,
                                'ts'    => $when ?? gmdate('c'),
                                'type'  => 'article',
                                'title' => $title,
                                'text'  => $body,
                                'alt'   => $title,
                                'link'  => ARTICLE_URL . $id,
                                'image' => 'news-data/img/' . $id . '.jpg',
                                'webp'  => $res['webp'] ? 'news-data/img/' . $id . '.webp' : '',
                                'w'     => $res['w'],
                                'h'     => $res['h'],
                                'cats'  => $cats,
                            ];
                            with_lock($DATA, function () use ($JSON, $item) {
                                $all = load_news($JSON);
                                $all[] = $item;
                                save_news($JSON, $all);
                            });
                            flash('ok', 'News „' . $title . '" wurde veröffentlicht. Das Bild im Karussell führt jetzt zur eigenen Seite.');
                        }
                    }
                }

                if ($action === 'add_card') {
                    $cats = valid_cats($_POST['cats'] ?? [], $PAGES);
                    $url  = clean_link((string)($_POST['url'] ?? ''));
                    $dateIn = (string)($_POST['date'] ?? '');
                    $when = $dateIn !== '' ? input_to_ts($dateIn) : null;
                    if (!$cats) {
                        flash('err', 'Bitte mindestens eine Seite auswählen.');
                    } elseif ($url === '') {
                        flash('err', 'Bitte eine gültige Adresse (https://…) eingeben.');
                    } else {
                        $page = http_get($url);
                        if (!is_array($page)) {
                            flash('err', $page);
                        } else {
                            $m = parse_link_meta($page[0], $page[1], $url);
                            if ($m['title'] === '') {
                                flash('err', 'Auf dieser Seite wurde kein Titel gefunden.');
                            } else {
                                $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
                                $imgPath = ''; $webpPath = ''; $iw = 0; $ih = 0; $imgNote = '';
                                if ($m['image'] !== '') {
                                    $pic = http_get($m['image'], 8000000);
                                    if (is_array($pic)) {
                                        $tmp = tempnam(sys_get_temp_dir(), 'card');
                                        file_put_contents($tmp, $pic[0]);
                                        $res = process_image($tmp, $IMG . '/' . $id);
                                        @unlink($tmp);
                                        if (is_array($res)) {
                                            $imgPath = 'news-data/img/' . $id . '.jpg';
                                            $webpPath = $res['webp'] ? 'news-data/img/' . $id . '.webp' : '';
                                            $iw = $res['w']; $ih = $res['h'];
                                        } else { $imgNote = ' (Bild nicht übernommen: ' . $res . ')'; }
                                    } else { $imgNote = ' (Bild nicht übernommen: ' . $pic . ')'; }
                                }
                                $item = [
                                    'id'     => $id,
                                    'ts'     => $when ?? gmdate('c'),
                                    'type'   => 'card',
                                    'title'  => $m['title'],
                                    'text'   => $m['text'],
                                    'source' => $m['source'],
                                    'alt'    => $m['title'],
                                    'link'   => $url,
                                    'image'  => $imgPath,
                                    'webp'   => $webpPath,
                                    'w'      => $iw,
                                    'h'      => $ih,
                                    'cats'   => $cats,
                                ];
                                with_lock($DATA, function () use ($JSON, $item) {
                                    $all = load_news($JSON);
                                    $all[] = $item;
                                    save_news($JSON, $all);
                                });
                                flash('ok', 'Karte „' . $m['title'] . '" wurde veröffentlicht.' . $imgNote);
                            }
                        }
                    }
                }

                if ($action === 'update' || $action === 'delete' || $action === 'bump') {
                    $id = (string)($_POST['id'] ?? '');
                    if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{6}$/', $id)) {
                        flash('err', 'Ungültiger Eintrag.');
                    } elseif ($action === 'update') {
                        $cats = valid_cats($_POST['cats'] ?? [], $PAGES);
                        $alt  = clean_text((string)($_POST['alt'] ?? ''), 200);
                        $link = clean_link((string)($_POST['link'] ?? ''));
                        $title = clean_text((string)($_POST['title'] ?? ''), 200);
                        $body  = clean_body((string)($_POST['body'] ?? ''), 20000);
                        $label = trim(preg_replace('/[<>]/', '', (string)($_POST['label'] ?? '')));
                        $label = mb_substr($label, 0, 80);
                        $titleDe = clean_text((string)($_POST['title_de'] ?? ''), 200);
                        $bodyDe  = clean_body((string)($_POST['body_de'] ?? ''), 20000);
                        $dateIn  = (string)($_POST['date'] ?? '');
                        $newTs = ($dateIn !== '' && $dateIn !== (string)($_POST['date_orig'] ?? '')) ? input_to_ts($dateIn) : null;
                        $file = $_FILES['image'] ?? null;
                        $hasFile = $file && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
                        $newImg = null;
                        $imgErr = '';
                        if (!$cats) {
                            flash('err', 'Es muss mindestens eine Seite ausgewählt bleiben. Zum Entfernen bitte „Löschen" nutzen.');
                        } else {
                            if ($hasFile) {
                                if ((int)$file['error'] !== UPLOAD_ERR_OK) {
                                    $imgErr = 'Upload fehlgeschlagen (Fehler ' . (int)$file['error'] . ', evtl. zu groß).';
                                } elseif ((int)$file['size'] > MAX_FILE_BYTES) {
                                    $imgErr = 'Das Bild ist größer als 25 MB.';
                                } else {
                                    // Erst in eine Zwischendatei schreiben: das alte Bild bleibt, falls etwas schiefgeht.
                                    $tmpBase = $IMG . '/' . $id . '.new';
                                    $res = process_image((string)$file['tmp_name'], $tmpBase);
                                    if (!is_array($res)) {
                                        $imgErr = $res;
                                        @unlink($tmpBase . '.jpg'); @unlink($tmpBase . '.webp');
                                    } else {
                                        $newImg = $res;
                                    }
                                }
                            }
                            with_lock($DATA, function () use ($JSON, $id, $cats, $alt, $link, $newTs, $title, $body, $label, $titleDe, $bodyDe, $newImg, $IMG) {
                                $all = load_news($JSON);
                                foreach ($all as &$it) {
                                    if (($it['id'] ?? '') === $id) {
                                        $it['cats'] = $cats;
                                        if ($newImg !== null) {
                                            $base = $IMG . '/' . $id;
                                            rename($base . '.new.jpg', $base . '.jpg');
                                            if ($newImg['webp']) { rename($base . '.new.webp', $base . '.webp'); } else { @unlink($base . '.webp'); }
                                            // ?v=… sorgt dafür, dass Browser das neue Bild laden und nicht das alte aus dem Cache zeigen
                                            $v = '?v=' . time();
                                            $it['image'] = 'news-data/img/' . $id . '.jpg' . $v;
                                            $it['webp']  = $newImg['webp'] ? 'news-data/img/' . $id . '.webp' . $v : '';
                                            $it['w'] = $newImg['w'];
                                            $it['h'] = $newImg['h'];
                                        }
                                        if (($it['type'] ?? '') === 'article') {
                                            if ($title !== '') { $it['title'] = $title; $it['alt'] = $title; }
                                            if ($body !== '') { $it['text'] = $body; }
                                            // Deutsche Fassung (optional): beide Felder gefüllt = ?lang=de und Sprachumschalter; beide leer = entfernt
                                            if ($titleDe !== '' && $bodyDe !== '') { $it['title_de'] = $titleDe; $it['text_de'] = $bodyDe; }
                                            elseif ($titleDe === '' && $bodyDe === '') { unset($it['title_de'], $it['text_de']); }
                                        } elseif (($it['type'] ?? '') === 'card') {
                                            $it['link'] = $link;
                                            if ($title !== '') { $it['title'] = $title; $it['alt'] = $title; }
                                            $it['text'] = $body;
                                            if ($label !== '') { $it['label'] = $label; } else { unset($it['label']); }
                                        } else {
                                            $it['link'] = $link;
                                            if ($alt !== '') { $it['alt'] = $alt; }
                                        }
                                        if ($newTs !== null) { $it['ts'] = $newTs; }
                                    }
                                }
                                unset($it);
                                save_news($JSON, $all);
                            });
                            if ($imgErr !== '') {
                                flash('err', 'Das Bild wurde nicht ersetzt: ' . $imgErr . ' Die übrigen Änderungen sind gespeichert.');
                            } else {
                                flash('ok', $newImg !== null ? 'Änderung gespeichert, das Bild wurde ersetzt.' : 'Änderung gespeichert.');
                            }
                        }
                    } elseif ($action === 'bump') {
                        with_lock($DATA, function () use ($JSON, $id) {
                            $all = load_news($JSON);
                            $cand = time();
                            foreach ($all as $o) {
                                if (($o['id'] ?? '') === $id) { continue; }
                                $t = (int)strtotime((string)($o['ts'] ?? ''));
                                if (abs($t - time()) <= 10 && $t >= $cand) { $cand = $t + 1; }
                            }
                            foreach ($all as &$it) { if (($it['id'] ?? '') === $id) { $it['ts'] = gmdate('c', $cand); } }
                            unset($it);
                            save_news($JSON, $all);
                        });
                        flash('ok', 'Das Bild steht jetzt ganz vorn.');
                    } else {
                        if (empty($_POST['confirm'])) {
                            flash('err', 'Zum Löschen bitte das Häkchen „Wirklich löschen" setzen.');
                        } else {
                            with_lock($DATA, function () use ($JSON, $id, $IMG) {
                                $all = array_values(array_filter(load_news($JSON), fn($it) => ($it['id'] ?? '') !== $id));
                                save_news($JSON, $all);
                                @unlink($IMG . '/' . $id . '.jpg');
                                @unlink($IMG . '/' . $id . '.webp');
                            });
                            flash('ok', 'Bild wurde gelöscht.');
                        }
                    }
                }
            } catch (Throwable $ex) {
                flash('err', 'Fehler: ' . $ex->getMessage());
            }
        }
    }
    $back = (string)($_POST['seite'] ?? '');
    header('Location: ./' . (isset($PAGES[$back]) ? '?seite=' . rawurlencode($back) : ''));
    exit;
}

$flashes = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
$news = $authed ? load_news($JSON) : [];
usort($news, fn($a, $b) => strcmp((string)($b['ts'] ?? ''), (string)($a['ts'] ?? '')));
$filter = (string)($_GET['seite'] ?? '');
if (!isset($PAGES[$filter])) { $filter = ''; }
$counts = array_fill_keys(array_keys($PAGES), 0);
foreach ($news as $it) { foreach ((array)($it['cats'] ?? []) as $c) { if (isset($counts[$c])) { $counts[$c]++; } } }
$view = $filter === '' ? $news : array_values(array_filter($news, fn($it) => in_array($filter, (array)($it['cats'] ?? []), true)));
$csrf = $_SESSION['csrf'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>News verwalten</title>
<style>
  :root { --bg:#1F4270; --card:#ffffff; --ink:#1b2a3a; --blue:#12396B; --soft:#cfe3f5; --err:#b3261e; --ok:#1e7a3c; }
  * { box-sizing: border-box; }
  body { margin:0; background:var(--bg); color:#fff; font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; }
  main { max-width: 860px; margin: 0 auto; padding: 24px 16px 60px; }
  h1 { font-size: 24px; margin: 0 0 4px; font-weight: 600; }
  h2 { font-size: 18px; margin: 0 0 12px; color: var(--blue); }
  .sub { color: var(--soft); margin: 0 0 20px; font-size: 14px; }
  .card { background: var(--card); color: var(--ink); border-radius: 10px; padding: 18px; margin-bottom: 18px; }
  textarea { font: inherit; resize: vertical; }
  label { display:block; font-weight:600; margin: 12px 0 4px; font-size: 14px; }
  input[type=text], input[type=url], input[type=password], input[type=file], input[type=datetime-local], textarea { width:100%; padding:10px; border:1px solid #9bb2cc; border-radius:8px; font-size:16px; background:#fff; color:var(--ink); }
  .cats { display:flex; flex-wrap:wrap; gap:8px 18px; margin-top:6px; }
  .cats label { display:flex; align-items:center; gap:8px; font-weight:400; margin:0; padding:6px 10px; border:1px solid #c5d4e6; border-radius:8px; cursor:pointer; }
  .cats input { width:18px; height:18px; }
  button { background:var(--blue); color:#fff; border:0; border-radius:8px; padding:11px 20px; font-size:16px; cursor:pointer; }
  button:hover { background:#0d2c54; }
  button.danger { background:var(--err); }
  button.light { background:#e7eef7; color:var(--blue); }
  .msg { border-radius:8px; padding:10px 14px; margin-bottom:12px; font-size:15px; }
  .msg.ok { background:#dff3e5; color:var(--ok); }
  .msg.err { background:#fbe3e1; color:var(--err); }
  .chip { text-decoration:none; color:var(--blue); background:#e7eef7; padding:6px 12px; border-radius:16px; font-size:14px; }
  .chip.on { background:var(--blue); color:#fff; }
  .filter { margin-bottom:6px; }
  .badge { background:#fbe3e1; color:var(--err); border-radius:10px; padding:2px 8px; font-size:12px; margin-left:6px; }
  .hint { font-size:13px; color:#51647a; margin-top:6px; }
  .item { display:grid; grid-template-columns: 110px 1fr; gap:14px; padding:14px 0; border-top:1px solid #e1e8f0; }
  .item:first-of-type { border-top:0; }
  .item img { width:110px; height:138px; object-fit:cover; border-radius:6px; background:#eef2f7; }
  .item .noimg { width:110px; height:138px; border-radius:6px; background:#eef2f7; color:#456; font-size:12px; padding:8px; overflow:hidden; }
  .meta { font-size:13px; color:#51647a; margin-bottom:6px; }
  .row { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-top:10px; }
  .top { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; }
  .del label { display:inline-flex; align-items:center; gap:6px; font-weight:400; margin:0; }
  @media (max-width:560px) { .item { grid-template-columns: 80px 1fr; } .item img, .item .noimg { width:80px; height:100px; } }
</style>
</head>
<body>
<main>
  <div class="top">
    <div>
      <h1>News verwalten</h1>
      <p class="sub">tvmartists.com &ndash; Bilder für die News-Karussells</p>
    </div>
    <?php if ($authed): ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="logout"><button class="light" type="submit">Abmelden</button></form>
    <?php endif; ?>
  </div>

  <?php foreach ($flashes as [$type, $msg]): ?>
    <div class="msg <?= $type === 'ok' ? 'ok' : 'err' ?>"><?= e($msg) ?></div>
  <?php endforeach; ?>
  <?php if (!empty($setupError)): ?><div class="msg err"><?= e($setupError) ?></div><?php endif; ?>

<?php if (!$hasPassword): ?>
  <div class="card">
    <h2>Passwort noch nicht eingerichtet</h2>
    <p>Bitte einmal im SSH-Fenster des Servers ausführen (das Passwort wird beim Tippen nicht angezeigt):</p>
    <pre style="white-space:pre-wrap;background:#eef2f7;padding:12px;border-radius:8px;font-size:13px">read -s -p "Neues Passwort: " P; echo
H=$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$P")
printf "&lt;?php return ['hash' =&gt; '%s'];\n" "$H" &gt; <?= e($DATA) ?>/config.php
unset P H</pre>
    <p class="hint">Danach diese Seite neu laden.</p>
  </div>

<?php elseif (!$authed): ?>
  <div class="card">
    <h2>Anmelden</h2>
    <form method="post" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="login">
      <label for="pw">Passwort</label>
      <input id="pw" type="password" name="password" required autofocus>
      <div class="row"><button type="submit">Anmelden</button></div>
    </form>
  </div>

<?php else: ?>
  <div class="card">
    <h2>News mit Bild und Text</h2>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="add_article">

      <label for="atitle">Titel</label>
      <input id="atitle" type="text" name="title" maxlength="200" placeholder="z. B. Mats Thiersch gewinnt den Concours de Genève" required>

      <label for="abody">Text</label>
      <textarea id="abody" name="body" rows="10" maxlength="20000" placeholder="Hier den News-Text schreiben. Eine Leerzeile beginnt einen neuen Absatz." required></textarea>
      <div class="hint">Nur reiner Text. Eine Leerzeile erzeugt einen neuen Absatz. Link auf ein Wort: [YouTube](https://www.youtube.com/watch?v=…) – oder einfach die Adresse https://… einfügen. Die News bekommt eine eigene Seite und erscheint im „News“-Button der gewählten Künstler.</div>

      <label for="aimage">Bild (JPG, PNG oder WebP)</label>
      <input id="aimage" type="file" name="image" accept="image/jpeg,image/png,image/webp" required>
      <div class="hint">Das Bild erscheint im Karussell und führt beim Klick zur Seite mit dem Text.</div>

      <label>Auf welchen Seiten soll sie erscheinen?</label>
      <div class="cats">
        <?php foreach ($PAGES as $key => $label): ?>
          <label><input type="checkbox" name="cats[]" value="<?= e($key) ?>"> <?= e($label) ?></label>
        <?php endforeach; ?>
      </div>

      <label for="adate">Datum (optional, bestimmt die Reihenfolge; leer = jetzt)</label>
      <input id="adate" type="datetime-local" name="date">

      <div class="row"><button type="submit">Veröffentlichen</button></div>
    </form>
  </div>

  <div class="card">
    <h2>Neue Bilder hochladen</h2>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="upload">

      <label for="images">Bilder (JPG, PNG oder WebP; mehrere möglich)</label>
      <input id="images" type="file" name="images[]" accept="image/jpeg,image/png,image/webp" multiple required>
      <div class="hint">Jedes Bild wird automatisch verkleinert (max. <?= MAX_WIDTH ?> px Breite) und als JPG und WebP gespeichert. Am besten im Hochformat 4:5.</div>

      <label>Auf welchen Seiten soll es erscheinen?</label>
      <div class="cats">
        <?php foreach ($PAGES as $key => $label): ?>
          <label><input type="checkbox" name="cats[]" value="<?= e($key) ?>"> <?= e($label) ?></label>
        <?php endforeach; ?>
      </div>

      <label for="alt">Beschreibung (optional, für Suchmaschinen und Screenreader)</label>
      <input id="alt" type="text" name="alt" maxlength="200" placeholder="z. B. Konzertplakat Lucerne Symphony Orchestra">

      <label for="link">Link (optional, öffnet beim Klick auf das Bild)</label>
      <input id="link" type="url" name="link" placeholder="https://…">

      <div class="row"><button type="submit">Hochladen und veröffentlichen</button></div>
    </form>
  </div>

  <div class="card">
    <h2>Link-Karte aus einer Webseite (z. B. Pressekritik)</h2>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="add_card">

      <label for="url">Adresse des Artikels</label>
      <input id="url" type="url" name="url" placeholder="https://…" required>
      <div class="hint">Titel, Auszug, Bild und Name der Seite werden automatisch von dort gelesen. Im Karussell erscheint eine Karte, die beim Klick den Artikel öffnet.</div>

      <label>Auf welchen Seiten soll sie erscheinen?</label>
      <div class="cats">
        <?php foreach ($PAGES as $key => $label): ?>
          <label><input type="checkbox" name="cats[]" value="<?= e($key) ?>"> <?= e($label) ?></label>
        <?php endforeach; ?>
      </div>

      <label for="cdate">Datum (optional, bestimmt die Reihenfolge; leer = jetzt)</label>
      <input id="cdate" type="datetime-local" name="date">

      <div class="row"><button type="submit">Karte anlegen</button></div>
    </form>
  </div>

  <div class="card">
    <h2>Vorhandene News (<?= count($news) ?>)</h2>
    <div class="cats filter">
      <a class="chip <?= $filter === '' ? 'on' : '' ?>" href="./">Alle (<?= count($news) ?>)</a>
      <?php foreach ($PAGES as $key => $label): ?>
        <a class="chip <?= $filter === $key ? 'on' : '' ?>" href="./?seite=<?= e($key) ?>"><?= e($label) ?> (<?= $counts[$key] ?>)</a>
      <?php endforeach; ?>
    </div>
    <p class="hint"><?= $filter !== '' ? 'So erscheinen die Bilder auf der Seite „' . e($PAGES[$filter]) . '": von links nach rechts, neueste zuerst. Es werden die neuesten ' . MAX_SHOWN . ' angezeigt.' : 'Die Reihenfolge auf den Seiten richtet sich nach dem Datum: neueste zuerst. Wähle oben eine Seite, um ihre Reihenfolge zu sehen.' ?></p>
    <?php if (!$news): ?><p class="hint">Noch keine eigenen News. Solange hier nichts steht, zeigen die Seiten die alten News aus WordPress.</p><?php endif; ?>
    <?php foreach ($view as $pos => $it): $id = (string)($it['id'] ?? ''); $cats = (array)($it['cats'] ?? []); ?>
      <div class="item">
        <?php if (!empty($it['image'])): ?><img src="../<?= e((string)$it['image']) ?>" alt=""><?php else: ?><div class="noimg"><?= e((string)($it['title'] ?? 'Karte')) ?></div><?php endif; ?>
        <div>
          <div class="meta">
            <?php if ($filter !== ''): ?><strong>Platz <?= $pos + 1 ?></strong> &middot; <?php endif; ?>
            <?= e(implode(', ', array_map(fn($c) => $PAGES[$c] ?? $c, $cats))) ?>
            <?php if (($it['type'] ?? '') === 'article'): ?><span class="badge" style="background:#12396B;color:#fff;">Text-News</span><?php endif; ?>
            <?php if ($filter !== '' && $pos >= MAX_SHOWN): ?><span class="badge">wird nicht angezeigt</span><?php endif; ?>
          </div>
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <input type="hidden" name="seite" value="<?= e($filter) ?>">
            <label>Bild ersetzen (optional; JPG, PNG oder WebP)</label>
            <input type="file" name="image" accept="image/jpeg,image/png,image/webp">
            <div class="hint">Leer lassen, um das Bild zu behalten. Datum, Seiten, Link und Text bleiben beim Ersetzen erhalten.</div>
            <div class="cats">
              <?php foreach ($PAGES as $key => $label): ?>
                <label><input type="checkbox" name="cats[]" value="<?= e($key) ?>" <?= in_array($key, $cats, true) ? 'checked' : '' ?>> <?= e($label) ?></label>
              <?php endforeach; ?>
            </div>
            <label>Veröffentlicht am (bestimmt die Reihenfolge: neueste zuerst)</label>
            <input type="datetime-local" name="date" value="<?= e(ts_to_input((string)($it['ts'] ?? ''))) ?>">
            <input type="hidden" name="date_orig" value="<?= e(ts_to_input((string)($it['ts'] ?? ''))) ?>">
            <?php if (($it['type'] ?? '') === 'article'): ?>
            <label>Titel</label>
            <input type="text" name="title" maxlength="200" value="<?= e((string)($it['title'] ?? '')) ?>">
            <label>Text</label>
            <textarea name="body" rows="8" maxlength="20000"><?= e((string)($it['text'] ?? '')) ?></textarea>
            <div class="hint"><a href="../news-article.php?id=<?= e($id) ?>" target="_blank" rel="noopener" style="color:#12396B;">Eigene Seite ansehen</a></div>
            <label>Titel (Deutsch, optional)</label>
            <input type="text" name="title_de" maxlength="200" value="<?= e((string)($it['title_de'] ?? '')) ?>">
            <label>Text (Deutsch, optional)</label>
            <textarea name="body_de" rows="8" maxlength="20000" placeholder="Leer lassen, wenn es keine deutsche Fassung geben soll. Titel und Text müssen beide ausgefüllt sein."><?= e((string)($it['text_de'] ?? '')) ?></textarea>
            <?php if (!empty($it['title_de']) && !empty($it['text_de'])): ?><div class="hint"><a href="../news-article.php?id=<?= e($id) ?>&amp;lang=de" target="_blank" rel="noopener" style="color:#12396B;">Deutsche Seite ansehen</a></div><?php endif; ?>
            <?php elseif (($it['type'] ?? '') === 'card'): ?>
            <label>Titel</label>
            <input type="text" name="title" maxlength="200" value="<?= e((string)($it['title'] ?? '')) ?>">
            <label>Text</label>
            <textarea name="body" rows="5" maxlength="20000"><?= e((string)($it['text'] ?? '')) ?></textarea>
            <label>Name auf dem Foto (optional)</label>
            <input type="text" name="label" maxlength="80" value="<?= e((string)($it['label'] ?? '')) ?>" placeholder="z. B. Johannes Pierre | Bettac">
            <div class="hint">Erscheint groß und weiß oben im Bild. Mit „|“ trennen Sie die zwei Zeilen. Leer lassen = kein Name im Bild.</div>
            <label>Link</label>
            <input type="url" name="link" value="<?= e((string)($it['link'] ?? '')) ?>" placeholder="https://…">
            <?php else: ?>
            <label>Beschreibung</label>
            <input type="text" name="alt" maxlength="200" value="<?= e((string)($it['alt'] ?? '')) ?>">
            <label>Link</label>
            <input type="url" name="link" value="<?= e((string)($it['link'] ?? '')) ?>" placeholder="https://…">
            <?php endif; ?>
            <div class="row">
              <button type="submit" name="action" value="update">Speichern</button>
              <button class="light" type="submit" name="action" value="bump">Nach vorn (jetzt)</button>
            </div>
          </form>
          <form method="post" class="del">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <input type="hidden" name="seite" value="<?= e($filter) ?>">
            <div class="row">
              <label><input type="checkbox" name="confirm" value="1"> Wirklich löschen</label>
              <button class="danger" type="submit" name="action" value="delete">Löschen</button>
            </div>
          </form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
</main>
</body>
</html>
