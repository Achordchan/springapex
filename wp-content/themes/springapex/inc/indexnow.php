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

/** 新发布或改动：这一篇的网址；第一次发布时连带它的列表页（/news/ 等）和首页。 */
function springapex_indexnow_on_transition(string $new_status, string $old_status, WP_Post $post): void
{
    if ($new_status !== 'publish' || !springapex_indexnow_post_counts($post) || wp_is_post_revision($post) || wp_is_post_autosave($post)) {
        return;
    }
    $urls = [(string) get_permalink($post)];
    if ($old_status !== 'publish') {
        $archive = get_post_type_archive_link($post->post_type);
        if (is_string($archive)) {
            $urls[] = $archive;
        }
        $urls[] = home_url('/');
    }
    springapex_indexnow_queue($urls);
}
add_action('transition_post_status', 'springapex_indexnow_on_transition', 10, 3);

/**
 * 改了网址、下线、移到回收站或加了密码：旧网址也要报，引擎才会去确认它已 404、跳转或不再公开。
 * 保存之前（pre_post_update，这时分类还没改，%category% 之类的网址还是旧的）记下这一篇和它所有已发布子页面的网址；
 * 请求结束时（shutdown，编辑器经 REST 另存的分类也已写好）再比：不再公开的报旧网址，网址变了的新旧都报。
 * 改父页面的别名或上级时，跟着变网址的子页面也这样报。之前就不公开的（草稿、本来就带密码的）不报。
 */
const SPRINGAPEX_INDEXNOW_MAX_DESCENDANTS = 500;

/** @return array<int, WP_Post> 这一篇已发布的子孙页面（分层文章类型才有），最多 500 个。 */
function springapex_indexnow_descendants(WP_Post $post): array
{
    if (!is_post_type_hierarchical($post->post_type)) {
        return [];
    }
    $found = [];
    $parents = [$post->ID];
    while ($parents && count($found) < SPRINGAPEX_INDEXNOW_MAX_DESCENDANTS) {
        $children = get_posts([
            'post_type' => $post->post_type,
            'post_status' => 'publish',
            'post_parent__in' => $parents,
            'numberposts' => SPRINGAPEX_INDEXNOW_MAX_DESCENDANTS,
            'orderby' => 'ID',
            'order' => 'ASC',
            'suppress_filters' => true,
        ]);
        $parents = [];
        foreach ($children as $child) {
            if ($child instanceof WP_Post && $child->ID !== $post->ID && !isset($found[$child->ID])) {
                $found[$child->ID] = $child;
                $parents[] = $child->ID;
            }
        }
    }
    return array_slice($found, 0, SPRINGAPEX_INDEXNOW_MAX_DESCENDANTS, true);
}

function springapex_indexnow_remember(int $post_id): void
{
    if (isset($GLOBALS['springapex_indexnow_before'][$post_id]) || !springapex_indexnow_enabled()) {
        return;
    }
    $post = get_post($post_id);
    if (!$post instanceof WP_Post || !springapex_indexnow_post_counts($post)) {
        return;
    }
    $urls = [$post_id => (string) get_permalink($post)];
    foreach (springapex_indexnow_descendants($post) as $id => $child) {
        if (springapex_indexnow_post_counts($child)) {
            $urls[$id] = (string) get_permalink($child);
        }
    }
    $GLOBALS['springapex_indexnow_before'][$post_id] = $urls;
}
add_action('pre_post_update', 'springapex_indexnow_remember', 10, 1);

function springapex_indexnow_settle(): void
{
    $before = $GLOBALS['springapex_indexnow_before'] ?? [];
    $GLOBALS['springapex_indexnow_before'] = [];
    $urls = [];
    foreach ($before as $old) {
        foreach ($old as $id => $url) {
            $post = get_post($id);
            $now = $post instanceof WP_Post && springapex_indexnow_post_counts($post) ? (string) get_permalink($post) : '';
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

/** 不经回收站直接删除（EMPTY_TRASH_DAYS 为 0 或强制删除）不触发上面两个钩子：删之前把网址报上。 */
function springapex_indexnow_on_delete(int $post_id, WP_Post $post): void
{
    if (springapex_indexnow_post_counts($post)) {
        springapex_indexnow_queue([(string) get_permalink($post)]);
    }
}
add_action('before_delete_post', 'springapex_indexnow_on_delete', 10, 2);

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
