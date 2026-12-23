<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

/**
 * 影单管理
 *
 * 在后台录入观看过的影视剧与书籍，在任意独立页面内容中写入
 * <!--movielist--> 标记即可渲染为卡片墙。
 *
 * @package MovieList
 * @author 关关和六六
 * @version 1.1.6
 * @since 1.3.0
 * @link https://www.gmcllp.cn
 */

/*
 * 显式加载：命名空间类的自动加载路径由 `/` 严格映射
 * （TypechoPlugin\MovieList\Schema → plugins/MovieList/Schema.php），
 * 因此类文件必须位于与命名空间对齐的位置。启用时显式 require，
 * 可保证 activate() 不依赖自动加载的时序。
 */
require_once __DIR__ . '/Schema.php';
require_once __DIR__ . '/Renderer.php';

use Typecho\Plugin;
use Typecho\Plugin\PluginInterface;
use Typecho\Widget\Helper\Form;

class MovieList_Plugin implements PluginInterface
{
    /** 前台渲染标记：独立页面内容中出现即替换为卡片墙 */
    public const MARKER = '<!--movielist-->';

    /**
     * 启用插件：建表 + 注册钩子 + 注册后台面板
     *
     * 钩子依据（回源核实）：
     * - `Widget_Abstract_Contents` 的 `contentEx`：内容渲染链的最后阶段，
     *   收到的已是 Markdown 渲染后的 HTML（Mirages 插件在 `content` 阶段
     *   于 99999999 优先级内完成 `parseContent`/`renderMarkdown`，见其
     *   Plugin.php L1015-1042），因此此处输出 HTML 不会被二次解析。
     * - `Widget_Archive` 的 `header`：前台 head 输出，用于注入样式与脚本。
     * 挂接均使用默认优先级，不使用 _N 后缀（避免覆盖他人回调）。
     *
     * @access public
     * @return string
     * @throws Typecho\Plugin\Exception
     * @throws Typecho\Db\Exception
     */
    public static function activate(): string
    {
        \TypechoPlugin\MovieList\Schema::install();

        /*
         * 内容钩子句柄：1.3 内核以 `Widget\Base\Contents` 的 native 名
         * （Widget_Base_Contents）触发 contentEx，而 1.2 时代及许多在站插件
         * 注册的是 Widget_Abstract_Contents。两个句柄名同时注册——
         * Renderer::render 幂等（标记被替换后第二次调用直接返回原值），
         * 因此无论内核实际命中哪个句柄都不会重复渲染。
         */
        Plugin::factory('Widget_Abstract_Contents')->contentEx
            = ['TypechoPlugin\MovieList\Renderer', 'render'];
        Plugin::factory('Widget_Base_Contents')->contentEx
            = ['TypechoPlugin\MovieList\Renderer', 'render'];
        Plugin::factory('Widget_Archive')->header
            = ['TypechoPlugin\MovieList\Renderer', 'injectAssets'];

        $menuIndex = \Helper::addMenu('影单管理');
        \Helper::addPanel($menuIndex, 'MovieList/panel/manage.php', '影单管理', '', 'administrator');

        return '影单管理插件已启用：数据表创建成功，请在后台「影单管理」中录入记录，'
            . '并在独立页面内容中写入 ' . self::MARKER . ' 标记。';
    }

    /**
     * 禁用插件：撤销面板与菜单。
     * 数据表默认保留（数据为站长手工录入，不随禁用丢失），
     * 仅当设置中勾选「卸载时删除数据表」时才删除。
     * 签名依据：PluginInterface 的 deactivate 返回 string（Notice 在站代码为证）。
     *
     * @access public
     * @return string
     */
    public static function deactivate(): string
    {
        $menuIndex = \Helper::removeMenu('影单管理');
        \Helper::removePanel($menuIndex, 'MovieList/panel/manage.php');

        $delTable = false;
        try {
            $options = \Helper::options()->plugin('MovieList');
            $delTable = !empty($options->delTable);
        } catch (\Throwable $e) {
            // 设置已被清空时不让禁用流程出错，按默认保守行为处理
        }

        if ($delTable) {
            \TypechoPlugin\MovieList\Schema::uninstall();
            return '影单管理插件已禁用，数据表已按设置一并删除。';
        }

        return '影单管理插件已禁用，数据表与数据已保留，可随时重新启用。';
    }

    /**
     * 插件设置面板
     *
     * @access public
     * @param Form $form
     * @return void
     */
    public static function config(Form $form): void
    {
        $slug = new Form\Element\Text(
            'moviesSlug',
            null,
            'mvlist',
            _t('影单页面缩略名'),
            _t('只有此缩略名的独立页面会加载卡片样式与脚本；留空则所有页面加载。')
        );
        $form->addInput($slug);

        $cacheDays = new Form\Element\Text(
            'coverCacheDays',
            null,
            '90',
            _t('封面缓存天数'),
            _t('封面图片在本地缓存的天数，到期后重新抓取。默认 90 天；填 0 或负数则始终重新抓取，留空按 90 天处理。')
        );
        $form->addInput($cacheDays);

        $delTable = new Form\Element\Checkbox(
            'delTable',
            [1 => _t('删除数据表')],
            [0],
            _t('卸载动作'),
            _t('禁用插件不会删除数据表；勾选后卸载时会连同数据一起删除。')
        );
        $form->addInput($delTable->multiMode());
    }

    /**
     * 个人设置（无）
     *
     * @access public
     * @param Form $form
     * @return void
     */
    public static function personalConfig(Form $form): void
    {
    }
}
