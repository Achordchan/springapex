<?php
if (!defined('ABSPATH')) {
    exit;
}

$slug = '';
$news_item = null;
// The queried post itself, not a publish-only slug lookup, so a logged-in
// editor's draft / "Preview changes" autosave renders here too.
$news_post = springapex_singular_post_for_view('spring_news');
if ($news_post) {
    $slug = (string) $news_post->post_name;
    $news_item = springapex_news_from_post($news_post);
}
if ($slug === '' && defined('SPRINGAPEX_PREVIEW')) {
    $slug = (string) get_query_var('news_slug', 'manufacturing-expo-bangkok-2024');
    $news_item = springapex_news($slug);
}
if (!$news_item) {
    status_header(404);
    echo '<section class="section"><div class="container"><h1>' . esc_html__('News item not found', 'springapex') . '</h1></div></section>';
    return;
}

$news_date = (string) ($news_item['date'] ?? '');
$news_date_label = (string) ($news_item['date_label'] ?? '');
$blocks = is_array($news_item['content'] ?? null) ? $news_item['content'] : [];
$gallery_title = (string) ($news_item['gallery_title'] ?? 'Event gallery');
$gallery = is_array($news_item['gallery'] ?? null) ? $news_item['gallery'] : [];

/* 推荐产品：从新闻数据里的产品 slug 解析 */
$products = [];
foreach ((array) ($news_item['products'] ?? []) as $product_slug) {
    $product = springapex_product((string) $product_slug);
    if ($product) {
        $products[] = $product;
    }
}

// Render the body first: the table of contents in the aside needs its headings.
$body_html = '';
$toc_items = [];
if (!$blocks && !defined('SPRINGAPEX_PREVIEW') && function_exists('the_content')) {
    ob_start();
    the_content();
    $toc = springapex_news_toc_prepare((string) ob_get_clean());
    $body_html = $toc['html'];
    $toc_items = $toc['items'];
}

$related = springapex_related_news($slug, 3);
$author = is_array($news_item['author'] ?? null) ? $news_item['author'] : null;
?>
<section class="sa-news-single-hero">
  <div class="container container-wide">
    <nav class="sa-news-single__breadcrumb" aria-label="<?php esc_attr_e('Breadcrumb', 'springapex'); ?>">
      <a href="<?php echo esc_url(springapex_url('/')); ?>"><?php esc_html_e('Home', 'springapex'); ?></a>
      <span class="sep" aria-hidden="true">›</span>
      <a href="<?php echo esc_url(springapex_url('/news/')); ?>"><?php esc_html_e('News', 'springapex'); ?></a>
      <span class="sep" aria-hidden="true">›</span>
      <span class="current" aria-current="page"><?php echo esc_html((string) ($news_item['category'] ?? 'News')); ?></span>
    </nav>

    <div class="sa-news-card__meta">
      <span class="sa-news-card__category"><?php echo esc_html((string) ($news_item['category'] ?? '')); ?></span>
      <?php if ($news_date !== '') : ?>
        <time datetime="<?php echo esc_attr($news_date); ?>"><?php echo esc_html($news_date_label !== '' ? $news_date_label : date_i18n('F j, Y', strtotime($news_date))); ?></time>
      <?php endif; ?>
      <?php if (isset($news_item['views'])) : ?>
        <?php // The data attributes let assets/js/news-views.js count this visit (guests only). ?>
        <?php echo springapex_news_views_html(
            (int) $news_item['views'],
            function_exists('springapex_news_view_beacon_attributes') ? springapex_news_view_beacon_attributes($news_post) : []
        ); ?>
      <?php endif; ?>
    </div>
    <h1><?php echo esc_html((string) ($news_item['title'] ?? '')); ?></h1>
    <p class="lede"><?php echo esc_html((string) ($news_item['summary'] ?? '')); ?></p>
  </div>
</section>

<div class="container container-wide sa-news-single-layout">
  <div class="sa-news-single-main">
    <?php if (!empty($news_item['image'])) : ?>
      <figure class="sa-news-single-media">
        <?php echo springapex_image($news_item['image'], (string) ($news_item['title'] ?? ''), [
            'width' => 1280,
            'height' => 720,
            'loading' => 'eager',
            'fetchpriority' => 'high',
            'sizes' => '(max-width: 860px) 100vw, 860px',
        ]); ?>
      </figure>
    <?php endif; ?>

    <article class="sa-news-single-body">
      <div class="sa-news-single-body__inner">
        <?php if ($blocks) : ?>
          <?php foreach ($blocks as $block) : ?>
            <?php
            $block_type = (string) ($block['type'] ?? 'p');
            if ($block_type === 'h2') :
            ?>
              <h2><?php echo esc_html((string) ($block['text'] ?? '')); ?></h2>
            <?php elseif ($block_type === 'list') : ?>
              <ul>
                <?php foreach ((array) ($block['items'] ?? []) as $point) : ?>
                  <li><?php echo esc_html((string) $point); ?></li>
                <?php endforeach; ?>
              </ul>
            <?php else : ?>
              <p><?php echo esc_html((string) ($block['text'] ?? '')); ?></p>
            <?php endif; ?>
          <?php endforeach; ?>
        <?php else : ?>
          <?php if ($toc_items) : ?>
            <?php // Below 1180px the aside drops under the article, so the contents open here instead. The list itself is written
            // once, in the aside; news-toc.js moves that same list in here, so the page never carries two copies of it (a reader
            // of the page's text would see it twice). ?>
            <details class="sa-news-toc sa-news-toc--inline" data-news-toc-fold>
              <summary><?php esc_html_e('In this article', 'springapex'); ?></summary>
            </details>
          <?php endif; ?>
          <?php echo $body_html; ?>
        <?php endif; ?>
      </div>
    </article>

    <?php if ($gallery) : ?>
      <section class="sa-news-gallery" aria-labelledby="sa-news-gallery-title">
        <div class="sa-news-gallery__head">
          <p class="section-kicker"><?php esc_html_e('EVENT GALLERY', 'springapex'); ?></p>
          <h2 id="sa-news-gallery-title"><?php echo esc_html($gallery_title); ?></h2>
        </div>
        <div class="sa-news-gallery__grid">
          <?php foreach ($gallery as $photo) : ?>
            <figure class="sa-news-gallery__item">
              <?php echo springapex_image((string) ($photo['image'] ?? ''), (string) ($photo['alt'] ?? ''), [
                  'width' => 1200,
                  'height' => 900,
                  'sizes' => '(max-width: 700px) 100vw, (max-width: 1180px) 50vw, 420px',
              ]); ?>
              <?php if (!empty($photo['caption'])) : ?>
                <figcaption><?php echo esc_html((string) $photo['caption']); ?></figcaption>
              <?php endif; ?>
            </figure>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>

    <div class="sa-news-single__footer">
      <a class="btn btn-outline" href="<?php echo esc_url(springapex_url('/news/')); ?>">
        <?php echo springapex_icon('arrow-right', 'icon icon-sm sa-icon-flip'); ?>
        <?php esc_html_e('Back to all news', 'springapex'); ?>
      </a>
    </div>
  </div>

  <aside class="sa-news-single-aside">
    <?php if ($author) :
        $author_name = (string) ($author['name'] ?? '');
        $author_role = (string) ($author['role'] ?? '');
        $author_bio = (string) ($author['bio'] ?? '');
        // The name sits right next to the picture, so the picture is decorative.
        $author_avatar = springapex_image($author['avatar'] ?? '', '', [
            'width' => 128,
            'height' => 128,
            'sizes' => '64px',
        ]);
    ?>
      <section class="sa-news-aside-card sa-news-aside-card--author" aria-label="<?php esc_attr_e('Author', 'springapex'); ?>">
        <h2 class="sa-news-aside-card__title"><?php esc_html_e('Written by', 'springapex'); ?></h2>
        <div class="sa-news-author">
          <span class="sa-news-author__avatar">
            <?php if ($author_avatar !== '') : ?>
              <?php echo $author_avatar; ?>
            <?php else : ?>
              <span class="sa-news-author__initials" aria-hidden="true"><?php echo esc_html((string) ($author['initials'] ?? '')); ?></span>
            <?php endif; ?>
          </span>
          <div class="sa-news-author__body">
            <p class="sa-news-author__name"><?php echo esc_html($author_name); ?></p>
            <?php if ($author_role !== '') : ?>
              <p class="sa-news-author__role"><?php echo esc_html($author_role); ?></p>
            <?php endif; ?>
          </div>
        </div>
        <?php if ($author_bio !== '') : ?>
          <p class="sa-news-author__bio"><?php echo nl2br(esc_html($author_bio)); ?></p>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if ($products) : ?>
      <section class="sa-news-aside-card" aria-label="<?php esc_attr_e('Related products', 'springapex'); ?>">
        <h2 class="sa-news-aside-card__title"><?php esc_html_e('Related products', 'springapex'); ?></h2>
        <ul class="sa-news-aside-list">
          <?php foreach ($products as $product) : ?>
            <li class="sa-news-aside-item">
              <a class="sa-news-aside-item__media" href="<?php echo esc_url(springapex_product_url($product)); ?>">
                <?php echo springapex_image($product['image'] ?? '', (string) ($product['title'] ?? ''), [
                    'width' => 160,
                    'height' => 160,
                    'sizes' => '72px',
                ]); ?>
              </a>
              <div class="sa-news-aside-item__body">
                <a href="<?php echo esc_url(springapex_product_url($product)); ?>"><?php echo esc_html((string) ($product['title'] ?? '')); ?></a>
                <a class="sa-news-aside-item__link" href="<?php echo esc_url(springapex_product_url($product)); ?>">
                  <?php esc_html_e('View product', 'springapex'); ?> <?php echo springapex_icon('arrow-right', 'icon icon-sm'); ?>
                </a>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <?php // The author and product cards scroll away; the contents and the contact card follow the reader. ?>
    <div class="sa-news-single-aside__sticky">
      <?php if ($toc_items) : ?>
        <nav class="sa-news-aside-card sa-news-toc sa-news-toc--aside" aria-label="<?php esc_attr_e('In this article', 'springapex'); ?>" data-news-toc>
          <h2 class="sa-news-aside-card__title"><?php esc_html_e('In this article', 'springapex'); ?></h2>
          <?php echo springapex_news_toc_list_html($toc_items); ?>
        </nav>
      <?php endif; ?>

      <section class="sa-news-aside-card sa-news-aside-card--contact" aria-label="<?php esc_attr_e('Contact', 'springapex'); ?>">
        <div class="sa-news-aside-card__head">
          <span class="sa-news-aside-card__icon"><?php echo springapex_icon('headset', 'icon'); ?></span>
          <h2 class="sa-news-aside-card__title"><?php esc_html_e('Talk to engineering', 'springapex'); ?></h2>
        </div>
        <p><?php esc_html_e('Send your drawing or operating conditions.', 'springapex'); ?></p>
        <a class="btn btn-primary" href="<?php echo esc_url(springapex_url('/contact/?intent=engineer')); ?>">
          <?php esc_html_e('Contact Engineering', 'springapex'); ?> <?php echo springapex_icon('arrow-right', 'icon icon-sm'); ?>
        </a>
      </section>
    </div>
  </aside>
</div>

<?php if ($related) : ?>
<section class="section sa-news-related">
  <div class="container container-wide">
    <div class="section-head sa-section-intro">
      <p class="section-kicker"><?php esc_html_e('KEEP READING', 'springapex'); ?></p>
      <h2><?php esc_html_e('Related news from NorenSpring.', 'springapex'); ?></h2>
    </div>
    <div class="sa-news-grid" data-reveal-group>
      <?php foreach ($related as $item) :
          $item_date = (string) ($item['date'] ?? '');
          $item_date_label = (string) ($item['date_label'] ?? '');
      ?>
        <article class="sa-news-card">
          <a class="sa-news-card__media" href="<?php echo esc_url(springapex_news_url($item)); ?>">
            <?php echo springapex_image($item['image'] ?? '', (string) ($item['title'] ?? ''), [
                'width' => 800,
                'height' => 500,
                'sizes' => '(max-width: 860px) 100vw, (max-width: 1180px) 50vw, 33vw',
            ]); ?>
          </a>
          <div class="sa-news-card__body">
            <div class="sa-news-card__meta">
              <span class="sa-news-card__category"><?php echo esc_html((string) ($item['category'] ?? '')); ?></span>
              <?php if ($item_date !== '') : ?>
                <time datetime="<?php echo esc_attr($item_date); ?>"><?php echo esc_html($item_date_label !== '' ? $item_date_label : date_i18n('M j, Y', strtotime($item_date))); ?></time>
              <?php endif; ?>
              <?php if (isset($item['views'])) : ?>
                <?php echo springapex_news_views_html((int) $item['views']); ?>
              <?php endif; ?>
            </div>
            <h3><a href="<?php echo esc_url(springapex_news_url($item)); ?>"><?php echo esc_html((string) ($item['title'] ?? '')); ?></a></h3>
            <a class="sa-news-card__link" href="<?php echo esc_url(springapex_news_url($item)); ?>">
              <?php esc_html_e('Read more', 'springapex'); ?><span class="sr-only">: <?php echo esc_html((string) ($item['title'] ?? '')); ?></span> <?php echo springapex_icon('arrow-right', 'icon icon-sm'); ?>
            </a>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>
