/**
 * TitanCart — product grid view mode (grid / list / compact).
 *
 * S520: lifted out of shop.js so the shop, category, tag AND search results
 * pages share one copy. A toggle is any element carrying
 * data-tc-view-grid="<id of the product grid>", plus:
 *   data-views         comma list of the enabled modes, e.g. "grid,list"
 *   data-default-view  the store default (Settings → Appearance)
 *   data-key           localStorage key for the visitor's choice
 * Buttons inside it are .tc-shop__view-btn[data-view]. The partial
 * templates/shop/view-toggle.php prints exactly that.
 *
 * window.titancartViewMode.get(gridId) → { mode(), set(mode), apply() };
 * shop.js calls apply() after an AJAX re-render.
 *
 * @package TitanCart
 */
(function () {
    'use strict';

    var controllers = {};

    function read(key)     { try { return localStorage.getItem(key); } catch (e) { return null; } }
    function write(key, v) { try { localStorage.setItem(key, v); } catch (e) { /* private mode */ } }

    function init(toggle) {
        var gridId = toggle.getAttribute('data-tc-view-grid');
        var grid   = gridId ? document.getElementById(gridId) : null;
        if (!grid) return null;

        var views   = (toggle.getAttribute('data-views') || 'grid').split(',');
        var key     = toggle.getAttribute('data-key') || 'tc_view_mode';
        var def     = toggle.getAttribute('data-default-view') || 'grid';
        var current = read(key) || def;

        // A remembered mode the store no longer offers falls back to the default.
        if (views.indexOf(current) === -1) {
            current = views.indexOf(def) !== -1 ? def : (views[0] || 'grid');
        }

        function apply() {
            grid.classList.remove('tc-product-grid--list', 'tc-product-grid--compact');
            if (current === 'list')    grid.classList.add('tc-product-grid--list');
            if (current === 'compact') grid.classList.add('tc-product-grid--compact');
            toggle.querySelectorAll('.tc-shop__view-btn').forEach(function (btn) {
                btn.classList.toggle('tc-shop__view-btn--active', btn.getAttribute('data-view') === current);
            });
        }

        function set(mode) {
            if (views.indexOf(mode) === -1 || mode === current) return;
            current = mode;
            write(key, mode);
            apply();
        }

        toggle.addEventListener('click', function (e) {
            var btn = e.target.closest('.tc-shop__view-btn');
            if (btn) set(btn.getAttribute('data-view'));
        });

        apply();

        var api = { mode: function () { return current; }, set: set, apply: apply };
        controllers[gridId] = api;
        return api;
    }

    document.querySelectorAll('[data-tc-view-grid]').forEach(init);

    window.titancartViewMode = {
        get:  function (gridId) { return controllers[gridId] || null; },
        init: init
    };
})();
