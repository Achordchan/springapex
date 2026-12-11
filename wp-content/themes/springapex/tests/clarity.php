<?php
/**
 * Microsoft Clarity：后台从未保存过 clarity_id 时用种子项目号；保存的空串关掉；格式不对或非生产站不输出。
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['springapex_test_options'] = [];
$GLOBALS['springapex_test_actions'] = [];
$GLOBALS['springapex_test_env'] = 'production';

function add_action(string $hook, callable|string $callback, int $priority = 10, int $args = 1): void
{
    $GLOBALS['springapex_test_actions'][$hook][] = $callback;
}
function get_option(string $name, mixed $default = false): mixed
{
    return $GLOBALS['springapex_test_options'][$name] ?? $default;
}
function wp_get_environment_type(): string
{
    return $GLOBALS['springapex_test_env'];
}
function esc_js(string $text): string
{
    return $text;
}
function esc_url(string $url): string
{
    return $url;
}
function add_query_arg(string $key, string $value, string $url): string
{
    return $url . '?' . $key . '=' . $value;
}

require dirname(__DIR__) . '/inc/analytics.php';

$failures = [];
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) {
        $failures[] = $message;
    }
};
$head = static function (): string {
    ob_start();
    foreach ($GLOBALS['springapex_test_actions']['wp_head'] ?? [] as $callback) {
        $callback();
    }
    return (string) ob_get_clean();
};
$set = static function (array $settings): void {
    $GLOBALS['springapex_test_options'][SPRINGAPEX_TRACKING_OPTION] = $settings;
};

// 从未保存过：种子项目号，排在 GTM 之后。
$html = $head();
$check(str_contains($html, '"clarity","script","zrbmzubq18"'), 'seed project not loaded');
$check(strpos($html, 'Google Tag Manager') < strpos($html, 'Microsoft Clarity'), 'Clarity should follow GTM');
$check(substr_count($html, 'www.clarity.ms/tag/') === 1, 'Clarity loaded more than once');

// 后台改过：用保存的值（大小写归一）；保存空串就关掉，不回退到种子。
$set(['clarity_id' => 'ABCD1234EF']);
$check(str_contains($head(), '"clarity","script","abcd1234ef"'), 'saved project not used');
$set(['clarity_id' => '']);
$check(!str_contains($head(), 'clarity.ms'), 'empty project id should switch Clarity off');
// 只保存过其他设置（如 GTM）：Clarity 仍用种子。
$set(['gtm_id' => 'GTM-W3B3NW5N']);
$check(springapex_clarity_project_id() === 'zrbmzubq18', 'seed lost after other settings were saved');
// 格式不对：整段不输出。
$set(['clarity_id' => 'x");alert(1);//']);
$check(!str_contains($head(), 'clarity.ms'), 'malformed project id printed');
// 非生产站不输出。
$set([]);
$GLOBALS['springapex_test_env'] = 'staging';
$check(!str_contains($head(), 'clarity.ms'), 'Clarity printed outside production');

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "clarity: ok\n";
