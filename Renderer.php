<?php

namespace TypechoPlugin\MovieList;

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

use Typecho\Db;

/**
 * 前台渲染器
 *
 * - render：挂接 `Widget_Abstract_Contents` 的 `contentEx` 过滤钩子，
 *   检测页面内容中的 MovieList_Plugin::MARKER 标记并替换为卡片墙 HTML。
 *   filter 回调必须无条件 return，否则正文为 null。
 * - injectAssets：挂接 `Widget_Archive` 的 `header` 钩子，
 *   仅在影单独立页面（按设置中的缩略名匹配）注入样式与脚本。
 *
 * @package MovieList
 */
class Renderer
{
    /** 无封面时使用的浅色纸感渐变（按片名稳定取色，同明度低饱和，搭配深色片名） */
    private const PALETTE = [
        ['#E8EDF2', '#D5DFE9'],  // 浅雾蓝
        ['#EDE9F0', '#DDD6E5'],  // 浅雾紫
        ['#E7EEEA', '#D3E0D9'],  // 浅雾绿
        ['#F1ECE4', '#E3D9C9'],  // 浅米
        ['#EAEFF0', '#D6E2E4'],  // 浅青灰
        ['#F0EAEA', '#E3D8D8'],  // 浅灰粉
    ];

    /** 分类图标（内联 SVG，11×11，currentColor 自动继承标签文字色，不经过 Mirages 图片管线） */
    private const CATEGORY_ICONS = [
        '电影' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3.5" width="12" height="9" rx="1.2"/><path d="M4.8 3.5v9M11.2 3.5v9M2 6h2.8M2 10h2.8M11.2 6H14M11.2 10H14"/></svg>',
        '剧集' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="12" height="8" rx="1.5"/><path d="M5.2 2.5 8 5l2.8-2.5"/></svg>',
        '动漫' => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3.5h10a1 1 0 0 1 1 1v5a1 1 0 0 1-1 1H6.5L3.5 14v-3.5H3a1 1 0 0 1-1-1v-5a1 1 0 0 1 1-1z"/><circle cx="6" cy="7" r="0.8" fill="currentColor" stroke="none"/><circle cx="10" cy="7" r="0.8" fill="currentColor" stroke="none"/></svg>',
        '书'   => '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 4.2C6.6 3.1 4.6 2.8 2 3.3v8.2c2.6-.5 4.6-.2 6 .9 1.4-1.1 3.4-1.4 6-.9V3.3c-2.6-.5-4.6-.2-6 .9z"/><path d="M8 4.2v8.2"/></svg>',
    ];

    /**
     * contentEx 过滤回调：标记替换
     *
     * @access public
     * @param string $content 渲染后的 HTML
     * @param mixed ...$args 钩子附加参数（$widget 等，本回调不依赖）
     * @return string
     */
    public static function render($content, ...$args): string
    {
        $content = (string) ($content ?? '');

        /*
         * 主标记是 HTML 注释（不会产生额外的包裹元素）；
         * 备用文本标记 {{movielist}} 覆盖极少数 Markdown 渲染器
         * 会吞掉 HTML 注释的场景。任一命中即替换，替换后标记消失，
         * 因此本回调对同一内容重复调用是幂等的。
         */
        $markers = [\MovieList_Plugin::MARKER, '{{movielist}}'];

        $hit = false;
        foreach ($markers as $each) {
            if (false !== strpos($content, $each)) {
                $hit = true;
                break;
            }
        }

        if (!$hit) {
            return $content;
        }

        return str_replace($markers, self::buildWidget(), $content);
    }

    /**
     * header 钩子回调：注入 assets
     *
     * 句柄参数形态与内核版本相关，因此用变长参数并在其中
     * 按特征（存在 is() 方法的对象）识别 Archive 实例；
     * 识别到实例时按页面缩略名精确限定注入范围，
     * 识别失败时保守注入（缺样式会直接破坏影单页，冗余无害）。
     *
     * @access public
     * @param mixed ...$args
     * @return void
     */
    public static function injectAssets(...$args): void
    {
        $archive = null;
        foreach ($args as $arg) {
            if (is_object($arg) && method_exists($arg, 'is')) {
                $archive = $arg;
                break;
            }
        }

        if (null === $archive) {
            // 参数形态无法识别时保守注入（缺样式会直接破坏影单页，样式冗余无害）
            self::echoAssets();
            return;
        }

        if (!$archive->is('page')) {
            return;
        }

        $slug = self::movieSlug();
        if ('' !== $slug && !$archive->is('page', $slug)) {
            return;
        }

        self::echoAssets();
    }

    /**
     * 输出样式与脚本
     *
     * @access private
     * @return void
     */
    private static function echoAssets(): void
    {
        $pluginUrl = \Helper::options()->pluginUrl . '/MovieList/assets';
        echo '<link rel="stylesheet" href="' . htmlspecialchars($pluginUrl . '/movielist.css', ENT_QUOTES, 'UTF-8') . '">'
           . '<script src="' . htmlspecialchars($pluginUrl . '/movielist.js', ENT_QUOTES, 'UTF-8') . '" defer></script>';
    }

    /**
     * 读取设置中的影单页面缩略名
     *
     * 后台钩子中读取插件设置必须 try/catch：无记录时
     * Helper::options()->plugin() 抛出异常，未捕获会导致 500。
     *
     * @access private
     * @return string
     */
    private static function movieSlug(): string
    {
        try {
            $options = \Helper::options()->plugin('MovieList');
            return trim((string) ($options->moviesSlug ?? 'mvlist'));
        } catch (\Throwable $e) {
            return 'mvlist';
        }
    }

    /**
     * 封面缓存天数
     *
     * cover.php 是被浏览器直接请求的独立脚本，不加载 Typecho 内核，
     * 无法自行读取插件设置，因此把天数编码进代理地址的参数传给它的。
     * 这里对设置值做归一：留空或非正数一律回退默认 90 天。
     *
     * @access public
     * @return int
     */
    public static function coverCacheDays(): int
    {
        try {
            $options = \Helper::options()->plugin('MovieList');
            $days = (int) ($options->coverCacheDays ?? 0);
        } catch (\Throwable $e) {
            $days = 0;
        }
        return $days > 0 ? $days : 90;
    }

    /**
     * 组装完整卡片墙（按年份分组，年内按日期倒序）
     *
     * @access private
     * @return string
     */
    private static function buildWidget(): string
    {
        $rows = self::fetchAll();

        $html = '<div class="movielist-widget" data-count="' . count($rows) . '">';

        if (empty($rows)) {
            $html .= '<div class="ml-empty">影单暂无记录，快去后台「影单管理」添加吧。</div></div>';
            return $html;
        }

        $groups = [];
        foreach ($rows as $row) {
            $year = substr((string) $row['watched_date'], 0, 4);
            $groups[$year][] = $row;
        }
        krsort($groups);

        foreach ($groups as $year => $items) {
            $html .= '<div class="ml-year">' . self::h($year) . ' 年 <small>共 ' . count($items) . ' 部</small></div>'
                   . '<div class="ml-grid">';
            foreach ($items as $row) {
                $html .= self::card($row);
            }
            $html .= '</div>';
        }

        $html .= '</div>';
        return $html;
    }

    /**
     * 单张卡片
     *
     * 封面策略：豆瓣 CDN 现要求 Referer 为豆瓣域名，前端 img 无法伪造，
     * 因此封面统一走插件的 cover.php 服务端代理（带豆瓣 Referer 抓取 + 落盘缓存）。
     *
     * 关于 src 的写法（重要）：Mirages 插件在 contentEx_99999999（最后执行）
     * 会扫描正文所有带 src/data-src 的 <img>，删除 query string、把域名换成
     * CDN 域名并改写成 data-src。代理地址恰好依赖 ?url= 参数，会被清空。
     * 因此这里刻意不输出 src，只把代理地址放在 data-ml-cover 自定义属性中——
     * Mirages 对无 src 的 img 原样放过，由 movielist.js 在前端读取并注入 src，
     * 从源头避开二次改写。代理失败时移除 img，露出浅色渐变色块 + 完整片名兜底。
     *
     * 感想区恒定输出（空感想也占位），保证全部卡片等高。
     *
     * @access private
     * @param array $row
     * @return string
     */
    private static function card(array $row): string
    {
        $title   = (string) $row['title'];
        $rating  = max(0, min(5, (int) $row['rating']));
        $comment = trim((string) $row['comment']);
        $date    = substr((string) $row['watched_date'], 0, 7);

        [$gradFrom, $gradTo] = self::gradientFor($title);

        $cover = '';
        if (!empty($row['cover'])) {
            $proxyUrl = self::coverProxyUrl((string) $row['cover']);
            /* 不输出 src：Mirages 只改写带 src/data-src 的 img，无 src 者原样放过。
             * no-zoom：Mirages 灯箱会给 article 内所有 img 绑放大（img[no-zoom] 除外），
             * 封面卡片不需要点击放大，显式跳过。 */
            $cover = '<img data-ml-cover="' . self::h($proxyUrl) . '" alt="' . self::h($title)
                   . '" loading="lazy" no-zoom onerror="this.remove()">';
        }

        $badge = $rating > 0
            ? '<span class="ml-rating">' . str_repeat('★', $rating) . str_repeat('☆', 5 - $rating) . '</span>'
            : '';

        $catIcon = self::CATEGORY_ICONS[$row['category']] ?? '';

        /* 兜底片名：末尾的「空格+数字/字母」（如「飞驰人生 3」）用 &nbsp; 绑定，
         * 避免编号被挤到下一行单独成行，破坏排版。 */
        $fallbackTitle = preg_replace('/\s+([0-9A-Za-z]+)$/u', '&nbsp;$1', self::h($title));

        return '<div class="ml-card">'
            . '<div class="ml-cover" style="background:linear-gradient(135deg,' . $gradFrom . ',' . $gradTo . ');">'
            . '<span class="ml-cover-fallback">' . $fallbackTitle . '</span>'
            . $cover . $badge . '</div>'
            . '<div class="ml-body">'
            . '<div class="ml-title">' . self::h($title) . '</div>'
            . '<div class="ml-meta"><span class="ml-cat">' . $catIcon . self::h($row['category']) . '</span>'
            . '<span>' . self::h($date) . '</span></div>'
            . '<div class="ml-comment">' . self::h($comment) . '</div>'
            . '</div></div>';
    }

    /**
     * 按片名稳定取一组渐变色
     *
     * @access private
     * @param string $title
     * @return array
     */
    private static function gradientFor(string $title): array
    {
        $index = abs(hexdec(substr(md5($title), 0, 6))) % count(self::PALETTE);
        return self::PALETTE[$index];
    }

    /**
     * 读取全部记录（按观看日期倒序）
     *
     * @access private
     * @return array
     */
    private static function fetchAll(): array
    {
        try {
            $db = Db::get();
            return $db->fetchAll(
                $db->select()->from('table.' . Schema::TABLE)
                    ->order('watched_date', Db::SORT_DESC)
                    ->order('created', Db::SORT_DESC)
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 生成封面代理地址
     *
     * 把豆瓣原图地址编码进 cover.php 的 url 参数，由服务端带豆瓣
     * Referer 抓取。使用 pluginUrl 构造绝对路径，与站点是否安装在
     * 子目录无关。
     *
     * @access private
     * @param string $cover 原始封面地址
     * @return string
     */
    private static function coverProxyUrl(string $cover): string
    {
        $base = rtrim((string) \Helper::options()->pluginUrl, '/') . '/MovieList/cover.php';
        return $base . '?url=' . rawurlencode($cover)
             . '&days=' . self::coverCacheDays();
    }

    /**
     * HTML 转义
     *
     * @access private
     * @param mixed $value
     * @return string
     */
    private static function h($value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}
