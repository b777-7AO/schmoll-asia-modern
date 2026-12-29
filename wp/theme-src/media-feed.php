<?php
/**
 * Media feed: keeps the LinkedIn and WeChat rows of the Media page up to date without a theme upload.
 *
 * LinkedIn: WP-Cron reads site/assets/data/linkedin.json from the public repository (written by build/linkedin-sync.js),
 *           copies the pictures to uploads/sap-feed and stores the list. If nothing has been stored yet, or a read fails,
 *           the page keeps what it had: first the last good list, then the rows baked into the page itself.
 * WeChat:   article links come from Appearance > Media feed (paste a link) and from site/assets/data/wechat.json
 *           (weekly job build/media-weekly.js, or build/media-weekly.js --add <link>). The row shows the genuine follow code and, once there are any, the articles.
 */
if (!defined('ABSPATH')) exit;

define('SAP_FEED_RAW', 'https://raw.githubusercontent.com/b777-7AO/schmoll-asia-modern/main/site/');
define('SAP_FEED_CDN', 'https://cdn.jsdelivr.net/gh/b777-7AO/schmoll-asia-modern@main/site/');
define('SAP_WECHAT_URL', 'https://weixin.qq.com/r/QRzdxSDE5H2brWSm90lT'); // content of assets/wechat-official-qr.png

/* ---------- reading ---------- */
function sap_feed_get($rel) {
    foreach (array(SAP_FEED_RAW, SAP_FEED_CDN) as $base) {
        $r = wp_remote_get($base . $rel, array('timeout' => 12, 'limit_response_size' => 4 * MB_IN_BYTES));
        if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) return wp_remote_retrieve_body($r);
    }
    return '';
}

/** Saves picture bytes under uploads/sap-feed and returns the public path, or '' if they are not a picture. */
function sap_feed_store_image($bytes, $name) {
    $info = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
    $ext = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif');
    if (!$info || !isset($ext[$info[2]])) return '';
    $up = wp_upload_dir();
    $dir = trailingslashit($up['basedir']) . 'sap-feed';
    if (!wp_mkdir_p($dir)) return '';
    $file = sanitize_file_name($name) . '.' . $ext[$info[2]];
    if (file_put_contents($dir . '/' . $file, $bytes) === false) return '';
    return wp_make_link_relative(trailingslashit($up['baseurl']) . 'sap-feed/' . $file);
}

function sap_feed_title($text, $max = 90) {
    $t = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $text)));
    return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
}

function sap_feed_sync_linkedin() {
    $d = json_decode(sap_feed_get('assets/data/linkedin.json'), true);
    if (!is_array($d) || empty($d['posts']) || !is_array($d['posts'])) return 'LinkedIn: list not readable, kept the previous one';
    $old = array();
    foreach ((array) get_option('sap_feed_linkedin', array()) as $p) $old[$p['id']] = $p;
    $out = array();
    foreach ($d['posts'] as $p) {
        if (count($out) >= 6) break;
        $id = isset($p['id']) ? (string) $p['id'] : '';
        $url = isset($p['url']) ? (string) $p['url'] : '';
        if (!ctype_digit($id) || strpos($url, 'https://www.linkedin.com/') !== 0) continue;
        if (!empty($p['hidden']) || (isset($p['approved']) && $p['approved'] === false)) continue;
        $title = !empty($p['customTitle']) ? $p['customTitle'] : strtok((string) (isset($p['text']) ? $p['text'] : ''), "\n");
        if (sap_feed_title($title) === '') continue;
        $img = '';
        $src = isset($p['images'][0]) ? (string) $p['images'][0] : '';
        if (preg_match('#^assets/img/linkedin/[\w.-]+$#', $src)) {
            if (!empty($old[$id]['img']) && isset($old[$id]['src']) && $old[$id]['src'] === $src && file_exists(ABSPATH . ltrim($old[$id]['img'], '/'))) $img = $old[$id]['img'];
            else $img = sap_feed_store_image(sap_feed_get($src), pathinfo($src, PATHINFO_FILENAME));
        }
        $out[] = array('id' => $id, 'url' => $url, 'title' => sap_feed_title($title), 'src' => $src, 'img' => $img);
    }
    if (count($out) < 3) return 'LinkedIn: list too short, kept the previous one';
    update_option('sap_feed_linkedin', $out, false);
    return 'LinkedIn: ' . count($out) . ' posts shown, newest "' . $out[0]['title'] . '"';
}

/* ---------- WeChat ---------- */
/** Only public article addresses on mp.weixin.qq.com count. */
function sap_wechat_url($url) {
    $url = html_entity_decode(trim((string) $url), ENT_QUOTES);
    $url = preg_replace('/#.*$/', '', preg_replace('#^http://#', 'https://', $url));
    return preg_match('#^https://mp\.weixin\.qq\.com/s(/[\w-]{10,}|\?[\w=&%.+-]*__biz=[\w=&%.+-]+)#', $url) ? $url : '';
}

/** Reads title, account and cover from the article itself. */
function sap_wechat_read($url) {
    $r = wp_remote_get($url, array('timeout' => 25, 'limit_response_size' => MB_IN_BYTES,
        'user-agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15'));
    if (is_wp_error($r)) return array('why' => $r->get_error_message());
    if (wp_remote_retrieve_response_code($r) !== 200) return array('why' => 'WeChat answered ' . wp_remote_retrieve_response_code($r));
    $h = wp_remote_retrieve_body($r);
    $meta = function ($k) use ($h) {
        return preg_match('#<meta\s+property="' . preg_quote($k, '#') . '"\s+content="([^"]*)"#', $h, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
    };
    $account = preg_match('#id="js_name"[^>]*>\s*([^<]+?)\s*<#u', $h, $m) ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
    return array('title' => sap_feed_title($meta('og:title')), 'cover' => $meta('og:image'), 'account' => sap_feed_title($account), 'why' => 'no title in the page (' . strlen($h) . ' bytes' . (strpos($h, '环境异常') !== false ? ', WeChat asks for a visitor check' : '') . ')');
}

/** $image: picture already in the repository (weekly job) or in this site's own uploads (added by hand).
 *  WeChat shows this server a visitor check, so title and cover normally come from the weekly job or the form. */
function sap_wechat_entry($url, $title = '', $cover = '', $image = '') {
    $info = sap_feed_title($title) === '' ? sap_wechat_read($url) : array();
    if (!empty($info['title'])) $title = $info['title'];
    if (!empty($info['cover'])) $cover = $info['cover'];
    if (sap_feed_title($title) === '') return array();
    $img = '';
    if (preg_match('#^assets/img/wechat/[\w.-]+$#', $image)) $img = sap_feed_store_image(sap_feed_get($image), 'wechat-' . md5($url));
    elseif (preg_match('#^(?:https://(?:www\.)?schmoll-asia\.com)?(/wp-content/uploads/[\w./%-]+\.(?:jpe?g|png|webp))$#i', $image, $m)) $img = $m[1];
    $host = (string) wp_parse_url($cover, PHP_URL_HOST);
    if ($img === '' && preg_match('/(^|\.)qpic\.cn$/', $host)) {
        $r = wp_remote_get(set_url_scheme($cover, 'https'), array('timeout' => 15, 'limit_response_size' => 6 * MB_IN_BYTES));
        if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) $img = sap_feed_store_image(wp_remote_retrieve_body($r), 'wechat-' . md5($url));
    }
    return array('url' => $url, 'title' => sap_feed_title($title), 'img' => $img, 'account' => isset($info['account']) ? $info['account'] : '');
}

/** Articles found by the weekly job join the ones added by hand; removed ones stay away. */
function sap_feed_sync_wechat() {
    $d = json_decode(sap_feed_get('assets/data/wechat.json'), true);
    if (!is_array($d) || !isset($d['articles']) || !is_array($d['articles'])) return 'WeChat: list not readable, kept the previous one';
    $list = (array) get_option('sap_feed_wechat', array());
    $known = array_merge(wp_list_pluck($list, 'url'), (array) get_option('sap_feed_wechat_removed', array()));
    $new = array();
    foreach (array_slice($d['articles'], 0, 12) as $a) {
        $url = sap_wechat_url(isset($a['url']) ? $a['url'] : '');
        if ($url === '' || in_array($url, $known, true)) continue;
        $e = sap_wechat_entry($url, isset($a['title']) ? $a['title'] : '', isset($a['cover']) ? $a['cover'] : '', isset($a['image']) ? (string) $a['image'] : '');
        if ($e) $new[] = $e;
    }
    if ($new) update_option('sap_feed_wechat', array_slice(array_merge($new, $list), 0, 30), false);
    return 'WeChat: ' . count($new) . ' new, ' . (count($list) + count($new)) . ' in the list';
}

function sap_feed_sync() {
    $log = array(sap_feed_sync_linkedin(), sap_feed_sync_wechat());
    update_option('sap_feed_status', array('time' => time(), 'log' => $log), false);
    return $log;
}
add_action('sap_feed_cron', 'sap_feed_sync');
add_action('init', function () {
    if (!wp_next_scheduled('sap_feed_cron')) wp_schedule_event(time() + 30, 'twicedaily', 'sap_feed_cron');
});
add_action('switch_theme', function () { wp_clear_scheduled_hook('sap_feed_cron'); });

/* The weekly job asks for a refresh right after publishing. Public, but it can only re-read our own list, once every five minutes. */
add_action('rest_api_init', function () {
    register_rest_route('sap/v1', '/feed-refresh', array(
        'methods' => 'POST', 'permission_callback' => '__return_true',
        'callback' => function () {
            if (get_transient('sap_feed_lock')) return new WP_REST_Response(array('ok' => false, 'wait' => true), 429);
            set_transient('sap_feed_lock', 1, 5 * MINUTE_IN_SECONDS);
            return new WP_REST_Response(array('ok' => true, 'log' => sap_feed_sync()), 200);
        },
    ));
});

/* ---------- output ---------- */
function sap_feed_icon($which) {
    $path = array(
        'li' => 'M4.98 3.5C4.98 4.88 3.87 6 2.5 6S0 4.88 0 3.5 1.12 1 2.5 1s2.48 1.12 2.48 2.5zM.24 8.16h4.52V23H.24V8.16zM8.34 8.16h4.33v2.03h.06c.6-1.14 2.08-2.34 4.28-2.34 4.58 0 5.42 3.01 5.42 6.93V23h-4.51v-7.29c0-1.74-.03-3.98-2.42-3.98-2.43 0-2.8 1.9-2.8 3.86V23H8.34V8.16z',
        'wx' => 'M8.691 2.188C3.891 2.188 0 5.476 0 9.53c0 2.212 1.17 4.203 3.002 5.55a.59.59 0 0 1 .213.665l-.39 1.48c-.019.07-.048.141-.048.213 0 .163.13.295.29.295a.326.326 0 0 0 .167-.054l1.903-1.114a.864.864 0 0 1 .717-.098 10.16 10.16 0 0 0 2.837.403c.276 0 .543-.027.811-.05-.857-2.578.157-4.972 1.932-6.446 1.703-1.415 3.882-1.98 5.853-1.838-.576-3.583-4.196-6.348-8.596-6.348zM5.785 5.991c.642 0 1.162.529 1.162 1.18a1.17 1.17 0 0 1-1.162 1.178A1.17 1.17 0 0 1 4.623 7.17c0-.651.52-1.18 1.162-1.18zm5.813 0c.642 0 1.162.529 1.162 1.18a1.17 1.17 0 0 1-1.162 1.178 1.17 1.17 0 0 1-1.162-1.178c0-.651.52-1.18 1.162-1.18zm5.34 2.867c-1.797-.052-3.746.512-5.28 1.786-1.72 1.428-2.687 3.72-1.78 6.22.942 2.453 3.666 4.229 6.884 4.229.826 0 1.622-.12 2.361-.336a.722.722 0 0 1 .598.082l1.584.926a.272.272 0 0 0 .14.047c.134 0 .24-.111.24-.247 0-.06-.023-.12-.038-.177l-.327-1.233a.582.582 0 0 1-.023-.156.49.49 0 0 1 .201-.398C23.024 18.48 24 16.82 24 14.98c0-3.21-2.931-5.837-6.656-6.088V8.89c-.135-.01-.27-.027-.407-.03zm-2.53 3.274c.535 0 .969.44.969.982a.976.976 0 0 1-.969.983.976.976 0 0 1-.969-.983c0-.542.434-.982.97-.982zm4.844 0c.535 0 .969.44.969.982a.976.976 0 0 1-.969.983.976.976 0 0 1-.969-.983c0-.542.434-.982.969-.982z',
    );
    return '<svg viewBox="0 0 24 24" width="' . ($which === 'wx' ? 14 : 12) . '" height="' . ($which === 'wx' ? 14 : 12) . '" aria-hidden="true"><path fill="currentColor" d="' . $path[$which] . '"/></svg>';
}

function sap_feed_panel($p, $which) {
    $img = !empty($p['img']) ? '<img src="' . esc_url($p['img']) . '" alt="" loading="lazy" width="640" height="360" onerror="this.hidden=true">' : '';
    return '
  <a class="fam-panel fam-panel--img" href="' . esc_url($p['url']) . '" target="_blank" rel="noopener noreferrer">
    ' . $img . '
    <span class="fam-panel__inner">
      <span class="fam-panel__head"><span>' . sap_feed_icon($which) . ($which === 'wx' ? ' WeChat ↗' : ' LinkedIn ↗') . '<span class="visually-hidden" data-i18n="m.external">(external link)</span></span></span>
      <span class="fam-panel__title fam-panel__title--s"' . ($which === 'wx' ? ' translate="no"' : '') . '>' . esc_html($p['title']) . '</span>
      <span class="fam-panel__more"><span data-i18n="li.view">View post</span> <span aria-hidden="true">↗</span></span>
    </span>
  </a>';
}

function sap_wechat_row($articles) {
    $qr = get_theme_file_uri('assets/wechat-official-qr.png');
    $arrow = function ($dir, $label, $d) {
        return '<button type="button" class="fam-row__' . $dir . ' is-hidden" aria-label="' . $label . '"><svg viewBox="0 0 16 16" width="18" height="18" aria-hidden="true"><path d="' . $d . '" stroke="currentColor" stroke-width="1.8" fill="none"/></svg></button>';
    };
    $panels = '';
    foreach (array_slice($articles, 0, 6) as $a) $panels .= sap_feed_panel($a, 'wx');
    return '
<section class="fam-row fam-row--wx" id="wechat">
  <style>.fam-panel--wx{flex-direction:row;align-items:center;gap:24px;flex-basis:clamp(320px,32vw,460px);background:var(--grey-200)}.fam-panel--wx img{width:148px;height:148px;flex:none;background:#fff}.fam-panel--wx .fam-panel__title{display:flex;flex-direction:column;gap:12px}@media(hover:hover){.fam-panel--wx{pointer-events:none}}@media(max-width:700px){.fam-panel--wx{flex-basis:100%;gap:18px;padding:22px 20px}.fam-panel--wx img{width:124px;height:124px}}</style>
  <div class="container"><h2 class="fam-row__h" data-i18n="foot.wechat">Our WeChat</h2></div>
  <div class="container fam-row__wrap">
    <div class="fam-row__slider">
  <a class="fam-panel fam-panel--wx" href="' . esc_url(SAP_WECHAT_URL) . '" target="_blank" rel="noopener noreferrer">
    <img src="' . esc_url($qr) . '" alt="WeChat QR code of Schmoll Asia Pacific" width="148" height="148">
    <span class="fam-panel__title fam-panel__title--s">' . str_replace('"14"', '"26"', sap_feed_icon('wx')) . '<span data-i18n="li.follow">Follow Schmoll Asia Pacific</span></span>
  </a>' . $panels . '</div>
    ' . $arrow('prev', 'Scroll left', 'M14 8H3M7 4L3 8l4 4') . '
    ' . $arrow('next', 'Scroll right', 'M2 8h11M9 4l4 4-4 4') . '
  </div>
</section>';
}

/** Puts the stored posts into the LinkedIn row of the Media page and adds the WeChat row below it. */
function sap_feed_render($html) {
    // the picture formerly labelled "Our WeChat" on the contact page opens a recruitment form, not the account
    $html = preg_replace('#/wp-content/plugins/schmoll-assets-\d+/img/wechat-qr\.png#', wp_make_link_relative(get_theme_file_uri('assets/wechat-official-qr.png')), $html);
    if (!is_page('news')) return $html;
    $start = strpos($html, '<section class="fam-row fam-row--li" id="linkedin">');
    $end = $start === false ? false : strpos($html, '</section>', $start);
    if ($end === false) return $html;
    $end += strlen('</section>');
    $row = substr($html, $start, $end - $start);
    $posts = (array) get_option('sap_feed_linkedin', array());
    $open = '<div class="fam-row__slider">';
    $a = strpos($row, $open);
    $b = strpos($row, '<a class="fam-panel fam-panel--follow"');
    if (count($posts) >= 3 && $a !== false && $b !== false && $b > $a) {
        $cards = '';
        foreach ($posts as $p) $cards .= sap_feed_panel($p, 'li');
        $row = substr($row, 0, $a + strlen($open)) . $cards . "\n  " . substr($row, $b);
    }
    return substr($html, 0, $start) . $row . sap_wechat_row((array) get_option('sap_feed_wechat', array())) . substr($html, $end);
}

/* ---------- Appearance > Media feed ---------- */
add_action('admin_menu', function () {
    add_theme_page('Media feed', 'Media feed', 'manage_options', 'sap-media-feed', 'sap_feed_admin');
});
function sap_feed_admin() {
    $note = '';
    if (isset($_POST['sap_do']) && check_admin_referer('sap_media_feed')) {
        $do = sanitize_key($_POST['sap_do']);
        $list = (array) get_option('sap_feed_wechat', array());
        $gone = (array) get_option('sap_feed_wechat_removed', array());
        $url = sap_wechat_url(isset($_POST['sap_url']) ? wp_unslash($_POST['sap_url']) : '');
        if ($do === 'refresh') $note = implode(' | ', sap_feed_sync());
        elseif ($url === '') $note = 'This is not a WeChat article link. It has to start with https://mp.weixin.qq.com/s';
        elseif ($do === 'add') {
            if (in_array($url, wp_list_pluck($list, 'url'), true)) $note = 'This article is already in the list.';
            else {
                $e = sap_wechat_entry($url, isset($_POST['sap_title']) ? sanitize_text_field(wp_unslash($_POST['sap_title'])) : '', '', isset($_POST['sap_image']) ? trim(wp_unslash($_POST['sap_image'])) : '');
                if (!$e) $note = 'WeChat did not return a title. Please type the title as well and add it again.';
                else { array_unshift($list, $e); update_option('sap_feed_wechat', $list, false); update_option('sap_feed_wechat_removed', array_values(array_diff($gone, array($url))), false); $note = 'Added: ' . $e['title']; }
            }
        } elseif ($do === 'remove') {
            update_option('sap_feed_wechat', array_values(array_filter($list, function ($e) use ($url) { return $e['url'] !== $url; })), false);
            $gone[] = $url; update_option('sap_feed_wechat_removed', array_values(array_unique($gone)), false); $note = 'Removed.';
        }
    }
    $st = (array) get_option('sap_feed_status', array());
    echo '<div class="wrap"><h1>Media feed</h1>';
    if ($note !== '') echo '<div class="notice notice-info"><p>' . esc_html($note) . '</p></div>';
    echo '<h2>Add a WeChat article</h2><p>In WeChat open the published article, choose Copy link and paste it here with its title. The picture is optional: upload it under Media and paste its address. The newest entry stands first, the page shows six.</p><form method="post">';
    wp_nonce_field('sap_media_feed');
    echo '<p><input type="text" class="large-text" name="sap_url" placeholder="https://mp.weixin.qq.com/s/..." required></p><p><input type="text" class="large-text" name="sap_title" placeholder="Title of the article" required></p><p><input type="text" class="large-text" name="sap_image" placeholder="Picture address (optional): https://schmoll-asia.com/wp-content/uploads/..."></p><p><button class="button button-primary" name="sap_do" value="add">Add article</button></p></form>';
    echo '<h2>WeChat articles on the Media page</h2>';
    $list = (array) get_option('sap_feed_wechat', array());
    if (!$list) echo '<p>None yet. Visitors see only the follow code.</p>';
    foreach ($list as $e) {
        echo '<form method="post" style="margin:6px 0">'; wp_nonce_field('sap_media_feed');
        echo '<input type="hidden" name="sap_url" value="' . esc_attr($e['url']) . '"><button class="button button-small" name="sap_do" value="remove">Remove</button> <a href="' . esc_url($e['url']) . '" target="_blank" rel="noopener">' . esc_html($e['title']) . '</a> ' . esc_html($e['account']) . '</form>';
    }
    echo '<h2>Automatic update</h2><p>LinkedIn posts are read twice a day. Last run: ' . esc_html(!empty($st['time']) ? wp_date('Y-m-d H:i', $st['time']) : 'never') . '</p><p>' . esc_html(implode(' | ', isset($st['log']) ? $st['log'] : array())) . '</p><form method="post">';
    wp_nonce_field('sap_media_feed');
    echo '<p><button class="button" name="sap_do" value="refresh">Update now</button></p></form></div>';
}
