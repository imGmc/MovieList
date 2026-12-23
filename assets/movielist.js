/**
 * MovieList 前台交互
 * - 封面注入：浏览器端把 data-ml-cover 写入 src，避开 Mirages 服务端 CDN 改写
 * - 长片名压缩：标题固定两行，超过两行时逐级缩小字号，保证卡片等高且片名完整
 * - 感想折叠：超过 3 行的感想渐隐提示，点击原位展开/收起；不足 3 行无交互
 *
 * 全文始终存在于 DOM 中，截断仅为样式折叠，无 JS 时数据仍完整保留。
 */
(function () {
    /** 标题基准字号（须与 CSS .ml-title 的 14px 一致），下限 9px 再小就看不清 */
    var TITLE_BASE = 14;
    var TITLE_MIN = 9;

    function init() {
        /*
         * 封面注入：代理地址放在 data-ml-cover 上（服务端 Mirages 只改写带
         * src/data-src 的 img，无 src 者被原样放过）。此处在浏览器端把地址
         * 写入 src——Mirages 的服务端改写早已结束，注入的 src 不会被二次改写。
         * Mirages 前端 lazysizes 只处理 img[data-src]，与本属性不冲突。
         */
        document.querySelectorAll('.movielist-widget .ml-cover img[data-ml-cover]').forEach(function (img) {
            var url = img.getAttribute('data-ml-cover');
            if (url) {
                img.src = url;
            }
        });

        /*
         * 长片名压缩：标题回归自然高度（一行约 24px），只在超过两行时缩字号。
         * 两行阈值 = 14px × 1.45 × 2 ≈ 41px，留 1px 容差取 42px。
         * 每次改字号后量元素实际高度（height:auto，会随内容变），直到 ≤42px
         * 或到达 9px 下限。卡片等高由 CSS .ml-body{height:158px} 保证，
         * 标题高度变化不会撑高卡片。只在超长标题上写 inline font-size。
         */
        document.querySelectorAll('.movielist-widget .ml-title').forEach(function (el) {
            if (el.getBoundingClientRect().height <= 42) {
                return;
            }
            var size = TITLE_BASE;
            while (size > TITLE_MIN && el.getBoundingClientRect().height > 42) {
                size = Math.max(TITLE_MIN, size - 0.5);
                el.style.fontSize = size + 'px';
            }
        });

        document.querySelectorAll('.movielist-widget .ml-comment').forEach(function (el) {
            if (el.scrollHeight > el.clientHeight + 2) {
                el.classList.add('ml-clampable');
                el.addEventListener('click', function () {
                    var expanded = el.classList.toggle('ml-expanded');
                    /* 同步标记到卡片：CSS 据此解除正文区固定高度，让展开的卡片自然长高，
                     * 而不是让长感想溢出被裁。grid 的 align-items:start 保证同排不受影响。 */
                    var card = el.closest('.ml-card');
                    if (card) {
                        card.classList.toggle('ml-card-expanded', expanded);
                    }
                });
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
