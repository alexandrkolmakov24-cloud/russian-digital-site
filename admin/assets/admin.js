/* =============================================================
   RCB Admin — клиентские интеракции
   Vanilla JS, без зависимостей.
   - подтверждение перед сменой статуса / опасными действиями;
   - автообновление списка лидов каждые 60 c (только на leads.php,
     и только если пользователь сейчас не вводит данные);
   - копирование телефона/email в буфер обмена по клику;
   - раскрытие/сворачивание истории диалога.
   ============================================================= */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        setupConfirmForms();
        setupStatusSelects();
        setupCopyable();
        setupConversationToggles();
        setupAutoRefresh();
    });

    // ─────────────────────────────────────────────────────────
    // Подтверждение отправки форм с data-confirm
    // ─────────────────────────────────────────────────────────
    function setupConfirmForms() {
        var forms = document.querySelectorAll('form[data-confirm]');
        forms.forEach(function (form) {
            form.addEventListener('submit', function (e) {
                // Если форму уже подтвердили ранее — пропускаем.
                if (form.getAttribute('data-confirmed') === '1') {
                    form.removeAttribute('data-confirmed');
                    return;
                }
                e.preventDefault();
                var msg = form.getAttribute('data-confirm') || 'Подтвердите действие.';
                if (window.confirm(msg)) {
                    form.setAttribute('data-confirmed', '1');
                    // form.submit() не вызывает повторно обработчик submit
                    form.submit();
                }
            });
        });
    }

    // ─────────────────────────────────────────────────────────
    // Смена статуса через <select> в строке списка лидов
    // (select[data-autosubmit] без кнопки — подтверждаем перед submit)
    // ─────────────────────────────────────────────────────────
    function setupStatusSelects() {
        var selects = document.querySelectorAll('form[data-confirm] select[name="status"][data-autosubmit]');
        selects.forEach(function (sel) {
            sel.addEventListener('change', function () {
                var form = sel.closest('form[data-confirm]');
                if (!form) return;
                var msg = form.getAttribute('data-confirm') || 'Сменить статус?';
                if (window.confirm(msg)) {
                    form.setAttribute('data-confirmed', '1');
                    form.submit();
                } else {
                    // откатываем выбор
                    sel.selectedIndex = 0;
                }
            });
        });
    }

    // ─────────────────────────────────────────────────────────
    // Копирование телефона/email по клику на .copyable[data-copy]
    // ─────────────────────────────────────────────────────────
    function setupCopyable() {
        var items = document.querySelectorAll('.copyable[data-copy]');
        if (!items.length) return;

        // Fallback для старых браузеров / незащищённого контекста
        function legacyCopy(text) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.style.position = 'fixed';
            ta.style.opacity = '0';
            ta.setAttribute('readonly', '');
            document.body.appendChild(ta);
            ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            document.body.removeChild(ta);
            return ok;
        }

        items.forEach(function (el) {
            el.setAttribute('title', 'Кликните, чтобы скопировать');
            el.addEventListener('click', function () {
                var text = el.getAttribute('data-copy') || '';
                if (!text) return;

                var done = function () { flashCopied(el); };
                var fail = function () {
                    if (legacyCopy(text)) { done(); } else { flashCopied(el, 'Не скопировано'); }
                };

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(text).then(done, fail);
                } else {
                    fail();
                }
            });
        });
    }

    function flashCopied(el, label) {
        var prev = el.getAttribute('data-flash-label');
        if (!prev) {
            prev = el.textContent;
            el.setAttribute('data-flash-label', prev);
        }
        el.textContent = label || 'Скопировано ✓';
        el.classList.add('copy-flash');
        clearTimeout(el.__flashTimer);
        el.__flashTimer = setTimeout(function () {
            el.textContent = prev;
            el.classList.remove('copy-flash');
        }, 1200);
    }

    // ─────────────────────────────────────────────────────────
    // Раскрытие/сворачивание истории диалога
    //   — на lead.php: кнопка #conv-toggle-btn переключает #conv-messages
    //   — на conversations.php: .conv-head[data-toggle] переключает цель
    // ─────────────────────────────────────────────────────────
    function setupConversationToggles() {
        // lead.php
        var btn = document.getElementById('conv-toggle-btn');
        var msgs = document.getElementById('conv-messages');
        var label = document.getElementById('conv-toggle-label');
        if (btn && msgs) {
            // по умолчанию свёрнуто
            msgs.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
            if (label) label.textContent = 'Показать';
            btn.addEventListener('click', function () {
                var open = !msgs.hidden;
                msgs.hidden = open;
                btn.setAttribute('aria-expanded', open ? 'false' : 'true');
                if (label) label.textContent = open ? 'Показать' : 'Скрыть';
            });
        }

        // conversations.php
        var heads = document.querySelectorAll('.conv-head[data-toggle]');
        heads.forEach(function (head) {
            head.addEventListener('click', function (e) {
                // не реагируем на клики по ссылкам внутри (на будущее)
                if (e.target.closest('a,button')) return;
                toggleTarget(head);
            });
            head.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    toggleTarget(head);
                }
            });
        });
    }

    function toggleTarget(head) {
        var id = head.getAttribute('data-toggle');
        if (!id) return;
        var body = document.getElementById(id);
        if (!body) return;
        var row = head.closest('.conv-row');
        var willOpen = body.hidden;
        body.hidden = !willOpen;
        head.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        if (row) {
            if (willOpen) row.classList.add('is-open');
            else row.classList.remove('is-open');
        }
    }

    // ─────────────────────────────────────────────────────────
    // Автообновление leads.php каждые 60 секунд
    // Условия: страница — leads.php, пользователь не вводит текст/не открыто
    // поле формы, нет подтверждаемого действия в процессе.
    // ─────────────────────────────────────────────────────────
    function setupAutoRefresh() {
        var path = window.location.pathname || '';
        if (!/leads\.php$/.test(path)) return;
        // только GET-страница (не после POST-редиректа с якорем)
        if (window.location.hash === '#norefresh') return;

        var REFRESH_MS = 60000;

        function isInteracting() {
            var el = document.activeElement;
            if (!el) return false;
            var tag = (el.tagName || '').toUpperCase();
            if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA') return true;
            // если открыто модальное confirm — не трогаем
            if (document.body.getAttribute('data-confirming') === '1') return true;
            return false;
        }

        setInterval(function () {
            if (isInteracting()) return;
            // мягкая перезагрузка: сохраняем скролл
            try {
                sessionStorage.setItem('admin_leads_scroll', String(window.scrollY));
            } catch (e) {}
            window.location.reload();
        }, REFRESH_MS);

        // восстановление скролла после перезагрузки
        try {
            var y = sessionStorage.getItem('admin_leads_scroll');
            if (y !== null) {
                sessionStorage.removeItem('admin_leads_scroll');
                window.addEventListener('load', function () {
                    window.scrollTo(0, parseInt(y, 10) || 0);
                });
            }
        } catch (e) {}
    }

})();
