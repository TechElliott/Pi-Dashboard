/* users.js — user.php (create + edit). Talks to api/users.php.
 * All dynamic text goes in via textContent, never innerHTML, so usernames,
 * service labels and app names can't inject markup. */
(function () {
    'use strict';

    const P = window.USER_PAGE;
    if (!P) return;

    const API = 'api/users.php';
    const $ = (id) => document.getElementById(id);

    // ---------------------------------------------------------------- helpers

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function showAlert(type, message, extra) {
        const box = $('pageAlerts');
        if (!box) return;
        const div = el('div', 'alert alert-' + type + ' small d-flex justify-content-between align-items-center gap-3');
        div.appendChild(el('span', '', message));
        if (extra) div.appendChild(extra);
        box.replaceChildren(div);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    async function call(action, body) {
        const res = await fetch(API, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN },
            body: JSON.stringify(Object.assign({ action: action }, body || {})),
        });
        let data = {};
        try { data = await res.json(); } catch (e) { /* non-JSON error body */ }
        if (res.status === 401) {
            window.location.href = 'login.php';
            throw new Error('Your session has ended.');
        }
        return { ok: res.ok, status: res.status, data: data };
    }

    // Shows what went wrong. A conflict gets a Reload button because that's the only way forward.
    function reportError(r) {
        if (r.status === 409 && r.data.code === 'conflict') {
            const btn = el('button', 'btn btn-sm btn-outline-light', 'Reload');
            btn.type = 'button';
            btn.addEventListener('click', () => { dirty = false; window.location.reload(); });
            showAlert('danger', r.data.error, btn);
            return;
        }
        showAlert('danger', r.data.error || ('Something went wrong (' + r.status + ').'));
    }

    // Some actions need a second, explicit yes (risky grants, promoting to admin). The server
    // asks with 409 confirm_required; we show its reasons and, if accepted, send again.
    async function callConfirmed(action, body) {
        let r = await call(action, body);
        if (r.status === 409 && r.data.code === 'confirm_required') {
            const yes = await confirmDialog({
                title: 'Please confirm',
                body: r.data.error,
                items: r.data.items,
                okText: 'Yes, continue',
                danger: true,
            });
            if (!yes) return null;
            r = await call(action, Object.assign({}, body, { confirmed: true }));
        }
        return r;
    }

    function confirmDialog(opts) {
        return new Promise((resolve) => {
            $('confirmTitle').textContent = opts.title;
            $('confirmBody').textContent = opts.body || '';
            const ul = $('confirmItems');
            ul.replaceChildren();
            (opts.items || []).forEach((t) => ul.appendChild(el('li', '', t)));
            ul.classList.toggle('d-none', !(opts.items && opts.items.length));
            const ok = $('confirmOk');
            ok.textContent = opts.okText || 'Confirm';
            ok.className = 'btn ' + (opts.danger ? 'btn-danger' : 'btn-primary');

            const modalEl = $('confirmModal');
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            let result = false;
            const onOk = () => { result = true; modal.hide(); };
            const onHidden = () => {
                ok.removeEventListener('click', onOk);
                modalEl.removeEventListener('hidden.bs.modal', onHidden);
                resolve(result);
            };
            ok.addEventListener('click', onOk);
            modalEl.addEventListener('hidden.bs.modal', onHidden);
            modal.show();
        });
    }

    function showTempPassword(username, password) {
        return new Promise((resolve) => {
            $('tempPwUser').textContent = username;
            const input = $('tempPwValue');
            input.value = password;
            $('tempPwCopyNote').textContent = '';

            const modalEl = $('tempPwModal');
            const modal = bootstrap.Modal.getOrCreateInstance(modalEl);

            const copy = $('tempPwCopy');
            const onCopy = async () => {
                input.select();
                let done = false;
                // The clipboard API only exists on HTTPS or localhost; a LAN http:// address needs the old way.
                if (navigator.clipboard && window.isSecureContext) {
                    try { await navigator.clipboard.writeText(password); done = true; } catch (e) { /* fall through */ }
                }
                if (!done) {
                    try { done = document.execCommand('copy'); } catch (e) { done = false; }
                }
                $('tempPwCopyNote').textContent = done ? 'Copied.' : 'Couldn\'t copy automatically. Select the text and copy it by hand.';
            };
            const onFocus = () => input.select();
            const doneBtn = $('tempPwDone');
            const onDone = () => {
                input.value = ''; // don't leave it sitting in the page
                copy.removeEventListener('click', onCopy);
                input.removeEventListener('focus', onFocus);
                doneBtn.removeEventListener('click', onDone);
                modal.hide();
                resolve();
            };
            copy.addEventListener('click', onCopy);
            input.addEventListener('focus', onFocus);
            doneBtn.addEventListener('click', onDone);
            modal.show();
        });
    }

    // Short messages that survive a page reload (shown once at the top of the next page).
    function flashThenGo(message, url) {
        try { sessionStorage.setItem('userFlash', message); } catch (e) { /* storage blocked: skip the message */ }
        dirty = false;
        if (url) window.location.href = url; else window.location.reload();
    }

    let dirty = false;
    window.addEventListener('beforeunload', (e) => {
        if (dirty) { e.preventDefault(); e.returnValue = ''; }
    });

    // ======================================================================= CREATE
    if (P.mode === 'create') {
        const form = $('createForm');
        const own = $('ownPassword');
        document.querySelectorAll('input[name="pwMode"]').forEach((r) => {
            r.addEventListener('change', () => {
                const useOwn = $('pwOwn').checked;
                own.classList.toggle('d-none', !useOwn);
                if (useOwn) own.focus();
            });
        });

        form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const username = $('newUsername').value.trim();
            const generate = $('pwGenerate').checked;
            $('newUsername').classList.remove('is-invalid');

            const btn = $('createBtn');
            btn.disabled = true;
            try {
                const r = await callConfirmed('create', {
                    username: username,
                    role: $('newRole').value,
                    generate: generate,
                    password: generate ? '' : own.value,
                });
                if (!r) return;
                if (!r.ok) {
                    if (r.data.code === 'username_taken' || /Username/.test(r.data.error || '')) {
                        $('usernameError').textContent = r.data.error;
                        $('newUsername').classList.add('is-invalid');
                    } else {
                        reportError(r);
                    }
                    return;
                }
                if (r.data.temp_password) {
                    await showTempPassword(username, r.data.temp_password);
                }
                window.location.href = 'user.php?id=' + encodeURIComponent(r.data.id);
            } finally {
                btn.disabled = false;
            }
        });
        return;
    }

    // ========================================================================= EDIT
    try {
        const msg = sessionStorage.getItem('userFlash');
        if (msg) { sessionStorage.removeItem('userFlash'); showAlert('success', msg); }
    } catch (e) { /* ignore */ }

    // ---- account actions (available whenever the page shows the buttons)
    async function discardOk() {
        if (!dirty) return true;
        return confirmDialog({
            title: 'Unsaved changes',
            body: 'You have permission changes that haven\'t been saved. Continue and discard them?',
            okText: 'Discard and continue',
            danger: true,
        });
    }

    const toggleBtn = $('toggleActiveBtn');
    if (toggleBtn) {
        toggleBtn.addEventListener('click', async () => {
            const goingActive = !P.isActive;
            if (!(await discardOk())) return;
            if (!goingActive) {
                const yes = await confirmDialog({
                    title: 'Disable ' + P.username + '?',
                    body: 'They\'ll be signed out immediately and can\'t sign in again until you re-enable the account. Their permissions are kept.',
                    okText: 'Disable account',
                    danger: true,
                });
                if (!yes) return;
            }
            const r = await call('set_active', { id: P.id, version: P.version, active: goingActive });
            if (!r.ok) return reportError(r);
            flashThenGo(P.username + (goingActive ? ' was enabled.' : ' was disabled.'));
        });
    }

    const roleSelect = $('roleSelect');
    const roleBtn = $('roleBtn');
    if (roleSelect && roleBtn) {
        roleSelect.addEventListener('change', () => { roleBtn.disabled = roleSelect.value === P.role; });
        roleBtn.addEventListener('click', async () => {
            if (!(await discardOk())) return;
            const r = await callConfirmed('set_role', { id: P.id, version: P.version, role: roleSelect.value });
            if (!r) return;
            if (!r.ok) return reportError(r);
            flashThenGo(P.username + ' is now ' + (roleSelect.value === 'admin' ? 'an administrator.' : 'a regular user.'));
        });
    }

    const resetBtn = $('resetPwBtn');
    if (resetBtn) {
        resetBtn.addEventListener('click', async () => {
            const yes = await confirmDialog({
                title: 'Reset password for ' + P.username + '?',
                body: 'A new temporary password will be created and shown to you once. They\'ll be signed out everywhere and must choose a new password at next sign-in.',
                okText: 'Reset password',
                danger: true,
            });
            if (!yes) return;
            const r = await call('reset_password', { id: P.id });
            if (!r.ok) return reportError(r);
            await showTempPassword(P.username, r.data.temp_password);
            showAlert('success', 'Password reset. ' + P.username + ' was signed out everywhere.');
        });
    }

    const revokeBtn = $('revokeBtn');
    if (revokeBtn) {
        revokeBtn.addEventListener('click', async () => {
            const yes = await confirmDialog({
                title: 'Sign ' + P.username + ' out everywhere?',
                body: 'Every browser they\'re signed in on will be signed out on its next request. They can sign back in with their current password.',
                okText: 'Sign out everywhere',
            });
            if (!yes) return;
            const r = await call('revoke_sessions', { id: P.id });
            if (!r.ok) return reportError(r);
            showAlert('success', P.username + ' was signed out everywhere.');
        });
    }

    const deleteBtn = $('deleteBtn');
    if (deleteBtn) {
        const input = $('deleteConfirmInput');
        const ok = $('deleteOk');
        input.addEventListener('input', () => { ok.disabled = input.value !== P.username; });
        deleteBtn.addEventListener('click', async () => {
            if (!(await discardOk())) return;
            $('deleteName').textContent = P.username;
            input.value = '';
            ok.disabled = true;
            const note = $('deleteAppsNote');
            if (P.createdApps > 0) {
                note.textContent = P.username + ' created ' + P.createdApps + ' app' + (P.createdApps === 1 ? '' : 's') +
                    '. They stay, with the same visibility, but lose the "creator can always see it" rule.';
                note.classList.remove('d-none');
            } else {
                note.classList.add('d-none');
            }
            bootstrap.Modal.getOrCreateInstance($('deleteModal')).show();
        });
        ok.addEventListener('click', async () => {
            ok.disabled = true;
            const r = await call('delete', { id: P.id, confirm_username: input.value });
            if (!r.ok) {
                bootstrap.Modal.getOrCreateInstance($('deleteModal')).hide();
                return reportError(r);
            }
            dirty = false;
            window.location.href = 'users.php?deleted=' + encodeURIComponent(P.username);
        });
    }

    // Everything below is the access editor, which only exists for editable regular users.
    if (!P.editable) return;

    // ---- reading the form
    function readState() {
        const perms = Array.from(document.querySelectorAll('.perm-check'))
            .filter((c) => c.checked).map((c) => c.dataset.perm);
        const services = {};
        document.querySelectorAll('.svc-row').forEach((row) => {
            if (row.dataset.locked === '1') return;
            const picked = row.querySelector('input[type="radio"]:checked');
            services[row.dataset.service] = picked ? picked.value : 'none';
        });
        const apps = Array.from(document.querySelectorAll('.app-check'))
            .filter((c) => c.checked).map((c) => parseInt(c.dataset.app, 10));
        return { perms: perms, services: services, apps: apps };
    }

    function fingerprint(s) {
        const svc = {};
        Object.keys(s.services).sort().forEach((k) => { if (s.services[k] !== 'none') svc[k] = s.services[k]; });
        return JSON.stringify([s.perms.slice().sort(), svc, s.apps.slice().sort((a, b) => a - b)]);
    }

    let baseline = fingerprint(readState());

    // ---- the live "what can they do" panel
    // [wording when granted, wording when not granted]
    const PHRASES = {
        view_overview:        ['See CPU, memory, disk and temperature', 'See the system overview'],
        view_services:        ['See every service that isn\'t admin-only', 'See all services (only the ones listed individually)'],
        view_service_details: ['Read service details and recent log lines', 'Read service details and logs'],
        view_apache:          ['Open the Apache status page', 'Open the Apache status page'],
        view_phpinfo:         ['Open the PHP info page (shows file paths and settings)', 'Open the PHP info page'],
        services_control:     ['Start, stop and restart every service that isn\'t admin-only', 'Start, stop or restart all services (only the ones listed individually)'],
        services_manage:      ['Add, remove and rename managed services', 'Change which services are managed'],
        apps_add:             ['Add new apps (they start hidden)', 'Add new apps'],
        apps_edit:            ['Edit and reorder apps they can see', 'Edit or reorder apps'],
        apps_delete:          ['Delete apps they can see', 'Delete apps'],
        apps_set_visibility:  ['Choose who can see an app', 'Change who can see an app'],
        power_reboot:         ['Restart the server', 'Restart the server'],
        power_shutdown:       ['Shut the server down (it can\'t be turned back on remotely)', 'Shut the server down'],
        view_audit:           ['Read the audit log', 'Read the audit log'],
    };

    function line(icon, iconClass, text) {
        const li = el('li', 'd-flex gap-2 mb-1');
        li.appendChild(el('i', 'bi ' + icon + ' ' + iconClass + ' flex-shrink-0'));
        li.appendChild(el('span', '', text));
        return li;
    }

    function renderEffective() {
        const s = readState();
        const can = $('effCan');
        const cannot = $('effCannot');
        can.replaceChildren();
        cannot.replaceChildren();
        const risky = {};
        P.permissions.forEach((p) => { risky[p.key] = (p.risk === 'high' || p.risk === 'critical'); });

        P.permissions.forEach((p) => {
            const phrase = PHRASES[p.key] || [p.label, p.label];
            if (s.perms.indexOf(p.key) !== -1) {
                can.appendChild(risky[p.key]
                    ? line('bi-exclamation-triangle-fill', 'text-warning', phrase[0])
                    : line('bi-check-circle-fill', 'text-success', phrase[0]));
            } else {
                cannot.appendChild(line('bi-x-circle', 'text-secondary', phrase[1]));
            }
        });

        const viewAll = s.perms.indexOf('view_services') !== -1;
        const controlAll = s.perms.indexOf('services_control') !== -1;
        P.services.forEach((svc) => {
            if (svc.adminOnly) return;
            const level = s.services[svc.service] || 'none';
            if (level === 'control' && !controlAll) {
                can.appendChild(line('bi-exclamation-triangle-fill', 'text-warning', 'Start, stop and restart ' + svc.label));
            } else if (level === 'view' && !viewAll && !controlAll) {
                can.appendChild(line('bi-check-circle-fill', 'text-success', 'See ' + svc.label + ' (view only)'));
            }
        });

        P.apps.forEach((app) => {
            if (s.apps.indexOf(app.id) !== -1) {
                can.appendChild(line('bi-check-circle-fill', 'text-success', 'See the shared app "' + app.name + '"'));
            }
        });

        can.appendChild(line('bi-check-circle-fill', 'text-success', 'See apps set to Public or Signed-in, and apps they create themselves'));
        cannot.appendChild(line('bi-x-circle', 'text-secondary', 'See apps set to Hidden (except ones they create)'));

        const locked = P.services.filter((x) => x.adminOnly).map((x) => x.label);
        if (locked.length) {
            cannot.appendChild(line('bi-x-circle', 'text-secondary', 'See or control admin-only services (' + locked.join(', ') + ')'));
        }
        cannot.appendChild(line('bi-x-circle', 'text-secondary', 'Manage users or change anyone\'s permissions'));

        dirty = fingerprint(s) !== baseline;
    }

    document.querySelectorAll('.perm-check, .app-check, .svc-row input[type="radio"]').forEach((i) => {
        i.addEventListener('change', renderEffective);
    });

    document.querySelectorAll('.preset-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            const preset = P.presets.find((x) => x.key === btn.dataset.preset);
            if (!preset) return;
            document.querySelectorAll('.perm-check').forEach((c) => {
                c.checked = preset.permissions.indexOf(c.dataset.perm) !== -1;
            });
            renderEffective();
        });
    });
    $('clearPerms').addEventListener('click', () => {
        document.querySelectorAll('.perm-check').forEach((c) => { c.checked = false; });
        renderEffective();
    });

    // ---- saving
    async function save() {
        const s = readState();
        const buttons = document.querySelectorAll('.save-access-btn');
        buttons.forEach((b) => { b.disabled = true; });
        try {
            const r = await callConfirmed('save_access', {
                id: P.id,
                version: P.version,
                permissions: s.perms,
                services: s.services,
                apps: s.apps,
            });
            if (!r) return; // they declined the confirmation
            if (!r.ok) return reportError(r);
            P.version = r.data.version;
            baseline = fingerprint(s);
            dirty = false;
            showAlert('success', r.data.changed
                ? 'Saved. The changes apply to ' + P.username + '\'s next request; they don\'t need to sign in again.'
                : 'There was nothing to change.');
        } finally {
            buttons.forEach((b) => { b.disabled = false; });
        }
    }
    document.querySelectorAll('.save-access-btn').forEach((b) => b.addEventListener('click', save));

    renderEffective();
    dirty = false;
})();
