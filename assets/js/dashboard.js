/* Pi Dashboard client logic
 * Handles: live system stats polling, service start/stop, and app CRUD.
 * Each section no-ops gracefully if its DOM elements aren't on the page.
 */
(function () {
    'use strict';

    const STATS_INTERVAL_MS = 1000;
    const SERVICES_INTERVAL_MS = 10000;
    const CONNECTION_INTERVAL_MS = 5000;

    function jsonFetch(url, options = {}) {
        options.headers = Object.assign({}, options.headers, {
            'Content-Type': 'application/json',
            'X-CSRF-Token': typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : '',
        });
        return fetch(url, options).then(async (res) => {
            const data = await res.json().catch(() => ({}));
            // Session ended (expired, signed out elsewhere, or account disabled): go sign in again.
            if (res.status === 401) {
                window.location.href = 'login.php';
                throw new Error('Your session has ended. Redirecting to sign in…');
            }
            if (res.status === 403 && data.code === 'password_change_required') {
                window.location.href = 'account.php?force=1';
                throw new Error('You need to change your password first.');
            }
            if (!res.ok) throw new Error(data.error || `Request failed (${res.status})`);
            return data;
        });
    }

    // ---------------------------------------------------------------
    // Connection indicator (nav bar) — independent heartbeat so it
    // reflects real connectivity on every page, not just the dashboard.
    // ---------------------------------------------------------------
    function setConnectionState(state) {
        const dot = document.getElementById('connectionDot');
        const text = document.getElementById('connectionText');
        if (!dot || !text) return;
        dot.classList.remove('connecting', 'offline');
        if (state === 'online') {
            text.textContent = 'Connected';
        } else if (state === 'offline') {
            dot.classList.add('offline');
            text.textContent = 'Disconnected';
        } else {
            dot.classList.add('connecting');
            text.textContent = 'Connecting…';
        }
    }

    function checkConnection() {
        if (!document.getElementById('connectionDot')) return;
        const controller = new AbortController();
        const timeoutId = setTimeout(() => controller.abort(), 6000);
        fetch('api/ping.php', {
            signal: controller.signal,
            credentials: 'same-origin',
            headers: { 'X-CSRF-Token': typeof CSRF_TOKEN !== 'undefined' ? CSRF_TOKEN : '' },
        })
            .then(async (res) => {
                if (res.ok) {
                    setConnectionState('online');
                } else if (res.status === 401) {
                    window.location.href = 'login.php';
                } else {
                    const body = await res.text().catch(() => '');
                    console.warn(`[Pi Dashboard] Connection check got HTTP ${res.status} from api/ping.php:`, body);
                    setConnectionState('offline');
                }
            })
            .catch((err) => {
                console.warn('[Pi Dashboard] Connection check failed:', err.name, err.message);
                setConnectionState('offline');
            })
            .finally(() => clearTimeout(timeoutId));
    }

    if (document.getElementById('connectionDot')) {
        checkConnection();
        setInterval(checkConnection, CONNECTION_INTERVAL_MS);
    }

    // ---------------------------------------------------------------
    // System stats
    // ---------------------------------------------------------------
    function fmtBytesMB(mb) {
        if (mb == null) return '—';
        if (mb >= 1024) return (mb / 1024).toFixed(1) + ' GB';
        return Math.round(mb) + ' MB';
    }

    function renderStats(data) {
        const el = (id) => document.getElementById(id);

        if (el('hostnameHeading')) el('hostnameHeading').textContent = data.hostname || 'System Overview';
        if (el('uptimeLine')) el('uptimeLine').textContent = data.uptime?.human ? `Uptime: ${data.uptime.human}` : '';
        if (el('lastUpdated')) el('lastUpdated').textContent = 'Updated ' + new Date(data.timestamp * 1000).toLocaleTimeString();

        if (el('cpuValue')) {
            const cpu = data.cpu_percent;
            el('cpuValue').textContent = cpu != null ? cpu.toFixed(1) + '%' : '—';
            if (el('cpuBar')) el('cpuBar').style.width = (cpu ?? 0) + '%';
        }
        if (el('loadAvgLine') && data.load_avg) {
            el('loadAvgLine').textContent = 'Load: ' + data.load_avg.map(n => n.toFixed(2)).join(' / ');
        }

        if (el('memValue') && data.memory) {
            el('memValue').textContent = data.memory.percent != null ? data.memory.percent.toFixed(1) + '%' : '—';
            if (el('memBar')) el('memBar').style.width = (data.memory.percent ?? 0) + '%';
            if (el('memDetailLine')) {
                el('memDetailLine').textContent = `${fmtBytesMB(data.memory.used_mb)} / ${fmtBytesMB(data.memory.total_mb)}`;
            }
        }

        if (el('diskValue') && data.disk) {
            el('diskValue').textContent = data.disk.percent != null ? data.disk.percent.toFixed(1) + '%' : '—';
            if (el('diskBar')) el('diskBar').style.width = (data.disk.percent ?? 0) + '%';
            if (el('diskDetailLine') && data.disk.used_gb != null) {
                el('diskDetailLine').textContent = `${data.disk.used_gb} GB / ${data.disk.total_gb} GB`;
            }
        }

        if (el('tempValue')) {
            const t = data.temperature;
            el('tempValue').textContent = t != null ? t.toFixed(1) + '°C' : '—';
            if (el('tempStatusLine')) {
                let status = 'Normal', cls = 'text-success';
                if (t != null) {
                    if (t >= 80) { status = 'Throttling risk'; cls = 'text-danger'; }
                    else if (t >= 65) { status = 'Warm'; cls = 'text-warning'; }
                }
                el('tempStatusLine').innerHTML = `<span class="${cls}">${status}</span>`;
            }
        }
    }

    function pollStats() {
        if (!document.getElementById('cpuValue')) return; // not on this page
        jsonFetch('api/stats.php')
            .then(renderStats)
            .catch(() => {
                const badge = document.getElementById('lastUpdated');
                if (badge) badge.textContent = 'Connection lost — retrying…';
            });
    }

    if (document.getElementById('cpuValue')) {
        pollStats();
        setInterval(pollStats, STATS_INTERVAL_MS);
    }

    // ---------------------------------------------------------------
    // Apache status (mod_status)
    // ---------------------------------------------------------------
    const APACHE_INTERVAL_MS = 1000;
    const SCOREBOARD_LABELS = {
        '_': 'Waiting for connection',
        'S': 'Starting up',
        'R': 'Reading request',
        'W': 'Sending reply',
        'K': 'Keepalive (read)',
        'D': 'DNS lookup',
        'C': 'Closing connection',
        'L': 'Logging',
        'G': 'Gracefully finishing',
        'I': 'Idle cleanup',
        '.': 'Open slot',
    };
    const SCOREBOARD_COLORS = {
        '_': '#3ddc84',
        'S': '#4f8cff',
        'R': '#4f8cff',
        'W': '#4f8cff',
        'K': '#3ddc84',
        'D': '#e0a63c',
        'C': '#e0a63c',
        'L': '#e0a63c',
        'G': '#6c757d',
        'I': '#6c757d',
        '.': '#2a2f38',
    };

    function fmtBytesPerSec(bytes) {
        if (bytes == null) return '—';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB/s';
        if (bytes >= 1024) return (bytes / 1024).toFixed(1) + ' KB/s';
        return Math.round(bytes) + ' B/s';
    }

    function renderApacheStatus(data) {
        const el = (id) => document.getElementById(id);

        if (el('apacheLastUpdated')) el('apacheLastUpdated').textContent = 'Updated ' + new Date().toLocaleTimeString();
        if (el('apacheUptimeLine')) el('apacheUptimeLine').textContent = data.uptime_human ? `Uptime: ${data.uptime_human}` : '';

        if (el('apacheReqPerSec')) {
            el('apacheReqPerSec').textContent = data.req_per_sec != null ? data.req_per_sec.toFixed(2) : '—';
        }
        if (el('apacheTotalReqLine') && data.total_accesses != null) {
            el('apacheTotalReqLine').textContent = `${data.total_accesses.toLocaleString()} total requests`;
        }

        if (el('apacheThroughput')) el('apacheThroughput').textContent = fmtBytesPerSec(data.bytes_per_sec);
        if (el('apacheBytesPerReqLine') && data.bytes_per_req != null) {
            el('apacheBytesPerReqLine').textContent = `${(data.bytes_per_req / 1024).toFixed(1)} KB avg / request`;
        }

        if (el('apacheCpuLoad')) {
            el('apacheCpuLoad').textContent = data.cpu_load != null ? data.cpu_load.toFixed(2) + '%' : '—';
        }

        if (el('apacheWorkers')) {
            const busy = data.busy_workers ?? 0;
            const idle = data.idle_workers ?? 0;
            el('apacheWorkers').textContent = (busy + idle) || '—';
            if (el('apacheWorkersDetail')) el('apacheWorkersDetail').textContent = `${busy} busy / ${idle} idle`;
        }

        const grid = el('scoreboardGrid');
        if (grid && data.scoreboard) {
            grid.innerHTML = data.scoreboard.split('').map((ch) => {
                const color = SCOREBOARD_COLORS[ch] || '#2a2f38';
                const label = SCOREBOARD_LABELS[ch] || 'Unknown';
                return `<span class="scoreboard-cell" style="background-color:${color}" title="${label}"></span>`;
            }).join('');
        }

        const legend = el('scoreboardLegend');
        if (legend && data.scoreboard_counts) {
            legend.innerHTML = Object.entries(data.scoreboard_counts)
                .filter(([, count]) => count > 0)
                .map(([ch, count]) => {
                    const color = SCOREBOARD_COLORS[ch] || '#2a2f38';
                    const label = SCOREBOARD_LABELS[ch] || ch;
                    return `<span><span class="legend-dot" style="background-color:${color}"></span>${label}: ${count}</span>`;
                }).join('');
        }
    }

    function pollApacheStatus() {
        if (!document.getElementById('apacheReqPerSec')) return;
        jsonFetch('api/apache_status.php')
            .then((data) => {
                document.getElementById('apacheError')?.classList.add('d-none');
                document.getElementById('apacheStatsRow')?.classList.remove('d-none');
                renderApacheStatus(data);
            })
            .catch((err) => {
                const errEl = document.getElementById('apacheError');
                if (errEl) {
                    errEl.textContent = err.message;
                    errEl.classList.remove('d-none');
                }
            });
    }

    if (document.getElementById('apacheReqPerSec')) {
        pollApacheStatus();
        setInterval(pollApacheStatus, APACHE_INTERVAL_MS);
    }

    // ---------------------------------------------------------------
    // Services — managed list (start/stop, rename, remove)
    // ---------------------------------------------------------------
    // What this person may do with services (set by services.php / index.php). The server enforces
    // all of it regardless; this only decides which buttons are drawn.
    const SCAPS = Object.assign({ manage: false, details: false, admin: false }, window.SERVICE_CAPS || {});

    // What stopping each well-known service would cost. Shown before stopping anything marked admin-only.
    const STOP_WARNINGS = {
        'apache2': 'Stopping Apache takes this dashboard offline. You would have to start it again from the server itself (for example over SSH).',
        'nginx': 'Stopping the web server takes this dashboard offline. You would have to start it again from the server itself (for example over SSH).',
        'mariadb': 'Stopping the database means nobody can sign in to this dashboard, and anything else that uses it stops working too.',
        'mysql': 'Stopping the database means nobody can sign in to this dashboard, and anything else that uses it stops working too.',
        'ssh': 'Stopping SSH ends remote terminal access to this server.',
        'sshd': 'Stopping SSH ends remote terminal access to this server.',
        'tailscaled': 'Stopping Tailscale cuts any access to this server that goes through your tailnet.',
        'pihole-FTL': 'Stopping Pi-hole stops DNS and ad blocking for every device that uses it.',
        'ttyd': 'Stopping the web terminal closes it for everyone who is using it.',
    };
    function stopWarning(service, label) {
        const why = STOP_WARNINGS[service] ||
            'This service is marked admin-only because stopping it can disrupt the server or the network.';
        return `Stop "${label}"?\n\n${why}`;
    }

    function serviceRowHTML(svc, compact) {
        const dotClass = svc.active ? 'active' : (svc.state === 'unknown' ? 'unknown' : 'inactive');
        const stateLabel = svc.active ? 'Running' : (svc.state === 'unknown' ? 'Unknown' : 'Stopped');
        const btnLabel = svc.active ? 'Stop' : 'Start';
        const btnClass = svc.active ? 'btn-outline-danger' : 'btn-outline-success';
        const adminOnly = svc.admin_only === true;   // only admins are ever sent this
        const wrapOpen = compact ? '' : '<div class="col-md-6 col-xl-4">';
        const wrapClose = compact ? '' : '</div>';

        // Start/Stop only if this person can control this service (view-only people just see its state).
        const toggleBtn = svc.can_control ? `
            <button class="btn btn-sm ${btnClass} toggle-service-btn" data-service="${svc.service}" data-label="${escAttr(svc.label)}" data-admin-only="${adminOnly ? 1 : 0}" data-action="${svc.active ? 'stop' : 'start'}">
                ${btnLabel}
            </button>` : '';
        const detailsBtn = SCAPS.details ? `
            <button class="btn btn-sm btn-outline-secondary details-service-btn" data-service="${svc.service}" data-label="${escAttr(svc.label)}" title="Details">
                <i class="bi bi-info-lg"></i>
            </button>` : '';
        // Admins and the owner: the admin-only lock, and who has access.
        const adminBtns = (!compact && SCAPS.admin) ? `
            <button class="btn btn-sm btn-outline-secondary toggle-admin-only-btn" data-service="${svc.service}" data-label="${escAttr(svc.label)}" data-admin-only="${adminOnly ? 1 : 0}"
                    title="${adminOnly ? 'Admin-only. Click to let regular users use it' : 'Click to make this admin-only'}">
                <i class="bi ${adminOnly ? 'bi-lock-fill text-warning' : 'bi-unlock'}"></i>
            </button>
            <button class="btn btn-sm btn-outline-secondary service-access-btn" data-service="${svc.service}" data-label="${escAttr(svc.label)}" title="Who has access">
                <i class="bi bi-people"></i>
            </button>` : '';
        const manageBtns = (!compact && SCAPS.manage) ? `
            <button class="btn btn-sm btn-outline-secondary rename-service-btn" data-service="${svc.service}" data-label="${escAttr(svc.label)}" title="Rename">
                <i class="bi bi-pencil"></i>
            </button>
            <button class="btn btn-sm btn-outline-secondary remove-service-btn" data-service="${svc.service}" title="Remove from managed list">
                <i class="bi bi-x-lg"></i>
            </button>` : '';
        // On the compact dashboard list the lock button isn't drawn, so show the state as a small mark instead.
        const lockMark = (compact && adminOnly)
            ? ' <i class="bi bi-lock-fill text-warning" title="Admin-only: regular users can\'t see or control this"></i>' : '';
        return `${wrapOpen}
            <div class="service-row" data-service="${svc.service}">
                <div>
                    <div class="service-name"><span class="status-dot ${dotClass}"></span>${escHTML(svc.label)}${lockMark}</div>
                    <div class="text-secondary small">${stateLabel}${svc.enabled ? ' · enabled at boot' : ''}</div>
                </div>
                <div class="d-flex align-items-center gap-1 flex-wrap justify-content-end">
                    ${toggleBtn}
                    ${detailsBtn}
                    ${adminBtns}
                    ${manageBtns}
                </div>
            </div>
        ${wrapClose}`;
    }

    function escHTML(str) {
        const d = document.createElement('div');
        d.textContent = str ?? '';
        return d.innerHTML;
    }
    function escAttr(str) {
        return (str ?? '').replace(/"/g, '&quot;');
    }

    function loadServices() {
        const previewEl = document.getElementById('servicesPreview');
        const fullEl = document.getElementById('servicesList');
        if (!previewEl && !fullEl) return;

        jsonFetch('api/services.php')
            .then(({ services }) => {
                if (previewEl) {
                    previewEl.innerHTML = services.map(s => serviceRowHTML(s, true)).join('') ||
                        '<div class="text-secondary small">No services managed yet. Add some from the Services page.</div>';
                }
                if (fullEl) {
                    fullEl.innerHTML = services.map(s => serviceRowHTML(s, false)).join('') ||
                        '<div class="col-12 text-secondary small">No services managed yet — turn some on from the Discover Services panel below.</div>';
                }
            })
            .catch((err) => {
                const msg = `<div class="text-danger small">${err.message}</div>`;
                if (previewEl) previewEl.innerHTML = msg;
                if (fullEl) fullEl.innerHTML = `<div class="col-12">${msg}</div>`;
            });
    }

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.toggle-service-btn');
        if (!btn) return;
        const service = btn.dataset.service;
        const action = btn.dataset.action;
        // Admin-only services are the ones that hurt when they stop: say how, and let them back out.
        if (action === 'stop' && btn.dataset.adminOnly === '1' &&
            !confirm(stopWarning(service, btn.dataset.label || service))) return;
        btn.disabled = true;
        btn.textContent = '…';
        jsonFetch('api/services.php', { method: 'POST', body: JSON.stringify({ service, action }) })
            .then(() => loadServices())
            .catch((err) => {
                alert('Could not update service: ' + err.message);
                loadServices();
            });
    });

    document.addEventListener('click', function (e) {
        const lockBtn = e.target.closest('.toggle-admin-only-btn');
        if (lockBtn) {
            const service = lockBtn.dataset.service;
            const lockIt = lockBtn.dataset.adminOnly !== '1';
            // Locking only ever removes access, so it needs no question. Unlocking adds access, so it does.
            if (!lockIt && !confirm(`Let regular users use "${lockBtn.dataset.label}"?\n\nAnyone who has been given access to it, or to all services, will be able to see it and control it.`)) return;
            lockBtn.disabled = true;
            jsonFetch('api/discover_services.php', {
                method: 'POST',
                body: JSON.stringify({ service, action: 'set_admin_only', admin_only: lockIt }),
            }).then(() => loadServices())
              .catch((err) => { alert('Could not change this: ' + err.message); loadServices(); });
            return;
        }

        const renameBtn = e.target.closest('.rename-service-btn');
        if (renameBtn) {
            const service = renameBtn.dataset.service;
            const current = renameBtn.dataset.label;
            const next = prompt('Display name for this service:', current);
            if (next && next.trim() && next.trim() !== current) {
                jsonFetch('api/discover_services.php', {
                    method: 'POST',
                    body: JSON.stringify({ service, action: 'rename', label: next.trim() }),
                }).then(() => { loadServices(); loadDiscoverList(); })
                  .catch((err) => alert('Could not rename: ' + err.message));
            }
            return;
        }

        const removeBtn = e.target.closest('.remove-service-btn');
        if (removeBtn) {
            const service = removeBtn.dataset.service;
            if (!confirm('Remove this service from your managed list? It will keep running as-is; this only removes it from the dashboard.')) return;
            jsonFetch('api/discover_services.php', {
                method: 'POST',
                body: JSON.stringify({ service, action: 'unmanage' }),
            }).then(() => { loadServices(); loadDiscoverList(); })
              .catch((err) => alert('Could not remove: ' + err.message));
        }
    });

    const refreshBtn = document.getElementById('refreshServices');
    if (refreshBtn) refreshBtn.addEventListener('click', () => { loadServices(); loadDiscoverList(); });

    if (document.getElementById('servicesPreview') || document.getElementById('servicesList')) {
        loadServices();
        setInterval(loadServices, SERVICES_INTERVAL_MS);
    }

    // ---------------------------------------------------------------
    // Service details modal (status, uptime, memory, logs, start/stop/restart)
    // ---------------------------------------------------------------
    const detailsModalEl = document.getElementById('serviceDetailsModal');
    if (detailsModalEl) {
        const detailsModal = new bootstrap.Modal(detailsModalEl);
        let currentDetailsService = null;
        let currentDetailsAdminOnly = false;
        let detailsRefreshTimer = null;

        function loadServiceDetails(service) {
            const loadingEl = document.getElementById('detailsLoading');
            const contentEl = document.getElementById('detailsContent');
            const errorEl = document.getElementById('detailsError');

            jsonFetch(`api/service_details.php?service=${encodeURIComponent(service)}`)
                .then((d) => {
                    loadingEl.classList.add('d-none');
                    errorEl.classList.add('d-none');
                    contentEl.classList.remove('d-none');

                    const dot = document.getElementById('detailsStatusDot');
                    dot.classList.remove('active', 'inactive', 'unknown');
                    dot.classList.add(d.active ? 'active' : (d.active_state === 'unknown' ? 'unknown' : 'inactive'));

                    document.getElementById('detailsStatus').textContent =
                        d.active ? 'Running' : (d.sub_state || d.active_state || 'Stopped');
                    document.getElementById('detailsUptime').textContent = d.active ? (d.uptime_human || '—') : '—';
                    document.getElementById('detailsMemory').textContent = d.memory_mb != null ? `${d.memory_mb} MB` : '—';
                    document.getElementById('detailsPid').textContent = d.main_pid != null ? d.main_pid : '—';

                    // Start/Stop/Restart only if this person may control this service.
                    document.getElementById('detailsStartBtn').classList.toggle('d-none', d.active || !d.can_control);
                    document.getElementById('detailsStopBtn').classList.toggle('d-none', !d.active || !d.can_control);
                    document.getElementById('detailsRestartBtn').classList.toggle('d-none', !d.can_control);
                    currentDetailsAdminOnly = !!d.admin_only;

                    const logsEl = document.getElementById('detailsLogs');
                    if (!d.logs_accessible) {
                        logsEl.textContent = "Can't read logs — the web server user needs journal access. See README.md.";
                    } else if (!d.logs || !d.logs.length) {
                        logsEl.textContent = 'No recent log entries.';
                    } else {
                        logsEl.textContent = d.logs.join('\n');
                        logsEl.scrollTop = logsEl.scrollHeight;
                    }
                })
                .catch((err) => {
                    loadingEl.classList.add('d-none');
                    contentEl.classList.add('d-none');
                    errorEl.textContent = err.message;
                    errorEl.classList.remove('d-none');
                });
        }

        document.addEventListener('click', function (e) {
            const detailsBtn = e.target.closest('.details-service-btn');
            if (!detailsBtn) return;
            currentDetailsService = detailsBtn.dataset.service;
            document.getElementById('detailsModalLabel').textContent = detailsBtn.dataset.label;
            document.getElementById('detailsLoading').classList.remove('d-none');
            document.getElementById('detailsContent').classList.add('d-none');
            document.getElementById('detailsError').classList.add('d-none');
            detailsModal.show();
            loadServiceDetails(currentDetailsService);
            clearInterval(detailsRefreshTimer);
            detailsRefreshTimer = setInterval(() => {
                if (currentDetailsService) loadServiceDetails(currentDetailsService);
            }, 5000);
        });

        detailsModalEl.addEventListener('hidden.bs.modal', () => {
            clearInterval(detailsRefreshTimer);
            currentDetailsService = null;
        });

        ['detailsStartBtn', 'detailsStopBtn', 'detailsRestartBtn'].forEach((id) => {
            document.getElementById(id).addEventListener('click', function () {
                if (!currentDetailsService) return;
                const action = this.dataset.action;
                if (action === 'stop' && currentDetailsAdminOnly &&
                    !confirm(stopWarning(currentDetailsService, document.getElementById('detailsModalLabel').textContent))) return;
                this.disabled = true;
                jsonFetch('api/services.php', {
                    method: 'POST',
                    body: JSON.stringify({ service: currentDetailsService, action }),
                })
                    .then(() => {
                        loadServiceDetails(currentDetailsService);
                        loadServices();
                    })
                    .catch((err) => alert('Could not update service: ' + err.message))
                    .finally(() => { this.disabled = false; });
            });
        });
    }

    // ---------------------------------------------------------------
    // Services — who has access (read-only; people are edited from their own page)
    // ---------------------------------------------------------------
    const accessModalEl = document.getElementById('serviceAccessModal');
    if (accessModalEl) {
        const accessModal = new bootstrap.Modal(accessModalEl);
        const accessBody = document.getElementById('serviceAccessBody');

        function accessLine(text, className) {
            const p = document.createElement('p');
            p.className = className || 'mb-2';
            p.textContent = text;
            return p;
        }

        function accessGroup(title, people) {
            const wrap = document.createElement('div');
            wrap.className = 'mb-3';
            const h = document.createElement('div');
            h.className = 'text-secondary text-uppercase mb-1';
            h.style.fontSize = '0.7rem';
            h.textContent = title;
            wrap.appendChild(h);
            people.forEach((person) => {
                const row = document.createElement('div');
                row.className = 'd-flex justify-content-between align-items-center py-1 border-bottom';
                const link = document.createElement('a');
                link.href = 'user.php?id=' + encodeURIComponent(person.id);
                link.textContent = person.username + (person.active ? '' : ' (disabled)');
                row.appendChild(link);
                if (person.level) {
                    const badge = document.createElement('span');
                    badge.className = 'badge ' + (person.level === 'control' ? 'bg-warning text-dark' : 'bg-secondary');
                    badge.textContent = person.level === 'control' ? 'Control' : 'View';
                    row.appendChild(badge);
                }
                wrap.appendChild(row);
            });
            return wrap;
        }

        function renderAccess(d) {
            accessBody.replaceChildren();
            accessBody.appendChild(accessLine('Administrators and the owner can always see and control every service.', 'mb-3 text-secondary'));
            if (d.admin_only) {
                accessBody.appendChild(accessLine('This service is admin-only, so regular users can\'t see or control it, whatever they\'ve been granted.', 'alert alert-warning py-2'));
                return;
            }
            if (d.control_all.length) accessBody.appendChild(accessGroup('Can see and control every service', d.control_all));
            if (d.view_all.length) accessBody.appendChild(accessGroup('Can see every service (not control)', d.view_all));
            if (d.specific.length) accessBody.appendChild(accessGroup('Given this service on its own', d.specific));
            if (!d.control_all.length && !d.view_all.length && !d.specific.length) {
                accessBody.appendChild(accessLine('No regular users have access to this service yet.'));
            }
            accessBody.appendChild(accessLine('Change anyone\'s access from their own page (Users → their name).', 'text-secondary mb-0'));
        }

        document.addEventListener('click', function (e) {
            const btn = e.target.closest('.service-access-btn');
            if (!btn) return;
            document.getElementById('serviceAccessTitle').textContent = 'Who can use ' + btn.dataset.label;
            accessBody.replaceChildren(accessLine('Loading…', 'text-secondary'));
            accessModal.show();
            jsonFetch(`api/service_access.php?service=${encodeURIComponent(btn.dataset.service)}`)
                .then(renderAccess)
                .catch((err) => { accessBody.replaceChildren(accessLine(err.message, 'text-danger')); });
        });
    }

    // ---------------------------------------------------------------
    // Services — discovery panel (pulls every systemd service on the box)
    // ---------------------------------------------------------------
    let discoverCache = [];

    function discoverRowHTML(svc) {
        const dotClass = svc.active ? 'active' : 'inactive';
        const desc = svc.description ? escHTML(svc.description) : '<span class="text-secondary">No description</span>';
        return `<div class="service-row" data-discover-service="${svc.service}">
            <div class="min-w-0">
                <div class="service-name text-truncate"><span class="status-dot ${dotClass}"></span>${escHTML(svc.service)}</div>
                <div class="text-secondary small text-truncate">${desc}</div>
            </div>
            <div class="form-check form-switch mb-0 flex-shrink-0">
                <input class="form-check-input manage-service-toggle" type="checkbox" role="switch"
                       data-service="${svc.service}" ${svc.managed ? 'checked' : ''} style="cursor:pointer;">
            </div>
        </div>`;
    }

    function renderDiscoverList(filterText) {
        const el = document.getElementById('discoverList');
        if (!el) return;
        const term = (filterText || '').toLowerCase().trim();
        const filtered = term
            ? discoverCache.filter(s => s.service.toLowerCase().includes(term) || s.description.toLowerCase().includes(term))
            : discoverCache;
        el.innerHTML = filtered.slice(0, 200).map(discoverRowHTML).join('') ||
            '<div class="text-secondary small">No matching services.</div>';
        if (filtered.length > 200) {
            el.insertAdjacentHTML('beforeend', `<div class="text-secondary small mt-1">${filtered.length - 200} more — refine your search.</div>`);
        }
    }

    function loadDiscoverList() {
        const el = document.getElementById('discoverList');
        if (!el) return;
        jsonFetch('api/discover_services.php')
            .then(({ services }) => {
                discoverCache = services;
                renderDiscoverList(document.getElementById('serviceSearch')?.value);
            })
            .catch((err) => {
                el.innerHTML = `<div class="text-danger small">${err.message}</div>`;
            });
    }

    const searchInput = document.getElementById('serviceSearch');
    if (searchInput) {
        searchInput.addEventListener('input', () => renderDiscoverList(searchInput.value));
    }

    document.addEventListener('change', function (e) {
        const toggle = e.target.closest('.manage-service-toggle');
        if (!toggle) return;
        const service = toggle.dataset.service;
        const action = toggle.checked ? 'manage' : 'unmanage';
        toggle.disabled = true;
        jsonFetch('api/discover_services.php', { method: 'POST', body: JSON.stringify({ service, action }) })
            .then(() => { loadServices(); loadDiscoverList(); })
            .catch((err) => {
                alert('Could not update: ' + err.message);
                toggle.checked = !toggle.checked;
            })
            .finally(() => { toggle.disabled = false; });
    });

    if (document.getElementById('discoverList')) {
        loadDiscoverList();
    }

    // ---------------------------------------------------------------
    // Apps
    // ---------------------------------------------------------------
    const ICON_CHOICES = [
        'bi-house-door-fill', 'bi-app', 'bi-globe', 'bi-camera-video-fill', 'bi-film',
        'bi-music-note-beamed', 'bi-cloud-fill', 'bi-hdd-network-fill', 'bi-shield-lock-fill',
        'bi-folder-fill', 'bi-download', 'bi-terminal-fill', 'bi-router-fill', 'bi-printer-fill',
        'bi-camera-fill', 'bi-chat-dots-fill', 'bi-calendar-event-fill', 'bi-journal-text',
        'bi-controller', 'bi-book-fill', 'bi-graph-up', 'bi-server', 'bi-wifi', 'bi-gear-fill',
        'bi-bell-fill', 'bi-envelope-fill', 'bi-lightning-fill', 'bi-database-fill', 'bi-code-slash',
    ];

    const iconSelect = document.getElementById('appIcon');
    if (iconSelect) {
        iconSelect.innerHTML = ICON_CHOICES.map(i => `<option value="${i}">${i.replace('bi-', '').replace(/-/g, ' ')}</option>`).join('');
    }

    // Lets a saved app URL contain a literal "{host}" placeholder, which gets
    // swapped for whatever hostname/IP the dashboard itself was loaded from.
    // This makes one saved app work correctly whether you're reaching the
    // dashboard via its LAN IP, a Tailscale IP, a hostname, etc. — instead of
    // baking in one fixed address that only works from one network.
    function resolveAppUrl(url) {
        return (url ?? '').replace(/\{host\}/g, window.location.hostname);
    }

    // What this person may do with apps (set by apps.php; the server enforces it regardless,
    // this only decides which buttons are drawn).
    const CAPS = Object.assign({ add: false, edit: false, delete: false, setVisibility: false }, window.APP_CAPS || {});

    // Only ever draw http(s) links. The server refuses anything else, but a stray old row
    // shouldn't be able to put a script link on the page.
    function safeHref(url) {
        const resolved = resolveAppUrl(url);
        return /^https?:\/\//i.test(resolved) ? resolved : '#';
    }

    // The small label on each tile for people who can change visibility.
    function visibilityBadgeHTML(app) {
        let icon = 'bi-eye-slash';
        let text = 'Hidden';
        let extra = '';
        if (app.visibility === 'public') {
            icon = 'bi-globe2'; text = 'Public'; extra = ' app-vis-public';
        } else if (app.visibility === 'signed_in') {
            icon = 'bi-person-check'; text = 'Signed-in';
        } else if (app.visibility === 'specific') {
            const n = (app.allowed_users || []).length;
            icon = 'bi-people';
            text = n ? `${n} ${n === 1 ? 'person' : 'people'}` : 'Nobody yet';
        }
        return `<div class="app-vis${extra}" title="Who can see this app"><i class="bi ${icon}"></i> ${escapeHTML(text)}</div>`;
    }

    function appTileHTML(app, editable) {
        // The pencil opens the editor, which is also where Delete lives, so it's shown if either is allowed.
        const editBtn = editable && (CAPS.edit || CAPS.delete)
            ? `<button class="app-edit-btn edit-app-btn" data-id="${app.id}" title="${CAPS.edit ? 'Edit' : 'Details'}"><i class="bi bi-pencil-fill"></i></button>`
            : '';
        const dragHandle = editable && CAPS.edit
            ? `<span class="app-drag-handle" title="Drag to reorder"><i class="bi bi-grip-vertical"></i></span>`
            : '';
        const badge = editable && CAPS.setVisibility ? visibilityBadgeHTML(app) : '';
        return `<div class="app-tile-wrapper" data-id="${app.id}">
            ${dragHandle}
            ${editBtn}
            <a class="app-tile" href="${escapeAttr(safeHref(app.url))}" target="_blank" rel="noopener">
                <div class="app-icon" style="background-color:${escapeAttr(app.color)}"><i class="bi ${escapeAttr(app.icon)}"></i></div>
                <div class="app-name">${escapeHTML(app.name)}</div>
                ${badge}
            </a>
        </div>`;
    }

    function escapeHTML(str) {
        const d = document.createElement('div');
        d.textContent = str ?? '';
        return d.innerHTML;
    }
    function escapeAttr(str) {
        return (str ?? '').replace(/"/g, '&quot;');
    }

    let appsCache = [];
    let usersCache = []; // regular users, for the "specific people" picker (only sent to people who can set visibility)
    let appsSortable = null;
    let reorderInFlight = false;

    function initAppsSortable() {
        const gridEl = document.getElementById('appsGrid');
        if (!gridEl || typeof Sortable === 'undefined' || appsSortable || !CAPS.edit) return;

        appsSortable = new Sortable(gridEl, {
            animation: 150,
            draggable: '.app-tile-wrapper',
            ghostClass: 'app-tile-ghost',
            filter: '.app-edit-btn',
            preventOnFilter: false,
            delay: 120,
            delayOnTouchOnly: true,
            touchStartThreshold: 5,
            onEnd: function () {
                if (reorderInFlight) return;
                const ids = Array.from(gridEl.querySelectorAll('.app-tile-wrapper')).map(el => el.dataset.id);
                if (!ids.length) return;
                reorderInFlight = true;
                jsonFetch('api/apps.php', { method: 'PUT', body: JSON.stringify({ reorder: ids }) })
                    .catch((err) => {
                        alert('Could not save the new order: ' + err.message);
                        loadApps(); // fall back to server's actual order
                    })
                    .finally(() => { reorderInFlight = false; });
            },
        });
    }

    function loadApps() {
        const previewEl = document.getElementById('appsPreview');
        const gridEl = document.getElementById('appsGrid');
        if (!previewEl && !gridEl) return;

        jsonFetch('api/apps.php')
            .then(({ apps, users }) => {
                appsCache = apps;
                usersCache = users || [];
                if (previewEl) {
                    const emptyMsg = previewEl.dataset.empty || 'No apps yet.';
                    previewEl.innerHTML = apps.map(a => appTileHTML(a, false)).join('') ||
                        `<div class="text-secondary small">${escapeHTML(emptyMsg)}</div>`;
                }
                if (gridEl) {
                    gridEl.innerHTML = apps.map(a => appTileHTML(a, true)).join('') ||
                        `<div class="text-secondary small">${CAPS.add
                            ? 'No apps yet. Click "Add App" to create your first shortcut.'
                            : 'No apps have been shared with you yet.'}</div>`;
                    initAppsSortable();
                }
            })
            .catch((err) => {
                const msg = `<div class="text-danger small">${err.message}</div>`;
                if (previewEl) previewEl.innerHTML = msg;
                if (gridEl) gridEl.innerHTML = msg;
            });
    }

    // Modal form (only present on apps.php)
    const appForm = document.getElementById('appForm');
    if (appForm) {
        const modalEl = document.getElementById('appModal');
        const modal = new bootstrap.Modal(modalEl);
        const nameInput = document.getElementById('appName');
        const pathInput = document.getElementById('appPath');
        const hasPortCheck = document.getElementById('appHasPort');
        const portWrapper = document.getElementById('appPortWrapper');
        const portInput = document.getElementById('appPort');
        const advancedToggle = document.getElementById('appAdvancedToggle');
        const advancedWrapper = document.getElementById('appAdvancedWrapper');
        const urlInput = document.getElementById('appUrl');
        const colorInput = document.getElementById('appColor');
        const idInput = document.getElementById('appId');
        const deleteBtn = document.getElementById('deleteAppBtn');
        const previewIcon = document.getElementById('previewIcon');
        const previewName = document.getElementById('previewName');
        const fieldsEl = document.getElementById('appFields');
        const saveBtn = document.getElementById('saveAppBtn');
        const hiddenNote = document.getElementById('hiddenNote');
        // Present only when this person may change visibility.
        const visSelect = document.getElementById('appVisibility');
        const visHelp = document.getElementById('visibilityHelp');
        const specificWrapper = document.getElementById('specificWrapper');
        const specificBox = document.getElementById('specificUsers');

        const VIS_HELP = {
            hidden: 'Only administrators and whoever created the app can see it.',
            specific: 'Only the people you choose below, plus administrators and whoever created it.',
            signed_in: 'Everyone with an account can see it once they sign in.',
            public: 'Anyone who can reach this dashboard will see this app\'s name and address without signing in. ' +
                    'This only controls the tile, not the app: the app\'s own login is what protects it.',
        };

        function renderSpecificUsers(selectedIds) {
            if (!specificBox) return;
            specificBox.replaceChildren();
            if (!usersCache.length) {
                const none = document.createElement('div');
                none.className = 'small text-secondary';
                none.textContent = 'There are no regular users to choose from yet.';
                specificBox.appendChild(none);
                return;
            }
            usersCache.forEach((u) => {
                const row = document.createElement('div');
                row.className = 'form-check';
                const box = document.createElement('input');
                box.type = 'checkbox';
                box.className = 'form-check-input specific-user';
                box.id = 'specificUser' + u.id;
                box.value = String(u.id);
                box.checked = selectedIds.indexOf(u.id) !== -1;
                const label = document.createElement('label');
                label.className = 'form-check-label';
                label.htmlFor = box.id;
                label.textContent = u.username + (u.active ? '' : ' (disabled)');
                row.appendChild(box);
                row.appendChild(label);
                specificBox.appendChild(row);
            });
        }

        function updateVisibilityUi() {
            if (!visSelect) return;
            visHelp.textContent = VIS_HELP[visSelect.value] || '';
            visHelp.classList.toggle('text-warning', visSelect.value === 'public');
            specificWrapper.classList.toggle('d-none', visSelect.value !== 'specific');
        }
        if (visSelect) visSelect.addEventListener('change', updateVisibilityUi);

        function setVisibilityFields(visibility, allowedIds) {
            if (!visSelect) return;
            visSelect.value = visibility || 'hidden';
            renderSpecificUsers(allowedIds || []);
            updateVisibilityUi();
        }

        function updatePreview() {
            previewIcon.innerHTML = `<i class="bi ${iconSelect.value}"></i>`;
            previewIcon.style.backgroundColor = colorInput.value;
            previewName.textContent = nameInput.value || 'App name';
        }
        [nameInput, iconSelect, colorInput].forEach(el => el.addEventListener('input', updatePreview));

        function updateFieldVisibility() {
            portWrapper.classList.toggle('d-none', !hasPortCheck.checked);
            const advanced = advancedToggle.checked;
            advancedWrapper.classList.toggle('d-none', !advanced);
            pathInput.closest('.mb-3').classList.toggle('d-none', advanced);
            hasPortCheck.closest('.form-check').classList.toggle('d-none', advanced);
            if (!advanced) portWrapper.classList.toggle('d-none', !hasPortCheck.checked);
        }
        hasPortCheck.addEventListener('change', updateFieldVisibility);
        advancedToggle.addEventListener('change', updateFieldVisibility);

        // Builds the final URL to save from the simple path/port fields.
        function buildSimpleUrl() {
            let path = pathInput.value.trim();
            if (path && !path.startsWith('/')) path = '/' + path;
            const port = hasPortCheck.checked && portInput.value.trim() ? ':' + portInput.value.trim() : '';
            return `http://{host}${port}${path}`;
        }

        // When editing, try to populate the simple fields from a saved URL
        // like "http://{host}:8585/project". Anything that doesn't match
        // that exact shape (a different scheme, a different host, no
        // {host} at all) falls back to advanced mode with the raw URL shown,
        // since we can't safely reduce it to just a path/port pair.
        function populateFromUrl(url) {
            const match = /^http:\/\/\{host\}(?::(\d+))?(\/.*)?$/i.exec(url || '');
            if (match) {
                advancedToggle.checked = false;
                pathInput.value = match[2] || '';
                if (match[1]) {
                    hasPortCheck.checked = true;
                    portInput.value = match[1];
                } else {
                    hasPortCheck.checked = false;
                    portInput.value = '';
                }
                urlInput.value = '';
            } else {
                advancedToggle.checked = true;
                pathInput.value = '';
                hasPortCheck.checked = false;
                portInput.value = '';
                urlInput.value = url || '';
            }
            updateFieldVisibility();
        }

        function resetForm() {
            idInput.value = '';
            appForm.reset();
            colorInput.value = '#0d6efd';
            pathInput.value = '';
            hasPortCheck.checked = false;
            portInput.value = '';
            advancedToggle.checked = false;
            urlInput.value = '';
            updateFieldVisibility();
            document.getElementById('appModalTitle').textContent = 'Add App';
            deleteBtn.classList.add('d-none');
            fieldsEl.disabled = false;
            saveBtn.classList.remove('d-none');
            if (hiddenNote) hiddenNote.classList.remove('d-none');   // new apps start hidden
            setVisibilityFields('hidden', []);                        // ...and that is the default choice
            updatePreview();
        }

        document.getElementById('addAppBtn')?.addEventListener('click', resetForm);

        document.addEventListener('click', function (e) {
            const editBtn = e.target.closest('.edit-app-btn');
            if (!editBtn) return;
            e.preventDefault();
            const app = appsCache.find(a => String(a.id) === editBtn.dataset.id);
            if (!app) return;
            idInput.value = app.id;
            nameInput.value = app.name;
            populateFromUrl(app.url);
            iconSelect.value = app.icon;
            colorInput.value = app.color;
            document.getElementById('appModalTitle').textContent = CAPS.edit ? 'Edit App' : 'App details';
            // Someone allowed to delete but not edit sees the details, locked, with just Delete available.
            fieldsEl.disabled = !CAPS.edit;
            saveBtn.classList.toggle('d-none', !CAPS.edit);
            deleteBtn.classList.toggle('d-none', !CAPS.delete);
            if (hiddenNote) hiddenNote.classList.add('d-none');
            setVisibilityFields(app.visibility, app.allowed_users || []);
            updatePreview();
            modal.show();
        });

        appForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const finalUrl = advancedToggle.checked ? urlInput.value.trim() : buildSimpleUrl();
            if (!finalUrl || finalUrl === 'http://{host}') {
                alert(advancedToggle.checked ? 'Enter a URL.' : 'Enter at least a path, or check "This app is on a different device" for a full custom URL.');
                return;
            }
            const payload = {
                name: nameInput.value.trim(),
                url: finalUrl,
                icon: iconSelect.value,
                color: colorInput.value,
            };
            const id = idInput.value;

            // Who can see it: only sent by people who are allowed to choose.
            if (visSelect) {
                const previous = id ? (appsCache.find(a => String(a.id) === String(id)) || {}).visibility : null;
                payload.visibility = visSelect.value;
                if (visSelect.value === 'specific') {
                    payload.allowed_users = Array.from(document.querySelectorAll('.specific-user'))
                        .filter(c => c.checked).map(c => parseInt(c.value, 10));
                    if (!payload.allowed_users.length &&
                        !confirm('No one is selected, so only administrators and the person who created this app will be able to see it. Continue?')) {
                        return;
                    }
                }
                if (visSelect.value === 'public' && previous !== 'public' &&
                    !confirm('Make this app visible to everyone, including people who are not signed in?\n\nThey will see its name and address.')) {
                    return;
                }
            }
            const req = id
                ? jsonFetch('api/apps.php', { method: 'PUT', body: JSON.stringify({ ...payload, id }) })
                : jsonFetch('api/apps.php', { method: 'POST', body: JSON.stringify(payload) });

            req.then(() => {
                modal.hide();
                loadApps();
            }).catch((err) => alert('Could not save app: ' + err.message));
        });

        deleteBtn.addEventListener('click', function () {
            const id = idInput.value;
            if (!id || !confirm('Delete this app shortcut?')) return;
            jsonFetch('api/apps.php', { method: 'DELETE', body: JSON.stringify({ id }) })
                .then(() => {
                    modal.hide();
                    loadApps();
                })
                .catch((err) => alert('Could not delete app: ' + err.message));
        });

        modalEl.addEventListener('hidden.bs.modal', resetForm);
        updateFieldVisibility();
        updatePreview();
    }

    if (document.getElementById('appsPreview') || document.getElementById('appsGrid')) {
        loadApps();
    }

    // ---------------------------------------------------------------
    // Power controls (reboot / shutdown)
    // ---------------------------------------------------------------
    const powerModalEl = document.getElementById('powerModal');
    if (powerModalEl) {
        const powerModal = new bootstrap.Modal(powerModalEl);
        const titleEl = document.getElementById('powerModalTitle');
        const bodyEl = document.getElementById('powerModalBody');
        const labelEl = document.getElementById('powerModalLabel');
        const inputEl = document.getElementById('powerConfirmInput');
        const confirmBtn = document.getElementById('powerConfirmBtn');

        const POWER_COPY = {
            reboot: {
                title: 'Restart server?',
                body: 'The dashboard and everything else on this Pi will be unavailable for a minute or two while it reboots.',
                phrase: 'RESTART',
            },
            shutdown: {
                title: 'Shut down server?',
                body: "The Pi will power off completely. You'll need physical access or a smart plug to turn it back on — there's no remote way to boot it back up from here.",
                phrase: 'SHUTDOWN',
            },
        };

        let pendingAction = null;

        document.querySelectorAll('.power-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                pendingAction = btn.dataset.action;
                const copy = POWER_COPY[pendingAction];
                titleEl.textContent = copy.title;
                bodyEl.textContent = copy.body;
                labelEl.textContent = `Type ${copy.phrase} to confirm`;
                inputEl.value = '';
                confirmBtn.disabled = true;
                powerModal.show();
                setTimeout(() => inputEl.focus(), 300);
            });
        });

        inputEl.addEventListener('input', () => {
            const copy = POWER_COPY[pendingAction];
            confirmBtn.disabled = !copy || inputEl.value !== copy.phrase;
        });

        confirmBtn.addEventListener('click', () => {
            const copy = POWER_COPY[pendingAction];
            if (!copy || inputEl.value !== copy.phrase) return;
            confirmBtn.disabled = true;
            confirmBtn.textContent = 'Working…';
            jsonFetch('api/power.php', {
                method: 'POST',
                body: JSON.stringify({ action: pendingAction, confirm: inputEl.value }),
            })
                .then(() => {
                    bodyEl.textContent = pendingAction === 'reboot'
                        ? 'Restarting now — this page will stop responding shortly. Give it a couple of minutes, then reload.'
                        : 'Shutting down now — the dashboard will go offline shortly.';
                    titleEl.textContent = 'In progress…';
                    labelEl.textContent = '';
                    inputEl.classList.add('d-none');
                    confirmBtn.classList.add('d-none');
                })
                .catch((err) => {
                    alert('Could not complete action: ' + err.message);
                    confirmBtn.disabled = false;
                    confirmBtn.textContent = 'Confirm';
                });
        });

        powerModalEl.addEventListener('hidden.bs.modal', () => {
            pendingAction = null;
            inputEl.classList.remove('d-none');
            confirmBtn.classList.remove('d-none');
            confirmBtn.textContent = 'Confirm';
        });
    }
})();
