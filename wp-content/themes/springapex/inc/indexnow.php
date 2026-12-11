<?php
/**
 * IndexNow：产品、方案、案例、文章、页面发布、改动或下线时，通知 Bing 等 IndexNow 引擎（ChatGPT 搜索和
 * Copilot 都从 Bing 索引取结果），不用等下次读 sitemap。
 *
 * 密钥是 32 位十六进制随机串，第一次要提交时生成，存 option springapex_indexnow_key，在 /<密钥>.txt 回应
 * （.txt 请求由 nginx 的 location / 交给 WordPress，见 deploy/nginx-norenspring.com.conf）。
 * 要提交的网址先进队列（option springapex_indexnow_queue），1 分钟后由 WP-Cron 一次批量 POST，
 * 同一篇连改几次也只发一次；POST 失败队列不动，1 小时后再发。
 * 只有线上站提交：home_url 的主机是 www.norenspring.com，并且「建议搜索引擎不索引」没勾（blog_public = 1）。
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

const SPRINGAPEX_INDEXNOW_ENDPOINT = 'https://api.indexnow.org/indexnow';
const SPRINGAPEX_INDEXNOW_HOST = 'www.norenspring.com';
const SPRINGAPEX_INDEXNOW_KEY_OPTION = 'springapex_indexnow_key';
const SPRINGAPEX_INDEXNOW_QUEUE_OPTION = 'springapex_indexnow_queue';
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
    $queue = get_option(SPRINGAPEX_INDEXNOW_QUEUE_OPTION, []);
    $queue = array_values(array_unique(array_merge(is_array($queue) ? $queue : [], array_values($urls))));
    update_option(SPRINGAPEX_INDEXNOW_QUEUE_OPTION, $queue, false);
    if (!wp_next_scheduled(SPRINGAPEX_INDEXNOW_HOOK)) {
        wp_schedule_single_event(time() + 60, SPRINGAPEX_INDEXNOW_HOOK);
    }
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

/** 改了网址、下线或移到回收站：旧网址也要报，引擎才会去确认它已 404 或跳转。 */
function springapex_indexnow_on_update(int $post_id, WP_Post $after, WP_Post $before): void
{
    if (!springapex_indexnow_post_counts($before)) {
        return;
    }
    $old = (string) get_permalink($before);
    if ($after->post_status !== 'publish' || $old !== (string) get_permalink($after)) {
        springapex_indexnow_queue([$old]);
    }
}
add_action('post_updated', 'springapex_indexnow_on_update', 10, 3);

/** 发送队列里的网址（每批最多 1 万条），成功的移出队列；失败的 1 小时后再发。 */
function springapex_indexnow_send(): void
{
    $queue = get_option(SPRINGAPEX_INDEXNOW_QUEUE_OPTION, []);
    if (!is_array($queue) || !$queue || !springapex_indexnow_enabled()) {
        return;
    }
    $key = springapex_indexnow_key(true);
    if ($key === '') {
        return;
    }
    $batch = array_slice($queue, 0, SPRINGAPEX_INDEXNOW_BATCH);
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
        // 发送期间又进队列的网址留着。
        $current = get_option(SPRINGAPEX_INDEXNOW_QUEUE_OPTION, []);
        $rest = array_values(array_diff(is_array($current) ? $current : [], $batch));
        update_option(SPRINGAPEX_INDEXNOW_QUEUE_OPTION, $rest, false);
        if ($rest && !wp_next_scheduled(SPRINGAPEX_INDEXNOW_HOOK)) {
            wp_schedule_single_event(time() + 60, SPRINGAPEX_INDEXNOW_HOOK);
        }
        return;
    }
    if (!wp_next_scheduled(SPRINGAPEX_INDEXNOW_HOOK)) {
        wp_schedule_single_event(time() + HOUR_IN_SECONDS, SPRINGAPEX_INDEXNOW_HOOK);
    }
}
add_action(SPRINGAPEX_INDEXNOW_HOOK, 'springapex_indexnow_send');
