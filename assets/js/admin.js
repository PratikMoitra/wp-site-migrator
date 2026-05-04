/**
 * WP Site Migrator — Admin JavaScript
 *
 * Uses wp.apiFetch for REST API calls with automatic nonce handling.
 */

(function () {
    'use strict';

    const { apiFetch } = wp;

    document.addEventListener('DOMContentLoaded', () => {
        loadEnvironment();
        loadPlugins();
        initExportForm();
        initImportForm();
        initEncryptToggle();
        initEnvSwitchers();
        loadBackups();
    });

    // ── Environment Banner ──────────────────────────────────────────────

    async function loadEnvironment() {
        const banner = document.getElementById('sm-env-banner');
        const badge = document.getElementById('sm-env-badge');
        const details = document.getElementById('sm-env-details');
        if (!banner) return;

        try {
            const env = await apiFetch({ path: 'site-migrator/v1/environment' });

            const envType = env.environment || 'unknown';
            badge.textContent = envType.toUpperCase();
            badge.className = `sm-env-badge sm-badge--${envType}`;
            banner.className = `sm-env-banner sm-env--${envType}`;

            const parts = [];
            if (env.is_ssl) parts.push('SSL ✓');
            if (env.debug_mode) parts.push('Debug ON');
            if (env.smtp_configured) parts.push('SMTP ✓');

            const gwActive = (env.payment_gateways || []).filter(g => g.enabled).length;
            const gwTest = (env.payment_gateways || []).filter(g => g.enabled && (g.testmode === 'yes' || g.testmode === true)).length;
            if (gwActive > 0) {
                parts.push(`${gwActive} gateway(s), ${gwTest} in test mode`);
            }

            details.textContent = parts.join(' · ');

            // Render payment gateways panel.
            renderGateways(env.payment_gateways || []);
        } catch (err) {
            badge.textContent = 'ERROR';
            console.error('[Site Migrator] Environment load error:', err);
        }
    }

    function renderGateways(gateways) {
        const container = document.getElementById('sm-gateways-list');
        if (!container) return;

        const enabled = gateways.filter(g => g.enabled);
        if (!enabled.length) {
            container.innerHTML = '<p class="sm-empty-state">No active payment gateways found.</p>';
            return;
        }

        container.innerHTML = enabled.map(g => {
            let modeClass = 'disabled';
            let modeText = 'Unknown';
            if (g.testmode === 'yes' || g.testmode === true || g.testmode === '1') {
                modeClass = 'test';
                modeText = 'TEST / SANDBOX';
            } else if (g.testmode === 'no' || g.testmode === false || g.testmode === '0') {
                modeClass = 'live';
                modeText = 'LIVE';
            }

            return `
                <div class="sm-gateway-item">
                    <span class="sm-gateway-name">${escapeHtml(g.title || g.id)}</span>
                    <span class="sm-gateway-mode ${modeClass}">${modeText}</span>
                </div>`;
        }).join('');
    }

    function initEnvSwitchers() {
        const stagingBtn = document.getElementById('sm-switch-staging');
        const prodBtn = document.getElementById('sm-switch-production');

        if (stagingBtn) {
            stagingBtn.addEventListener('click', () => switchEnvironment('staging'));
        }
        if (prodBtn) {
            prodBtn.addEventListener('click', () => switchEnvironment('production'));
        }
    }

    async function switchEnvironment(target) {
        const msg = target === 'staging'
            ? '⚠️ This will switch payment gateways to TEST mode and disable customer emails. Continue?'
            : '⚠️ This will mark the site as PRODUCTION. You must manually verify payment gateways are LIVE. Continue?';

        if (!confirm(msg)) return;

        try {
            const result = await apiFetch({
                path: 'site-migrator/v1/environment/switch',
                method: 'POST',
                data: { target },
            });

            let summary = `Environment switched to ${target}.\n\nActions applied:\n`;
            (result.actions_applied || []).forEach(a => { summary += `  ✓ ${a}\n`; });

            const recs = (result.recommendations || []).filter(r => !r.auto);
            if (recs.length > 0) {
                summary += '\n⚠️ Manual actions required:\n';
                recs.forEach(r => { summary += `  • ${r.description}\n`; });
            }

            alert(summary);
            loadEnvironment();
        } catch (err) {
            alert(`Failed to switch environment: ${err.message || 'Unknown error'}`);
        }
    }

    // ── Plugin Dependencies ─────────────────────────────────────────────

    async function loadPlugins() {
        const container = document.getElementById('sm-plugins-list');
        if (!container) return;

        try {
            const data = await apiFetch({ path: 'site-migrator/v1/plugins/scan' });
            const plugins = data.plugins || [];
            const active = plugins.filter(p => p.active);

            if (!active.length) {
                container.innerHTML = '<p class="sm-empty-state">No API-dependent plugins detected.</p>';
                return;
            }

            container.innerHTML = active.map(p => {
                let statusClass = 'inactive';
                let statusTip = 'Not configured';
                if (p.active && p.configured) {
                    statusClass = 'active';
                    statusTip = 'Active & configured';
                } else if (p.active && !p.configured) {
                    statusClass = 'unconfigured';
                    statusTip = 'Active but needs configuration';
                }

                const testIndicator = p.has_test_keys ? ' <em>(test mode)</em>' : '';

                return `
                    <div class="sm-plugin-item">
                        <div class="sm-plugin-status ${statusClass}" title="${statusTip}"></div>
                        <div class="sm-plugin-info">
                            <div class="sm-plugin-name">${escapeHtml(p.name)}${testIndicator}</div>
                            <div class="sm-plugin-meta">
                                ${p.env_keys_present.length > 0 ? 'Keys: ' + p.env_keys_present.join(', ') : 'No API keys detected'}
                            </div>
                        </div>
                        <span class="sm-plugin-badge ${p.type}">${p.type}</span>
                    </div>`;
            }).join('');
        } catch (err) {
            container.innerHTML = '<p class="sm-empty-state">Failed to scan plugins.</p>';
            console.error('[Site Migrator] Plugin scan error:', err);
        }
    }

    // ── Export ───────────────────────────────────────────────────────────

    function initExportForm() {
        const form = document.getElementById('sm-export-form');
        if (!form) return;

        form.addEventListener('submit', async (e) => {
            e.preventDefault();

            const btn = document.getElementById('sm-export-btn');
            const progressEl = document.getElementById('sm-export-progress');
            const progressBar = document.getElementById('sm-progress-bar');
            const progressText = document.getElementById('sm-progress-text');

            btn.disabled = true;
            btn.textContent = 'Exporting...';
            progressEl.style.display = 'block';
            progressBar.value = 10;
            progressText.textContent = 'Starting export...';

            try {
                const data = {
                    include_database: form.querySelector('[name="include_database"]').checked,
                    include_media: form.querySelector('[name="include_media"]').checked,
                    include_plugins: form.querySelector('[name="include_plugins"]').checked,
                    include_themes: form.querySelector('[name="include_themes"]').checked,
                    encrypt: form.querySelector('[name="encrypt"]').checked,
                    passphrase: form.querySelector('[name="passphrase"]')?.value || '',
                };

                progressBar.value = 30;
                progressText.textContent = 'Processing... (this may take a few minutes)';

                const result = await apiFetch({
                    path: 'site-migrator/v1/export',
                    method: 'POST',
                    data: data,
                });

                progressBar.value = 100;
                progressText.textContent = `✅ Export complete: ${result.filename} (${result.size_hr})`;
                loadBackups();
            } catch (err) {
                progressText.textContent = `❌ Export failed: ${err.message || 'Unknown error'}`;
            } finally {
                btn.disabled = false;
                btn.textContent = 'Export Site';
            }
        });
    }

    // ── Import ───────────────────────────────────────────────────────────

    function initImportForm() {
        const form = document.getElementById('sm-import-form');
        if (!form) return;

        form.addEventListener('submit', async (e) => {
            e.preventDefault();

            const fileInput = document.getElementById('sm-backup-file');
            if (!fileInput.files.length) {
                alert('Please select a backup file.');
                return;
            }

            if (!confirm('⚠️ This will OVERWRITE the current site data. Payment gateways will be automatically adjusted for the current environment. Continue?')) {
                return;
            }

            const btn = document.getElementById('sm-import-btn');
            btn.disabled = true;
            btn.textContent = 'Importing...';

            try {
                const formData = new FormData();
                formData.append('backup_file', fileInput.files[0]);
                const passphrase = document.getElementById('sm-import-passphrase')?.value;
                if (passphrase) formData.append('passphrase', passphrase);

                await apiFetch({
                    path: 'site-migrator/v1/import',
                    method: 'POST',
                    body: formData,
                });

                alert('✅ Import complete! Payment gateways and environment settings have been auto-configured. The page will now reload.');
                window.location.reload();
            } catch (err) {
                alert(`❌ Import failed: ${err.message || 'Unknown error'}`);
            } finally {
                btn.disabled = false;
                btn.textContent = 'Import Site';
            }
        });
    }

    // ── Encrypt Toggle ──────────────────────────────────────────────────

    function initEncryptToggle() {
        const toggle = document.getElementById('sm-encrypt-toggle');
        const field = document.getElementById('sm-passphrase-field');
        if (!toggle || !field) return;
        toggle.addEventListener('change', () => {
            field.style.display = toggle.checked ? 'block' : 'none';
        });
    }

    // ── Backups List ────────────────────────────────────────────────────

    async function loadBackups() {
        const container = document.getElementById('sm-backups-list');
        if (!container) return;

        try {
            const backups = await apiFetch({ path: 'site-migrator/v1/backups' });

            if (!backups.length) {
                container.innerHTML = '<p class="sm-empty-state">No backups found.</p>';
                return;
            }

            container.innerHTML = backups.map(b => `
                <div class="sm-backup-item" data-filename="${escapeHtml(b.name)}">
                    <div class="sm-backup-info">
                        <div class="sm-backup-name">${escapeHtml(b.name)}</div>
                        <div class="sm-backup-meta">${escapeHtml(b.size_hr)} · ${new Date(b.modified).toLocaleString()}</div>
                    </div>
                    <div class="sm-backup-actions">
                        <button type="button" class="button-link-delete sm-delete-btn" data-name="${escapeHtml(b.name)}">Delete</button>
                    </div>
                </div>
            `).join('');

            container.querySelectorAll('.sm-delete-btn').forEach(btn => {
                btn.addEventListener('click', () => deleteBackup(btn.dataset.name));
            });
        } catch (err) {
            container.innerHTML = '<p class="sm-empty-state">Failed to load backups.</p>';
        }
    }

    async function deleteBackup(filename) {
        if (!confirm(`Delete backup "${filename}"? This cannot be undone.`)) return;
        try {
            await apiFetch({
                path: `site-migrator/v1/backups/${encodeURIComponent(filename)}`,
                method: 'DELETE',
            });
            loadBackups();
        } catch (err) {
            alert(`Failed to delete: ${err.message}`);
        }
    }

    // ── Utilities ────────────────────────────────────────────────────────

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
})();
