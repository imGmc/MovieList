<?php

namespace TypechoPlugin\MovieList;

if (!defined('__TYPECHO_ROOT_DIR__')) exit;

use Typecho\Db;
use Typecho\Plugin\Exception as PluginException;

/**
 * 数据表结构与安装/删除
 *
 * 原生 SQL 用 Db::getPrefix() 拼接真实表名，查询构造器用 `table.` 前缀约定。
 * 插件禁用不删表；仅当站长在设置中明确勾选后才执行 uninstall()。
 *
 * @package MovieList
 */
class Schema
{
    /** 去除前缀的表名 */
    public const TABLE = 'movielist';

    /**
     * 建表（MySQL）
     *
     * @access public
     * @return void
     * @throws PluginException 建表失败时抛出，中断插件启用
     */
    public static function install(): void
    {
        $db = Db::get();
        $table = $db->getPrefix() . self::TABLE;

        try {
            $db->query(
                "CREATE TABLE IF NOT EXISTS `{$table}` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `title` varchar(200) NOT NULL DEFAULT '',
                    `category` varchar(20) NOT NULL DEFAULT '电影',
                    `cover` varchar(500) NOT NULL DEFAULT '',
                    `watched_date` date NOT NULL,
                    `rating` tinyint NOT NULL DEFAULT 0,
                    `comment` varchar(1000) NOT NULL DEFAULT '',
                    `created` int unsigned NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`),
                    KEY `idx_watched_date` (`watched_date`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
                Db::WRITE
            );
        } catch (Db\Exception $e) {
            throw new PluginException('影单管理插件启用失败：数据表创建失败。原因：' . $e->getMessage());
        }
    }

    /**
     * 删表（仅在站长于设置中勾选「禁用时删除数据表」后由 deactivate 调用）
     *
     * @access public
     * @return void
     */
    public static function uninstall(): void
    {
        $db = Db::get();
        $table = $db->getPrefix() . self::TABLE;
        try {
            $db->query("DROP TABLE IF EXISTS `{$table}`", Db::WRITE);
        } catch (Db\Exception $e) {
            // 删表失败不阻断禁用流程，保留表以待手工处理
        }
    }

    /**
     * 分类白名单（前台渲染与后台表单共用）
     *
     * @access public
     * @return string[]
     */
    public static function categories(): array
    {
        return ['电影', '剧集', '动漫', '书'];
    }
}
