/**
 * RCB AI — Чат-виджет v4.0 (Jivo-style, тёмно-зелёная тема)
 *
 * Изменения v4.0:
 * 1. Новая цветовая схема (тёмно-зелёная, Jivo-style): #021614, #06241F, #00E087, #8B3DFF
 * 2. Человечные сообщения об ошибках (без технических деталей и кодов статусов)
 * 3. Авто-открытие формы заявки при ошибке AI + ссылка «Открыть форму на сайте»
 *    (форма и ссылка показываются только ОДИН РАЗ за сессию — флаг errorFormShown)
 * 4. Зелёная пульсирующая подсветка кнопки чата (3с активная фаза + 2с пауза = 5с цикл),
 *    с поддержкой prefers-reduced-motion
 * 5. Редизайн шапки: тёмный фон #021614, имя белым, роль в #9DB5AF, статус в #00E087
 * 6. Добавлена кнопка Max мессенджера (фиолетовая #8B3DFF, слева от кнопки чата)
 * 7. Обновлённое приветствие ИИ-консультанта RC CITY
 * 8. Зелёные точки индикатора набора (#00E087)
 * 9. Сохранена вся функциональность: isSending, history (action='history'),
 *    lead form (action='lead'), conversationId/localStorage, Enter/Shift+Enter,
 *    auto-resize textarea, дедупликация, accessibility, humanizeHttpError, realistic pause 2-5с
 * 10. Мобильная адаптивность: кнопки 56px с 8px gap, окно чата на всю ширину без горизонтального скролла
 *
 * Локальный хостинг: CONFIG.chatApiUrl = '/chat.php' (относительный путь)
 */

(function () {
    'use strict';

    const CONFIG = {
        // API эндпоинт — относительный путь работает и на локалхосте, и на проде
        chatApiUrl: '/chat.php',
        partnerName: 'Александр',
        partnerRole: 'Консультант «Русский Цифровой»',
        partnerEmail: 'rcbiz@konturbiz.ru',
        partnerPhone: '+7 950 970-09-16',
        consultantPhoto: '/assets/img/alexandr-consultant.jpg',
        // Max мессенджер — внешняя ссылка, открывается в новой вкладке
        maxMessengerUrl: 'https://max.ru/u/f9LHodD0cOJvcq0ZWwgHIqDLg-ly2WPcpGZYNK43KfVa7Tz5lJzbYLelIN0',
        // Контактная форма на сайте — открывается в новой вкладке при ошибке AI
        siteContactUrl: 'https://xn--b1aladcb5ablegayu2a.xn--p1ai/index.html#contact',
        initialGreeting: '', // Приветствие убрано — чат открывается пустым
        statusText: 'Готов помочь с вашей задачей',
        // Окно дедупликации (мс) — повторное сообщение в течение этого интервала игнорируется
        dedupWindowMs: 2000,
        // Человечные сообщения об ошибках (без технических деталей)
        errorMsgGeneric: 'Похоже, сейчас у меня не получается получить ответ. Не хочу оставлять вас без помощи. Оставьте заявку — расскажите, что вас интересует, и мы свяжемся с вами.',
        errorMsgNetwork: 'Сейчас у меня временно не получается ответить. Но мы можем продолжить — оставьте заявку, и я помогу организовать обратную связь с нашим специалистом.',
    };

    // Состояние
    const CONVERSATION_STORAGE_KEY = 'rcb_chat_conversation_id_v1';
    let conversationId = null;
    let messages = [];
    let isChatOpen = false;
    let isSending = false;
    // Дедупликация: запоминаем последний отправленный текст и время
    let lastSentText = '';
    let lastSentAt = 0;
    // Флаг: форма заявки уже показана после ошибки AI — не дублируем при повторных ошибках
    let errorFormShown = false;

    // DOM
    let btn, maxBtn, chatWindow, chatHeader, chatBody, chatInput, sendBtn, closeBtn;

    function init() {
        if (document.getElementById('rcb-chat-btn')) return;

        // Кнопка чата (зелёная, справа снизу)
        btn = document.createElement('button');
        btn.id = 'rcb-chat-btn';
        btn.type = 'button';
        btn.setAttribute('aria-label', 'Открыть чат с консультантом');
        btn.setAttribute('aria-expanded', 'false');
        btn.innerHTML = `
            <svg viewBox="0 0 24 24" width="28" height="28" aria-hidden="true" focusable="false">
                <path fill="currentColor" d="M12 3C6.5 3 2 6.6 2 11c0 2 1 3.8 2.7 5.2L4 21l5.3-2.3c.9.2 1.8.3 2.7.3 5.5 0 10-3.6 10-8S17.5 3 12 3z"/>
            </svg>
            <span class="rcb-chat-tooltip">Задать вопрос консультанту</span>
        `;
        btn.addEventListener('click', toggleChat);
        document.body.appendChild(btn);

        // Кнопка Max мессенджера (фиолетовая, слева от кнопки чата)
        maxBtn = document.createElement('a');
        maxBtn.id = 'rcb-max-btn';
        maxBtn.href = CONFIG.maxMessengerUrl;
        maxBtn.target = '_blank';
        maxBtn.rel = 'noopener noreferrer';
        maxBtn.setAttribute('aria-label', 'Написать в Max мессенджер (откроется в новой вкладке)');
        maxBtn.innerHTML = `
            <img class="rcb-max-logo" src="/assets/img/max-logo.svg" alt="Max" width="36" height="36" aria-hidden="true" />
            <span class="rcb-chat-tooltip">Написать в Max</span>
        `;
        document.body.appendChild(maxBtn);

        // Окно чата
        chatWindow = document.createElement('div');
        chatWindow.id = 'rcb-chat-window';
        chatWindow.setAttribute('role', 'dialog');
        chatWindow.setAttribute('aria-modal', 'false');
        chatWindow.setAttribute('aria-label', 'Чат с консультантом');
        chatWindow.innerHTML = `
            <div class="rcb-chat-header">
                <div class="rcb-chat-avatar">
                    <img src="${CONFIG.consultantPhoto}" alt="Александр, консультант" onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
                    <div class="rcb-chat-avatar-fallback" style="display:none" aria-hidden="true">А</div>
                </div>
                <div class="rcb-chat-meta">
                    <div class="rcb-chat-name">${CONFIG.partnerName}</div>
                    <div class="rcb-chat-role">${CONFIG.partnerRole}</div>
                    <div class="rcb-chat-status"><span class="rcb-dot" aria-hidden="true"></span> ${CONFIG.statusText}</div>
                </div>
                <button type="button" class="rcb-chat-close" aria-label="Закрыть чат">×</button>
            </div>
            <div class="rcb-chat-body" id="rcb-chat-body" role="log" aria-live="polite" aria-label="История сообщений"></div>
            <div class="rcb-chat-input-row">
                <label for="rcb-chat-input" class="rcb-sr-only">Сообщение консультанту</label>
                <textarea id="rcb-chat-input" class="rcb-chat-input"
                    placeholder="Напишите вопрос..."
                    rows="1"
                    aria-label="Сообщение консультанту"
                    autocomplete="off"></textarea>
                <button type="button" id="rcb-chat-send" class="rcb-chat-send" aria-label="Отправить сообщение">
                    <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path fill="currentColor" d="M2 21l21-9L2 3v7l15 2-15 2v7z"/></svg>
                </button>
            </div>
            <div class="rcb-chat-footer">
                Нажмите Enter — отправить · Shift+Enter — новая строка · Esc — закрыть
            </div>
        `;
        document.body.appendChild(chatWindow);

        // Стили
        injectStyles();

        // Ссылки
        chatHeader = chatWindow.querySelector('.rcb-chat-header');
        chatBody = chatWindow.querySelector('#rcb-chat-body');
        chatInput = chatWindow.querySelector('#rcb-chat-input');
        sendBtn = chatWindow.querySelector('#rcb-chat-send');
        closeBtn = chatWindow.querySelector('.rcb-chat-close');

        // События
        sendBtn.addEventListener('click', onSend);
        closeBtn.addEventListener('click', closeChat);
        chatInput.addEventListener('keydown', onKeyDown);
        chatInput.addEventListener('input', autoResize);

        // Восстанавливаем предыдущий диалог после перезагрузки страницы.
        chatInput.disabled = true;
        restoreConversation().finally(() => { chatInput.disabled = false; });
    }

    function toggleChat() {
        if (isChatOpen) closeChat();
        else openChat();
    }

    function openChat() {
        isChatOpen = true;
        chatWindow.classList.add('rcb-open');
        btn.classList.add('rcb-hidden');
        maxBtn.classList.add('rcb-hidden');
        btn.setAttribute('aria-expanded', 'true');
        setTimeout(() => chatInput.focus(), 100);
    }

    function closeChat() {
        isChatOpen = false;
        chatWindow.classList.remove('rcb-open');
        btn.classList.remove('rcb-hidden');
        maxBtn.classList.remove('rcb-hidden');
        btn.setAttribute('aria-expanded', 'false');
        btn.focus();
    }

    /**
     * Добавляет сообщение в чат.
     * Безопасный рендеринг: используется textContent, чтобы предотвратить XSS.
     */
    function addMessage(role, text, withTimestamp = true, isError = false) {
        messages.push({ role, text });
        const div = document.createElement('div');
        div.className = 'rcb-msg rcb-msg-' + (role === 'user' ? 'user' : 'bot');
        if (isError) div.classList.add('rcb-msg-error');

        // Безопасная вставка текста (без HTML-инъекций) — textContent, не innerHTML
        const span = document.createElement('span');
        span.textContent = String(text || '');
        div.appendChild(span);

        chatBody.appendChild(div);
        chatBody.scrollTop = chatBody.scrollHeight;
    }

    /**
     * Показывает индикатор набора.
     * Это статический HTML (без пользовательских данных), innerHTML безопасен.
     */
    function showTyping() {
        const div = document.createElement('div');
        div.className = 'rcb-msg rcb-msg-bot rcb-typing';
        div.id = 'rcb-typing-indicator';
        div.setAttribute('aria-label', 'Консультант печатает ответ');

        const dots = document.createElement('span');
        dots.className = 'rcb-typing-dots';
        dots.setAttribute('aria-hidden', 'true');
        for (let i = 0; i < 3; i++) {
            const dot = document.createElement('i');
            dots.appendChild(dot);
        }
        div.appendChild(dots);

        const label = document.createElement('span');
        label.className = 'rcb-typing-label';
        label.textContent = 'Александр изучает вопрос и готовит ответ…';
        div.appendChild(label);

        chatBody.appendChild(div);
        chatBody.scrollTop = chatBody.scrollHeight;
    }

    function removeTyping() {
        const t = document.getElementById('rcb-typing-indicator');
        if (t) t.remove();
    }

    async function restoreConversation() {
        try {
            conversationId = localStorage.getItem(CONVERSATION_STORAGE_KEY) || null;
        } catch (e) {
            conversationId = null;
        }

        if (!conversationId) {
            // Чат открывается пустым — без приветствия
            return;
        }

        try {
            const response = await fetch(CONFIG.chatApiUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'history', conversation_id: conversationId }),
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const data = await response.json();

            if (data.conversation_id) {
                conversationId = data.conversation_id;
                try { localStorage.setItem(CONVERSATION_STORAGE_KEY, conversationId); } catch (e) {}
            }

            if (data.ok && Array.isArray(data.messages) && data.messages.length) {
                data.messages.forEach((m) => {
                    if (m && (m.role === 'user' || m.role === 'assistant') && typeof m.text === 'string') {
                        addMessage(m.role, m.text);
                    }
                });
            }
            // Если история пуста — чат остаётся пустым, без приветствия
        } catch (err) {
            console.warn('[RCB Chat] history restore failed:', err);
            // При ошибке восстановления — чат остаётся пустым
        }
    }

    function onKeyDown(e) {
        // Enter — отправить, Shift+Enter — новая строка
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            onSend();
            return;
        }
        // Esc — закрыть чат
        if (e.key === 'Escape' && isChatOpen) {
            e.preventDefault();
            closeChat();
            return;
        }
    }

    function autoResize() {
        chatInput.style.height = 'auto';
        chatInput.style.height = Math.min(chatInput.scrollHeight, 120) + 'px';
    }

    /**
     * Дедупликация: если то же сообщение отправлено повторно в течение короткого окна — игнор.
     */
    function isDuplicate(text) {
        const now = Date.now();
        if (text === lastSentText && (now - lastSentAt) < CONFIG.dedupWindowMs) {
            return true;
        }
        return false;
    }

    /**
     * Преобразует HTTP-ошибку в человекочитаемое сообщение.
     * v4.0: все HTTP-ошибки возвращают единое человечное сообщение без технических деталей
     * (код статуса, текст ошибки) — пользователь видит только предложение оставить заявку.
     */
    function humanizeHttpError(status) {
        // Единое человечное сообщение для всех HTTP-ошибок (429, 4xx, 5xx)
        return CONFIG.errorMsgGeneric;
    }

    /**
     * Показывает fallback-сообщение об ошибке AI + форму заявки + ссылку на сайт.
     * Форма заявки и ссылка показываются только ОДИН РАЗ за сессию (флаг errorFormShown),
     * чтобы не дублировать их при повторных ошибках.
     */
    function showErrorFallback(message) {
        addMessage('assistant', message, false, true);
        if (!errorFormShown) {
            errorFormShown = true;
            showLeadForm();
            showContactSiteLink();
        }
    }

    /**
     * Добавляет ссылку-кнопку «Открыть форму на сайте» под формой заявки.
     * Открывает контактную форму сайта в новой вкладке.
     */
    function showContactSiteLink() {
        if (document.getElementById('rcb-contact-link')) return;

        const wrapper = document.createElement('div');
        wrapper.id = 'rcb-contact-link';
        wrapper.className = 'rcb-contact-link';

        const link = document.createElement('a');
        link.href = CONFIG.siteContactUrl;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.className = 'rcb-contact-link-btn';
        link.textContent = 'Открыть форму на сайте';
        link.setAttribute('aria-label', 'Открыть контактную форму на сайте в новой вкладке');

        wrapper.appendChild(link);
        chatBody.appendChild(wrapper);
        chatBody.scrollTop = chatBody.scrollHeight;
    }

    async function onSend() {
        // Защита от двойной отправки (например, Enter при активной кнопке)
        if (isSending) return;

        const text = chatInput.value.trim();
        if (!text) return;

        // Дедупликация: повторная отправка того же текста в течение 2 секунд игнорируется
        if (isDuplicate(text)) {
            chatInput.value = '';
            chatInput.style.height = 'auto';
            return;
        }

        // Блокируем интерфейс
        isSending = true;
        sendBtn.disabled = true;
        chatInput.disabled = true;
        sendBtn.setAttribute('aria-busy', 'true');

        // Запоминаем отправленный текст для дедупликации
        lastSentText = text;
        lastSentAt = Date.now();

        // Показываем сообщение пользователя
        addMessage('user', text);
        chatInput.value = '';
        chatInput.style.height = 'auto';

        // Индикатор набора показывается немедленно и держится только пока ждём ответ сервера
        showTyping();

        try {
            const payload = {
                action: 'chat',
                message: text,
                conversation_id: conversationId,
                page_url: window.location.href,
                user_agent: navigator.userAgent,
                request_id: generateRequestId(),
            };

            const response = await fetch(CONFIG.chatApiUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
                credentials: 'same-origin',
            });

            // Проверка HTTP-статуса — даём читаемое сообщение об ошибке + форму заявки
            if (!response.ok) {
                removeTyping();
                showErrorFallback(humanizeHttpError(response.status));
                return;
            }

            const data = await response.json();

            // Сохраняем conversation_id
            if (data.conversation_id) {
                conversationId = data.conversation_id;
                try { localStorage.setItem(CONVERSATION_STORAGE_KEY, conversationId); } catch (e) {}
            }

            // Реалистичная пауза перед показом ответа — имитирует набор текста
            // Быстрые ответы (data.quick === true) — 2-3 секунды
            // Содержательные ответы — 3-5 секунд
            const isQuick = data.quick === true;
            const minDelay = isQuick ? 2000 : 3000;
            const maxDelay = isQuick ? 3000 : 5000;
            const delay = minDelay + Math.random() * (maxDelay - minDelay);
            await new Promise(r => setTimeout(r, delay));

            // Убираем индикатор набора и показываем ответ
            removeTyping();

            if (data.ok === true && data.text) {
                addMessage('assistant', data.text);

                // Проактивный показ формы заявки при достижении этапа согласования
                // Триггер приходит с бэка: show_lead_form = true
                // Срабатывает ОДИН РАЗ за сессию (errorFormShown переиспользуется)
                if (data.show_lead_form === true && !errorFormShown) {
                    errorFormShown = true;
                    setTimeout(() => {
                        showLeadForm();
                    }, 1500);
                }
            } else {
                // Ошибка AI — показываем человечный fallback + форму заявки + ссылку на сайт
                showErrorFallback(CONFIG.errorMsgGeneric);
            }
        } catch (err) {
            console.error('[RCB Chat] send error:', err);
            removeTyping();
            // Сетевая ошибка (fetch бросил) — отдельное сообщение
            showErrorFallback(CONFIG.errorMsgNetwork);
        } finally {
            // Разблокируем интерфейс
            isSending = false;
            sendBtn.disabled = false;
            chatInput.disabled = false;
            sendBtn.removeAttribute('aria-busy');
            chatInput.focus();
        }
    }

    /**
     * Генерирует RFC 4122 v4 UUID для request_id (для идемпотентности на сервере).
     */
    function generateRequestId() {
        try {
            if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
                return crypto.randomUUID();
            }
        } catch (e) { /* ignore */ }
        // Fallback: формируем v4 UUID вручную
        const tpl = 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx';
        let out = '';
        for (let i = 0; i < tpl.length; i++) {
            const c = tpl[i];
            if (c === 'x' || c === 'y') {
                const r = Math.floor(Math.random() * 16);
                const v = c === 'x' ? r : (r & 0x3) | 0x8;
                out += v.toString(16);
            } else {
                out += c;
            }
        }
        return out;
    }

    function showLeadForm() {
        // Если уже показана — не дублируем
        if (document.getElementById('rcb-lead-form')) return;

        const form = document.createElement('div');
        form.id = 'rcb-lead-form';
        form.className = 'rcb-lead-form';
        form.setAttribute('role', 'form');
        form.setAttribute('aria-label', 'Форма заявки');

        // Безопасная сборка формы через DOM API (без innerHTML)
        const title = document.createElement('div');
        title.className = 'rcb-lead-title';
        title.textContent = 'Оставить заявку';
        form.appendChild(title);

        const nameInput = document.createElement('input');
        nameInput.type = 'text';
        nameInput.className = 'rcb-lead-input';
        nameInput.id = 'rcb-lead-name';
        nameInput.placeholder = 'Имя';
        nameInput.maxLength = 100;
        nameInput.setAttribute('aria-label', 'Ваше имя');
        form.appendChild(nameInput);

        const phoneInput = document.createElement('input');
        phoneInput.type = 'tel';
        phoneInput.className = 'rcb-lead-input';
        phoneInput.id = 'rcb-lead-phone';
        phoneInput.placeholder = 'Телефон';
        phoneInput.maxLength = 20;
        phoneInput.setAttribute('aria-label', 'Ваш телефон');
        form.appendChild(phoneInput);

        const emailInput = document.createElement('input');
        emailInput.type = 'email';
        emailInput.className = 'rcb-lead-input';
        emailInput.id = 'rcb-lead-email';
        emailInput.placeholder = 'Email (необязательно)';
        emailInput.maxLength = 100;
        emailInput.setAttribute('aria-label', 'Ваш email');
        form.appendChild(emailInput);

        const submitBtnEl = document.createElement('button');
        submitBtnEl.type = 'button';
        submitBtnEl.className = 'rcb-lead-btn';
        submitBtnEl.id = 'rcb-lead-submit';
        submitBtnEl.textContent = 'Отправить';
        submitBtnEl.setAttribute('aria-label', 'Отправить заявку');
        form.appendChild(submitBtnEl);

        chatBody.appendChild(form);
        chatBody.scrollTop = chatBody.scrollHeight;

        submitBtnEl.addEventListener('click', submitLead);
        submitBtnEl.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); submitLead(); }
        });
    }

    async function submitLead() {
        const name = document.getElementById('rcb-lead-name').value.trim();
        const phone = document.getElementById('rcb-lead-phone').value.trim();
        const email = document.getElementById('rcb-lead-email').value.trim();
        if (!name && !phone) {
            alert('Укажите имя или телефон');
            return;
        }

        const submitBtnEl = document.getElementById('rcb-lead-submit');
        submitBtnEl.disabled = true;
        submitBtnEl.textContent = 'Отправляем...';
        submitBtnEl.setAttribute('aria-busy', 'true');

        try {
            const payload = {
                action: 'lead',
                name: name,
                phone: phone,
                email: email,
                conversation_id: conversationId,
                source: 'website_chat',
                request_id: generateRequestId(),
            };
            const response = await fetch(CONFIG.chatApiUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload),
                credentials: 'same-origin',
            });

            if (!response.ok) {
                alert(humanizeHttpError(response.status));
                submitBtnEl.disabled = false;
                submitBtnEl.textContent = 'Отправить';
                submitBtnEl.removeAttribute('aria-busy');
                return;
            }

            const data = await response.json();
            if (data.ok === true) {
                const form = document.getElementById('rcb-lead-form');
                if (form) form.remove();
                addMessage('assistant', 'Спасибо! Заявка принята, перезвоню в течение рабочего дня. — Александр');
            } else {
                alert(CONFIG.errorMsgGeneric);
                submitBtnEl.disabled = false;
                submitBtnEl.textContent = 'Отправить';
                submitBtnEl.removeAttribute('aria-busy');
            }
        } catch (err) {
            console.error('[RCB Chat] lead error:', err);
            alert(CONFIG.errorMsgNetwork);
            submitBtnEl.disabled = false;
            submitBtnEl.textContent = 'Отправить';
            submitBtnEl.removeAttribute('aria-busy');
        }
    }

    function injectStyles() {
        if (document.getElementById('rcb-chat-styles')) return;
        const css = `
            @keyframes rcb-bounce-in { 0%{transform:scale(0.3);opacity:0} 50%{transform:scale(1.05)} 70%{transform:scale(0.95)} 100%{transform:scale(1);opacity:1} }
            @keyframes rcb-typing-bounce { 0%,60%,100%{transform:translateY(0);opacity:0.4} 30%{transform:translateY(-6px);opacity:1} }

            /* Зелёная пульсирующая подсветка кнопки чата.
               5с цикл: 0-3с активная фаза (scale + glow), 3-5с пауза (static). */
            @keyframes rcb-green-glow {
                0%   { transform: scale(1);    box-shadow: 0 0 0 0 rgba(0,224,135,0.55), 0 6px 24px rgba(0,224,135,0.35); }
                30%  { transform: scale(1.05); box-shadow: 0 0 0 14px rgba(0,224,135,0),  0 10px 32px rgba(0,224,135,0.55); }
                60%  { transform: scale(1);    box-shadow: 0 0 0 0 rgba(0,224,135,0),    0 6px 24px rgba(0,224,135,0.35); }
                100% { transform: scale(1);    box-shadow: 0 0 0 0 rgba(0,224,135,0),    0 6px 24px rgba(0,224,135,0.35); }
            }
            /* Фиолетовая пульсирующая подсветка кнопки Max. Тот же ритм. */
            @keyframes rcb-purple-glow {
                0%   { transform: scale(1);    box-shadow: 0 0 0 0 rgba(139,61,255,0.55), 0 6px 24px rgba(139,61,255,0.35); }
                30%  { transform: scale(1.05); box-shadow: 0 0 0 14px rgba(139,61,255,0),  0 10px 32px rgba(139,61,255,0.55); }
                60%  { transform: scale(1);    box-shadow: 0 0 0 0 rgba(139,61,255,0),    0 6px 24px rgba(139,61,255,0.35); }
                100% { transform: scale(1);    box-shadow: 0 0 0 0 rgba(139,61,255,0),    0 6px 24px rgba(139,61,255,0.35); }
            }

            .rcb-sr-only {
                position: absolute !important; width: 1px !important; height: 1px !important;
                padding: 0 !important; margin: -1px !important; overflow: hidden !important;
                clip: rect(0,0,0,0) !important; white-space: nowrap !important; border: 0 !important;
            }

            /* ===== Кнопка чата (зелёная) ===== */
            #rcb-chat-btn {
                position: fixed; bottom: 24px; right: 24px; z-index: 999999;
                width: 64px; height: 64px; border-radius: 50%; border: none;
                background: linear-gradient(135deg, #00E087 0%, #00B86A 100%);
                color: #021614; cursor: pointer;
                display: flex; align-items: center; justify-content: center;
                box-sizing: border-box;
                animation: rcb-bounce-in 0.6s ease-out 0.5s both, rcb-green-glow 5s ease-in-out infinite 1s;
                transition: transform 0.2s ease, box-shadow 0.2s ease;
            }
            #rcb-chat-btn:hover {
                animation-play-state: paused;
                transform: scale(1.1);
                box-shadow: 0 0 0 8px rgba(0,224,135,0.25), 0 10px 40px rgba(0,224,135,0.6);
            }
            #rcb-chat-btn:active { transform: scale(0.95); }
            #rcb-chat-btn.rcb-hidden { display: none; }
            #rcb-chat-btn:focus-visible {
                outline: 3px solid #00E087;
                outline-offset: 4px;
            }

            /* ===== Кнопка Max мессенджера (фиолетовая, слева от чата) ===== */
            #rcb-max-btn {
                position: fixed; bottom: 24px; right: 96px; z-index: 999999;
                width: 64px; height: 64px; border-radius: 50%;
                background: linear-gradient(135deg, #8B3DFF 0%, #6D2BD6 100%);
                color: #ffffff; cursor: pointer; text-decoration: none;
                display: flex; align-items: center; justify-content: center;
                box-sizing: border-box;
                animation: rcb-bounce-in 0.6s ease-out 0.7s both, rcb-purple-glow 5s ease-in-out infinite 1.5s;
                transition: transform 0.2s ease, box-shadow 0.2s ease;
            }
            #rcb-max-btn:hover {
                animation-play-state: paused;
                transform: scale(1.1);
                box-shadow: 0 0 0 8px rgba(139,61,255,0.25), 0 10px 40px rgba(139,61,255,0.6);
            }
            #rcb-max-btn:active { transform: scale(0.95); }
            #rcb-max-btn.rcb-hidden { display: none; }
            #rcb-max-btn:focus-visible {
                outline: 3px solid #8B3DFF;
                outline-offset: 4px;
            }
            #rcb-max-btn .rcb-max-logo {
                width: 36px; height: 36px;
                display: block;
                filter: brightness(0) invert(1);
                user-select: none;
                pointer-events: none;
            }

            /* ===== Тултипы (общие для обеих кнопок) ===== */
            #rcb-chat-btn .rcb-chat-tooltip,
            #rcb-max-btn .rcb-chat-tooltip {
                position: absolute; right: 78px; top: 50%; transform: translateY(-50%);
                background: #06241F; color: #E0E0E0; padding: 10px 14px; border-radius: 8px;
                font: 13px/1.4 'Segoe UI', system-ui, sans-serif; white-space: nowrap;
                opacity: 0; pointer-events: none; transition: opacity 0.2s;
                box-shadow: 0 4px 16px rgba(0,0,0,0.5);
                border: 1px solid #0D3329;
            }
            #rcb-chat-btn .rcb-chat-tooltip::after,
            #rcb-max-btn .rcb-chat-tooltip::after {
                content: ''; position: absolute; right: -7px; top: 50%; transform: translateY(-50%);
                border: 7px solid transparent; border-left-color: #06241F;
            }
            #rcb-chat-btn:hover .rcb-chat-tooltip,
            #rcb-max-btn:hover .rcb-chat-tooltip { opacity: 1; }

            /* ===== Окно чата ===== */
            #rcb-chat-window {
                position: fixed; bottom: 24px; right: 24px; z-index: 1000000;
                width: 380px; height: 560px; max-height: calc(100vh - 48px);
                background: #021614; border-radius: 16px;
                box-shadow: 0 12px 48px rgba(0,0,0,0.55), 0 0 0 1px rgba(0,224,135,0.1);
                display: flex; flex-direction: column; overflow: hidden;
                opacity: 0; transform: translateY(20px) scale(0.95); pointer-events: none;
                transition: opacity 0.25s ease, transform 0.25s ease;
                font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
                box-sizing: border-box;
            }
            #rcb-chat-window.rcb-open { opacity: 1; transform: translateY(0) scale(1); pointer-events: auto; }
            #rcb-chat-window:focus-within { outline: none; }
            #rcb-chat-window * { box-sizing: border-box; }

            /* ===== Шапка ===== */
            .rcb-chat-header {
                background: #021614;
                color: #ffffff; padding: 14px; display: flex; align-items: center; gap: 12px;
                border-bottom: 1px solid #0D3329;
            }
            .rcb-chat-avatar {
                width: 44px; height: 44px; border-radius: 50%; overflow: hidden;
                background: rgba(0,224,135,0.15); flex-shrink: 0;
                border: 2px solid #00E087;
                box-shadow: 0 0 12px rgba(0,224,135,0.25);
            }
            .rcb-chat-avatar img { width: 100%; height: 100%; object-fit: cover; display: block; }
            .rcb-chat-avatar-fallback {
                width: 100%; height: 100%; display: flex; align-items: center; justify-content: center;
                font-size: 20px; font-weight: 700; color: #00E087; background: rgba(0,224,135,0.15);
            }
            .rcb-chat-meta { flex: 1; min-width: 0; }
            .rcb-chat-name { font-size: 16px; font-weight: 700; line-height: 1.2; color: #ffffff; }
            .rcb-chat-role { font-size: 12px; line-height: 1.2; margin-top: 2px; color: #9DB5AF; }
            .rcb-chat-status {
                font-size: 11px; margin-top: 4px; display: flex; align-items: center; gap: 6px;
                color: #00E087; font-weight: 500;
            }
            .rcb-dot {
                width: 8px; height: 8px; background: #00E087; border-radius: 50%; display: inline-block;
                box-shadow: 0 0 8px rgba(0,224,135,0.7);
                flex-shrink: 0;
            }
            .rcb-chat-close {
                background: none; border: none; color: #9DB5AF; font-size: 24px; cursor: pointer;
                padding: 0 4px; line-height: 1; opacity: 0.85; transition: opacity 0.2s, color 0.2s;
                min-width: 36px; min-height: 36px;
            }
            .rcb-chat-close:hover { opacity: 1; color: #ffffff; }
            .rcb-chat-close:focus-visible {
                outline: 2px solid #00E087;
                outline-offset: 2px;
                border-radius: 6px;
            }

            /* ===== Тело чата ===== */
            .rcb-chat-body {
                flex: 1; overflow-y: auto; padding: 14px;
                background: #021614; display: flex; flex-direction: column; gap: 10px;
                scrollbar-width: thin; scrollbar-color: #0D3329 transparent;
            }
            .rcb-chat-body::-webkit-scrollbar { width: 8px; }
            .rcb-chat-body::-webkit-scrollbar-thumb { background: #0D3329; border-radius: 4px; }
            .rcb-chat-body::-webkit-scrollbar-thumb:hover { background: #1a4a3d; }
            .rcb-chat-body::-webkit-scrollbar-track { background: transparent; }

            .rcb-msg {
                max-width: 82%; padding: 10px 14px; border-radius: 14px;
                font-size: 14px; line-height: 1.45; word-wrap: break-word;
            }
            .rcb-msg-bot {
                align-self: flex-start; background: #06241F; color: #E0E0E0;
                border: 1px solid #0D3329;
                border-bottom-left-radius: 4px;
            }
            .rcb-msg-user {
                align-self: flex-end; background: #8B3DFF; color: #ffffff;
                border-bottom-right-radius: 4px;
            }
            /* Сообщения об ошибках — мягкий красный (#FF6B6B), не агрессивный */
            .rcb-msg-error { color: #FF6B6B; border-color: rgba(255,107,107,0.25); }

            .rcb-typing .rcb-typing-label { margin-left: 8px; font-size: 12px; color: #9DB5AF; }
            .rcb-typing-dots { display: flex; gap: 4px; align-items: center; }
            .rcb-typing-dots i {
                width: 7px; height: 7px; background: #00E087; border-radius: 50%; display: inline-block;
                animation: rcb-typing-bounce 1.4s infinite;
            }
            .rcb-typing-dots i:nth-child(2) { animation-delay: 0.2s; }
            .rcb-typing-dots i:nth-child(3) { animation-delay: 0.4s; }

            /* ===== Строка ввода ===== */
            .rcb-chat-input-row {
                display: flex; gap: 8px; padding: 10px;
                background: #021614; border-top: 1px solid #0D3329;
            }
            .rcb-chat-input {
                flex: 1; resize: none; border: 1px solid #0D3329; border-radius: 10px;
                padding: 10px 12px; font: 14px 'Segoe UI', system-ui, sans-serif;
                background: #06241F; color: #E0E0E0;
                max-height: 120px; outline: none;
                transition: border-color 0.2s, box-shadow 0.2s;
            }
            .rcb-chat-input::placeholder { color: #9DB5AF; }
            .rcb-chat-input:focus {
                border-color: #00E087;
                box-shadow: 0 0 0 3px rgba(0,224,135,0.2);
            }
            .rcb-chat-input:focus-visible {
                outline: 2px solid #00E087;
                outline-offset: 1px;
            }
            .rcb-chat-input:disabled { background: #021614; opacity: 0.6; }

            .rcb-chat-send {
                width: 44px; height: 44px; border-radius: 50%; border: none; cursor: pointer;
                background: #00E087; color: #021614; display: flex; align-items: center; justify-content: center;
                transition: background 0.2s, transform 0.1s;
                flex-shrink: 0;
            }
            .rcb-chat-send:hover { background: #00C973; transform: scale(1.05); }
            .rcb-chat-send:active { transform: scale(0.95); }
            .rcb-chat-send:disabled { background: #0D3329; color: #9DB5AF; cursor: not-allowed; }
            .rcb-chat-send:focus-visible {
                outline: 3px solid #00E087;
                outline-offset: 2px;
            }

            /* ===== Подвал ===== */
            .rcb-chat-footer {
                padding: 6px 10px; background: #021614;
                border-top: 1px solid #0D3329;
                font-size: 10px; color: #9DB5AF; text-align: center;
            }

            /* ===== Форма заявки ===== */
            .rcb-lead-form {
                align-self: flex-start; max-width: 82%;
                background: #06241F; border: 1px solid #0D3329;
                border-radius: 12px; padding: 12px; display: flex; flex-direction: column; gap: 8px;
            }
            .rcb-lead-title { font-size: 13px; font-weight: 600; color: #E0E0E0; margin-bottom: 4px; }
            .rcb-lead-input {
                border: 1px solid #0D3329; border-radius: 8px; padding: 8px 10px;
                font: 13px 'Segoe UI', system-ui, sans-serif; outline: none;
                background: #021614; color: #E0E0E0;
                transition: border-color 0.2s, box-shadow 0.2s;
            }
            .rcb-lead-input::placeholder { color: #9DB5AF; }
            .rcb-lead-input:focus {
                border-color: #00E087;
                box-shadow: 0 0 0 2px rgba(0,224,135,0.2);
            }
            .rcb-lead-input:focus-visible {
                outline: 2px solid #00E087;
                outline-offset: 1px;
            }
            .rcb-lead-btn {
                background: #00E087; color: #021614; border: none; padding: 10px;
                border-radius: 8px; cursor: pointer; font: 600 13px 'Segoe UI', sans-serif;
                transition: background 0.2s;
            }
            .rcb-lead-btn:hover { background: #00C973; }
            .rcb-lead-btn:disabled { background: #0D3329; color: #9DB5AF; cursor: not-allowed; }
            .rcb-lead-btn:focus-visible {
                outline: 3px solid #00E087;
                outline-offset: 2px;
            }

            /* ===== Ссылка «Открыть форму на сайте» ===== */
            .rcb-contact-link {
                align-self: flex-start; max-width: 82%; margin-top: 2px;
            }
            .rcb-contact-link-btn {
                display: inline-block;
                background: #8B3DFF; color: #ffffff;
                padding: 10px 14px; border-radius: 10px; text-decoration: none;
                font: 600 13px 'Segoe UI', system-ui, sans-serif;
                transition: background 0.2s, transform 0.1s;
                border: none;
            }
            .rcb-contact-link-btn:hover { background: #7A2EE0; transform: translateY(-1px); }
            .rcb-contact-link-btn:focus-visible {
                outline: 3px solid #8B3DFF;
                outline-offset: 2px;
            }

            /* ===== Мобильная адаптивность (< 480px) ===== */
            @media (max-width: 480px) {
                #rcb-chat-btn {
                    bottom: 16px; right: 16px;
                    width: 56px; height: 56px;
                }
                #rcb-chat-btn svg { width: 24px; height: 24px; }
                #rcb-max-btn {
                    bottom: 16px; right: 80px; /* 16 + 56 + 8 gap = 80 */
                    width: 56px; height: 56px;
                }
                #rcb-max-btn .rcb-max-letter { font-size: 26px; }
                #rcb-chat-window {
                    left: 0 !important; right: 0 !important;
                    width: auto !important;
                    bottom: 80px !important;
                    height: calc(100vh - 96px) !important;
                    max-height: calc(100vh - 96px) !important;
                    border-radius: 0;
                }
            }

            /* ===== Уважение к prefers-reduced-motion: отключаем всю анимацию ===== */
            @media (prefers-reduced-motion: reduce) {
                #rcb-chat-btn, #rcb-max-btn {
                    animation: none !important;
                }
                .rcb-typing-dots i { animation: none !important; }
                #rcb-chat-window { transition: none !important; }
            }
        `;
        const style = document.createElement('style');
        style.id = 'rcb-chat-styles';
        style.textContent = css;
        document.head.appendChild(style);
    }

    // Инициализация после загрузки DOM
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
