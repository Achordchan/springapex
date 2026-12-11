<?php
/**
 * IndexNow：产品、方案、案例、文章、页面发布、改动或下线时，通知 Bing 等 IndexNow 引擎（ChatGPT 搜索和
 * Copilot 都从 Bing 索引取结果），不用等下次读 sitemap。
 *
 * 密钥是 32 位十六进制随机串，第一次要提交时生成，存 option springapex_indexnow_key，在 /<密钥>.txt 回应
 * （.txt 请求由 nginx 的 location / 交给 WordPress，见 deploy/nginx-norenspring.com.conf）。
 * 要提交的网址先进队列，1 分钟后由 WP-Cron 一次批量 POST，同一篇连改几次也只发一次；POST 失败队列不动，
 * 1 小时后再发。队列每个网址单独一行 option（springapex_indexnow_q_<md5>，值是「网址|版本」）：并发保存各写各的行，
 * 不会互相覆盖；发送时直接查库，成功后只删版本没变的行，发送途中又改过的网址留着下次发。
 * 只有线上站提交：home_url 的主机是 www.norenspring.com，并且「建议搜索引擎不索引」没勾（blog_public = 1）。
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

const SPRINGAPEX_INDEXNOW_ENDPOINT = 'https://api.indexnow.org/indexnow';
const SPRINGAPEX_INDEXNOW_HOST = 'www.norenspring.com';
const SPRINGAPEX_INDEXNOW_KEY_OPTION = 'springapex_indexnow_key';
const SPRINGAPEX_INDEXNOW_QUEUE_PREFIX = 'springapex_indexnow_q_';
const SPRINGAPEX_INDEXNOW_HOOK = 'springapex_indexnow_send';
const SPRINGAPEX_INDEXNOW_BATCH = 10000;

function springapex_indexnow_enabled(): bool
{
    if ((string) get_option('blog_public') !== '1') {
        return false;
    }
    return strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST)) === SPRINGAPEX_INDEXNOW_HOST;
}

function springapex_indexnow_valid_key(mixed $key): bool
{
    return is_string($key) && preg_match('/^[a-f0-9]{32}\z/', $key) === 1;
}

/** 已存的密钥；还没有（或坏了）且 $create 为 false 时返回 ''。 */
function springapex_indexnow_key(bool $create = false): string
{
    $key = get_option(SPRINGAPEX_INDEXNOW_KEY_OPTION, '');
    if (springapex_indexnow_valid_key($key)) {
        return $key;
    }
    if (!$create) {
        return '';
    }
    $fresh = bin2hex(random_bytes(16));
    // 另一个请求先存了密钥时 add_option 失败，就用那一个。
    if (!add_option(SPRINGAPEX_INDEXNOW_KEY_OPTION, $fresh, '', false) && !springapex_indexnow_valid_key(get_option(SPRINGAPEX_INDEXNOW_KEY_OPTION, ''))) {
        update_option(SPRINGAPEX_INDEXNOW_KEY_OPTION, $fresh, false);
    }
    $key = get_option(SPRINGAPEX_INDEXNOW_KEY_OPTION, '');
    return springapex_indexnow_valid_key($key) ? $key : '';
}

/** /<密钥>.txt 回应密钥本身，其他地址不接管。 */
function springapex_serve_indexnow_key(WP $wp): void
{
    if (!preg_match('/^([a-f0-9]{32})\.txt\z/', $wp->request, $match) || !springapex_indexnow_enabled()) {
        return;
    }
    $key = springapex_indexnow_key();
    if ($key === '' || !hash_equals($key, $match[1])) {
        return;
    }
    status_header(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex');
    header('Cache-Control: public, max-age=86400');
    header('Content-Length: 32');
    echo $key;
    exit;
}
add_action('parse_request', 'springapex_serve_indexnow_key', 1);

/** 前台能打开的内容才提交：公开可访问的文章类型（询盘、作者等后台类型不算），且没有密码。 */
function springapex_indexnow_post_counts(WP_Post $post): bool
{
    return $post->post_status === 'publish' && $post->post_password === '' && $post->post_type !== 'attachment' && is_post_type_viewable($post->post_type);
}

/** 把网址加进队列（去重，只收本站地址），1 分钟后发送。 */
function springapex_indexnow_queue(array $urls): void
{
    if (!springapex_indexnow_enabled()) {
        return;
    }
    $prefix = 'https://' . SPRINGAPEX_INDEXNOW_HOST . '/';
    $urls = array_filter($urls, static fn($url): bool => is_string($url) && str_starts_with($url, $prefix));
    if (!$urls) {
        return;
    }
    foreach (array_unique($urls) as $url) {
        // 版本每次都不同，所以同一网址再改一次一定会写库，发送那边据此知道它在发送途中又变过。
        springapex_indexnow_upsert(SPRINGAPEX_INDEXNOW_QUEUE_PREFIX . md5($url), $url . '|' . uniqid('', true));
    }
    if (!wp_next_scheduled(SPRINGAPEX_INDEXNOW_HOOK)) {
        wp_schedule_single_event(time() + 60, SPRINGAPEX_INDEXNOW_HOOK);
    }
}

/**
 * 队列行的原子写入：一条 INSERT … ON DUPLICATE KEY UPDATE，行在就改、不在就建。update_option() 先读再 UPDATE，
 * 中间要是发送那边刚好把这行删了，UPDATE 改到 0 行，这次改动就丢了。
 */
function springapex_indexnow_upsert(string $name, string $value): void
{
    global $wpdb;
    if (!is_object($wpdb)) {
        return;
    }
    $autoload = function_exists('wp_determine_option_autoload_value')
        ? wp_determine_option_autoload_value($name, $value, $value, false)
        : 'no';
    $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)"
        . ' ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)',
        $name,
        $value,
        $autoload
    ));
    wp_cache_delete($name, 'options');
    wp_cache_delete('notoptions', 'options');
    wp_cache_delete('alloptions', 'options');
}

/**
 * 一篇文章在这次请求里被保存、发布、下线或删除时，先记下它和它所有子孙页面当时的公开网址；请求结束时（shutdown：编辑器经
 * REST 另存的分类、删除父页面后子页面的改挂都已完成）再比：
 * - 这一篇现在公开：报它最终的网址；第一次公开的，连带它的列表页（/news/ 等）和首页。
 * - 它之前公开、现在不公开（下线、回收站、加密码、删除）或网址变了（改别名、上级、%category% 的分类）：报旧网址。
 * - 子孙页面各看各的（父页面带密码不影响子页面）：网址变了新旧都报，不再公开的报旧网址。
 */
const SPRINGAPEX_INDEXNOW_PAGE_SIZE = 200;

/** @return array<int, WP_Post> 这一篇的全部子孙页面（分层文章类型才有，草稿、回收站里的也算在内以便往下找），逐层分页查，每次最多 200 条。 */
function springapex_indexnow_descendants(WP_Post $post): array
{
    if (!is_post_type_hierarchical($post->post_type)) {
        return [];
    }
    $found = [];
    $parents = [$post->ID];
    while ($parents) {
        $next = [];
        foreach (array_chunk($parents, SPRINGAPEX_INDEXNOW_PAGE_SIZE) as $chunk) {
            for ($page = 1; ; $page++) {
                $children = get_posts([
                    'post_type' => $post->post_type,
                    // 'any' 不含回收站：回收站里的中间页面下面可能还有已发布的页面，也要往下找。
                    'post_status' => ['publish', 'future', 'draft', 'pending', 'private', 'trash'],
                    'post_parent__in' => $chunk,
                    'posts_per_page' => SPRINGAPEX_INDEXNOW_PAGE_SIZE,
                    'paged' => $page,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'no_found_rows' => true,
                    'suppress_filters' => true,
                ]);
                foreach ($children as $child) {
                    if ($child instanceof WP_Post && $child->ID !== $post->ID && !isset($found[$child->ID])) {
                        $found[$child->ID] = $child;
                        $next[] = $child->ID;
                    }
                }
                if (count($children) < SPRINGAPEX_INDEXNOW_PAGE_SIZE) {
                    break;
                }
            }
        }
        $parents = $next;
    }
    return $found;
}

/**
 * 记下保存前的状态（每篇每个请求只记第一次）。$was_public 为 null 时按文章现在的状态算；发布钩子里文章已经是发布状态，
 * 由调用方给出发布前是否公开。
 */
function springapex_indexnow_remember(int $post_id, ?bool $was_public = null): void
{
    if (isset($GLOBALS['springapex_indexnow_before'][$post_id]) || !springapex_indexnow_enabled()) {
        return;
    }
    $post = get_post($post_id);
    if (!$post instanceof WP_Post || $post->post_type === 'attachment' || wp_is_post_revision($post) || wp_is_post_autosave($post) || !is_post_type_viewable($post->post_type)) {
        return;
    }
    $public = $was_public ?? springapex_indexnow_post_counts($post);
    $urls = $public ? [$post_id => (string) get_permalink($post)] : [];
    foreach (springapex_indexnow_descendants($post) as $id => $child) {
        if (springapex_indexnow_post_counts($child)) {
            $urls[$id] = (string) get_permalink($child);
        }
    }
    $GLOBALS['springapex_indexnow_before'][$post_id] = ['public' => $public, 'urls' => $urls];
}

function springapex_indexnow_before_update(int $post_id): void
{
    springapex_indexnow_remember($post_id);
}
add_action('pre_post_update', 'springapex_indexnow_before_update', 10, 1);
// 移到回收站时，WordPress 在 pre_post_update 之前就给别名加了 __trashed，所以在 wp_trash_post 先记下原网址。
add_action('wp_trash_post', 'springapex_indexnow_before_update', 10, 1);

/** 新建直接发布的文章没有 pre_post_update，在这里记下（发布前不公开）；改动已发布的文章时这里也兜底。 */
function springapex_indexnow_on_transition(string $new_status, string $old_status, WP_Post $post): void
{
    if ($new_status === 'publish' || $old_status === 'publish') {
        springapex_indexnow_remember($post->ID, $old_status === 'publish' ? null : false);
    }
}
add_action('transition_post_status', 'springapex_indexnow_on_transition', 10, 3);

/** 不经回收站直接删除：删之前记下，删完（子页面已改挂）再比。 */
function springapex_indexnow_on_delete(int $post_id): void
{
    springapex_indexnow_remember($post_id);
}
add_action('before_delete_post', 'springapex_indexnow_on_delete', 10, 1);

function springapex_indexnow_settle(): void
{
    $before = $GLOBALS['springapex_indexnow_before'] ?? [];
    $GLOBALS['springapex_indexnow_before'] = [];
    $urls = [];
    foreach ($before as $post_id => $snapshot) {
        $post = get_post($post_id);
        if ($post instanceof WP_Post && springapex_indexnow_post_counts($post)) {
            $urls[] = (string) get_permalink($post);
            if (!$snapshot['public']) {
                $archive = get_post_type_archive_link($post->post_type);
                if (is_string($archive)) {
                    $urls[] = $archive;
                }
                $urls[] = home_url('/');
            }
        }
        foreach ($snapshot['urls'] as $id => $url) {
            $item = $id === $post_id ? $post : get_post($id);
            $now = $item instanceof WP_Post && springapex_indexnow_post_counts($item) ? (string) get_permalink($item) : '';
            if ($now !== $url) {
                $urls[] = $url;
                if ($now !== '') {
                    $urls[] = $now;
                }
            }
        }
    }
    if ($urls) {
        springapex_indexnow_queue($urls);
    }
}
add_action('shutdown', 'springapex_indexnow_settle', 0);

/**
 * 队列里的行，直接查库（不经 option 缓存）：option_name => 「网址|版本」。
 *
 * @return array<string, string>
 */
function springapex_indexnow_queued(int $limit): array
{
    global $wpdb;
    if (!is_object($wpdb)) {
        return [];
    }
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT %d",
        $wpdb->esc_like(SPRINGAPEX_INDEXNOW_QUEUE_PREFIX) . '%',
        $limit
    ), ARRAY_A);
    $queued = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $queued[(string) $row['option_name']] = (string) $row['option_value'];
    }
    return $queued;
}

/** 发送队列里的网址（每批最多 1 万条），成功的移出队列；失败的 1 小时后再发。 */
function springapex_indexnow_send(): void
{
    if (!springapex_indexnow_enabled()) {
        return;
    }
    $queued = springapex_indexnow_queued(SPRINGAPEX_INDEXNOW_BATCH);
    if (!$queued) {
        return;
    }
    $key = springapex_indexnow_key(true);
    if ($key === '') {
        return;
    }
    $batch = array_values(array_unique(array_map(static fn(string $value): string => explode('|', $value, 2)[0], $queued)));
    $response = wp_remote_post(SPRINGAPEX_INDEXNOW_ENDPOINT, [
        'timeout' => 15,
        'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
        'body' => (string) wp_json_encode([
            'host' => SPRINGAPEX_INDEXNOW_HOST,
            'key' => $key,
            'keyLocation' => 'https://' . SPRINGAPEX_INDEXNOW_HOST . '/' . $key . '.txt',
            'urlList' => $batch,
        ], JSON_UNESCAPED_SLASHES),
    ]);
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    if ($code === 200 || $code === 202) {
        // 只删发出去的那一版；发送途中又改过的网址版本变了，删不掉，留着下次发。
        foreach ($queued as $name => $value) {
            springapex_delete_option_if_unchanged($name, $value);
        }
        if (springapex_indexnow_queued(1) && !wp_next_scheduled(SPRINGAPEX_INDEXNOW_HOOK)) {
            wp_schedule_single_event(time() + 60, SPRINGAPEX_INDEXNOW_HOOK);
        }
        return;
    }
    if (!wp_next_scheduled(SPRINGAPEX_INDEXNOW_HOOK)) {
        wp_schedule_single_event(time() + HOUR_IN_SECONDS, SPRINGAPEX_INDEXNOW_HOOK);
    }
}
add_action(SPRINGAPEX_INDEXNOW_HOOK, 'springapex_indexnow_send');

/**
 * 发送时站点暂时禁止索引（blog_public 为 0）会直接返回、不再排下一次；重新允许索引时，队列里还有网址就排上发送。
 */
function springapex_indexnow_on_blog_public(mixed $old_value, mixed $value): void
{
    if ((string) $value === '1' && springapex_indexnow_enabled() && springapex_indexnow_queued(1) && !wp_next_scheduled(SPRINGAPEX_INDEXNOW_HOOK)) {
        wp_schedule_single_event(time() + 60, SPRINGAPEX_INDEXNOW_HOOK);
    }
}
add_action('update_option_blog_public', 'springapex_indexnow_on_blog_public', 10, 2);
