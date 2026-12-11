<?php
/**
 * IndexNow：只在线上站提交；发布、改动、改网址、下线都进队列，1 分钟后一次批量发送；失败留在队列 1 小时后再发；
 * /<密钥>.txt 回应密钥，其他地址不接管。
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
const HOUR_IN_SECONDS = 3600;

$GLOBALS['o'] = ['blog_public' => '1'];
$GLOBALS['home'] = 'https://www.norenspring.com';
$GLOBALS['scheduled'] = [];
$GLOBALS['posts_sent'] = [];
$GLOBALS['reply'] = 200;

function add_action(string $hook, callable|string $callback, int $priority = 10, int $args = 1): void {}
function get_option(string $name, mixed $default = false): mixed { return $GLOBALS['o'][$name] ?? $default; }
function add_option(string $name, mixed $value, string $deprecated = '', bool $autoload = true): bool
{
    if (isset($GLOBALS['o'][$name])) return false;
    $GLOBALS['o'][$name] = $value;
    return true;
}
function update_option(string $name, mixed $value, bool $autoload = true): bool { $GLOBALS['o'][$name] = $value; return true; }
function wp_cache_delete(string $key, string $group = ''): bool { return true; }
function home_url(string $path = ''): string { return $GLOBALS['home'] . $path; }
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function is_post_type_viewable(string $type): bool { return $type !== 'spring_inquiry'; }
function wp_is_post_revision(WP_Post $post): bool { return false; }
function wp_is_post_autosave(WP_Post $post): bool { return false; }
// 页面网址带上级页面的别名（/about/team/），其他类型是 /类型/别名/；分类网址（%category%）用 $post->category 模拟。
function get_permalink(WP_Post $post): string
{
    if ($post->post_status !== 'publish') return 'https://www.norenspring.com/?p=' . $post->ID;
    if ($post->post_type === 'page') {
        $path = $post->post_name;
        for ($parent = $GLOBALS['posts'][$post->post_parent] ?? null; $parent; $parent = $GLOBALS['posts'][$parent->post_parent] ?? null) $path = $parent->post_name . '/' . $path;
        return 'https://www.norenspring.com/' . $path . '/';
    }
    return 'https://www.norenspring.com/' . ($post->category !== '' ? $post->category : $post->post_type) . '/' . $post->post_name . '/';
}
$GLOBALS['posts'] = [];
function get_post(int $id): ?WP_Post { return $GLOBALS['posts'][$id] ?? null; }
function is_post_type_hierarchical(string $type): bool { return $type === 'page'; }
function get_posts(array $args): array
{
    $all = array_values(array_filter($GLOBALS['posts'], static fn(WP_Post $p): bool => $p->post_type === $args['post_type'] && in_array($p->post_status, (array) $args['post_status'], true) && in_array($p->post_parent, $args['post_parent__in'], true)));
    return array_slice($all, ($args['paged'] - 1) * $args['posts_per_page'], $args['posts_per_page']);
}
function get_post_type_archive_link(string $type): string|false { return $type === 'page' ? false : 'https://www.norenspring.com/' . $type . '/'; }
function wp_next_scheduled(string $hook): int|false { return $GLOBALS['scheduled'][$hook] ?? false; }
function wp_schedule_single_event(int $time, string $hook): bool { $GLOBALS['scheduled'][$hook] = $time; return true; }
function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
function wp_remote_post(string $url, array $args): array
{
    $GLOBALS['posts_sent'][] = [$url, json_decode($args['body'], true)];
    if (isset($GLOBALS['during_send'])) ($GLOBALS['during_send'])();
    return ['code' => $GLOBALS['reply']];
}
function is_wp_error(mixed $thing): bool { return false; }
function wp_remote_retrieve_response_code(array $response): int { return $response['code']; }
function status_header(int $code): void { $GLOBALS['status'] = $code; }
const ARRAY_A = 'ARRAY_A';
// 队列行直接查「库」：这里的库就是 $GLOBALS['o']，按写入先后排。
final class FakeWpdb
{
    public string $options = 'wp_options';
    public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
    public function prepare(string $sql, mixed ...$args): array { return $args; }
    public function query(array $args): int
    {
        // INSERT … ON DUPLICATE KEY UPDATE：(name, value, autoload)
        $GLOBALS['o'][$args[0]] = $args[1];
        return 1;
    }
    public function get_results(array $args, string $output): array
    {
        $prefix = stripslashes(substr($args[0], 0, -1));
        $rows = [];
        foreach ($GLOBALS['o'] as $name => $value) {
            if (str_starts_with($name, $prefix)) $rows[] = ['option_name' => $name, 'option_value' => $value];
        }
        return array_slice($rows, 0, $args[1]);
    }
}
$GLOBALS['wpdb'] = new FakeWpdb();
function springapex_delete_option_if_unchanged(string $name, mixed $expected): bool
{
    if (($GLOBALS['o'][$name] ?? null) !== $expected) return false;
    unset($GLOBALS['o'][$name]);
    return true;
}

final class WP_Post
{
    public string $post_password = '';
    public int $ID = 0;
    public int $post_parent = 0;
    public string $category = '';
    public function __construct(public string $post_type, public string $post_name, public string $post_status = 'publish') {}
}
final class WP
{
    public function __construct(public string $request) {}
}

require __DIR__ . '/../inc/indexnow.php';

function springapex_test_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$queue = static fn(): array => array_values(array_map(static fn(string $v): string => explode('|', $v, 2)[0], springapex_indexnow_queued(2000)));
$reset = static function (): void {
    foreach (array_keys($GLOBALS['o']) as $name) if (str_starts_with($name, SPRINGAPEX_INDEXNOW_QUEUE_PREFIX)) unset($GLOBALS['o'][$name]);
    $GLOBALS['scheduled'] = [];
    $GLOBALS['posts_sent'] = [];
};

// 保存一次：保存前记下网址，$change 改「库」里的文章，请求结束时比较。
$save = static function (array $ids, callable $change): void {
    foreach ($ids as $id) springapex_indexnow_before_update($id);
    $change();
    springapex_indexnow_settle();
};
$add = static function (int $id, string $type, string $name, int $parent = 0): WP_Post {
    $post = new WP_Post($type, $name);
    $post->ID = $id;
    $post->post_parent = $parent;
    return $GLOBALS['posts'][$id] = $post;
};

// 第一次发布（新建直接发布，没有 pre_post_update）：请求结束时报本篇最终网址、列表页、首页；1 分钟后发送。
$news = $add(20, 'spring_news', 'die-spring-guide');
springapex_indexnow_on_transition('publish', 'new', $news);
springapex_indexnow_settle();
springapex_test_assert($queue() === ['https://www.norenspring.com/spring_news/die-spring-guide/', 'https://www.norenspring.com/spring_news/', 'https://www.norenspring.com/'], 'first publish: ' . json_encode($queue()));
springapex_test_assert(isset($GLOBALS['scheduled'][SPRINGAPEX_INDEXNOW_HOOK]), 'send not scheduled');
// 再改一次：不重复。
$save([20], static function (): void {});
springapex_test_assert(count($queue()) === 3, 'duplicate queued');

// 发送：一批 POST，带 host/key/keyLocation，成功清空队列，密钥此时生成。
springapex_indexnow_send();
[$url, $body] = $GLOBALS['posts_sent'][0];
$key = $GLOBALS['o'][SPRINGAPEX_INDEXNOW_KEY_OPTION];
springapex_test_assert($url === 'https://api.indexnow.org/indexnow' && preg_match('/^[a-f0-9]{32}$/', $key) === 1, 'endpoint or key');
springapex_test_assert($body['host'] === 'www.norenspring.com' && $body['key'] === $key && $body['keyLocation'] === "https://www.norenspring.com/$key.txt" && count($body['urlList']) === 3, 'payload: ' . json_encode($body));
springapex_test_assert($queue() === [], 'sent urls kept');

// 发送途中又改过的网址（版本变了）不被删，留着下次发；没改过的照删。
$reset();
springapex_indexnow_queue(['https://www.norenspring.com/a/', 'https://www.norenspring.com/b/']);
$GLOBALS['during_send'] = static function (): void { springapex_indexnow_queue(['https://www.norenspring.com/a/']); };
springapex_indexnow_send();
springapex_test_assert($queue() === ['https://www.norenspring.com/a/'], 'edit during send lost: ' . json_encode($queue()));
unset($GLOBALS['during_send']);

// 不经回收站直接删除：删之前记下，删完再比；草稿删了不报。
$reset();
$add(21, 'spring_case', 'gone');
$add(22, 'spring_case', 'draft-only')->post_status = 'draft';
springapex_indexnow_on_delete(21);
springapex_indexnow_on_delete(22);
unset($GLOBALS['posts'][21], $GLOBALS['posts'][22]);
springapex_indexnow_settle();
springapex_test_assert($queue() === ['https://www.norenspring.com/spring_case/gone/'], 'permanent delete: ' . json_encode($queue()));

// 失败：队列不动，1 小时后再发。
$reset();
$GLOBALS['reply'] = 429;
springapex_indexnow_queue(['https://www.norenspring.com/about/']);
$GLOBALS['scheduled'] = [];
springapex_indexnow_send();
springapex_test_assert($queue() === ['https://www.norenspring.com/about/'] && $GLOBALS['scheduled'][SPRINGAPEX_INDEXNOW_HOOK] > time() + 3000, 'failure not retried later');
$GLOBALS['reply'] = 200;

// 下线和改网址报旧网址；没发布过的、询盘、带密码的、外站地址都不报。
$reset();
$add(1, 'spring_product', 'old');
$save([1], static function (): void { $GLOBALS['posts'][1]->post_status = 'trash'; });
springapex_test_assert($queue() === ['https://www.norenspring.com/spring_product/old/'], 'trashed: ' . json_encode($queue()));
// 按 WordPress 的顺序移到回收站：wp_trash_post → 别名加 __trashed → pre_post_update → 状态改 trash。父页面的子页面也报新旧网址。
$reset();
$add(15, 'page', 'catalog');
$add(16, 'page', 'coil', 15);
springapex_indexnow_before_update(15); // wp_trash_post
$GLOBALS['posts'][15]->post_name = 'catalog__trashed';
springapex_indexnow_before_update(15); // pre_post_update
$GLOBALS['posts'][15]->post_status = 'trash';
springapex_indexnow_settle();
springapex_test_assert($queue() === ['https://www.norenspring.com/catalog/', 'https://www.norenspring.com/catalog/coil/', 'https://www.norenspring.com/catalog__trashed/coil/'], 'trash order: ' . json_encode($queue()));
unset($GLOBALS['posts'][15], $GLOBALS['posts'][16]);
$reset();
$add(2, 'spring_product', 'old');
$save([2], static function (): void { $GLOBALS['posts'][2]->post_name = 'new'; });
springapex_test_assert($queue() === ['https://www.norenspring.com/spring_product/new/', 'https://www.norenspring.com/spring_product/old/'], 'renamed: ' . json_encode($queue()));
$reset();
$add(3, 'spring_product', 'same');
$save([3], static function (): void {});
springapex_test_assert($queue() === ['https://www.norenspring.com/spring_product/same/'], 'edited: ' . json_encode($queue()));
$reset();
// 公开的加了密码（网址不变）：报；本来就带密码的再改：不报；草稿不报。
$add(4, 'spring_product', 'pw');
$save([4], static function (): void { $GLOBALS['posts'][4]->post_password = 'secret'; });
$add(5, 'spring_product', 'pw2')->post_password = 'secret';
$save([5], static function (): void { $GLOBALS['posts'][5]->post_name = 'pw3'; });
$add(6, 'spring_product', 'draft')->post_status = 'draft';
$save([6], static function (): void { $GLOBALS['posts'][6]->post_status = 'trash'; });
springapex_test_assert($queue() === ['https://www.norenspring.com/spring_product/pw/'], 'password added: ' . json_encode($queue()));
// 网址按分类生成时，保存时才改分类：用保存前记下的旧网址。
$reset();
$add(7, 'post', 'coil')->category = 'springs';
$save([7], static function (): void { $GLOBALS['posts'][7]->category = 'news'; });
springapex_test_assert($queue() === ['https://www.norenspring.com/news/coil/', 'https://www.norenspring.com/springs/coil/'], 'category change: ' . json_encode($queue()));
// 草稿经编辑器发布：发布时分类还没存，请求结束时报的是最终分类的网址。
$reset();
$add(8, 'post', 'wire')->post_status = 'draft';
$save([8], static function (): void { $GLOBALS['posts'][8]->post_status = 'publish'; });
springapex_test_assert($queue() !== [], 'publish not queued');
$reset();
$add(9, 'post', 'wire2')->post_status = 'draft';
springapex_indexnow_before_update(9);
$GLOBALS['posts'][9]->post_status = 'publish';
$GLOBALS['posts'][9]->category = 'uncategorized';
springapex_indexnow_on_transition('publish', 'draft', $GLOBALS['posts'][9]);
$GLOBALS['posts'][9]->category = 'springs';
springapex_indexnow_settle();
springapex_test_assert($queue() === ['https://www.norenspring.com/springs/wire2/', 'https://www.norenspring.com/post/', 'https://www.norenspring.com/'], 'rest publish: ' . json_encode($queue()));
// 父页面改别名：子孙页面的新旧网址也报；没发布的子页面不报。
$reset();
$add(10, 'page', 'about');
$add(11, 'page', 'team', 10);
$add(12, 'page', 'lab', 11);
$add(13, 'page', 'hidden', 10)->post_status = 'draft';
$save([10], static function (): void { $GLOBALS['posts'][10]->post_name = 'company'; });
springapex_test_assert($queue() === [
    'https://www.norenspring.com/company/', 'https://www.norenspring.com/about/',
    'https://www.norenspring.com/about/team/', 'https://www.norenspring.com/company/team/',
    'https://www.norenspring.com/about/team/lab/', 'https://www.norenspring.com/company/team/lab/',
], 'descendants: ' . json_encode($queue()));
// 子页面挪到别的上级下面：它和它的子页面一起报。
$reset();
$add(14, 'page', 'products');
$save([11], static function (): void { $GLOBALS['posts'][11]->post_parent = 14; });
springapex_test_assert($queue() === [
    'https://www.norenspring.com/products/team/', 'https://www.norenspring.com/company/team/',
    'https://www.norenspring.com/company/team/lab/', 'https://www.norenspring.com/products/team/lab/',
], 'moved: ' . json_encode($queue()));
$GLOBALS['posts'] = [];
$reset();
// 父页面带密码：它自己不报，子页面改了网址照报。
$add(30, 'page', 'private-hub')->post_password = 'secret';
$add(31, 'page', 'open-child', 30);
$save([30], static function (): void { $GLOBALS['posts'][30]->post_name = 'hub'; });
springapex_test_assert($queue() === ['https://www.norenspring.com/private-hub/open-child/', 'https://www.norenspring.com/hub/open-child/'], 'child of protected parent: ' . json_encode($queue()));
// 删除父页面：子页面改挂到上一级，新旧网址都报。
$reset();
$add(32, 'page', 'parent');
$add(33, 'page', 'kid', 32);
springapex_indexnow_on_delete(32);
unset($GLOBALS['posts'][32]);
$GLOBALS['posts'][33]->post_parent = 0;
springapex_indexnow_settle();
springapex_test_assert($queue() === ['https://www.norenspring.com/parent/', 'https://www.norenspring.com/parent/kid/', 'https://www.norenspring.com/kid/'], 'deleted parent: ' . json_encode($queue()));
// 回收站里的中间页面下面的已发布页面：祖父页面改别名时也报。
$reset();
$add(50, 'page', 'top');
$add(51, 'page', 'mid', 50)->post_status = 'trash';
$add(52, 'page', 'leaf', 51);
$save([50], static function (): void { $GLOBALS['posts'][50]->post_name = 'summit'; });
springapex_test_assert(in_array('https://www.norenspring.com/top/mid/leaf/', $queue(), true) && in_array('https://www.norenspring.com/summit/mid/leaf/', $queue(), true), 'under trashed page: ' . json_encode($queue()));
$GLOBALS['posts'] = [];
// 子孙页面超过一页（200 条）也全部报：父页面下 450 个子页面改别名，450 × 新旧 + 父页面新旧。
$reset();
$add(1000, 'page', 'big');
for ($i = 1; $i <= 450; $i++) $add(1000 + $i, 'page', 'c' . $i, 1000);
$save([1000], static function (): void { $GLOBALS['posts'][1000]->post_name = 'bigger'; });
springapex_test_assert(count($queue()) === 902 && in_array('https://www.norenspring.com/bigger/c450/', $queue(), true), 'paged descendants: ' . count($queue()));
$GLOBALS['posts'] = [];
$reset();
$add(40, 'spring_news', 'x')->post_status = 'draft';
$save([40], static function (): void {});
$add(41, 'spring_inquiry', 'x');
springapex_indexnow_on_transition('publish', 'new', $GLOBALS['posts'][41]);
$add(42, 'page', 'locked')->post_password = 'secret';
springapex_indexnow_on_transition('publish', 'draft', $GLOBALS['posts'][42]);
springapex_indexnow_settle();
$GLOBALS['posts'] = [];
springapex_indexnow_queue(['https://evil.example/x', 'http://www.norenspring.com/x']);
springapex_test_assert($queue() === [] && $GLOBALS['scheduled'] === [], 'non-public queued');

// 非线上站（测试机、禁止索引）什么都不做。
$GLOBALS['o']['blog_public'] = '0';
springapex_indexnow_queue(['https://www.norenspring.com/x/']);
springapex_test_assert($queue() === [], 'queued while search engines are discouraged');
$GLOBALS['o']['blog_public'] = '1';
// 队列里有网址时临时禁止索引：发送什么都不做也不排下一次；重新允许索引时排上发送。
$reset();
springapex_indexnow_queue(['https://www.norenspring.com/wait/']);
$GLOBALS['scheduled'] = [];
$GLOBALS['o']['blog_public'] = '0';
springapex_indexnow_send();
springapex_test_assert($GLOBALS['posts_sent'] === [] && $GLOBALS['scheduled'] === [], 'sent while discouraged');
springapex_indexnow_on_blog_public('0', '0');
springapex_test_assert($GLOBALS['scheduled'] === [], 'scheduled while still discouraged');
$GLOBALS['o']['blog_public'] = '1';
springapex_indexnow_on_blog_public('0', '1');
springapex_test_assert(isset($GLOBALS['scheduled'][SPRINGAPEX_INDEXNOW_HOOK]), 'not rescheduled when indexing came back');
springapex_indexnow_send();
springapex_test_assert($queue() === [] && count($GLOBALS['posts_sent']) === 1, 'pending url not sent after reenabling');
$reset();
$GLOBALS['home'] = 'http://localhost:8080';
springapex_indexnow_queue(['https://www.norenspring.com/x/']);
springapex_test_assert($queue() === [], 'queued on a copy of the site');

// 密钥文件：线上站才回应，只认自己的密钥。
springapex_serve_indexnow_key(new WP($key . '.txt'));
springapex_test_assert(!isset($GLOBALS['status']), 'key served on a copy of the site');
$GLOBALS['home'] = 'https://www.norenspring.com';
springapex_serve_indexnow_key(new WP(str_repeat('0', 32) . '.txt'));
springapex_serve_indexnow_key(new WP('llms.txt'));
springapex_test_assert(!isset($GLOBALS['status']), 'wrong key served');

echo "indexnow: ok\n";
