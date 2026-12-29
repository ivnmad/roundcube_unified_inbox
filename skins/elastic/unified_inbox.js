/*
 * Integrate Unified Inbox with Gecka ident_switch 5.x without altering Gecka files.
 * Works regardless of plugin load order in Roundcube's $config['plugins'] array.
 * Also handles in-place Ajax message loading, scroll preservation, and sandboxed
 * message iframe auto-resizing.
 */
(function () {
    var sentinel = '__unified_inbox__';
    var isUnifiedActive = window.location.search.indexOf('plugin.unified_inbox') !== -1;
    var activeFetch = null;
    // Remember whichever Gecka account is already active in the PHP session BEFORE we
    // display "Unified Inbox" in the dropdown. Returning to that same account must NOT
    // invoke Gecka's plugin_switchIdent_switch(), because Gecka can overwrite $_SESSION['password']
    // with an empty $_SESSION['password_iswitch'] when switching primary -> primary.
    var initialAccountValue = null;

    var redirectToActiveMailbox = function () {
        window.location.href = './?_task=mail&_mbox=INBOX';
    };

    // 1. Capture-phase listener fires before Gecka's inline onchange="plugin_switchIdent_switch(this.value)".
    document.addEventListener('change', function (event) {
        var target = event.target;
        if (!target || target.tagName !== 'SELECT') {
            return;
        }
        if (target.id === 'plugin-ident_switch-account' || target.id === 'ident_switch' || target.name === '_ident_switch') {
            if (target.value === sentinel) {
                event.stopImmediatePropagation();
                event.preventDefault();
                window.location.href = './?_task=mail&_action=plugin.unified_inbox';
                return;
            }
            if (isUnifiedActive && initialAccountValue !== null && String(target.value) === String(initialAccountValue)) {
                event.stopImmediatePropagation();
                event.preventDefault();
                redirectToActiveMailbox();
            }
        }
    }, true);

    var wrapGeckaFunction = function () {
        if (typeof window.plugin_switchIdent_switch === 'function' && !window.plugin_switchIdent_switch.__unifiedWrapped) {
            var origSwitch = window.plugin_switchIdent_switch;
            var wrapped = function (val) {
                if (val === sentinel) {
                    window.location.href = './?_task=mail&_action=plugin.unified_inbox';
                    return false;
                }
                if (isUnifiedActive && initialAccountValue !== null && String(val) === String(initialAccountValue)) {
                    redirectToActiveMailbox();
                    return false;
                }
                return origSwitch.apply(this, arguments);
            };
            wrapped.__unifiedWrapped = true;
            window.plugin_switchIdent_switch = wrapped;
        }
    };

    var attachUnifiedOption = function () {
        wrapGeckaFunction();

        var $switcher = $('#plugin-ident_switch-account, select#ident_switch, select[name="_ident_switch"]').first();
        if (!$switcher.length) {
            return false;
        }

        if (isUnifiedActive && initialAccountValue === null) {
            var currentVal = $switcher.val();
            if (currentVal !== null && currentVal !== undefined && String(currentVal) !== sentinel) {
                initialAccountValue = String(currentVal);
            } else {
                var $sel = $switcher.find('option[selected]').filter(function () {
                    return this.value !== sentinel;
                }).first();
                if ($sel.length) {
                    initialAccountValue = String($sel.val());
                }
            }
        }

        var $existing = $switcher.find('option').filter(function () {
            return this.value === sentinel;
        });

        if (!$existing.length) {
            var $opt = $('<option>', { value: sentinel, text: 'Unified Inbox' });
            $opt.data('orig-text', 'Unified Inbox');
            $opt.prependTo($switcher);
        } else {
            $existing.data('orig-text', 'Unified Inbox');
        }

        if (isUnifiedActive) {
            $switcher.val(sentinel);
        }

        return true;
    };

    var getScrollKey = function () {
        var params = new URLSearchParams(window.location.search);
        return 'unified_inbox_scroll:' + (params.get('_folder') || 'inbox') + ':' + (params.get('_page') || '1');
    };

    var saveListScroll = function () {
        var scroller = document.getElementById('messagelist-content');
        if (!scroller) {
            return;
        }
        try {
            window.sessionStorage.setItem(getScrollKey(), String(scroller.scrollTop));
        } catch (err) {
            // Ignore storage errors in private browsing.
        }
    };

    var restoreListScroll = function () {
        var scroller = document.getElementById('messagelist-content');
        if (!scroller) {
            return;
        }
        try {
            var saved = window.sessionStorage.getItem(getScrollKey());
            if (saved !== null) {
                var pos = parseInt(saved, 10);
                if (!isNaN(pos) && pos >= 0) {
                    scroller.scrollTop = pos;
                }
            }
        } catch (err) {
            // Ignore storage errors.
        }
        var selected = scroller.querySelector('li.unified-msg-item.is-selected');
        if (selected && typeof selected.scrollIntoView === 'function') {
            selected.scrollIntoView({ block: 'nearest' });
        }
    };

    var sizeMessageFrame = function (frame, allowShrink) {
        if (!frame || frame.__unifiedSizing) {
            return;
        }
        frame.__unifiedSizing = true;
        try {
            var doc = frame.contentDocument;
            if (!doc || !doc.body) {
                return;
            }
            if (document.documentElement.classList.contains('dark-mode')) {
                doc.body.classList.add('is-dark');
            } else {
                doc.body.classList.remove('is-dark');
            }
            if (allowShrink) {
                frame.style.height = '1px';
            }
            var h = Math.max(
                doc.body.scrollHeight || 0,
                doc.documentElement ? (doc.documentElement.scrollHeight || 0) : 0,
                64
            );
            frame.style.height = (h + 6) + 'px';
        } catch (err) {
            frame.style.minHeight = '320px';
        } finally {
            frame.__unifiedSizing = false;
        }
    };

    var bindMessageFrames = function (root) {
        var scope = root || document;
        var frames = scope.querySelectorAll('iframe.unified-message-frame');
        frames.forEach(function (frame) {
            var updateShrink = function () {
                sizeMessageFrame(frame, true);
            };
            var updateGrow = function () {
                sizeMessageFrame(frame, false);
            };
            frame.addEventListener('load', function () {
                updateShrink();
                try {
                    var doc = frame.contentDocument;
                    if (doc && doc.body) {
                        doc.querySelectorAll('img').forEach(function (img) {
                            img.addEventListener('load', updateGrow);
                            img.addEventListener('error', updateGrow);
                        });
                        if (typeof ResizeObserver === 'function') {
                            var ro = new ResizeObserver(updateGrow);
                            ro.observe(doc.body);
                        }
                    }
                } catch (err) {
                    // Ignore cross-origin frame access errors.
                }
                setTimeout(updateGrow, 120);
                setTimeout(updateGrow, 500);
            });
            if (frame.contentDocument && frame.contentDocument.readyState === 'complete') {
                updateShrink();
            }
        });
    };

    var markRowSelected = function (linkEl) {
        document.querySelectorAll('ul.unified-messagelist > li.unified-msg-item.is-selected').forEach(function (li) {
            li.classList.remove('is-selected');
            li.setAttribute('aria-selected', 'false');
            var a = li.querySelector('a.unified-msg-row');
            if (a) {
                a.removeAttribute('aria-current');
            }
        });
        if (!linkEl) {
            return;
        }
        var item = linkEl.closest('li.unified-msg-item');
        if (item) {
            item.classList.add('is-selected');
            item.setAttribute('aria-selected', 'true');
        }
        linkEl.setAttribute('aria-current', 'true');
    };

    var loadPane = function (paneUrl, pageUrl, pushState) {
        var contentEl = document.getElementById('layout-content');
        var listEl = document.getElementById('layout-list');
        if (!contentEl || !paneUrl || typeof window.fetch !== 'function') {
            if (pageUrl) {
                saveListScroll();
                window.location.href = pageUrl;
            }
            return;
        }

        if (activeFetch && typeof activeFetch.abort === 'function') {
            activeFetch.abort();
        }
        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        activeFetch = controller;

        contentEl.classList.add('is-loading');
        contentEl.classList.add('selected');
        if (listEl) {
            listEl.classList.remove('selected');
        }

        var fetchOpts = {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        };
        if (controller) {
            fetchOpts.signal = controller.signal;
        }

        window.fetch(paneUrl, fetchOpts)
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, data: data };
                });
            })
            .then(function (payload) {
                if (controller && activeFetch !== controller) {
                    return;
                }
                if (payload.data && typeof payload.data.html === 'string') {
                    destroyComposeEditor();
                    contentEl.innerHTML = payload.data.html;
                    var frameContent = contentEl.querySelector('.content.frame-content');
                    if (frameContent) {
                        frameContent.scrollTop = 0;
                    }
                    bindMessageFrames(contentEl);
                    initComposeEditor(contentEl);
                    if (pushState && pageUrl && window.history && typeof window.history.pushState === 'function') {
                        window.history.pushState({ unifiedPaneUrl: paneUrl, pageUrl: pageUrl }, '', pageUrl);
                    }
                } else if (pageUrl) {
                    saveListScroll();
                    window.location.href = pageUrl;
                }
            })
            .catch(function (err) {
                if (err && err.name === 'AbortError') {
                    return;
                }
                if (pageUrl) {
                    saveListScroll();
                    window.location.href = pageUrl;
                }
            })
            .finally(function () {
                if (!controller || activeFetch === controller) {
                    contentEl.classList.remove('is-loading');
                    activeFetch = null;
                }
            });
    };

    var destroyComposeEditor = function () {
        if (window.tinymce && typeof window.tinymce.get === 'function') {
            var existing = window.tinymce.get('unified-compose-body');
            if (existing) {
                try {
                    existing.remove();
                } catch (err) {
                    // Ignore teardown errors.
                }
            }
        }
    };

    var escapeHtml = function (text) {
        return String(text || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    };

    var plainToEditorHtml = function (text) {
        var lines = String(text || '').replace(/\r\n/g, '\n').split('\n');
        return lines.map(function (line) {
            return line === '' ? '<p><br></p>' : '<p>' + escapeHtml(line) + '</p>';
        }).join('');
    };

    var resolveTinyMceBaseUrl = function () {
        var scriptEl = document.querySelector('script[src*="tinymce.min.js"], script[src*="tinymce.js"]');
        if (scriptEl && scriptEl.src) {
            try {
                var parsed = new URL(scriptEl.src, window.location.href);
                var cleanPath = parsed.pathname.replace(/\/tinymce(?:\.min)?\.js$/i, '');
                if (cleanPath && cleanPath !== parsed.pathname) {
                    return parsed.origin + cleanPath;
                }
            } catch (err) {
                var raw = scriptEl.src.replace(/[?#].*$/, '');
                var stripped = raw.replace(/\/tinymce(?:\.min)?\.js$/i, '');
                if (stripped && stripped !== raw) {
                    return stripped;
                }
            }
        }
        if (window.tinymce && window.tinymce.baseURL) {
            try {
                return new URL(String(window.tinymce.baseURL), window.location.href).href.replace(/\/+$/, '');
            } catch (err) {
                return String(window.tinymce.baseURL).replace(/\/+$/, '');
            }
        }
        var envBase = window.rcmail && window.rcmail.env && window.rcmail.env.unified_tinymce_base;
        if (envBase) {
            try {
                return new URL(String(envBase), window.location.href).href.replace(/\/+$/, '');
            } catch (err) {
                return String(envBase).replace(/\/+$/, '');
            }
        }
        return '';
    };

    var restorePlainFallback = function (bodyEl, plainFallback, isHtmlInput, toggleBtn, reason) {
        destroyComposeEditor();
        if (bodyEl) {
            bodyEl.style.display = '';
            bodyEl.style.visibility = '';
            bodyEl.removeAttribute('aria-hidden');
            if (plainFallback && (!bodyEl.value || !bodyEl.value.trim())) {
                bodyEl.value = plainFallback;
            }
        }
        if (isHtmlInput) {
            isHtmlInput.value = '0';
        }
        if (toggleBtn) {
            toggleBtn.hidden = true;
            toggleBtn.setAttribute('data-mode', 'plain');
            var span = toggleBtn.querySelector('span');
            if (span) {
                span.textContent = 'Plain text';
            }
        }
        if (reason && window.console && typeof window.console.warn === 'function') {
            window.console.warn('Unified Inbox: TinyMCE fallback to plain text (' + reason + ').');
        }
    };

    var startTinyMce = function (bodyEl, htmlContent, plainFallback, isHtmlInput, toggleBtn) {
        if (!window.tinymce || typeof window.tinymce.init !== 'function') {
            restorePlainFallback(bodyEl, plainFallback, isHtmlInput, toggleBtn, 'tinymce unavailable');
            return false;
        }
        destroyComposeEditor();
        var isDark = document.documentElement.classList.contains('dark-mode');
        var baseUrl = resolveTinyMceBaseUrl();
        var suffix = (window.rcmail && window.rcmail.env && typeof window.rcmail.env.unified_tinymce_suffix === 'string')
            ? window.rcmail.env.unified_tinymce_suffix
            : '.min';
        var bqColor = isDark ? '#94a3b8' : '#475569';
        var bqBorder = isDark ? '#475569' : '#cbd5e1';
        var initialHtml = (htmlContent && String(htmlContent).trim() !== '')
            ? String(htmlContent)
            : plainToEditorHtml(plainFallback || '');

        var initFinished = false;
        var fellBack = false;
        var watchdog = setTimeout(function () {
            if (!initFinished) {
                fellBack = true;
                restorePlainFallback(bodyEl, plainFallback, isHtmlInput, toggleBtn, 'init timeout; base_url=' + baseUrl);
            }
        }, 2500);

        var populateQuote = function (editor) {
            try {
                editor.setContent(initialHtml);
                var checkText = (editor.getContent({ format: 'text' }) || '').trim();
                if (!checkText && plainFallback && String(plainFallback).trim() !== '') {
                    editor.setContent(plainToEditorHtml(plainFallback));
                }
            } catch (err) {
                try {
                    editor.setContent(plainToEditorHtml(plainFallback || ''));
                } catch (innerErr) {
                    // Leave textarea content intact on failure.
                }
            }
            try {
                editor.save();
            } catch (saveErr) {
                // Ignore save quirk.
            }
        };

        var finalizeEditorUi = function (editor) {
            if (fellBack) {
                try {
                    editor.remove();
                } catch (err) {
                    // Ignore late teardown errors.
                }
                return;
            }
            initFinished = true;
            clearTimeout(watchdog);
            populateQuote(editor);
            try {
                editor.focus();
                editor.selection.setCursorLocation(editor.getBody(), 0);
            } catch (err) {
                // Ignore cursor placement quirks.
            }
            if (isHtmlInput) {
                isHtmlInput.value = '1';
            }
            if (toggleBtn) {
                toggleBtn.hidden = false;
                toggleBtn.setAttribute('data-mode', 'html');
                var span = toggleBtn.querySelector('span');
                if (span) {
                    span.textContent = 'Plain text';
                }
            }
            // Extra safety check in case TinyMCE finishes attaching body asynchronously.
            setTimeout(function () {
                if (fellBack) {
                    return;
                }
                try {
                    var currentText = (editor.getContent({ format: 'text' }) || '').trim();
                    if (!currentText && (initialHtml || plainFallback)) {
                        populateQuote(editor);
                    }
                } catch (err) {
                    // Ignore if editor was torn down.
                }
            }, 80);
        };

        var initConfig = {
            selector: '#unified-compose-body',
            theme: 'silver',
            suffix: suffix,
            skin: isDark ? 'oxide-dark' : 'oxide',
            content_css: isDark ? 'dark' : 'default',
            menubar: false,
            branding: false,
            promotion: false,
            statusbar: true,
            resize: true,
            height: 380,
            min_height: 240,
            plugins: 'lists link autolink code',
            toolbar: 'undo redo | bold italic underline strikethrough | forecolor backcolor | alignleft aligncenter alignright | bullist numlist outdent indent | blockquote link removeformat | code',
            convert_urls: false,
            relative_urls: false,
            remove_script_host: false,
            entity_encoding: 'raw',
            content_style: 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;font-size:14px;line-height:1.5;margin:10px 14px;}blockquote{margin:.5em 0 .5em .2em;padding-left:.85em;border-left:2px solid ' + bqBorder + ';color:' + bqColor + ';}',
            init_instance_callback: function (editor) {
                finalizeEditorUi(editor);
            },
            setup: function (editor) {
                editor.on('change input keyup', function () {
                    editor.save();
                });
            },
        };
        if (baseUrl) {
            initConfig.base_url = baseUrl;
        }

        try {
            var result = window.tinymce.init(initConfig);
            if (result && typeof result.catch === 'function') {
                result.catch(function (err) {
                    if (!initFinished) {
                        fellBack = true;
                        clearTimeout(watchdog);
                        restorePlainFallback(bodyEl, plainFallback, isHtmlInput, toggleBtn, (err && err.message) || 'init promise rejected');
                    }
                });
            }
            return true;
        } catch (err) {
            if (!initFinished) {
                fellBack = true;
                clearTimeout(watchdog);
                restorePlainFallback(bodyEl, plainFallback, isHtmlInput, toggleBtn, (err && err.message) || 'init threw');
            }
            return false;
        }
    };

    var initComposeEditor = function (root) {
        var scope = root || document;
        var bodyEl = scope.querySelector('#unified-compose-body');
        if (!bodyEl) {
            return;
        }
        var form = bodyEl.closest('form');
        var isHtmlInput = scope.querySelector('#unified-compose-is-html');
        var htmlSeedEl = scope.querySelector('#unified-compose-html-seed');
        var plainSeedEl = scope.querySelector('#unified-compose-plain-seed');
        var toggleBtn = scope.querySelector('#unified-editor-toggle');
        var fromSelect = scope.querySelector('#unified-compose-from');
        var fromLabel = scope.querySelector('#unified-compose-from-label');

        if (fromSelect && fromSelect.tagName === 'SELECT' && !fromSelect.__unifiedBound) {
            fromSelect.__unifiedBound = true;
            fromSelect.addEventListener('change', function () {
                if (fromLabel && fromSelect.options && fromSelect.selectedIndex >= 0) {
                    fromLabel.textContent = fromSelect.options[fromSelect.selectedIndex].text;
                }
            });
        }

        if (form && !form.__unifiedBound) {
            form.__unifiedBound = true;
            form.addEventListener('submit', function () {
                if (isHtmlInput && isHtmlInput.value === '1' && window.tinymce && typeof window.tinymce.triggerSave === 'function') {
                    window.tinymce.triggerSave();
                }
            });
        }

        if (!window.tinymce || typeof window.tinymce.init !== 'function') {
            restorePlainFallback(bodyEl, plainSeedEl ? plainSeedEl.value : bodyEl.value, isHtmlInput, toggleBtn, '');
            return;
        }

        if (bodyEl.__unifiedEditorInit) {
            return;
        }
        bodyEl.__unifiedEditorInit = true;

        var plainFallback = plainSeedEl ? plainSeedEl.value : bodyEl.value;
        var initialHtml = htmlSeedEl ? htmlSeedEl.value : '';
        startTinyMce(bodyEl, initialHtml, plainFallback, isHtmlInput, toggleBtn);

        if (toggleBtn && !toggleBtn.__unifiedBound) {
            toggleBtn.__unifiedBound = true;
            toggleBtn.addEventListener('click', function () {
                var currentMode = toggleBtn.getAttribute('data-mode');
                var labelSpan = toggleBtn.querySelector('span');
                if (currentMode === 'html') {
                    var editor = window.tinymce.get('unified-compose-body');
                    var plainText = '';
                    if (editor) {
                        plainText = editor.getContent({ format: 'text' });
                    }
                    if ((!plainText || !plainText.trim()) && plainSeedEl) {
                        plainText = plainSeedEl.value;
                    }
                    destroyComposeEditor();
                    bodyEl.value = plainText;
                    bodyEl.style.display = '';
                    bodyEl.style.visibility = '';
                    bodyEl.removeAttribute('aria-hidden');
                    if (isHtmlInput) {
                        isHtmlInput.value = '0';
                    }
                    toggleBtn.setAttribute('data-mode', 'plain');
                    if (labelSpan) {
                        labelSpan.textContent = 'HTML editor';
                    }
                    bodyEl.focus();
                } else {
                    var seedPlain = (bodyEl.value && bodyEl.value.trim()) ? bodyEl.value : (plainSeedEl ? plainSeedEl.value : '');
                    var htmlNext = plainToEditorHtml(seedPlain);
                    if (!startTinyMce(bodyEl, htmlNext, seedPlain, isHtmlInput, toggleBtn)) {
                        restorePlainFallback(bodyEl, seedPlain, isHtmlInput, toggleBtn, 'toggle retry failed');
                    }
                }
            });
        }
    };

    $(function () {
        attachUnifiedOption();
        setTimeout(attachUnifiedOption, 0);
        setTimeout(attachUnifiedOption, 120);

        if (isUnifiedActive) {
            restoreListScroll();
            bindMessageFrames(document);
            initComposeEditor(document);
        }

        // Intercept normal left-clicks on message rows so the list never refreshes or jumps.
        document.addEventListener('click', function (event) {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            var target = event.target;
            if (!target || typeof target.closest !== 'function') {
                return;
            }
            var rowLink = target.closest('a.unified-msg-row[data-pane-url]');
            if (rowLink) {
                event.preventDefault();
                markRowSelected(rowLink);
                saveListScroll();
                loadPane(rowLink.getAttribute('data-pane-url'), rowLink.getAttribute('href'), true);
                return;
            }

            var cancelLink = target.closest('a.unified-cancel-reply[data-pane-url]');
            if (cancelLink) {
                event.preventDefault();
                saveListScroll();
                loadPane(cancelLink.getAttribute('data-pane-url'), cancelLink.getAttribute('href'), true);
                return;
            }

            var imgLink = target.closest('a.unified-load-images[data-pane-url]');
            if (imgLink) {
                event.preventDefault();
                saveListScroll();
                loadPane(imgLink.getAttribute('data-pane-url'), imgLink.getAttribute('href'), false);
                return;
            }
        });

        window.addEventListener('resize', function () {
            document.querySelectorAll('iframe.unified-message-frame').forEach(sizeMessageFrame);
        });

        window.addEventListener('popstate', function () {
            if (!isUnifiedActive) {
                return;
            }
            var params = new URLSearchParams(window.location.search);
            if (params.get('_uid')) {
                var paneParams = new URLSearchParams(window.location.search);
                paneParams.set('_action', 'plugin.unified_inbox_pane');
                loadPane('./?' + paneParams.toString(), window.location.href, false);
            } else {
                saveListScroll();
                window.location.reload();
            }
        });

        // Execute Flag/Unflag and Mark Read/Unread in place via Ajax so the toolbar never reloads or shifts.
        var updateSelectedListState = function (op) {
            var item = document.querySelector('ul.unified-messagelist > li.unified-msg-item.is-selected');
            if (!item) {
                return;
            }
            if (op === 'mark_read') {
                item.classList.remove('is-unread');
                var dot = item.querySelector('.unified-unread-dot');
                if (dot && dot.parentNode) {
                    dot.parentNode.removeChild(dot);
                }
            } else if (op === 'mark_unread') {
                item.classList.add('is-unread');
                var sender = item.querySelector('.unified-msg-sender');
                if (sender && !sender.querySelector('.unified-unread-dot')) {
                    var newDot = document.createElement('span');
                    newDot.className = 'unified-unread-dot';
                    newDot.setAttribute('aria-hidden', 'true');
                    sender.insertBefore(newDot, sender.firstChild);
                }
            } else if (op === 'flag') {
                item.classList.add('is-flagged');
                var mid = item.querySelector('.unified-msg-mid');
                if (mid && !mid.querySelector('.unified-msg-flag')) {
                    var flagEl = document.createElement('span');
                    flagEl.className = 'unified-msg-flag';
                    flagEl.setAttribute('aria-label', 'Flagged');
                    flagEl.setAttribute('title', 'Flagged');
                    flagEl.innerHTML = '<svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>';
                    mid.appendChild(flagEl);
                }
            } else if (op === 'unflag') {
                item.classList.remove('is-flagged');
                var existingFlag = item.querySelector('.unified-msg-flag');
                if (existingFlag && existingFlag.parentNode) {
                    existingFlag.parentNode.removeChild(existingFlag);
                }
            }
        };

        $('#layout-content').on('submit', 'form.unified-inline-form', function (event) {
            saveListScroll();
            var form = this;
            var opInput = form.querySelector('input[name="_op"]');
            var op = opInput ? opInput.value : '';
            if (typeof window.fetch !== 'function' || typeof FormData !== 'function') {
                return;
            }
            if (op !== 'mark_read' && op !== 'mark_unread' && op !== 'flag' && op !== 'unflag') {
                return;
            }
            event.preventDefault();
            var contentEl = document.getElementById('layout-content');
            if (!contentEl) {
                return;
            }
            var formData = new FormData(form);
            formData.append('_ajax', '1');
            contentEl.classList.add('is-loading');

            window.fetch(form.getAttribute('action'), {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            })
                .then(function (res) {
                    return res.json().then(function (data) {
                        return { ok: res.ok, data: data };
                    });
                })
                .then(function (payload) {
                    if (payload.ok && payload.data && payload.data.ok && typeof payload.data.html === 'string') {
                        contentEl.innerHTML = payload.data.html;
                        bindMessageFrames(contentEl);
                        updateSelectedListState(op);
                        if (window.rcmail && typeof window.rcmail.display_message === 'function' && payload.data.message) {
                            window.rcmail.display_message(payload.data.message, 'confirmation');
                        }
                    } else if (window.rcmail && typeof window.rcmail.display_message === 'function') {
                        window.rcmail.display_message((payload.data && payload.data.message) || 'Action failed.', 'error');
                    }
                })
                .catch(function () {
                    form.submit();
                })
                .finally(function () {
                    contentEl.classList.remove('is-loading');
                });
        });

        $('#unified-select-all').on('click', function () {
            $('#unified-inbox input[name="_accounts[]"]').prop('checked', true);
        });
        $('#unified-select-none').on('click', function () {
            $('#unified-inbox input[name="_accounts[]"]').prop('checked', false);
        });

        $('#unified-inbox, #layout-content').on('click', 'button[data-confirm]', function (event) {
            var msg = $(this).attr('data-confirm');
            if (msg && !window.confirm(msg)) {
                event.preventDefault();
                return false;
            }
        });
    });

    $(window).on('load', function () {
        attachUnifiedOption();
        if (isUnifiedActive) {
            initComposeEditor(document);
        }
        document.querySelectorAll('iframe.unified-message-frame').forEach(sizeMessageFrame);
    });
})();
