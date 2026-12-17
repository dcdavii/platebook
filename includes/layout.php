<?php

$platebookOpenSpread = false;
$platebookJustOpened = false;
$closeBookKind = 'kinetic_assay';
$closeBookName = '';
$closeBookSummary = '';
$platebookLeafPager = null;

function render_header(string $title, string $active): void
{
    global $platebookOpenSpread, $platebookJustOpened, $closeBookKind, $closeBookName, $closeBookSummary;
    $user = current_user();
    $book = current_lab_book();
    take_flash();
    $onShelf = $active === 'books';
    $platebookOpenSpread = (bool) ($book && !$onShelf);
    $platebookJustOpened = $platebookOpenSpread && isset($_GET['opened']) && (string) $_GET['opened'] === '1';
    if ($onShelf || !$book) {
        $items = [];
    } elseif (lab_book_has_curve_workspace($book)) {
        $ui = lab_book_ui($book);
        $items = [
            'archive' => ['index.php', 'Contents'],
            'experiments' => ['experiments.php', $ui['experiments_nav']],
            'compounds' => ['compounds.php', $ui['compounds_nav']],
            'cell-lines' => ['cell-lines.php', $ui['cultures_nav']],
            'reports' => ['reports.php', 'Reports'],
        ];
    } elseif (lab_book_has_calib_workspace($book)) {
        $ui = lab_book_ui($book);
        $items = [
            'archive' => ['index.php', 'Contents'],
            'calib-runs' => ['calib-runs.php', $ui['runs_nav']],
            'reports' => ['reports.php', 'Reports'],
        ];
    } elseif (lab_book_has_hts_workspace($book)) {
        $ui = lab_book_ui($book);
        $items = [
            'archive' => ['index.php', 'Contents'],
            'hts-plates' => ['hts-plates.php', $ui['plates_nav']],
            'reports' => ['reports.php', 'Reports'],
        ];
    } else {
        $items = [
            'archive' => ['index.php', 'Contents'],
        ];
    }
    $cssVersion = '206';
    $bodyClass = trim(
        ($platebookOpenSpread ? 'book-open' : '')
        . ($platebookJustOpened ? ' book-just-opened' : '')
        . ($book && !$onShelf ? ' kind-' . preg_replace('/[^a-z0-9_]/', '', (string) $book['kind']) : '')
    );
    $closeBookId = ($book && !$onShelf) ? (int) $book['lab_book_id'] : 0;
    $closeBookKind = ($book && !$onShelf) ? (string) $book['kind'] : 'kinetic_assay';
    $closeBookName = ($book && !$onShelf) ? (string) $book['name'] : '';
    $closeBookSummary = ($book && !$onShelf) ? (string) ($book['summary'] ?? '') : '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> · PlateBook</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,500;9..144,600;9..144,700&family=IBM+Plex+Mono:wght@400;500&family=Literata:ital,opsz,wght@0,7..72,500;0,7..72,600;0,7..72,700;1,7..72,400&family=Source+Sans+3:ital,wght@0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css?v=<?= h($cssVersion) ?>">
</head>
<body<?= $bodyClass !== '' ? ' class="' . h($bodyClass) . '"' : '' ?>>
<div class="shell">
    <div class="spine" aria-hidden="true"></div>
    <header class="topbar">
        <div class="brand">
            <span class="mark" aria-label="PlateBook">
                <span class="mark-book" aria-hidden="true">
                    <span class="mark-leaf"></span>
                    <span class="mark-leaf wells"></span>
                </span>
            </span>
            <strong class="wordmark"><span class="wm-plate">Plate</span><span class="wm-book">Book</span></strong>
        </div>
        <?php if ($book && !$onShelf): ?>
            <div class="rail-volume" title="<?= h($book['name']) ?>">
                <span class="rail-readout"><?= h(lab_book_kind_label((string) $book['kind'])) ?></span>
                <strong><?= h($book['name']) ?></strong>
            </div>
        <?php endif; ?>
        <?php if ($items): ?>
            <nav class="rail-nav" data-page-turn="1" aria-label="Volume sections">
                <?php $tabIndex = 0; foreach ($items as $key => $item): ?>
                    <a
                        class="<?= $active === $key ? 'active' : '' ?>"
                        href="<?= h($item[0]) ?>"
                        data-tab-index="<?= $tabIndex ?>"
                        <?= $active === $key ? 'aria-current="page"' : '' ?>
                    ><?= h($item[1]) ?></a>
                <?php $tabIndex++; endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php if ($user): ?>
            <div class="rail-user">
                <span>
                    <strong><?= h($user['name']) ?></strong>
                    <a href="account.php">Account</a>
                </span>
                <?php if ($book && !$onShelf): ?>
                    <form method="post" action="books.php" class="rail-close" id="rail-close-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="close">
                        <input type="hidden" name="lab_book_id" value="<?= $closeBookId ?>">
                        <button class="button ghost small" type="submit">Close</button>
                    </form>
                <?php else: ?>
                <a class="button ghost small" href="logout.php">Sign out</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </header>
    <main class="main">
        <div class="main-inner">
            <?php if ($platebookOpenSpread): ?>
                <div class="open-spread" id="open-spread">
                    <div class="open-spread-board left" aria-hidden="true"></div>
                    <div class="open-spread-stage">
                        <div class="open-spread-under" aria-hidden="true"></div>
                        <div class="open-spread-pages">
                            <div class="spread-leaf leaf-verso">
                                <div class="leaf-inner">
            <?php endif; ?>
    <?php
}

function render_footer(): void
{
    global $platebookOpenSpread, $platebookJustOpened;
    if ($platebookOpenSpread) {
        global $closeBookKind, $closeBookName, $closeBookSummary;
        $kindClass = preg_replace('/[^a-z0-9_]/', '', (string) ($closeBookKind ?? 'kinetic_assay')) ?: 'kinetic_assay';
        echo '</div></div>'; // .leaf-inner + .leaf-verso
        echo '<div class="open-spread-gutter" aria-hidden="true"></div>';
        echo '<div class="spread-leaf leaf-recto"><div class="leaf-inner"></div></div>';
        echo '</div>'; // .open-spread-pages
        echo '<div class="open-spread-lid kind-' . h($kindClass) . '" id="open-spread-lid" aria-hidden="true">';
        echo '<div class="open-spread-lid-spine"></div>';
        echo '<div class="open-spread-lid-front">';
        echo '<div class="open-spread-lid-plate">';
        echo '<p class="book-cover-kind">' . h(lab_book_kind_label((string) ($closeBookKind ?? ''))) . '</p>';
        echo '<strong>' . h((string) ($closeBookName ?? '')) . '</strong>';
        if ($closeBookSummary !== '') {
            echo '<p class="lede">' . h($closeBookSummary) . '</p>';
        }
        echo '</div></div></div>';
        echo '</div>'; // .open-spread-stage
        echo '<div class="open-spread-board right" aria-hidden="true"></div></div>'; // board + spread
        echo render_leaf_pager_bar();
    }
    echo '</div></main></div>';
    if ($platebookOpenSpread) {
        $justOpenedJson = $platebookJustOpened ? 'true' : 'false';
        ?>
<script>
(function () {
    var body = document.body;
    var spread = document.getElementById('open-spread');
    var justOpened = <?= $justOpenedJson ?>;
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    var coverStoreKey = 'platebookCoverHtml';

    function readStoredCover() {
        try {
            return sessionStorage.getItem(coverStoreKey) || '';
        } catch (err) {
            return '';
        }
    }

    function applyExactLid(lid) {
        if (!lid) {
            return;
        }
        var stored = readStoredCover();
        if (!stored) {
            return;
        }
        lid.className = 'open-spread-lid is-exact';
        lid.id = 'open-spread-lid';
        lid.setAttribute('aria-hidden', 'true');
        lid.innerHTML = '<div class="book-block lid-book-block">' + stored + '</div>';
    }

    function playOpenCoverReveal() {
        var pages = spread ? spread.querySelector('.open-spread-pages') : null;
        if (pages) {
            balanceSpread(pages);
        }
        if (!spread || reduce) {
            body.classList.remove('book-just-opened');
            body.classList.add('is-spread-fitted');
            return;
        }
        var stored = readStoredCover();
        var versoInner = pages ? pages.querySelector('.leaf-verso .leaf-inner') : null;
        var versoHtml = versoInner ? versoInner.innerHTML : '';
        // 1) Park closed cover centered  2) slide right until spine is mid-page  3) open
        // Cover veil is hinged at the page junction (50%), not inside the right leaf box.
        var veil = null;
        if (stored && pages) {
            veil = document.createElement('div');
            veil.className = 'open-cover-veil';
            veil.innerHTML =
                '<div class="open-cover-veil-stage">' +
                    '<div class="open-cover-leaf">' +
                        '<div class="open-cover-face open-cover-front-face">' +
                            '<div class="book-block veil-book-block">' + stored + '</div>' +
                        '</div>' +
                        '<div class="open-cover-face open-cover-back-face">' +
                            '<div class="open-cover-back-page"><div class="leaf-inner">' + versoHtml + '</div></div>' +
                        '</div>' +
                    '</div>' +
                '</div>';
            pages.appendChild(veil);
        }
        // Hold the closed cover centered, slide it to mid-spine, THEN open — never flip early.
        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () {
                window.setTimeout(function () {
                    body.classList.add('is-cover-aligning');
                }, 180);
            });
        });
        window.setTimeout(function () {
            body.classList.remove('book-just-opened');
            body.classList.add('is-cover-opening');
            if (veil) {
                // Refresh reverse from the settled left page so the swing shows real content.
                var liveVerso = pages ? pages.querySelector('.leaf-verso .leaf-inner') : null;
                var backInner = veil.querySelector('.open-cover-back-page .leaf-inner');
                if (liveVerso && backInner) {
                    backInner.innerHTML = liveVerso.innerHTML;
                }
                veil.classList.add('is-opening-cover');
            }
        }, stored ? 880 : 40);
        window.setTimeout(function () {
            // Same handoff as in-book turns: show the real left page under the reverse, then drop the veil.
            var liveVerso = pages ? pages.querySelector('.leaf-verso .leaf-inner') : null;
            var backInner = veil ? veil.querySelector('.open-cover-back-page .leaf-inner') : null;
            if (liveVerso && backInner) {
                liveVerso.innerHTML = backInner.innerHTML;
            }
            if (veil) {
                var leaf = veil.querySelector('.open-cover-leaf');
                if (leaf) {
                    leaf.style.transition = 'none';
                    leaf.style.transform = 'rotateY(-180deg)';
                }
            }
            body.classList.add('is-cover-handoff');
            body.classList.remove('is-cover-opening', 'is-cover-aligning');
            if (liveVerso) {
                void liveVerso.offsetWidth;
            }
            if (veil && veil.parentNode) {
                veil.parentNode.removeChild(veil);
            }
            body.classList.remove('is-cover-handoff');
            body.classList.add('is-spread-fitted');
        }, stored ? 1600 : 80);
    }

    if (justOpened && window.history && window.history.replaceState) {
        var openedUrl = new URL(window.location.href);
        openedUrl.searchParams.delete('opened');
        window.history.replaceState({}, '', openedUrl.pathname + (openedUrl.search || '') + openedUrl.hash);
        playOpenCoverReveal();
    }

    function collectLeafBlocks(root) {
        var blocks = [];
        if (!root) {
            return blocks;
        }
        var verso = root.querySelector('.leaf-verso .leaf-inner');
        var recto = root.querySelector('.leaf-recto .leaf-inner');
        if (verso) {
            Array.prototype.forEach.call(verso.children, function (node) {
                blocks.push(node);
            });
        }
        if (recto) {
            Array.prototype.forEach.call(recto.children, function (node) {
                blocks.push(node);
            });
        }
        if (!blocks.length) {
            Array.prototype.forEach.call(root.children, function (node) {
                if (node.classList && (node.classList.contains('spread-leaf') || node.classList.contains('open-spread-gutter'))) {
                    return;
                }
                blocks.push(node);
            });
        }
        return blocks;
    }

    function isRightPageBlock(el) {
        if (!el || !el.classList) {
            return false;
        }
        return (
            el.classList.contains('archive-hero') ||
            el.classList.contains('title-leaf') ||
            el.classList.contains('readout') ||
            el.classList.contains('kind-overview') ||
            el.classList.contains('contents-instructions')
        );
    }

    function isListBodyBlock(el) {
        if (!el || !el.classList) {
            return false;
        }
        return (
            el.classList.contains('table-wrap') ||
            el.classList.contains('channels') ||
            el.classList.contains('experiment-stage')
        );
    }

    function pickSplitIndex(nodes) {
        // Contents leaf 1: researchers left, title/stats right.
        // Contents leaf 2: assay left, instructions right.
        for (var i = 0; i < nodes.length; i++) {
            if (isRightPageBlock(nodes[i])) {
                return i > 0 ? i : 1;
            }
        }
        // List pages: guide/instructions left, full list right.
        for (var j = 0; j < nodes.length; j++) {
            if (isListBodyBlock(nodes[j])) {
                return j > 0 ? j : 1;
            }
        }
        return Math.max(1, Math.ceil(nodes.length / 2));
    }

    function ensureSpreadShell(pages) {
        var verso = pages.querySelector('.leaf-verso .leaf-inner');
        var recto = pages.querySelector('.leaf-recto .leaf-inner');
        var gutter = pages.querySelector('.open-spread-gutter');
        if (verso && recto && gutter) {
            return { verso: verso, recto: recto, gutter: gutter };
        }
        var blocks = collectLeafBlocks(pages);
        pages.innerHTML = '';
        var versoLeaf = document.createElement('div');
        versoLeaf.className = 'spread-leaf leaf-verso';
        verso = document.createElement('div');
        verso.className = 'leaf-inner';
        versoLeaf.appendChild(verso);
        gutter = document.createElement('div');
        gutter.className = 'open-spread-gutter';
        gutter.setAttribute('aria-hidden', 'true');
        var rectoLeaf = document.createElement('div');
        rectoLeaf.className = 'spread-leaf leaf-recto';
        recto = document.createElement('div');
        recto.className = 'leaf-inner';
        rectoLeaf.appendChild(recto);
        pages.appendChild(versoLeaf);
        pages.appendChild(gutter);
        pages.appendChild(rectoLeaf);
        blocks.forEach(function (node) {
            verso.appendChild(node);
        });
        return { verso: verso, recto: recto, gutter: gutter };
    }

    function fillLeaf(target, items) {
        target.innerHTML = '';
        items.forEach(function (node) {
            target.appendChild(node);
        });
    }

    function balanceSpread(pages) {
        if (!pages) {
            return;
        }
        var shell = ensureSpreadShell(pages);
        var nodes = collectLeafBlocks(pages);
        if (!nodes.length) {
            return;
        }
        var splitAt = pickSplitIndex(nodes);
        fillLeaf(shell.verso, nodes.slice(0, Math.max(1, splitAt)));
        fillLeaf(shell.recto, nodes.slice(Math.max(1, splitAt)));
        pages.classList.add('is-balanced');
    }

    function extractPagesHtml(doc) {
        var source = doc.querySelector('.open-spread-pages');
        if (!source) {
            return null;
        }
        return source.innerHTML;
    }

    function leafHtml(pagesRoot, side) {
        var inner = pagesRoot.querySelector(side === 'verso' ? '.leaf-verso .leaf-inner' : '.leaf-recto .leaf-inner');
        return inner ? inner.innerHTML : '';
    }

    function buildBalancedPages(nextHtml) {
        var wrap = document.createElement('div');
        wrap.innerHTML = '<div class="open-spread-pages">' + nextHtml + '</div>';
        var nextPages = wrap.firstChild;
        balanceSpread(nextPages);
        return nextPages;
    }

    function finishTurn(pages, nextVerso, nextRecto, doc, href) {
        var versoInner = pages.querySelector('.leaf-verso .leaf-inner');
        var rectoInner = pages.querySelector('.leaf-recto .leaf-inner');
        var turnLeaf = spread.querySelector('.page-turn-leaf');

        // Settle content under the turning leaf first so removing it doesn't jump.
        if (versoInner) {
            versoInner.innerHTML = nextVerso;
        }
        if (rectoInner) {
            rectoInner.innerHTML = nextRecto;
        }
        if (turnLeaf && turnLeaf.parentNode) {
            turnLeaf.parentNode.removeChild(turnLeaf);
        }
        spread.classList.remove('is-page-turning', 'is-turning-forward', 'is-turning-back');
        if (doc.title) {
            document.title = doc.title;
        }
        var newRail = doc.querySelector('.rail-nav');
        var rail = document.querySelector('.rail-nav');
        if (newRail && rail) {
            rail.innerHTML = newRail.innerHTML;
            wireTurnNav(rail);
        }
        syncSpreadPager(doc);
        if (window.history && window.history.pushState) {
            window.history.pushState({ platebookTurn: 1 }, document.title, href);
        }
        wireTurnNav(document.querySelector('.subnav'));
        wireTurnNav(document.querySelector('.report-nav'));
        wireSpreadLinks(pages);
        hideExpPeek();
        wireExpPeeks(pages);
        runFetchedScripts(doc);
        spread.dataset.turning = '0';
    }

    function syncSpreadPager(doc) {
        var pager = document.getElementById('spread-pager');
        var nextPager = doc ? doc.querySelector('#spread-pager') : null;
        if (!pager) {
            return;
        }
        if (nextPager && !nextPager.classList.contains('is-empty') && nextPager.getAttribute('hidden') == null) {
            pager.className = nextPager.className;
            pager.hidden = false;
            pager.removeAttribute('hidden');
            pager.innerHTML = nextPager.innerHTML;
        } else {
            pager.className = 'spread-pager is-empty';
            pager.hidden = true;
            pager.setAttribute('hidden', 'hidden');
            pager.innerHTML = '';
        }
    }

    function runFetchedScripts(doc) {
        var source = doc ? doc.querySelector('.open-spread-pages') : null;
        if (!source) {
            return;
        }
        Array.prototype.forEach.call(source.querySelectorAll('script'), function (oldScript) {
            var script = document.createElement('script');
            if (oldScript.src) {
                script.src = oldScript.src;
            } else {
                script.textContent = oldScript.textContent;
            }
            document.body.appendChild(script);
            document.body.removeChild(script);
        });
    }

    function playPageTurn(doc, href, direction) {
        var pages = spread.querySelector('.open-spread-pages');
        if (!pages) {
            window.location.href = href;
            return;
        }
        var nextHtml = extractPagesHtml(doc);
        if (!nextHtml) {
            window.location.href = href;
            return;
        }
        var nextPages = buildBalancedPages(nextHtml);
        var nextVerso = leafHtml(nextPages, 'verso');
        var nextRecto = leafHtml(nextPages, 'recto');
        var versoLeaf = pages.querySelector('.leaf-verso');
        var rectoLeaf = pages.querySelector('.leaf-recto');
        var versoInner = versoLeaf ? versoLeaf.querySelector('.leaf-inner') : null;
        var rectoInner = rectoLeaf ? rectoLeaf.querySelector('.leaf-inner') : null;
        if (!versoLeaf || !rectoLeaf || !versoInner || !rectoInner) {
            window.location.href = href;
            return;
        }

        var turnLeaf = document.createElement('div');
        turnLeaf.className = 'page-turn-leaf ' + (direction === 'back' ? 'is-back' : 'is-forward');
        var settled = false;
        function settle() {
            if (settled) {
                return;
            }
            settled = true;
            finishTurn(pages, nextVerso, nextRecto, doc, href);
        }

        if (direction === 'back') {
            turnLeaf.innerHTML =
                '<div class="page-turn-face page-turn-front"><div class="leaf-inner">' + versoInner.innerHTML + '</div></div>' +
                '<div class="page-turn-face page-turn-back"><div class="leaf-inner">' + nextRecto + '</div></div>';
            versoInner.innerHTML = nextVerso;
            versoLeaf.appendChild(turnLeaf);
            spread.classList.add('is-page-turning', 'is-turning-back');
        } else {
            turnLeaf.innerHTML =
                '<div class="page-turn-face page-turn-front"><div class="leaf-inner">' + rectoInner.innerHTML + '</div></div>' +
                '<div class="page-turn-face page-turn-back"><div class="leaf-inner">' + nextVerso + '</div></div>';
            rectoInner.innerHTML = nextRecto;
            rectoLeaf.appendChild(turnLeaf);
            spread.classList.add('is-page-turning', 'is-turning-forward');
        }

        turnLeaf.addEventListener('transitionend', function onEnd(event) {
            if (event.target !== turnLeaf || event.propertyName !== 'transform') {
                return;
            }
            turnLeaf.removeEventListener('transitionend', onEnd);
            settle();
        });
        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(function () {
                turnLeaf.classList.add('is-turning');
            });
        });
        window.setTimeout(settle, 700);
    }

    function turnThenGo(href, direction) {
        if (!spread || reduce) {
            window.location.href = href;
            return;
        }
        if (spread.dataset.turning === '1') {
            return;
        }
        hideExpPeek();
        spread.dataset.turning = '1';
        fetch(href, {
            credentials: 'same-origin',
            headers: { 'Accept': 'text/html' }
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('bad response');
            }
            return response.text();
        }).then(function (html) {
            playPageTurn(new DOMParser().parseFromString(html, 'text/html'), href, direction);
        }).catch(function () {
            spread.dataset.turning = '0';
            window.location.href = href;
        });
    }

    function turnThenSubmit(form, submitter, direction) {
        if (!form) {
            return;
        }
        var action = form.getAttribute('action') || window.location.href;
        var fallbackHref = action;
        try {
            fallbackHref = new URL(action, window.location.href).href;
        } catch (err) {
            fallbackHref = window.location.href;
        }
        if (!spread || reduce) {
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter || undefined);
            } else {
                form.submit();
            }
            return;
        }
        if (spread.dataset.turning === '1') {
            return;
        }
        hideExpPeek();
        spread.dataset.turning = '1';
        var data = new FormData(form);
        if (submitter && submitter.name) {
            data.append(submitter.name, submitter.value || '1');
        }
        fetch(fallbackHref, {
            method: (form.getAttribute('method') || 'POST').toUpperCase(),
            credentials: 'same-origin',
            body: data,
            headers: { 'Accept': 'text/html' }
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('bad response');
            }
            if (response.redirected && response.url) {
                fallbackHref = response.url;
            }
            return response.text();
        }).then(function (html) {
            playPageTurn(new DOMParser().parseFromString(html, 'text/html'), fallbackHref, direction);
        }).catch(function () {
            spread.dataset.turning = '0';
            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit(submitter || undefined);
            } else {
                form.submit();
            }
        });
    }

    function wireTurnNav(nav) {
        if (!nav) {
            return;
        }
        var links = Array.prototype.slice.call(nav.querySelectorAll('a[href]'));
        links.forEach(function (link, index) {
            if (link.dataset.tabIndex == null) {
                link.dataset.tabIndex = String(index);
            }
            if (link.dataset.turnBound === '1') {
                return;
            }
            link.dataset.turnBound = '1';
            link.addEventListener('click', function (event) {
                if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                var dest;
                try {
                    dest = new URL(link.href, window.location.href);
                } catch (err) {
                    return;
                }
                // Only ignore the click when already on that tab's exact page.
                if (
                    dest.pathname === window.location.pathname &&
                    dest.search === window.location.search
                ) {
                    event.preventDefault();
                    return;
                }
                var current = nav.querySelector('a.active');
                var from = current ? parseInt(current.dataset.tabIndex || '0', 10) : 0;
                var to = parseInt(link.dataset.tabIndex || String(index), 10);
                var direction = (link.classList.contains('active') || to < from) ? 'back' : 'forward';
                event.preventDefault();
                turnThenGo(link.href, direction);
            });
        });
    }

    function wireSpreadLinks(root) {
        if (!root) {
            return;
        }
        var links = Array.prototype.slice.call(root.querySelectorAll('a[href]'));
        links.forEach(function (link) {
            if (link.dataset.turnBound === '1') {
                return;
            }
            var href = link.getAttribute('href');
            if (!href || href.charAt(0) === '#' || /^(mailto:|tel:|javascript:)/i.test(href)) {
                return;
            }
            link.dataset.turnBound = '1';
            link.addEventListener('click', function (event) {
                if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                var url;
                try {
                    url = new URL(link.href, window.location.href);
                } catch (err) {
                    return;
                }
                if (url.origin !== window.location.origin) {
                    return;
                }
                // Same path (edit modes, Cancel, in-page filters): navigate without a page turn.
                if (url.pathname === window.location.pathname) {
                    return;
                }
                if (link.getAttribute('data-turn') === 'none') {
                    return;
                }
                var direction = link.getAttribute('data-turn') === 'back' ? 'back' : 'forward';
                event.preventDefault();
                turnThenGo(link.href, direction);
            });
        });
    }

    function ensureExpPeek() {
        var peek = document.getElementById('exp-peek');
        if (peek) {
            return peek;
        }
        peek = document.createElement('div');
        peek.id = 'exp-peek';
        peek.className = 'exp-peek';
        peek.hidden = true;
        peek.setAttribute('role', 'tooltip');
        document.body.appendChild(peek);
        return peek;
    }

    function hideExpPeek() {
        var peek = document.getElementById('exp-peek');
        if (peek) {
            peek.hidden = true;
            peek.innerHTML = '';
        }
    }

    function placeExpPeek(anchor, peek) {
        var pad = 8;
        peek.hidden = false;
        peek.style.visibility = 'hidden';
        peek.style.top = '0px';
        peek.style.left = '0px';
        var rect = anchor.getBoundingClientRect();
        var width = peek.offsetWidth;
        var height = peek.offsetHeight;
        var top = rect.bottom + 4;
        if (top + height > window.innerHeight - pad) {
            top = rect.top - height - 4;
        }
        if (top < pad) {
            top = pad;
        }
        if (top + height > window.innerHeight - pad) {
            top = Math.max(pad, window.innerHeight - height - pad);
        }
        var left = rect.left;
        if (left + width > window.innerWidth - pad) {
            left = window.innerWidth - width - pad;
        }
        if (left < pad) {
            left = pad;
        }
        peek.style.top = Math.round(top) + 'px';
        peek.style.left = Math.round(left) + 'px';
        peek.style.visibility = 'visible';
    }

    function wireExpPeeks(root) {
        if (!root || root.dataset.expPeekBound === '1') {
            return;
        }
        root.dataset.expPeekBound = '1';
        var peek = ensureExpPeek();
        var activeRow = null;

        function showForRow(row) {
            if (!row || activeRow === row) {
                return;
            }
            var source = row.querySelector('.exp-card');
            if (!source) {
                return;
            }
            activeRow = row;
            peek.innerHTML = source.innerHTML;
            placeExpPeek(row, peek);
        }

        function clearIfLeaving(row, related) {
            if (!row || activeRow !== row) {
                return;
            }
            if (related && row.contains(related)) {
                return;
            }
            activeRow = null;
            hideExpPeek();
        }

        root.addEventListener('mouseover', function (event) {
            var row = event.target.closest ? event.target.closest('.exp-row') : null;
            if (!row || !root.contains(row)) {
                return;
            }
            showForRow(row);
        });
        root.addEventListener('mouseout', function (event) {
            var row = event.target.closest ? event.target.closest('.exp-row') : null;
            if (!row || !root.contains(row)) {
                return;
            }
            clearIfLeaving(row, event.relatedTarget);
        });
        root.addEventListener('focusin', function (event) {
            var row = event.target.closest ? event.target.closest('.exp-row') : null;
            if (!row || !root.contains(row)) {
                return;
            }
            showForRow(row);
        });
        root.addEventListener('focusout', function (event) {
            var row = event.target.closest ? event.target.closest('.exp-row') : null;
            if (!row || !root.contains(row)) {
                return;
            }
            clearIfLeaving(row, event.relatedTarget);
        });
        window.addEventListener('scroll', hideExpPeek, true);
        window.addEventListener('resize', hideExpPeek);
    }

    if (spread) {
        balanceSpread(spread.querySelector('.open-spread-pages'));
        wireSpreadLinks(spread.querySelector('.open-spread-pages'));
        wireExpPeeks(spread.querySelector('.open-spread-pages'));
    }

    wireTurnNav(document.querySelector('.rail-nav[data-page-turn]'));
    wireTurnNav(document.querySelector('.subnav'));
    wireTurnNav(document.querySelector('.report-nav'));

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        var pager = document.getElementById('spread-pager');
        if (pager && !pager.hidden && !pager.classList.contains('is-empty') && pager.contains(event.target)) {
            var link = event.target.closest ? event.target.closest('a.spread-pager-link[href]') : null;
            if (link && pager.contains(link)) {
                event.preventDefault();
                turnThenGo(link.href, link.getAttribute('data-turn') === 'back' ? 'back' : 'forward');
                return;
            }
            var pagerButton = event.target.closest ? event.target.closest('button.spread-pager-link[type="submit"]') : null;
            if (pagerButton && pager.contains(pagerButton)) {
                event.preventDefault();
                var pagerFormId = pagerButton.getAttribute('form');
                var pagerForm = pagerButton.form || (pagerFormId ? document.getElementById(pagerFormId) : null);
                turnThenSubmit(pagerForm, pagerButton, pagerButton.getAttribute('data-turn') === 'back' ? 'back' : 'forward');
                return;
            }
        }
        if (!spread || !spread.contains(event.target)) {
            return;
        }
        var continueButton = event.target.closest
            ? event.target.closest('button[name="continue_to_points"], button[name="continue_to_setup"]')
            : null;
        if (!continueButton) {
            return;
        }
        event.preventDefault();
        turnThenSubmit(
            continueButton.form,
            continueButton,
            continueButton.getAttribute('name') === 'continue_to_setup' ? 'back' : 'forward'
        );
    });

    document.addEventListener('keydown', function (event) {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.altKey) {
            return;
        }
        var tag = (event.target && event.target.tagName) ? event.target.tagName.toLowerCase() : '';
        if (tag === 'input' || tag === 'select' || tag === 'textarea' || (event.target && event.target.isContentEditable)) {
            return;
        }
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
            return;
        }
        var rail = document.querySelector('.rail-nav[data-page-turn]');
        if (!rail) {
            return;
        }
        var links = Array.prototype.slice.call(rail.querySelectorAll('a[href]'));
        var current = rail.querySelector('a.active');
        var from = current ? parseInt(current.dataset.tabIndex || '0', 10) : 0;
        var next = event.key === 'ArrowLeft' ? from - 1 : from + 1;
        if (next < 0 || next >= links.length) {
            return;
        }
        event.preventDefault();
        links[next].click();
    });

    window.addEventListener('popstate', function () {
        window.location.reload();
    });

    var closeForm = document.getElementById('rail-close-form');
    if (closeForm) {
        closeForm.addEventListener('submit', function (event) {
            if (closeForm.dataset.closing === '1') {
                return;
            }
            if (reduce || !spread) {
                return;
            }
            event.preventDefault();
            closeForm.dataset.closing = '1';
            var pages = spread.querySelector('.open-spread-pages');
            var versoInner = pages ? pages.querySelector('.leaf-verso .leaf-inner') : null;
            var stored = readStoredCover();
            body.classList.add('book-closing');
            spread.classList.add('is-closing-volume');
            // Mirror open: cover hinged at the junction; reverse carries the left page.
            if (stored && pages) {
                var versoHtml = versoInner ? versoInner.innerHTML : '';
                var veil = document.createElement('div');
                veil.className = 'open-cover-veil is-closing-cover';
                veil.innerHTML =
                    '<div class="open-cover-veil-stage">' +
                        '<div class="open-cover-leaf">' +
                            '<div class="open-cover-face open-cover-front-face">' +
                                '<div class="book-block veil-book-block">' + stored + '</div>' +
                            '</div>' +
                            '<div class="open-cover-face open-cover-back-face">' +
                                '<div class="open-cover-back-page"><div class="leaf-inner">' + versoHtml + '</div></div>' +
                            '</div>' +
                        '</div>' +
                    '</div>';
                pages.appendChild(veil);
                window.requestAnimationFrame(function () {
                    window.requestAnimationFrame(function () {
                        veil.classList.add('is-closing-run');
                    });
                });
                // Collapse to the closed footprint only after the cover has fully shut.
                window.setTimeout(function () {
                    spread.classList.add('is-closing-shut');
                }, 780);
            } else {
                applyExactLid(document.getElementById('open-spread-lid'));
            }
            window.setTimeout(function () {
                closeForm.submit();
            }, 900);
        });
    }
})();
</script>
        <?php
    }
    echo '<script src="assets/lab-instruments.js?v=5" defer></script>';
    echo '</body></html>';
}

function set_leaf_pager(array $config): void
{
    global $platebookLeafPager;
    $platebookLeafPager = $config;
}

function leaf_pager(int $page, int $total, ?string $prevHref, ?string $nextHref, string $prevLabel = 'Previous page', string $nextLabel = 'Next page'): void
{
    set_leaf_pager([
        'mode' => 'links',
        'page' => $page,
        'total' => $total,
        'prev_href' => $prevHref,
        'next_href' => $nextHref,
        'prev_label' => $prevLabel,
        'next_label' => $nextLabel,
    ]);
}

function leaf_pager_form(string $formId, int $page, int $total, ?string $prevName, ?string $nextName, string $prevLabel = 'Previous page', string $nextLabel = 'Next page'): void
{
    set_leaf_pager([
        'mode' => 'form',
        'form_id' => $formId,
        'page' => $page,
        'total' => $total,
        'prev_name' => $prevName,
        'next_name' => $nextName,
        'prev_label' => $prevLabel,
        'next_label' => $nextLabel,
    ]);
}

function render_leaf_pager_bar(): string
{
    global $platebookLeafPager;
    if (!$platebookLeafPager) {
        return '<div id="spread-pager" class="spread-pager is-empty" hidden></div>';
    }
    $page = (int) ($platebookLeafPager['page'] ?? 1);
    $total = (int) ($platebookLeafPager['total'] ?? 1);
    $prevLabel = (string) ($platebookLeafPager['prev_label'] ?? 'Previous page');
    $nextLabel = (string) ($platebookLeafPager['next_label'] ?? 'Next page');
    $html = '<nav id="spread-pager" class="spread-pager" aria-label="Section pages">';
    if (($platebookLeafPager['mode'] ?? '') === 'form') {
        $formId = (string) ($platebookLeafPager['form_id'] ?? '');
        $prevName = $platebookLeafPager['prev_name'] ?? null;
        $nextName = $platebookLeafPager['next_name'] ?? null;
        if ($prevName) {
            $html .= '<button class="spread-pager-link" type="submit" form="' . h($formId) . '" name="' . h((string) $prevName) . '" value="1" data-turn="back">' . h($prevLabel) . '</button>';
        } else {
            $html .= '<span class="spread-pager-link is-disabled">' . h($prevLabel) . '</span>';
        }
        $html .= '<span class="spread-pager-status">' . $page . ' / ' . $total . '</span>';
        if ($nextName) {
            $html .= '<button class="spread-pager-link" type="submit" form="' . h($formId) . '" name="' . h((string) $nextName) . '" value="1" data-turn="forward">' . h($nextLabel) . '</button>';
        } else {
            $html .= '<span class="spread-pager-link is-disabled">' . h($nextLabel) . '</span>';
        }
    } else {
        $prevHref = $platebookLeafPager['prev_href'] ?? null;
        $nextHref = $platebookLeafPager['next_href'] ?? null;
        if ($prevHref) {
            $html .= '<a class="spread-pager-link" href="' . h((string) $prevHref) . '" data-turn="back">' . h($prevLabel) . '</a>';
        } else {
            $html .= '<span class="spread-pager-link is-disabled">' . h($prevLabel) . '</span>';
        }
        $html .= '<span class="spread-pager-status">' . $page . ' / ' . $total . '</span>';
        if ($nextHref) {
            $html .= '<a class="spread-pager-link" href="' . h((string) $nextHref) . '" data-turn="forward">' . h($nextLabel) . '</a>';
        } else {
            $html .= '<span class="spread-pager-link is-disabled">' . h($nextLabel) . '</span>';
        }
    }
    $html .= '</nav>';
    return $html;
}

/**
 * @return array<string, array{href: string, label: string, title: string, blurb: string}>
 */
function reports_catalog(?array $book = null): array
{
    $book = $book ?? current_lab_book();
    $ui = lab_book_ui($book);

    if (lab_book_has_calib_workspace($book)) {
        $all = [
            'weak' => [
                'href' => 'reports.php?r=weak',
                'label' => 'Weak',
                'title' => 'Weak curves',
                'blurb' => 'Calibration curves with R² under 0.9',
            ],
            'missing' => [
                'href' => 'reports.php?r=missing',
                'label' => 'Missing',
                'title' => 'Missing curves',
                'blurb' => 'Plate reads with wells but no stored curve',
            ],
            'inactive' => [
                'href' => 'reports.php?r=inactive',
                'label' => 'Inactive',
                'title' => 'Inactive assays',
                'blurb' => 'Assay kits without a run on or after a date',
            ],
        ];
    } elseif (lab_book_has_hts_workspace($book)) {
        $all = [
            'low_z' => [
                'href' => 'reports.php?r=low_z',
                'label' => 'Low Z′',
                'title' => 'Low Z′',
                'blurb' => 'Plates whose Z′ falls below a quality threshold',
            ],
            'high_cv' => [
                'href' => 'reports.php?r=high_cv',
                'label' => 'High CV',
                'title' => 'High control CV',
                'blurb' => 'Plates whose control CV exceeds a threshold',
            ],
            'hits' => [
                'href' => 'reports.php?r=hits',
                'label' => 'Hits',
                'title' => 'Hit list',
                'blurb' => 'Compound wells flagged as hits across plates',
            ],
            'inactive' => [
                'href' => 'reports.php?r=inactive',
                'label' => 'Inactive',
                'title' => 'Inactive libraries',
                'blurb' => 'Libraries without a plate on or after a date',
            ],
        ];
    } else {
        $mid = midpoint_label($book);
        $compound = $ui['compound_singular'] ?? 'compound';
        $culture = $ui['culture_singular'] ?? 'culture';
        $compoundsNav = $ui['compounds_nav'] ?? 'Compounds';
        $culturesNav = $ui['cultures_nav'] ?? 'Cultures';
        $all = [
            'potency' => [
                'href' => 'reports.php?r=potency',
                'label' => 'Potency',
                'title' => 'Potency',
                'blurb' => 'Smallest ' . $mid . ' first for one ' . $compound . ' and ' . $culture,
            ],
            'median' => [
                'href' => 'reports.php?r=median',
                'label' => 'Median',
                'title' => 'Median ' . $mid,
                'blurb' => $compoundsNav . ' below a chosen ' . $mid . ' cutoff',
            ],
            'weak' => [
                'href' => 'reports.php?r=weak',
                'label' => 'Weak',
                'title' => 'Weak fits',
                'blurb' => 'Fits with R² under 0.9',
            ],
            'missing' => [
                'href' => 'reports.php?r=missing',
                'label' => 'Missing',
                'title' => 'Missing fits',
                'blurb' => 'Measurements recorded, no model stored',
            ],
            'coverage' => [
                'href' => 'reports.php?r=coverage',
                'label' => 'Coverage',
                'title' => 'Coverage',
                'blurb' => 'Experiments and ' . strtolower($compoundsNav) . ' per ' . $culture,
            ],
            'mean' => [
                'href' => 'reports.php?r=mean',
                'label' => 'Mean',
                'title' => 'Mean response',
                'blurb' => 'Mean response at one dose or time point',
            ],
            'inactive' => [
                'href' => 'reports.php?r=inactive',
                'label' => 'Inactive',
                'title' => 'Inactive ' . $culturesNav,
                'blurb' => $culturesNav . ' without a recent assay',
            ],
        ];
    }

    $allowed = $ui['reports'] ?? array_keys($all);
    $filtered = [];
    foreach ($allowed as $key) {
        if (isset($all[$key])) {
            $filtered[$key] = $all[$key];
        }
    }
    return $filtered !== [] ? $filtered : $all;
}

function report_links(string $active): void
{
    // Reports now live on one spread (reports.php?r=…). Keep this helper
    // for any leftover includes; it no longer renders a pager.
}

function render_options(array $rows, string $valueKey, string $labelKey, $selected): void
{
    foreach ($rows as $row) {
        $value = (string) $row[$valueKey];
        $sel = $value === (string) $selected ? ' selected' : '';
        echo '<option value="' . h($value) . '"' . $sel . '>' . h((string) $row[$labelKey]) . '</option>';
    }
}
