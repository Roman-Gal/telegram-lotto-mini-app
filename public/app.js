'use strict';

(() => {
    const $ = (id) => document.getElementById(id);
    const telegram = window.Telegram?.WebApp;
    const demo = document.body.dataset.demo === '1';
    const format = new Intl.NumberFormat('uk-UA');
    let ticket = [];
    let runs = [];
    let activeRun = null;
    let looping = false;
    let loopPromise = null;
    let busy = false;
    let tab = 'simulator';
    let polling = false;
    let cabinetReady = false;
    const unfinished = (run) => ['running', 'paused'].includes(run.status);

    function node(tag, className, text) {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    function error(message = '') {
        $('error-message').textContent = message;
        $('error-message').hidden = !message;
    }

    async function api(path, body) {
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 15000);
        try {
            const response = await fetch(path, {
                method: body === undefined ? 'GET' : 'POST',
                headers: {Authorization: `tma ${telegram?.initData || ''}`, ...(body === undefined ? {} : {'Content-Type': 'application/json'})},
                body: body === undefined ? undefined : JSON.stringify(body),
                signal: controller.signal,
                cache: 'no-store',
                credentials: 'omit',
            });
            const data = await response.json();
            if (!response.ok) throw new Error(data.error || 'Не вдалося виконати запит.');
            return data;
        } catch (failure) {
            if (failure.name === 'AbortError' || failure instanceof TypeError) {
                throw new Error('З’єднання перервалось. Прогрес збережено — спробуй продовжити.');
            }
            throw failure;
        } finally {
            window.clearTimeout(timeout);
        }
    }

    function balls(numbers, small = false) {
        const container = node('div', small ? 'small-balls' : 'ticket-balls');
        const count = small ? numbers.length : 6;
        for (let index = 0; index < count; index++) {
            const number = numbers[index];
            container.append(node('span', small ? 'small-ball' : `ticket-ball${number === undefined ? ' empty' : ''}`, number === undefined ? '·' : String(number).padStart(2, '0')));
        }
        return container;
    }

    function renderTicket() {
        const hasUnfinished = runs.some(unfinished);
        const locked = busy || hasUnfinished;
        $('ticket-balls').replaceChildren(...balls(ticket).childNodes);
        $('selection-count').textContent = `${ticket.length} / 6`;
        for (const button of $('number-grid').children) {
            const selected = ticket.includes(Number(button.dataset.number));
            button.classList.toggle('selected', selected);
            button.setAttribute('aria-pressed', String(selected));
            button.disabled = locked || (!selected && ticket.length === 6);
        }
        $('quick-pick').disabled = locked;
        $('clear-ticket').disabled = locked || ticket.length === 0;
        $('background-mode').disabled = locked;
        $('notify-completion').disabled = locked;
        $('notification-option').hidden = !$('background-mode').checked;
        $('start').disabled = locked || ticket.length !== 6;
        const remaining = 6 - ticket.length;
        const noun = remaining === 1 ? 'число' : remaining >= 2 && remaining <= 4 ? 'числа' : 'чисел';
        $('start').textContent = busy ? 'Зберігаємо квиток…' : hasUnfinished ? 'Спочатку заверши поточну симуляцію' : ticket.length === 6 ? ($('background-mode').checked ? 'Запустити у фоні' : 'Запустити симуляцію') : `Вибери ще ${remaining} ${noun}`;
        try { localStorage.setItem('lotto-ticket', JSON.stringify(ticket)); } catch { /* Storage can be disabled in webviews. */ }
    }

    function statusLabel(run) {
        if (run.mode === 'background' && unfinished(run)) return run.status === 'paused' ? 'Пауза на сервері' : 'У фоні на сервері';
        return run.status === 'won' ? 'Повний збіг!' : run.status === 'stopped' ? 'Завершено' : run.id === activeRun?.id && looping ? 'Розігруємо' : 'Пауза';
    }

    function renderRun() {
        $('run-panel').hidden = !activeRun || tab !== 'simulator';
        if (!activeRun) return;
        $('run-title').textContent = activeRun.status === 'won' ? 'Твоя шістка випала!' : 'У пошуках шістки';
        $('run-status').textContent = statusLabel(activeRun);
        $('run-ticket').replaceChildren(...balls(activeRun.ticket, true).childNodes);
        $('attempts').textContent = format.format(activeRun.attempts);
        $('compute-time').textContent = `Час обчислень: ${(activeRun.computeMs / 1000).toLocaleString('uk-UA', {maximumFractionDigits: 1})} с`;
        $('best-match').textContent = `${activeRun.bestMatch} із 6`;
        $('last-draw').textContent = activeRun.lastDraw.length ? activeRun.lastDraw.map((n) => String(n).padStart(2, '0')).join(' · ') : '—';
        const background = activeRun.mode === 'background';
        $('running-indicator').hidden = background || !looping;
        $('pause-resume').hidden = !unfinished(activeRun);
        $('pause-resume').textContent = background ? (activeRun.status === 'running' ? 'Пауза' : 'Продовжити') : looping ? 'Пауза' : 'Продовжити';
        $('pause-resume').disabled = busy || (!looping && loopPromise !== null);
        $('stop').hidden = !unfinished(activeRun);
        $('stop').disabled = busy;
        $('run-helper').textContent = background
            ? 'Симуляція зберігається на сервері й продовжується після закриття Telegram. Пауза та завершення керують серверним обчисленням.'
            : 'Обчислення йдуть, поки цей екран відкритий. Після повернення натисни «Продовжити».';
        const notificationText = {pending: 'Повідомлення очікує відправлення.', sending: 'Надсилаємо повідомлення в Telegram.', sent: 'Повідомлення надіслано в Telegram.', failed: 'Повідомлення не вдалося доставити. Результат збережено в історії.'};
        $('notification-status').textContent = notificationText[activeRun.notificationStatus] || (activeRun.notify ? 'Сповіщення про завершення ввімкнено.' : '');
        $('notification-status').hidden = !$('notification-status').textContent;
        const rows = activeRun.matches.map((count, index) => {
            const row = node('div', 'distribution-row');
            const track = node('span', 'bar-track');
            const fill = node('span', 'bar-fill');
            fill.style.width = `${activeRun.attempts ? count / activeRun.attempts * 100 : 0}%`;
            track.append(fill);
            row.append(node('span', '', `${index} / 6`), track, node('span', '', format.format(count)));
            return row;
        });
        $('match-distribution').replaceChildren(...rows);
        $('after-win').hidden = activeRun.status !== 'won';
        $('after-win-draws').replaceChildren(...activeRun.afterWin.map((draw) => balls(draw, true)));
    }

    function setTab(next) {
        tab = next;
        $('simulator-panel').hidden = next !== 'simulator';
        $('history-panel').hidden = next !== 'history';
        for (const name of ['simulator', 'history']) {
            $(`tab-${name}`).classList.toggle('active', name === next);
            $(`tab-${name}`).setAttribute('aria-pressed', String(name === next));
        }
        renderRun();
        if (next === 'history') renderHistory();
    }

    function renderHistory() {
        $('history-count').textContent = runs.length;
        const cards = runs.map((run) => {
            const card = node('article', 'history-card');
            const meta = node('div', 'history-meta');
            meta.append(node('span', '', new Date(run.createdAt).toLocaleString('uk-UA', {day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit'})), node('span', '', statusLabel(run)));
            const bottom = node('div', 'history-bottom');
            const open = node('button', 'text-button', 'Переглянути');
            open.type = 'button';
            open.addEventListener('click', () => {
                if (looping) { error('Спочатку постав поточну симуляцію на паузу.'); return; }
                activeRun = run;
                ticket = [...run.ticket];
                setTab('simulator');
                renderTicket();
                $('run-panel').scrollIntoView({behavior: 'auto', block: 'start'});
            });
            bottom.append(node('strong', '', `${format.format(run.attempts)} розіграшів`), open);
            card.append(meta, balls(run.ticket, true), bottom);
            return card;
        });
        $('history-list').replaceChildren(...(cards.length ? cards : [node('p', 'empty-state', 'Тут буде історія твоїх симуляцій. Почни зі своєї першої шістки.')]));
    }

    function rememberRun(run) {
        activeRun = run;
        const index = runs.findIndex((item) => item.id === run.id);
        if (index < 0) runs.unshift(run); else runs[index] = run;
        runs = runs.slice(0, 30);
        renderRun();
        renderTicket();
        $('history-count').textContent = runs.length;
    }

    async function loop() {
        if (loopPromise || !activeRun || activeRun.status !== 'running' || activeRun.mode === 'background') return;
        looping = true;
        error();
        renderRun();
        loopPromise = (async () => {
            try {
                while (looping && activeRun.status === 'running' && !document.hidden) {
                    rememberRun(await api(`/api/runs/${activeRun.id}/advance`, {version: activeRun.version}));
                    if (activeRun.status === 'won') telegram?.HapticFeedback?.notificationOccurred('success');
                    await new Promise((resolve) => window.setTimeout(resolve, 120));
                }
            } catch (failure) {
                error(failure.message);
            } finally {
                looping = false;
                loopPromise = null;
                renderRun();
                renderTicket();
                renderHistory();
            }
        })();
        await loopPromise;
    }

    for (let number = 1; number <= 49; number++) {
        const button = node('button', 'number', number);
        button.type = 'button';
        button.dataset.number = number;
        button.setAttribute('aria-pressed', 'false');
        button.addEventListener('click', () => {
            ticket = ticket.includes(number) ? ticket.filter((n) => n !== number) : [...ticket, number].sort((a, b) => a - b);
            telegram?.HapticFeedback?.selectionChanged();
            renderTicket();
        });
        $('number-grid').append(button);
    }
    $('quick-pick').addEventListener('click', () => {
        // Rejection sampling avoids modulo bias when mapping cryptographic bytes to 1..49.
        const picked = new Set();
        const bytes = new Uint8Array(32);
        while (picked.size < 6) {
            crypto.getRandomValues(bytes);
            for (const byte of bytes) {
                if (byte < 245) picked.add(byte % 49 + 1);
                if (picked.size === 6) break;
            }
        }
        ticket = [...picked].sort((a, b) => a - b);
        renderTicket();
    });
    $('clear-ticket').addEventListener('click', () => { ticket = []; renderTicket(); });
    $('tab-simulator').addEventListener('click', () => setTab('simulator'));
    $('tab-history').addEventListener('click', () => setTab('history'));
    $('start').addEventListener('click', async () => {
        if (busy || ticket.length !== 6 || runs.some(unfinished)) return;
        busy = true;
        error();
        renderTicket();
        try {
            const mode = $('background-mode').checked ? 'background' : 'foreground';
            const notify = mode === 'background' && $('notify-completion').checked;
            if (notify && !demo) {
                if (!telegram?.isVersionAtLeast?.('6.9') || !telegram?.requestWriteAccess) {
                    throw new Error('Для сповіщень онови Telegram або вимкни цей прапорець.');
                }
                const allowed = await new Promise((resolve) => telegram.requestWriteAccess(resolve));
                if (!allowed) throw new Error('Дозвіл на повідомлення не надано. Можна запустити у фоні без сповіщення.');
            }
            rememberRun(await api('/api/runs', {ticket, mode, notify}));
            $('run-panel').scrollIntoView({behavior: 'auto', block: 'start'});
            if (mode === 'foreground') void loop();
        } catch (failure) {
            error(failure.message);
            // A create may have succeeded before a connection failed; reload before allowing a retry.
            try {
                const data = await api('/api/cabinet');
                runs = data.runs;
                activeRun = runs.find(unfinished) || activeRun;
                renderHistory();
                renderRun();
            } catch { /* Keep the original actionable error. */ }
        } finally { busy = false; renderTicket(); }
    });
    $('background-mode').addEventListener('change', renderTicket);
    $('pause-resume').addEventListener('click', async () => {
        if (activeRun?.mode === 'background') {
            await controlBackground(activeRun.status === 'running' ? 'pause' : 'resume');
            return;
        }
        if (looping) { looping = false; renderRun(); } else void loop();
    });
    $('stop').addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        looping = false;
        renderRun();
        renderTicket();
        try {
            if (loopPromise) await loopPromise;
            // A concurrent tab may have advanced the version. Read the canonical state first.
            const data = await api('/api/cabinet');
            const latest = data.runs.find((run) => run.id === activeRun.id);
            if (latest) rememberRun(latest);
            await changeRun('stop');
            renderHistory();
        } catch (failure) { error(failure.message); }
        finally { busy = false; renderRun(); renderTicket(); }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) { looping = false; renderRun(); }
    });
    telegram?.onEvent?.('deactivated', () => { looping = false; renderRun(); });

    async function changeRun(action) {
        const id = activeRun.id;
        // A worker can finish a batch between this read and the action. Retry a bounded number of times.
        for (let attempt = 0; attempt < 4; attempt++) {
            const latest = await api(`/api/runs/${id}`);
            const result = await api(`/api/runs/${id}/${action}`, {version: latest.version});
            rememberRun(result);
            const target = action === 'pause' ? 'paused' : action === 'resume' ? 'running' : 'stopped';
            if (result.status === target || ['won', 'stopped'].includes(result.status)) return;
        }
        throw new Error('Прогрес змінився під час запиту. Повтори дію.');
    }

    async function controlBackground(action) {
        if (busy) return;
        busy = true;
        error();
        renderRun();
        try { await changeRun(action); renderHistory(); }
        catch (failure) { error(failure.message); }
        finally { busy = false; renderRun(); renderTicket(); }
    }

    async function refreshBackground() {
        if (!cabinetReady || document.hidden || polling || busy || looping || !runs.some((run) => run.mode === 'background' && (unfinished(run) || ['pending', 'sending'].includes(run.notificationStatus)))) return;
        polling = true;
        const selected = activeRun?.id;
        try {
            const data = await api('/api/cabinet');
            if (busy || activeRun?.id !== selected) return;
            runs = data.runs;
            activeRun = runs.find((run) => run.id === selected) || activeRun;
            renderRun(); renderTicket(); renderHistory();
        } catch (failure) { error(failure.message); }
        finally { polling = false; }
    }
    window.setInterval(() => { void refreshBackground(); }, 4000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) void refreshBackground(); });

    async function init() {
        const syncTheme = () => {
            if (telegram?.initData && ['light', 'dark'].includes(telegram.colorScheme)) {
                document.documentElement.dataset.theme = telegram.colorScheme;
            }
        };
        syncTheme();
        telegram?.onEvent?.('themeChanged', syncTheme);
        telegram?.ready?.();
        telegram?.expand?.();
        if (!demo && !telegram?.initData) {
            $('access-message').textContent = 'Відкрий Lotto через кнопку «Відкрити Lotto» в Telegram. Так ми зможемо завантажити саме твою історію.';
            $('telegram-link').hidden = false;
            return;
        }
        try {
            const data = await api('/api/cabinet');
            $('account').textContent = data.user.first_name;
            runs = data.runs;
            activeRun = runs.find(unfinished) || runs[0] || null;
            // Launch parameters only select a record after the server checks its ownership.
            const start = telegram?.initDataUnsafe?.start_param || '';
            if (/^run_[a-f0-9]{32}$/.test(start)) {
                try { activeRun = await api(`/api/runs/${start.slice(4)}`); }
                catch { error('Цей результат недоступний для твого акаунта.'); }
            }
            try {
                const saved = JSON.parse(localStorage.getItem('lotto-ticket') || '[]');
                if (Array.isArray(saved) && saved.length <= 6 && new Set(saved).size === saved.length && saved.every((n) => Number.isInteger(n) && n >= 1 && n <= 49)) ticket = saved.sort((a, b) => a - b);
            } catch { /* A saved selection is optional. */ }
            if (activeRun && unfinished(activeRun)) ticket = [...activeRun.ticket];
            cabinetReady = true;
            $('access-message').hidden = true;
            $('cabinet').hidden = false;
            renderTicket();
            renderRun();
            renderHistory();
        } catch (failure) { $('access-message').textContent = failure.message; }
    }
    void init();
})();
