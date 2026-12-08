// Planer: Tabs mit To-do-Liste oder Kanban-Board, Drag & Drop (Maus und
// Touch), Bearbeiten-Dialog mit Fälligkeit/Erinnerung und Push-Aktivierung.
(function () {
    const Z = window.ZE;
    const dataEl = document.getElementById('planner-data');
    if (!dataEl) return;
    const data = JSON.parse(dataEl.textContent);
    const board = data.board;
    let columns = data.columns;
    let items = data.items;
    const root = document.getElementById('planner-root');
    const errEl = document.getElementById('planner-error');

    function api(action, params) {
        return Z.postForm('/api/planner.php', Object.assign({ action, csrf: data.csrf }, params || {}));
    }
    function fail(e, target) { Z.showError(target || errEl, e.message || String(e)); }

    function el(tag, attrs, ...children) {
        const n = document.createElement(tag);
        Object.entries(attrs || {}).forEach(([k, v]) => {
            if (v == null || v === false) return;
            if (k === 'class') n.className = v;
            else if (k === 'text') n.textContent = v;
            else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
            else n.setAttribute(k, v === true ? '' : v);
        });
        children.flat().forEach((c) => { if (c != null && c !== false) n.append(c); });
        return n;
    }

    function pad(n) { return String(n).padStart(2, '0'); }
    function fmtDate(d) { return d ? `${d.slice(8, 10)}.${d.slice(5, 7)}.${d.slice(0, 4)}` : ''; }
    function fmtShortDateTime(s) { return s ? `${s.slice(8, 10)}.${s.slice(5, 7)}. ${s.slice(11, 16)}` : ''; }
    function toInputDT(s) { return s ? s.replace(' ', 'T').slice(0, 16) : ''; }
    function localDT(d) { return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`; }
    function todayStr() { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`; }

    function sortItems(list) { return list.slice().sort((a, b) => a.position - b.position || a.id - b.id); }
    function itemById(id) { return items.find((i) => i.id === id); }
    function replaceItem(it) {
        const i = items.findIndex((x) => x.id === it.id);
        if (i >= 0) items[i] = it; else items.push(it);
    }

    // ---------- Darstellung ----------

    function itemMeta(it) {
        const meta = [];
        if (it.due_date) {
            const today = todayStr();
            let cls = 'pl-due';
            if (!it.is_done && it.due_date < today) cls += ' overdue';
            else if (!it.is_done && it.due_date === today) cls += ' today';
            meta.push(el('span', { class: cls, title: 'Fällig am' }, it.due_date === today ? 'Heute' : fmtDate(it.due_date)));
        }
        if (it.remind_at) {
            meta.push(el('span', { class: 'pl-remind' + (it.reminded ? ' sent' : ''), title: it.reminded ? 'Erinnerung gesendet' : 'Erinnerung' }, '🔔 ' + fmtShortDateTime(it.remind_at)));
        }
        if (it.note) meta.push(el('span', { class: 'pl-note-flag', title: it.note }, '📝'));
        return meta.length ? el('div', { class: 'pl-meta' }, meta) : null;
    }

    function itemEl(it, withCheckbox) {
        const li = el('li', { class: 'pl-item' + (it.is_done ? ' done' : '') + (board.kind === 'kanban' ? ' kb-card' : ''), 'data-id': it.id, id: 'item-' + it.id },
            el('span', { class: 'pl-handle', title: 'Ziehen zum Verschieben', 'aria-hidden': 'true' }, '⠿'),
            withCheckbox ? el('input', {
                type: 'checkbox', class: 'pl-check', checked: !!it.is_done, 'aria-label': 'Erledigt',
                onchange: (ev) => toggleDone(it, ev.target.checked),
            }) : null,
            el('div', { class: 'pl-body', role: 'button', tabindex: '0' },
                el('div', { class: 'pl-title' }, it.title),
                itemMeta(it))
        );
        return li;
    }

    function addForm(placeholder, onAdd) {
        const input = el('input', { type: 'text', maxlength: '300', placeholder, enterkeyhint: 'done' });
        const form = el('form', { class: 'pl-add' }, input, el('button', { type: 'submit', class: 'primary', 'aria-label': 'Hinzufügen' }, '+'));
        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const title = input.value.trim();
            if (!title) return;
            input.disabled = true;
            try {
                await onAdd(title);
                input.value = '';
            } catch (e) { fail(e); }
            input.disabled = false;
            input.focus();
        });
        return form;
    }

    function render() {
        Z.clearError(errEl);
        root.innerHTML = '';
        if (board.kind === 'kanban') renderKanban(); else renderList();
    }

    function renderList() {
        const open = sortItems(items.filter((i) => !i.is_done));
        const done = sortItems(items.filter((i) => i.is_done));
        root.append(addForm('Neues To-do …', async (title) => {
            const r = await api('item_create', { board_id: board.id, title });
            replaceItem(r.item);
            render();
            const input = root.querySelector('.pl-add input');
            if (input) input.focus();
        }));
        const ul = el('ul', { class: 'pl-list dropzone', 'data-column': '' }, open.map((it) => itemEl(it, true)));
        root.append(ul);
        if (!open.length) root.append(el('p', { class: 'hint pl-empty' }, done.length ? 'Alles erledigt.' : 'Noch keine Einträge.'));
        if (done.length) {
            const det = el('details', { class: 'pl-done' },
                el('summary', {}, `Erledigt (${done.length})`),
                el('ul', { class: 'pl-list' }, done.map((it) => itemEl(it, true))),
                el('button', { type: 'button', class: 'btn-small', onclick: clearDone }, 'Erledigte löschen'));
            if (sessionStorage.getItem('pl-done-open-' + board.id)) det.open = true;
            det.addEventListener('toggle', () => {
                if (det.open) sessionStorage.setItem('pl-done-open-' + board.id, '1');
                else sessionStorage.removeItem('pl-done-open-' + board.id);
            });
            root.append(det);
        }
    }

    function renderKanban() {
        const wrap = el('div', { class: 'kanban' });
        columns.forEach((col, idx) => {
            const colItems = sortItems(items.filter((i) => i.column_id === col.id));
            const isLast = idx === columns.length - 1;
            const menu = el('details', { class: 'kb-menu' },
                el('summary', { title: 'Spalte bearbeiten', 'aria-label': 'Spalte bearbeiten' }, '⋯'),
                el('div', { class: 'kb-menu-list' },
                    el('button', { type: 'button', onclick: () => renameColumn(col) }, 'Umbenennen'),
                    idx > 0 ? el('button', { type: 'button', onclick: () => moveColumn(col, -1) }, '◀ Nach links') : null,
                    !isLast ? el('button', { type: 'button', onclick: () => moveColumn(col, 1) }, 'Nach rechts ▶') : null,
                    el('button', { type: 'button', class: 'danger-text', onclick: () => deleteColumn(col, colItems.length) }, 'Löschen')));
            wrap.append(el('section', { class: 'kb-col' + (isLast ? ' kb-col-done' : ''), 'data-id': col.id },
                el('header', { class: 'kb-col-head' },
                    el('h3', {}, col.name),
                    el('span', { class: 'kb-count' }, String(colItems.length)),
                    menu),
                el('ul', { class: 'kb-cards dropzone', 'data-column': col.id }, colItems.map((it) => itemEl(it, false))),
                addForm('Karte hinzufügen …', async (title) => {
                    const r = await api('item_create', { board_id: board.id, column_id: col.id, title });
                    replaceItem(r.item);
                    render();
                    const input = root.querySelector(`.kb-col[data-id="${col.id}"] .pl-add input`);
                    if (input) input.focus();
                })));
        });
        wrap.append(el('div', { class: 'kb-add-col' },
            el('button', { type: 'button', onclick: addColumn }, '+ Spalte')));
        root.append(wrap);
        root.append(el('p', { class: 'hint' }, 'Karten in der letzten Spalte gelten als erledigt (keine Erinnerung mehr). Verschieben: Karte am Griff ⠿ ziehen oder im Bearbeiten-Dialog die Spalte wählen.'));
    }

    // ---------- Aktionen ----------

    async function toggleDone(it, done) {
        try {
            const r = await api('item_toggle', { id: it.id, done: done ? 1 : 0 });
            replaceItem(r.item);
        } catch (e) { fail(e); }
        render();
    }

    async function clearDone() {
        const n = items.filter((i) => i.is_done).length;
        if (!confirm(`${n} erledigte Einträge endgültig löschen?`)) return;
        try {
            await api('clear_done', { board_id: board.id });
            items = items.filter((i) => !i.is_done);
            render();
        } catch (e) { fail(e); }
    }

    function applyBoard(r) {
        columns = r.columns.map((c) => ({ id: +c.id, name: c.name }));
        items = r.items;
        render();
    }

    async function addColumn() {
        const name = (prompt('Name der neuen Spalte:') || '').trim();
        if (!name) return;
        try { applyBoard(await api('column_create', { board_id: board.id, name })); } catch (e) { fail(e); }
    }
    async function renameColumn(col) {
        const name = (prompt('Neuer Name der Spalte:', col.name) || '').trim();
        if (!name || name === col.name) return;
        try {
            await api('column_rename', { board_id: board.id, id: col.id, name });
            col.name = name;
            render();
        } catch (e) { fail(e); }
    }
    async function moveColumn(col, dir) {
        const ids = columns.map((c) => c.id);
        const i = ids.indexOf(col.id);
        const j = i + dir;
        if (j < 0 || j >= ids.length) return;
        [ids[i], ids[j]] = [ids[j], ids[i]];
        try { applyBoard(await api('column_order', { board_id: board.id, ids: ids.join(',') })); } catch (e) { fail(e); }
    }
    async function deleteColumn(col, count) {
        const msg = count ? `Spalte „${col.name}“ mit ${count} Karte(n) löschen?` : `Spalte „${col.name}“ löschen?`;
        if (!confirm(msg)) return;
        try { applyBoard(await api('column_delete', { board_id: board.id, id: col.id })); } catch (e) { fail(e); }
    }

    // ---------- Drag & Drop (Maus: ganze Karte, Touch: am Griff) ----------

    let drag = null;
    let suppressClick = false;

    root.addEventListener('pointerdown', (ev) => {
        const li = ev.target.closest('.pl-item');
        if (!li || !li.closest('.dropzone')) return;
        const handle = ev.target.closest('.pl-handle');
        if (ev.pointerType === 'mouse') {
            if (ev.button !== 0 || ev.target.closest('input, button, a, textarea, select')) return;
        } else if (!handle) {
            return;
        }
        drag = { li, startX: ev.clientX, startY: ev.clientY, x: ev.clientX, y: ev.clientY, started: false, pointerId: ev.pointerId };
        if (handle) { ev.preventDefault(); beginDrag(); }
        window.addEventListener('pointermove', onMove, { passive: false });
        window.addEventListener('pointerup', onUp);
        window.addEventListener('pointercancel', onUp);
    });

    function beginDrag() {
        const li = drag.li;
        const rect = li.getBoundingClientRect();
        drag.started = true;
        drag.offX = drag.x - rect.left;
        drag.offY = drag.y - rect.top;
        drag.fromZone = li.parentElement;
        drag.fromIndex = Array.from(drag.fromZone.children).indexOf(li);
        drag.placeholder = el('li', { class: 'pl-placeholder' });
        drag.placeholder.style.height = rect.height + 'px';
        li.before(drag.placeholder);
        li.classList.add('dragging');
        li.style.width = rect.width + 'px';
        document.body.append(li);
        document.body.classList.add('pl-is-dragging');
        positionGhost();
        drag.raf = requestAnimationFrame(autoScroll);
    }

    function positionGhost() {
        drag.li.style.left = (drag.x - drag.offX) + 'px';
        drag.li.style.top = (drag.y - drag.offY) + 'px';
    }

    function onMove(ev) {
        if (!drag) return;
        drag.x = ev.clientX;
        drag.y = ev.clientY;
        if (!drag.started) {
            if (Math.abs(drag.x - drag.startX) + Math.abs(drag.y - drag.startY) < 6) return;
            beginDrag();
        }
        ev.preventDefault();
        positionGhost();
        placePlaceholder();
    }

    function placePlaceholder() {
        const under = document.elementFromPoint(drag.x, drag.y);
        let zone = under && under.closest('.dropzone');
        if (!zone) {
            // Über Spaltenkopf oder Eingabefeld einer Spalte: in deren Liste.
            const col = under && under.closest('.kb-col');
            zone = col && col.querySelector('.dropzone');
        }
        if (!zone || !root.contains(zone)) return;
        const siblings = Array.from(zone.children).filter((c) => c !== drag.placeholder && c.classList.contains('pl-item'));
        const before = siblings.find((c) => {
            const r = c.getBoundingClientRect();
            return drag.y < r.top + r.height / 2;
        });
        if (before) zone.insertBefore(drag.placeholder, before); else zone.append(drag.placeholder);
    }

    function autoScroll() {
        if (!drag || !drag.started) return;
        const edge = 50;
        const kb = root.querySelector('.kanban');
        if (kb) {
            const r = kb.getBoundingClientRect();
            if (drag.x < r.left + edge) kb.scrollLeft -= 12;
            else if (drag.x > r.right - edge) kb.scrollLeft += 12;
        }
        if (drag.y < edge) window.scrollBy(0, -12);
        else if (drag.y > window.innerHeight - edge) window.scrollBy(0, 12);
        placePlaceholder();
        drag.raf = requestAnimationFrame(autoScroll);
    }

    async function onUp() {
        window.removeEventListener('pointermove', onMove);
        window.removeEventListener('pointerup', onUp);
        window.removeEventListener('pointercancel', onUp);
        const d = drag;
        drag = null;
        if (!d || !d.started) return;
        cancelAnimationFrame(d.raf);
        suppressClick = true;
        setTimeout(() => { suppressClick = false; }, 50);
        const li = d.li;
        d.placeholder.replaceWith(li);
        li.classList.remove('dragging');
        li.style.width = li.style.left = li.style.top = '';
        document.body.classList.remove('pl-is-dragging');
        const zone = li.parentElement;
        const index = Array.from(zone.children).indexOf(li);
        if (zone === d.fromZone && index === d.fromIndex) return;

        const id = +li.dataset.id;
        const ids = Array.from(zone.children).filter((c) => c.classList.contains('pl-item')).map((c) => +c.dataset.id);
        const columnId = zone.dataset.column ? +zone.dataset.column : null;
        ids.forEach((x, pos) => { const it = itemById(x); if (it) { it.position = pos; if (board.kind === 'kanban') it.column_id = columnId; } });
        try {
            const r = await api('item_move', { id, column_id: columnId || '', ids: ids.join(',') });
            replaceItem(r.item);
        } catch (e) { fail(e); }
        render();
    }

    // Antippen/Klicken öffnet den Bearbeiten-Dialog.
    root.addEventListener('click', (ev) => {
        if (suppressClick) { ev.preventDefault(); ev.stopPropagation(); return; }
        const body = ev.target.closest('.pl-body');
        if (!body) return;
        const it = itemById(+body.closest('.pl-item').dataset.id);
        if (it) openItem(it);
    }, true);
    root.addEventListener('keydown', (ev) => {
        if ((ev.key === 'Enter' || ev.key === ' ') && ev.target.classList.contains('pl-body')) {
            ev.preventDefault();
            const it = itemById(+ev.target.closest('.pl-item').dataset.id);
            if (it) openItem(it);
        }
    });
    document.addEventListener('click', (ev) => {
        // Offene Spalten-Menüs schließen, wenn daneben getippt wird.
        root.querySelectorAll('.kb-menu[open]').forEach((m) => { if (!m.contains(ev.target)) m.open = false; });
    });

    // ---------- Bearbeiten-Dialog ----------

    const dlg = document.getElementById('item-dialog');
    const form = document.getElementById('item-form');
    const itemErr = document.getElementById('item-error');
    let current = null;

    function openItem(it) {
        current = it;
        Z.clearError(itemErr);
        form.elements.title.value = it.title;
        form.elements.note.value = it.note || '';
        form.elements.due_date.value = it.due_date || '';
        form.elements.remind_at.value = toInputDT(it.remind_at);
        document.getElementById('remind-sent').hidden = !(it.remind_at && it.reminded);
        const colLabel = form.querySelector('.dialog-column');
        colLabel.hidden = board.kind !== 'kanban';
        if (board.kind === 'kanban') {
            form.elements.column_id.innerHTML = '';
            columns.forEach((c) => form.elements.column_id.append(el('option', { value: c.id, selected: c.id === it.column_id }, c.name)));
        }
        if (typeof dlg.showModal === 'function') dlg.showModal(); else dlg.setAttribute('open', '');
    }
    function closeItem() {
        if (typeof dlg.close === 'function') dlg.close(); else dlg.removeAttribute('open');
        current = null;
    }

    document.getElementById('item-cancel').addEventListener('click', closeItem);
    document.getElementById('quick-remind').addEventListener('click', (ev) => {
        const b = ev.target.closest('button[data-remind]');
        if (!b) return;
        const d = new Date();
        const mode = b.dataset.remind;
        if (mode === '1h') {
            d.setMinutes(Math.ceil((d.getMinutes() + 60) / 5) * 5, 0, 0);
            form.elements.remind_at.value = localDT(d);
        } else if (mode === 'tomorrow') {
            d.setDate(d.getDate() + 1);
            d.setHours(8, 0, 0, 0);
            form.elements.remind_at.value = localDT(d);
        } else if (mode === 'due') {
            if (!form.elements.due_date.value) { Z.showError(itemErr, 'Zuerst ein Fälligkeitsdatum eintragen.'); return; }
            form.elements.remind_at.value = form.elements.due_date.value + 'T08:00';
        } else {
            form.elements.remind_at.value = '';
        }
        Z.clearError(itemErr);
    });

    form.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        if (!current) return;
        const it = current;
        try {
            const r = await api('item_update', {
                id: it.id,
                title: form.elements.title.value,
                note: form.elements.note.value,
                due_date: form.elements.due_date.value,
                remind_at: Z.localInputToServer(form.elements.remind_at.value),
            });
            replaceItem(r.item);
            if (board.kind === 'kanban' && +form.elements.column_id.value !== it.column_id) {
                const target = +form.elements.column_id.value;
                const ids = sortItems(items.filter((i) => i.column_id === target && i.id !== it.id)).map((i) => i.id).concat(it.id);
                const m = await api('item_move', { id: it.id, column_id: target, ids: ids.join(',') });
                ids.forEach((x, pos) => { const t = itemById(x); if (t) t.position = pos; });
                replaceItem(m.item);
            }
            closeItem();
            render();
            if (r.item.remind_at && !r.item.reminded) maybeHintPush();
        } catch (e) { fail(e, itemErr); }
    });

    document.getElementById('item-delete').addEventListener('click', async () => {
        if (!current || !confirm(`„${current.title}“ löschen?`)) return;
        try {
            await api('item_delete', { id: current.id });
            items = items.filter((i) => i.id !== current.id);
            closeItem();
            render();
        } catch (e) { fail(e, itemErr); }
    });

    // ---------- Tabs ----------

    const tabDlg = document.getElementById('tab-dialog');
    const tabForm = document.getElementById('tab-form');
    const tabErr = document.getElementById('tab-error');
    let tabMode = 'new';

    function openTab(mode) {
        tabMode = mode;
        Z.clearError(tabErr);
        document.getElementById('tab-dialog-title').textContent = mode === 'new' ? 'Neuer Tab' : 'Tab bearbeiten';
        tabForm.elements.name.value = mode === 'new' ? '' : board.name;
        document.getElementById('tab-kind').hidden = mode !== 'new';
        document.getElementById('tab-move').hidden = mode === 'new' || data.boards.length < 2;
        document.getElementById('tab-delete').hidden = mode === 'new';
        if (typeof tabDlg.showModal === 'function') tabDlg.showModal(); else tabDlg.setAttribute('open', '');
        tabForm.elements.name.focus();
    }
    function closeTab() { if (typeof tabDlg.close === 'function') tabDlg.close(); else tabDlg.removeAttribute('open'); }

    document.getElementById('tab-add').addEventListener('click', () => openTab('new'));
    document.getElementById('tab-edit').addEventListener('click', () => openTab('edit'));
    document.getElementById('tab-cancel').addEventListener('click', closeTab);

    tabForm.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        try {
            if (tabMode === 'new') {
                const kind = tabForm.querySelector('input[name=kind]:checked').value;
                const r = await api('board_create', { name: tabForm.elements.name.value, kind });
                location.href = '/planner.php?b=' + r.id;
            } else {
                await api('board_rename', { id: board.id, name: tabForm.elements.name.value });
                location.reload();
            }
        } catch (e) { fail(e, tabErr); }
    });
    document.getElementById('tab-move').addEventListener('click', async (ev) => {
        const b = ev.target.closest('button[data-move]');
        if (!b) return;
        const ids = data.boards.map((x) => x.id);
        const i = ids.indexOf(board.id);
        const j = i + (+b.dataset.move);
        if (j < 0 || j >= ids.length) return;
        [ids[i], ids[j]] = [ids[j], ids[i]];
        try {
            await api('board_order', { ids: ids.join(',') });
            location.reload();
        } catch (e) { fail(e, tabErr); }
    });
    document.getElementById('tab-delete').addEventListener('click', async () => {
        if (!confirm(`Tab „${board.name}“ mit allen Einträgen endgültig löschen?`)) return;
        try {
            await api('board_delete', { id: board.id });
            location.href = '/planner.php';
        } catch (e) { fail(e, tabErr); }
    });

    // ---------- Push ----------

    const pushStatus = document.getElementById('push-status');
    const btnEnable = document.getElementById('push-enable');
    const btnTest = document.getElementById('push-test');
    const btnDisable = document.getElementById('push-disable');
    let swReg = null;
    let pushActive = false;

    function isStandalone() {
        return window.navigator.standalone === true || (window.matchMedia && matchMedia('(display-mode: standalone)').matches);
    }
    function isIOS() {
        return /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    }
    function keyToBytes(b64) {
        const s = (b64 + '='.repeat((4 - b64.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        return Uint8Array.from(atob(s), (c) => c.charCodeAt(0));
    }
    function setPushUi(text, state) {
        pushStatus.textContent = text;
        pushStatus.className = 'push-status' + (state ? ' ' + state : '');
        btnEnable.hidden = state !== 'off';
        btnTest.hidden = btnDisable.hidden = state !== 'on';
        pushActive = state === 'on';
    }
    async function sendSubscription(sub) {
        const j = sub.toJSON();
        await api('push_subscribe', { endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth });
    }
    function maybeHintPush() {
        if (!pushActive && !sessionStorage.getItem('pl-push-hint')) {
            sessionStorage.setItem('pl-push-hint', '1');
            document.querySelector('.push-card').scrollIntoView({ behavior: 'smooth' });
            pushStatus.classList.add('flash-hint');
        }
    }

    async function pushInit() {
        if (!data.vapidPublic) { setPushUi('Auf dem Server fehlt die PHP-Erweiterung openssl oder curl. Push ist nicht möglich.', 'na'); return; }
        const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
        if (!supported) {
            setPushUi(isIOS() && !isStandalone()
                ? 'Auf iPhone/iPad gehen Mitteilungen nur in der Home-Bildschirm-App (ab iOS 16.4): In Safari „Teilen“ → „Zum Home-Bildschirm“ und die App dann von dort öffnen.'
                : 'Dieser Browser unterstützt keine Push-Mitteilungen.', 'na');
            return;
        }
        try {
            swReg = await navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' });
            await navigator.serviceWorker.ready;
            const sub = await swReg.pushManager.getSubscription();
            if (sub && Notification.permission === 'granted') {
                setPushUi('Auf diesem Gerät aktiv.', 'on');
                sendSubscription(sub).catch(() => {});
            } else if (Notification.permission === 'denied') {
                setPushUi(isIOS()
                    ? 'Mitteilungen sind für diese App blockiert. Erlauben unter iPhone-Einstellungen → Mitteilungen → ' + document.title.split('–').pop().trim() + '.'
                    : 'Mitteilungen sind für diese Seite im Browser blockiert. In den Website-Einstellungen erlauben.', 'na');
            } else {
                setPushUi('Auf diesem Gerät nicht aktiviert.', 'off');
            }
        } catch (e) {
            setPushUi('Push konnte nicht geprüft werden: ' + e.message, 'na');
        }
    }

    btnEnable.addEventListener('click', async () => {
        try {
            // iOS verlangt die Anfrage direkt nach dem Antippen.
            const perm = await Notification.requestPermission();
            if (perm !== 'granted') { setPushUi('Mitteilungen wurden nicht erlaubt.', perm === 'denied' ? 'na' : 'off'); return; }
            const reg = swReg || await navigator.serviceWorker.ready;
            const opts = { userVisibleOnly: true, applicationServerKey: keyToBytes(data.vapidPublic) };
            let sub;
            try {
                sub = await reg.pushManager.subscribe(opts);
            } catch (e) {
                // Altes Abo mit anderem Schlüssel: abmelden und neu versuchen.
                const old = await reg.pushManager.getSubscription();
                if (!old) throw e;
                await old.unsubscribe();
                sub = await reg.pushManager.subscribe(opts);
            }
            await sendSubscription(sub);
            setPushUi('Auf diesem Gerät aktiv.', 'on');
        } catch (e) {
            setPushUi('Aktivieren fehlgeschlagen: ' + e.message, 'off');
        }
    });
    btnTest.addEventListener('click', async () => {
        btnTest.disabled = true;
        try {
            const r = await api('push_test');
            pushStatus.textContent = `Auf diesem Gerät aktiv. Test an ${r.sent} Gerät(e) gesendet.`;
        } catch (e) {
            pushStatus.textContent = 'Test fehlgeschlagen: ' + e.message;
        }
        btnTest.disabled = false;
    });
    btnDisable.addEventListener('click', async () => {
        try {
            const sub = swReg && await swReg.pushManager.getSubscription();
            if (sub) {
                await api('push_unsubscribe', { endpoint: sub.endpoint });
                await sub.unsubscribe();
            }
            setPushUi('Auf diesem Gerät nicht aktiviert.', 'off');
        } catch (e) { setPushUi('Deaktivieren fehlgeschlagen: ' + e.message, 'on'); }
    });

    // ---------- Start ----------

    render();
    pushInit();
    const m = location.hash.match(/^#item-(\d+)$/);
    if (m) {
        const n = document.getElementById('item-' + m[1]);
        if (n) {
            n.scrollIntoView({ block: 'center' });
            n.classList.add('highlight');
        }
    }
})();
