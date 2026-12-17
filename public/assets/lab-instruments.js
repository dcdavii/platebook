(function () {
    'use strict';

    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function predict(model, x, mid, second, low, high) {
        if (!(x > 0) && model === 'Hill') {
            return low != null ? low : 0;
        }
        if (model === 'Michaelis-Menten') {
            return (second * x) / (mid + x);
        }
        var L = low != null ? low : 0;
        var H = high != null ? high : 100;
        var ratio = Math.pow(mid / x, second);
        return L + (H - L) / (1 + ratio);
    }

    function formatNum(n) {
        if (!isFinite(n)) {
            return '—';
        }
        var a = Math.abs(n);
        if (a !== 0 && (a < 0.001 || a >= 10000)) {
            return n.toExponential(2);
        }
        return (Math.round(n * 1000) / 1000).toString();
    }

    function parseCurve(el) {
        try {
            return JSON.parse(el.getAttribute('data-curve') || '{}');
        } catch (e) {
            return null;
        }
    }

    function projectX(cfg, x) {
        return cfg.useLog ? Math.log10(x) : x;
    }

    function unprojectX(cfg, px) {
        return cfg.useLog ? Math.pow(10, px) : px;
    }

    function place(cfg, x, y) {
        var g = cfg.geom;
        var innerW = g.width - g.left - g.right;
        var innerH = g.height - g.top - g.bottom;
        var px = projectX(cfg, x);
        return {
            x: g.left + ((px - g.minX) / (g.maxX - g.minX)) * innerW,
            y: g.top + (1 - ((y - g.minY) / (g.maxY - g.minY))) * innerH
        };
    }

    function yAtX(cfg, fit, x) {
        if (fit) {
            return predict(
                fit.model_name,
                x,
                fit.ec50_or_km,
                fit.hill_or_vmax,
                fit.response_low,
                fit.response_high
            );
        }
        var pts = cfg.points || [];
        if (pts.length < 2) {
            return null;
        }
        for (var i = 0; i < pts.length - 1; i++) {
            var a = pts[i];
            var b = pts[i + 1];
            if (x >= a[0] && x <= b[0]) {
                var t = (x - a[0]) / (b[0] - a[0] || 1);
                return a[1] + (b[1] - a[1]) * t;
            }
        }
        return pts[pts.length - 1][1];
    }

    function lightEquation(terms) {
        document.querySelectorAll('.model-help [data-term]').forEach(function (node) {
            var key = node.getAttribute('data-term');
            node.classList.toggle('is-lit', terms.indexOf(key) !== -1);
        });
    }

    function rebuildFitLine(svg, cfg, fit) {
        var line = svg.querySelector('.fit-line');
        if (!line || !fit) {
            return;
        }
        var pts = cfg.points || [];
        if (pts.length < 2) {
            return;
        }
        var xStart = pts[0][0];
        var xEnd = pts[pts.length - 1][0];
        var parts = [];
        for (var i = 0; i < 80; i++) {
            var t = i / 79;
            var x = cfg.useLog
                ? Math.pow(10, Math.log10(xStart) + (Math.log10(xEnd) - Math.log10(xStart)) * t)
                : xStart + (xEnd - xStart) * t;
            var y = predict(fit.model_name, x, fit.ec50_or_km, fit.hill_or_vmax, fit.response_low, fit.response_high);
            var at = place(cfg, x, y);
            parts.push(at.x + ',' + at.y);
        }
        line.setAttribute('points', parts.join(' '));

        var mark = svg.querySelector('.halfway-mark');
        var guides = svg.querySelectorAll('.guide');
        var mid = fit.ec50_or_km;
        var halfY = null;
        if (fit.model_name === 'Hill' && fit.response_low != null && fit.response_high != null) {
            halfY = (fit.response_low + fit.response_high) / 2;
        } else if (fit.model_name === 'Michaelis-Menten') {
            halfY = fit.hill_or_vmax / 2;
        }
        if (mark && halfY != null && mid >= xStart && mid <= xEnd) {
            var at = place(cfg, mid, halfY);
            mark.setAttribute('cx', at.x);
            mark.setAttribute('cy', at.y);
            if (guides[0]) {
                guides[0].setAttribute('y1', at.y);
                guides[0].setAttribute('x2', at.x);
                guides[0].setAttribute('y2', at.y);
            }
            if (guides[1]) {
                guides[1].setAttribute('x1', at.x);
                guides[1].setAttribute('x2', at.x);
                guides[1].setAttribute('y2', at.y);
            }
        }
    }

    function wireCurve(root) {
        var cfg = parseCurve(root);
        if (!cfg || !cfg.geom || !cfg.points || cfg.points.length < 2) {
            return;
        }
        var svg = root.querySelector('svg.curve');
        var readout = root.querySelector('[data-curve-readout]');
        var scrub = svg && svg.querySelector('.curve-scrub');
        var vline = scrub && scrub.querySelector('.scrub-vline');
        var dot = scrub && scrub.querySelector('.scrub-dot');
        if (!svg || !scrub) {
            return;
        }

        function showAtClientX(clientX) {
            var rect = svg.getBoundingClientRect();
            var g = cfg.geom;
            var scale = g.width / rect.width;
            var svgX = (clientX - rect.left) * scale;
            var innerW = g.width - g.left - g.right;
            var clamped = Math.max(g.left, Math.min(g.left + innerW, svgX));
            var px = g.minX + ((clamped - g.left) / innerW) * (g.maxX - g.minX);
            var x = unprojectX(cfg, px);
            var fit = cfg.fit;
            var y = yAtX(cfg, fit, x);
            if (y == null) {
                return;
            }
            var at = place(cfg, x, y);
            scrub.style.display = '';
            vline.setAttribute('x1', at.x);
            vline.setAttribute('x2', at.x);
            dot.setAttribute('cx', at.x);
            dot.setAttribute('cy', at.y);
            if (readout) {
                readout.hidden = false;
                var rx = readout.querySelector('[data-rx]');
                var ry = readout.querySelector('[data-ry]');
                if (rx) {
                    rx.textContent = (cfg.xTitle || 'x') + ' ' + formatNum(x);
                }
                if (ry) {
                    ry.textContent = (cfg.yTitle || 'y') + ' ' + formatNum(y);
                }
            }
            var nearMid = fit && Math.abs(Math.log10(Math.max(x, 1e-12)) - Math.log10(Math.max(fit.ec50_or_km, 1e-12))) < 0.15;
            if (fit && fit.model_name === 'Hill') {
                lightEquation(nearMid ? ['mid', 'n', 'L', 'H'] : ['n', 'L', 'H']);
            } else if (fit && fit.model_name === 'Michaelis-Menten') {
                lightEquation(nearMid ? ['Km', 'Vmax'] : ['Vmax', 'x', 'v']);
            }
        }

        function clear() {
            scrub.style.display = 'none';
            if (readout) {
                readout.hidden = true;
            }
            lightEquation([]);
        }

        svg.addEventListener('pointermove', function (event) {
            showAtClientX(event.clientX);
        });
        svg.addEventListener('pointerleave', clear);
        svg.addEventListener('pointerdown', function (event) {
            if (svg.setPointerCapture) {
                svg.setPointerCapture(event.pointerId);
            }
            showAtClientX(event.clientX);
        });

        root._curveCfg = cfg;
        root._rebuildFit = function (fit) {
            cfg.fit = fit;
            root.setAttribute('data-curve', JSON.stringify(cfg));
            rebuildFitLine(svg, cfg, fit);
        };

        if (!reduce) {
            window.setTimeout(function () {
                root.classList.remove('is-scanning');
            }, 1200);
        } else {
            root.classList.remove('is-scanning');
        }
    }

    function wireFitPreview() {
        var instrument = document.querySelector('[data-curve-instrument]');
        if (!instrument || !instrument._rebuildFit) {
            return;
        }
        var modelSelect = document.getElementById('model_name');
        if (!document.getElementById('ec50_or_km')) {
            return;
        }

        function readFit() {
            var model = modelSelect ? modelSelect.value : 'Hill';
            var mid = parseFloat(document.getElementById('ec50_or_km')?.value);
            var second = parseFloat(document.getElementById('hill_or_vmax')?.value);
            var low = parseFloat(document.getElementById('response_low')?.value);
            var high = parseFloat(document.getElementById('response_high')?.value);
            if (!isFinite(mid) || !isFinite(second)) {
                return null;
            }
            return {
                model_name: model === 'Michaelis-Menten' ? 'Michaelis-Menten' : 'Hill',
                ec50_or_km: mid,
                hill_or_vmax: second,
                response_low: isFinite(low) ? low : null,
                response_high: isFinite(high) ? high : null
            };
        }

        function termForField(id, model) {
            if (model === 'Hill') {
                if (id === 'ec50_or_km') {
                    return ['mid'];
                }
                if (id === 'hill_or_vmax') {
                    return ['n'];
                }
                if (id === 'response_low') {
                    return ['L'];
                }
                return ['H'];
            }
            return id === 'ec50_or_km' ? ['Km'] : ['Vmax'];
        }

        function refresh(fieldId) {
            var fit = readFit();
            if (!fit) {
                return;
            }
            instrument._rebuildFit(fit);
            if (fieldId) {
                lightEquation(termForField(fieldId, fit.model_name));
            }
        }

        ['ec50_or_km', 'hill_or_vmax', 'response_low', 'response_high'].forEach(function (id) {
            var input = document.getElementById(id);
            if (!input) {
                return;
            }
            input.addEventListener('input', function () {
                refresh(id);
            });
        });
        if (modelSelect) {
            modelSelect.addEventListener('change', function () {
                refresh(null);
            });
        }
    }

    function wirePlateMaps() {
        document.querySelectorAll('[data-plate-map]').forEach(function (map) {
            var focus = map.querySelector('[data-well-focus]');
            if (!focus) {
                return;
            }
            function fill(well) {
                map.querySelectorAll('.plate-well.is-focus').forEach(function (w) {
                    w.classList.remove('is-focus');
                });
                well.classList.add('is-focus');
                focus.hidden = false;
                ['label', 'role', 'conc', 'raw', 'od', 'coord', 'norm', 'hit'].forEach(function (key) {
                    var dd = focus.querySelector('[data-f="' + key + '"]');
                    if (!dd) {
                        return;
                    }
                    var val = well.getAttribute('data-' + key);
                    if (key === 'hit') {
                        val = val === '1' ? 'Yes' : '—';
                    }
                    dd.textContent = val && val !== '' ? val : '—';
                });
            }
            map.querySelectorAll('.plate-well').forEach(function (well) {
                well.addEventListener('pointerenter', function () {
                    fill(well);
                });
                well.addEventListener('focus', function () {
                    fill(well);
                });
                well.addEventListener('click', function () {
                    fill(well);
                });
            });
            map.addEventListener('pointerleave', function (event) {
                if (!map.contains(event.relatedTarget)) {
                    map.querySelectorAll('.plate-well.is-focus').forEach(function (w) {
                        w.classList.remove('is-focus');
                    });
                }
            });
        });
    }

    function wireReaderBezels() {
        document.querySelectorAll('[data-reader-bezel].is-scanning').forEach(function (bezel) {
            if (reduce) {
                bezel.classList.remove('is-scanning');
                return;
            }
            window.setTimeout(function () {
                bezel.classList.remove('is-scanning');
            }, 1400);
        });
    }

    function wirePipetteForm() {
        var table = document.getElementById('wells');
        var map = document.querySelector('[data-pipette-map]');
        if (!table || !map) {
            return;
        }
        var grid = map.querySelector('.plate-map-grid');
        if (!grid) {
            return;
        }

        function sync() {
            var rows = table.querySelectorAll('tbody tr');
            grid.innerHTML = '';
            rows.forEach(function (row, i) {
                var role = row.querySelector('select[name="well_role[]"]');
                var label = row.querySelector('input[name="well_label[]"]');
                var od = row.querySelector('input[name="well_od[]"]');
                var roleVal = role ? role.value : 'sample';
                var short = label && label.value ? label.value : (roleVal === 'standard' ? 'S' : 'U');
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'plate-well role-' + roleVal;
                btn.dataset.index = String(i);
                btn.innerHTML = '<em></em>';
                btn.querySelector('em').textContent = short.slice(0, 4);
                if (od && od.value !== '') {
                    btn.classList.add('is-filled');
                }
                btn.addEventListener('click', function () {
                    var target = rows[i];
                    if (!target) {
                        return;
                    }
                    var focusInput = target.querySelector('input[name="well_od[]"]') || target.querySelector('input');
                    if (focusInput) {
                        focusInput.focus();
                    }
                });
                grid.appendChild(btn);
            });
        }

        table.addEventListener('focusin', function (event) {
            var row = event.target.closest('tr');
            if (!row || !row.parentElement || row.parentElement.tagName !== 'TBODY') {
                return;
            }
            var index = Array.prototype.indexOf.call(row.parentElement.children, row);
            grid.querySelectorAll('.plate-well').forEach(function (well, i) {
                well.classList.toggle('is-pipette', i === index);
            });
            document.body.classList.add('is-pipetting');
        });
        table.addEventListener('focusout', function () {
            window.setTimeout(function () {
                if (!table.contains(document.activeElement)) {
                    document.body.classList.remove('is-pipetting');
                    grid.querySelectorAll('.plate-well.is-pipette').forEach(function (w) {
                        w.classList.remove('is-pipette');
                    });
                }
            }, 0);
        });
        table.addEventListener('input', sync);
        table.addEventListener('change', sync);
        sync();
    }

    function wireShelfSpecimen() {
        var cover = document.getElementById('pulled-cover');
        if (!cover) {
            return;
        }
        var lastId = null;
        function flash() {
            cover.classList.remove('is-specimen');
            void cover.offsetWidth;
            cover.classList.add('is-specimen');
            window.setTimeout(function () {
                cover.classList.remove('is-specimen');
            }, reduce ? 0 : 1100);
        }
        document.querySelectorAll('.shelf-book[data-book-id]').forEach(function (book) {
            book.addEventListener('click', function () {
                if (book.dataset.bookId !== lastId) {
                    lastId = book.dataset.bookId;
                    window.requestAnimationFrame(flash);
                }
            });
        });
        if (document.querySelector('.shelf-book.is-selected')) {
            flash();
        }
    }

    function wireClickRows() {
        document.querySelectorAll('tr.is-click-row[data-href]').forEach(function (row) {
            if (row.dataset.clickBound === '1') {
                return;
            }
            row.dataset.clickBound = '1';
            row.addEventListener('click', function (event) {
                if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                if (event.target.closest('a, button, input, select, textarea, label, form')) {
                    return;
                }
                var href = row.getAttribute('data-href');
                if (!href) {
                    return;
                }
                var link = row.querySelector('a.row-stretch-link, a.exp-row-link');
                if (link) {
                    link.click();
                    return;
                }
                window.location.href = href;
            });
        });
    }

    function init() {
        document.querySelectorAll('[data-curve-instrument]').forEach(wireCurve);
        wireFitPreview();
        wirePlateMaps();
        wireReaderBezels();
        wirePipetteForm();
        wireShelfSpecimen();
        wireClickRows();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
