<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

/**
 * 影单管理面板
 *
 * 由 Plugin::activate() 通过 Helper::addPanel 注册，仅管理员可见。
 * 表单自提交（POST 回本面板 URL），安全令牌由后台统一的 CSRF 校验机制
 * 消费：隐藏字段 `_` 取 Security::getToken(当前请求 URL)，与提交时的
 * Referer 一致。所有输出经 ml_h() 转义，防存储型 XSS。
 *
 * @package MovieList
 */

use Typecho\Db;
use Widget\Notice;

if (!function_exists('ml_h')) {
    /** HTML 转义 */
    function ml_h($value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

/*
 * $options / $user / $security / $request / $response 全部由 admin/common.php
 * 在后台上下文中初始化（面板被 admin/extending.php 直接 include，同一作用域），
 * 面板内直接使用这些全局变量，不再自行 alloc——这是内核面板的标准约定。
 */
$db     = Db::get();
$notice = Notice::alloc();

/* 面板基准 URL（确定性构造，用于重定向与链接拼接，避免基于请求 URL 的注入面） */
$panelUrlRaw = \Typecho\Common::url(
    'extending.php?panel=MovieList/panel/manage.php',
    \Helper::options()->adminUrl
);
$panelUrl    = ml_h($panelUrlRaw);
/* GET 表单的 action：不带 query，panel 由表单隐藏字段提交（GET 提交会丢弃 action 自带 query） */
$panelBaseUrl = ml_h(\Typecho\Common::url('extending.php', \Helper::options()->adminUrl));

$table        = 'table.' . \TypechoPlugin\MovieList\Schema::TABLE;
$categories   = \TypechoPlugin\MovieList\Schema::categories();
$maxCommentLen = 1000;

/* 筛选参数归一：GET 读取与 POST 回跳共用一套白名单规则，避免两处逻辑漂移 */
$normalizeFilters = function (array $src) use ($categories): array {
    $year = trim((string) ($src['fyear'] ?? ''));
    if (!preg_match('/^\d{4}$/', $year)) { $year = ''; }
    $cat = trim((string) ($src['fcat'] ?? ''));
    if (!in_array($cat, $categories, true)) { $cat = ''; }
    $key = trim((string) ($src['fkey'] ?? ''));
    if (mb_strlen($key, 'UTF-8') > 100) { $key = mb_substr($key, 0, 100, 'UTF-8'); }
    return [$year, $cat, $key];
};

/* 筛选参数串：分页、编辑、保存回跳共用 */
$buildFilterQuery = function (string $year, string $cat, string $key): string {
    $q = '';
    if ($year !== '') { $q .= '&fyear=' . rawurlencode($year); }
    if ($cat !== '') { $q .= '&fcat=' . rawurlencode($cat); }
    if ($key !== '') { $q .= '&fkey=' . rawurlencode($key); }
    return $q;
};

/* ---------------------------------- POST 处理 ---------------------------------- */

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $security->protect();
    } catch (\Throwable $e) {
        $notice->set('安全校验失败，请刷新页面后重试。', 'error');
        $response->goBack();
    }

    $do = (string) ($request->get('do', ''));

    /* 片名重复实时查询：仅按片名精确匹配，只提示不阻断；编辑态排除自身 */
    if ('check' === $do) {
        $title = trim((string) ($_POST['title'] ?? ''));
        $id    = intval($_POST['id'] ?? 0);
        $found = [];

        if ('' !== $title && mb_strlen($title, 'UTF-8') <= 200) {
            $select = $db->select('title', 'watched_date', 'category')->from($table)
                ->where('title = ?', $title)
                ->order('watched_date', Db::SORT_DESC)
                ->limit(3);
            if ($id > 0) {
                $select->where('id <> ?', $id);
            }
            $found = $db->fetchAll($select);
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['matches' => $found], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /* 保存（新增或更新） */
    if ('save' === $do) {
        $id       = intval($_POST['id'] ?? 0);
        $title    = trim((string) ($_POST['title'] ?? ''));
        $category = in_array($_POST['category'] ?? '', $categories, true) ? $_POST['category'] : $categories[0];
        $cover    = trim((string) ($_POST['cover'] ?? ''));
        $date     = trim((string) ($_POST['watched_date'] ?? ''));
        $rating   = max(0, min(5, intval($_POST['rating'] ?? 0)));
        $comment  = trim((string) ($_POST['comment'] ?? ''));

        if ('' === $title) {
            $notice->set('片名不能为空。', 'error');
            $response->goBack();
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $notice->set('观看日期格式不正确。', 'error');
            $response->goBack();
        }
        if (mb_strlen($comment, 'UTF-8') > $maxCommentLen) {
            $comment = mb_substr($comment, 0, $maxCommentLen, 'UTF-8');
        }
        if (mb_strlen($cover, 'UTF-8') > 500) {
            $cover = mb_substr($cover, 0, 500, 'UTF-8');
        }

        $fields = [
            'title'        => $title,
            'category'     => $category,
            'cover'        => $cover,
            'watched_date' => $date,
            'rating'       => $rating,
            'comment'      => $comment,
        ];

        try {
            if ($id > 0) {
                $db->query($db->update($table)->rows($fields)->where('id = ?', $id), Db::WRITE);
                $notice->set('记录已更新。', 'success');
            } else {
                $fields['created'] = time();
                $db->query($db->insert($table)->rows($fields), Db::WRITE);
                $notice->set('记录已添加。', 'success');
            }
        } catch (Db\Exception $e) {
            $notice->set('保存失败：' . $e->getMessage(), 'error');
            $response->goBack();
        }

        /* 成功后回到原来的页码与筛选态：POST 表单回传 page/fyear/fcat/fkey */
        $backPage = max(1, intval($request->get('page', 1)));
        list($by, $bc, $bk) = $normalizeFilters([
            'fyear' => $request->get('fyear', ''),
            'fcat'  => $request->get('fcat', ''),
            'fkey'  => $request->get('fkey', ''),
        ]);
        header('Location: ' . $panelUrlRaw . $buildFilterQuery($by, $bc, $bk) . '&page=' . $backPage);
        exit;
    }

    /* 删除 */
    if ('delete' === $do) {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            try {
                $db->query($db->delete($table)->where('id = ?', $id), Db::WRITE);
                $notice->set('记录已删除。', 'success');
            } catch (Db\Exception $e) {
                $notice->set('删除失败：' . $e->getMessage(), 'error');
            }
        }
        $response->goBack();
    }

    /* 导出 JSON / CSV（POST + CSRF 校验，仅管理员可用） */
    if ('export' === $do) {
        $format = (string) ($request->get('format', 'json'));
        if (!in_array($format, ['json', 'csv'], true)) {
            $format = 'json';
        }

        try {
            $all = $db->fetchAll(
                $db->select()->from($table)
                    ->order('watched_date', Db::SORT_DESC)
                    ->order('created', Db::SORT_DESC)
            );
        } catch (Db\Exception $e) {
            $notice->set('导出失败：' . $e->getMessage(), 'error');
            $response->goBack();
        }

        /* 统一字段与类型：PDO/Mysqli 取回的 id、rating 可能是字符串 */
        $exportRows = [];
        foreach ($all as $r) {
            $exportRows[] = [
                'id'           => intval($r['id']),
                'title'        => (string) $r['title'],
                'category'     => (string) $r['category'],
                'cover'        => (string) $r['cover'],
                'watched_date' => (string) $r['watched_date'],
                'rating'       => intval($r['rating']),
                'comment'      => (string) $r['comment'],
                'created'      => intval($r['created']),
            ];
        }

        $filename = 'movielist-' . date('Ymd') . '.' . $format;
        if ('csv' === $format) {
            /* CSV：BOM 头保证 Excel 中文不乱码；用 php://temp + fputcsv 正确处理引号与换行 */
            $fp = fopen('php://temp', 'w+');
            fwrite($fp, "\xEF\xBB\xBF");
            fputcsv($fp, ['id', 'title', 'category', 'cover', 'watched_date', 'rating', 'comment', 'created']);
            foreach ($exportRows as $row) {
                fputcsv($fp, array_values($row));
            }
            rewind($fp);
            $payload = stream_get_contents($fp);
            fclose($fp);
            $mime = 'text/csv; charset=UTF-8';
        } else {
            $payload = json_encode($exportRows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $mime = 'application/json; charset=UTF-8';
        }

        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Content-Length: ' . strlen($payload));
        }
        echo $payload;
        exit;
    }
}

/* ---------------------------------- 数据读取 ---------------------------------- */

$editId = intval($request->get('edit', 0));
$edit   = null;
if ($editId > 0) {
    $edit = $db->fetchRow($db->select()->from($table)->where('id = ?', $editId));
}

/* 筛选条件（GET，与 POST 表单互不干扰）——复用与回跳共用的归一规则 */
list($fYear, $fCat, $fKey) = $normalizeFilters([
    'fyear' => $request->get('fyear', ''),
    'fcat'  => $request->get('fcat', ''),
    'fkey'  => $request->get('fkey', ''),
]);

/* 统一构造列表查询（计数与取数共用同一套筛选，避免分页总数与列表不符） */
$buildListQuery = function (bool $countOnly = false) use ($db, $table, $fYear, $fCat, $fKey) {
    $select = $countOnly
        ? $db->select('COUNT(id) AS num')->from($table)
        : $db->select()->from($table);
    if ($fYear !== '') {
        $select->where('watched_date >= ?', $fYear . '-01-01')
               ->where('watched_date < ?', ($fYear + 1) . '-01-01');
    }
    if ($fCat !== '') {
        $select->where('category = ?', $fCat);
    }
    if ($fKey !== '') {
        /* LIKE 通配符转义：% _ \ 前加反斜杠，由数据库默认的转义符（反斜杠）识别。
         * 这里刻意不写 ESCAPE 子句——Typecho 的 Query::filterColumn() 会把非关键字
         * 单词包成列名（如 `ESCAPE`），导致语法错误；而 MySQL/PostgreSQL/SQLite 的
         * LIKE 默认转义符本就是反斜杠，语义等价，无需显式声明。 */
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $fKey);
        $select->where('title LIKE ?', '%' . $escaped . '%');
    }
    return $select;
};

$total = intval($db->fetchObject($buildListQuery(true))->num);
$perPage = 20;
$page    = max(1, intval($request->get('page', 1)));
$totalPages = max(1, (int) ceil($total / $perPage));
$page       = min($page, $totalPages);

$rows = $db->fetchAll(
    $buildListQuery(false)
        ->order('watched_date', Db::SORT_DESC)
        ->order('created', Db::SORT_DESC)
        ->offset(($page - 1) * $perPage)
        ->limit($perPage)
);

/* 筛选参数串：拼进分页与编辑链接，翻页不丢筛选态 */
$fQuery = $buildFilterQuery($fYear, $fCat, $fKey);

/* 年份下拉的可选项：从数据里取，避免年份写死 */
$yearOptions = [];
$yearRows = $db->fetchAll($db->select('watched_date')->from($table)
    ->order('watched_date', Db::SORT_DESC));
foreach ($yearRows as $yr) {
    $y = substr((string) $yr['watched_date'], 0, 4);
    if (preg_match('/^\d{4}$/', $y)) { $yearOptions[$y] = $y; }
}

$valTitle   = ml_h($edit['title'] ?? '');
$valCover   = ml_h($edit['cover'] ?? '');
$valDate    = ml_h($edit['watched_date'] ?? date('Y-m-d'));
$valRating  = $edit ? max(0, min(5, intval($edit['rating']))) : 0;
$valComment = ml_h($edit['comment'] ?? '');
$editIdVal  = $edit ? intval($edit['id']) : 0;

include 'header.php';
include 'menu.php';
$mlCssUrl = \Helper::options()->pluginUrl . '/MovieList/assets/movielist-admin.css';
/* 封面代理地址（豆瓣图必须带豆瓣 Referer，前端 img 无法伪造，统一走服务端代理） */
$mlCoverProxy = rtrim((string) \Helper::options()->pluginUrl, '/') . '/MovieList/cover.php';
/* 缓存天数与前台共用同一套归一逻辑，保证前后台命中同一份缓存判断 */
$mlCoverDays = \TypechoPlugin\MovieList\Renderer::coverCacheDays();
/* CSRF token 全页只算一次，供所有表单复用（当前请求 URL 固定） */
$csrfToken = $security->getToken($request->getRequestUrl());
?>
<link rel="stylesheet" href="<?php echo ml_h($mlCssUrl); ?>">
<div class="main">
    <div class="body container">
        <div class="typecho-page-title">
            <h2>影单管理</h2>
        </div>
        <div class="row typecho-page-main ml-wrap" role="main">

            <!-- 录入表单 -->
            <div class="ml-card">
                <h2><?php echo $edit ? '编辑记录 #' . $editIdVal : '添加记录'; ?></h2>
                <div class="ml-row">
                <div class="ml-main">
                <form method="post" action="<?php echo $panelUrl; ?>">
                    <input type="hidden" name="do" value="save">
                    <input type="hidden" name="id" value="<?php echo $editIdVal; ?>">
                    <input type="hidden" name="page" value="<?php echo $page; ?>">
                    <input type="hidden" name="fyear" value="<?php echo ml_h($fYear); ?>">
                    <input type="hidden" name="fcat" value="<?php echo ml_h($fCat); ?>">
                    <input type="hidden" name="fkey" value="<?php echo ml_h($fKey); ?>">
                    <input type="hidden" name="_" value="<?php echo $csrfToken; ?>">

                    <div class="ml-field">
                        <label for="ml-title">片名 <small>必填</small></label>
                        <input type="text" id="ml-title" name="title" required value="<?php echo $valTitle; ?>" autocomplete="off">
                        <div class="ml-dup-hint" id="ml-dup-hint" aria-live="polite"></div>
                    </div>
                    <div class="ml-field-inline">
                        <div class="ml-field">
                            <span class="ml-label">分类</span>
                            <select name="category">
                                <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo ml_h($cat); ?>"<?php echo $cat === ($edit['category'] ?? $categories[0]) ? ' selected' : ''; ?>><?php echo ml_h($cat); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="ml-field">
                            <label for="ml-date">观看日期 <small>用于分组与排序</small></label>
                            <input type="date" id="ml-date" name="watched_date" value="<?php echo $valDate; ?>" required>
                        </div>
                    </div>
                    <div class="ml-field">
                        <label for="ml-cover">封面地址 <small>豆瓣电影页右键海报「复制图片地址」，可留空</small></label>
                        <input type="text" id="ml-cover" name="cover" value="<?php echo $valCover; ?>" placeholder="https://img*.doubanio.com/...">
                    </div>
                    <div class="ml-field">
                        <div class="ml-label">评分 <small>点击星星，0 = 不评分</small></div>
                        <div class="ml-stars" id="ml-stars">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                            <span data-val="<?php echo $i; ?>" style="color:<?php echo $i <= $valRating ? '#f5a623' : '#d5d5d5'; ?>;">★</span>
                            <?php endfor; ?>
                        </div>
                        <input type="hidden" name="rating" id="ml-rating" value="<?php echo $valRating; ?>">
                    </div>
                    <div class="ml-field">
                        <label for="ml-comment">一句话观后感</label>
                        <textarea id="ml-comment" name="comment"><?php echo $valComment; ?></textarea>
                    </div>
                    <button type="submit" class="ml-btn ml-btn-primary"><?php echo $edit ? '更新记录' : '保存记录'; ?></button>
                    <?php if ($edit): ?>
                    <a class="ml-btn" href="<?php echo $panelUrl . $fQuery . '&page=' . $page; ?>" style="background:#f0f0f0;color:#857f7f;margin-left:8px;">取消编辑</a>
                    <?php endif; ?>
                </form>
                </div>
                <div class="ml-side">
                    <label class="ml-side-label">封面预览</label>
                    <div class="ml-cover-preview" id="ml-cover-preview">
                        <?php if ($valCover !== ''): ?>
                        <img src="<?php echo ml_h($mlCoverProxy . '?url=' . rawurlencode($valCover) . '&days=' . $mlCoverDays); ?>" alt="封面预览">
                        <?php else: ?>
                        无封面（前台显示渐变色块）
                        <?php endif; ?>
                    </div>
                </div>
                </div>
            </div>

            <!-- 记录列表 -->
            <div class="ml-card">
                <div class="ml-list-head">
                    <h2>记录列表 <small>共 <?php echo $total; ?> 条 · 按观看日期倒序</small></h2>
                    <form class="ml-filters" method="get" action="<?php echo $panelBaseUrl; ?>">
                        <input type="hidden" name="panel" value="MovieList/panel/manage.php">
                        <select name="fyear" aria-label="按年份筛选">
                            <option value="">全部年份</option>
                            <?php foreach ($yearOptions as $y): ?>
                            <option value="<?php echo ml_h($y); ?>"<?php echo $y === $fYear ? ' selected' : ''; ?>><?php echo ml_h($y); ?> 年</option>
                            <?php endforeach; ?>
                        </select>
                        <select name="fcat" aria-label="按分类筛选">
                            <option value="">全部分类</option>
                            <?php foreach ($categories as $cat): ?>
                            <option value="<?php echo ml_h($cat); ?>"<?php echo $cat === $fCat ? ' selected' : ''; ?>><?php echo ml_h($cat); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" name="fkey" value="<?php echo ml_h($fKey); ?>" placeholder="搜索片名" aria-label="搜索片名">
                        <button type="submit" class="ml-btn ml-btn-primary">筛选</button>
                        <?php if ($fQuery !== ''): ?>
                        <a class="ml-btn" href="<?php echo $panelUrl; ?>" style="background:#f0f0f0;color:#857f7f;">重置</a>
                        <?php endif; ?>
                    </form>
                </div>
                <table class="ml-table">
                    <tr>
                        <th style="width:56px;">封面</th><th>片名</th><th style="width:70px;">分类</th><th style="width:100px;">观看日期</th><th style="width:80px;">评分</th><th>观后感</th><th style="width:110px;">操作</th>
                    </tr>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="7" style="text-align:center; color:#857f7f;"><?php echo $fQuery === '' ? '暂无记录，使用左侧表单添加第一条吧。' : '没有符合条件的记录，试试调整筛选条件。'; ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($rows as $row): $rid = intval($row['id']); ?>
                    <tr>
                        <td>
                            <?php if (($row['cover'] ?? '') !== ''): ?>
                            <img class="ml-thumb" src="<?php echo ml_h($mlCoverProxy . '?url=' . rawurlencode($row['cover']) . '&days=' . $mlCoverDays); ?>" alt="">
                            <?php else: ?>
                            <div class="ml-thumb-empty"><?php echo ml_h(mb_substr((string) $row['title'], 0, 2, 'UTF-8')); ?></div>
                            <?php endif; ?>
                        </td>
                        <td><b><?php echo ml_h($row['title']); ?></b></td>
                        <td><span class="ml-tag"><?php echo ml_h($row['category']); ?></span></td>
                        <td><?php echo ml_h($row['watched_date']); ?></td>
                        <td><?php echo intval($row['rating']) > 0 ? '<span class="ml-star-txt">' . str_repeat('★', intval($row['rating'])) . '</span>' : '—'; ?></td>
                        <td class="ml-comment-cell"><?php echo ml_h($row['comment'] ?? ''); ?></td>
                        <td>
                            <a class="ml-btn ml-btn-sm ml-btn-edit" href="<?php echo $panelUrl . $fQuery . '&page=' . $page . '&edit=' . $rid; ?>">编辑</a>
                            <?php $confirmMsg = '确定删除「' . $row['title'] . '」吗？此操作不可恢复。'; ?>
                            <form method="post" action="<?php echo $panelUrl; ?>" style="display:inline;"
                                  onsubmit="return confirm(<?php echo ml_h(json_encode($confirmMsg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)); ?>);">
                                <input type="hidden" name="do" value="delete">
                                <input type="hidden" name="id" value="<?php echo $rid; ?>">
                                <input type="hidden" name="_" value="<?php echo $csrfToken; ?>">
                                <button type="submit" class="ml-btn ml-btn-sm ml-btn-del">删除</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </table>
                <?php if ($totalPages > 1): ?>
                <div class="ml-pager">
                    每页 <?php echo $perPage; ?> 条 · 第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页
                    <?php if ($page > 1): ?>
                    <a class="ml-page-nav" href="<?php echo $panelUrl . $fQuery . '&page=' . ($page - 1); ?>">‹ 上一页</a>
                    <?php else: ?>
                    <span class="ml-page-nav ml-page-disabled">‹ 上一页</span>
                    <?php endif; ?>
                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                        <?php if ($p === $page): ?>
                        <b><?php echo $p; ?></b>
                        <?php else: ?>
                        <a href="<?php echo $panelUrl . $fQuery . '&page=' . $p; ?>"><?php echo $p; ?></a>
                        <?php endif; ?>
                        <?php if ($p < $totalPages): ?> · <?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                    <a class="ml-page-nav" href="<?php echo $panelUrl . $fQuery . '&page=' . ($page + 1); ?>">下一页 ›</a>
                    <?php else: ?>
                    <span class="ml-page-nav ml-page-disabled">下一页 ›</span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- 数据导出 -->
            <div class="ml-card">
                <h2>数据导出 <small>导出全部记录</small></h2>
                <p class="ml-export-desc">JSON 用于备份与迁移（可完整还原）；CSV 适合 Excel 查看与整理（含 BOM 头，中文不乱码）。</p>
                <div class="ml-export-actions">
                    <form method="post" action="<?php echo $panelUrl; ?>">
                        <input type="hidden" name="do" value="export">
                        <input type="hidden" name="format" value="json">
                        <input type="hidden" name="_" value="<?php echo $csrfToken; ?>">
                        <button type="submit" class="ml-btn ml-btn-primary">导出 JSON</button>
                    </form>
                    <form method="post" action="<?php echo $panelUrl; ?>">
                        <input type="hidden" name="do" value="export">
                        <input type="hidden" name="format" value="csv">
                        <input type="hidden" name="_" value="<?php echo $csrfToken; ?>">
                        <button type="submit" class="ml-btn ml-btn-ghost">导出 CSV</button>
                    </form>
                </div>
            </div>

        </div>
    </div>
</div>
<script>
(function () {
    /* 星级点选：再次点击同一颗归零（不评分） */
    var box = document.getElementById('ml-stars');
    var input = document.getElementById('ml-rating');
    if (box && input) {
        box.addEventListener('click', function (e) {
            var span = e.target;
            if (!span.dataset || !span.dataset.val) { return; }
            var val = parseInt(span.dataset.val, 10);
            input.value = (val === parseInt(input.value, 10)) ? 0 : val;
            box.querySelectorAll('span').forEach(function (s, i) {
                s.style.color = (i < parseInt(input.value, 10)) ? '#f5a623' : '#d5d5d5';
            });
        });
    }
    /* 封面地址实时预览：经服务端代理加载（豆瓣图需豆瓣 Referer），失败给出提示 */
    var cover = document.getElementById('ml-cover');
    var preview = document.getElementById('ml-cover-preview');
    var proxyBase = <?php echo json_encode($mlCoverProxy, JSON_UNESCAPED_SLASHES); ?>;
    var proxyDays = <?php echo $mlCoverDays; ?>;
    if (cover && preview) {
        cover.addEventListener('change', function () {
            var url = cover.value.trim();
            if (!url) { preview.textContent = '无封面（前台显示渐变色块）'; return; }
            preview.textContent = '封面加载中…';
            var shown = new Image();
            shown.onload = function () {
                preview.innerHTML = '';
                shown.alt = '封面预览';
                preview.appendChild(shown);
            };
            shown.onerror = function () {
                preview.textContent = '封面加载失败，请检查地址';
            };
            shown.src = proxyBase + '?url=' + encodeURIComponent(url) + '&days=' + proxyDays;
        });
    }
    /* 片名重复实时查询：防抖 + 取消旧请求，实时查库，只提示不阻断保存 */
    var titleInput = document.getElementById('ml-title');
    var dupHint = document.getElementById('ml-dup-hint');
    var checkUrl = <?php echo json_encode($panelUrlRaw, JSON_UNESCAPED_SLASHES); ?>;
    var csrfToken = <?php echo json_encode($csrfToken, JSON_UNESCAPED_SLASHES); ?>;
    var editId = <?php echo $editIdVal; ?>;
    if (titleInput && dupHint) {
        var timer = null, ctrl = null;
        function clearHint() { dupHint.textContent = ''; dupHint.classList.remove('is-dup'); }
        function checkTitle() {
            var name = titleInput.value.trim();
            if (ctrl) { ctrl.abort(); }
            if (!name) { clearHint(); return; }
            ctrl = new AbortController();
            var body = new FormData();
            body.append('do', 'check');
            body.append('title', name);
            body.append('id', String(editId));
            body.append('_', csrfToken);
            fetch(checkUrl, { method: 'POST', body: body, credentials: 'same-origin', signal: ctrl.signal })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (data) {
                    if (!data || !Array.isArray(data.matches) || !data.matches.length) { clearHint(); return; }
                    var items = data.matches.map(function (r) {
                        return r.watched_date + ' · ' + r.category;
                    });
                    dupHint.textContent = '库中已有相同片名：' + items.join('；') + '（仅提示，可继续保存）';
                    dupHint.classList.add('is-dup');
                })
                .catch(function (e) { if (e.name !== 'AbortError') { clearHint(); } });
        }
        titleInput.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(checkTitle, 250);
        });
        titleInput.addEventListener('blur', function () {
            clearTimeout(timer);
            checkTitle();
        });
    }
})();
</script>
<?php
include 'copyright.php';
include 'common-js.php';
include 'footer.php';
?>
