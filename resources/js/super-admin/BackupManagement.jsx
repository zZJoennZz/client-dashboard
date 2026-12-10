import React, { useEffect, useState } from 'react';

const initialSettings = {
    enabled: true,
    automated_enabled: false,
    database_enabled: true,
    storage_enabled: true,
    frequency: 'daily',
    interval: 1,
    weekday: 1,
    execution_time: '02:00',
    retention_days: 30,
    retention_count: 30,
    destination: 'local',
    encryption_enabled: false,
    notifications: {
        success: false,
        failure: false,
        destination_failure: false,
        cleanup_failure: false,
    },
    notification_email: '',
};

function formatDate(value) {
    return value ? new Date(value).toLocaleString() : 'Not yet';
}

function formatBytes(bytes) {
    if (bytes === null || bytes === undefined) return '—';
    if (bytes < 1024) return `${bytes} B`;
    const units = ['KB', 'MB', 'GB', 'TB'];
    let size = bytes / 1024;
    let unit = 0;
    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit += 1;
    }
    return `${size.toFixed(1)} ${units[unit]}`;
}

function Field({ label, children, hint }) {
    return <label className="block text-sm font-medium">
        <span>{label}</span>
        {children}
        {hint && <span className="mt-1 block text-xs font-normal text-[var(--rr-neutral-mid)]">{hint}</span>}
    </label>;
}

function Toggle({ label, checked, onChange, disabled = false }) {
    return <label className={`flex min-h-11 items-center gap-3 text-sm ${disabled ? 'opacity-60' : ''}`}>
        <input type="checkbox" checked={checked} disabled={disabled} onChange={(event) => onChange(event.target.checked)} className="h-4 w-4 rounded border-[var(--rr-border)] text-[var(--rr-primary)] focus:ring-[var(--rr-accent)]" />
        <span>{label}</span>
    </label>;
}

export default function BackupManagement({ url, settingsUrl, runUrl, requestJson, canWrite }) {
    const [data, setData] = useState(null);
    const [settings, setSettings] = useState(initialSettings);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [running, setRunning] = useState('');
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [expanded, setExpanded] = useState('');
    const [page, setPage] = useState(1);
    const [inspections, setInspections] = useState({});
    const [inspecting, setInspecting] = useState('');
    const [selectedRestore, setSelectedRestore] = useState(null);
    const [restoreConfirmation, setRestoreConfirmation] = useState('');
    const [restoreAcknowledged, setRestoreAcknowledged] = useState(false);
    const [restoring, setRestoring] = useState(false);

    async function refresh(requestedPage = page) {
        setLoading(true);
        setError('');
        try {
            const result = await requestJson(`${url}?page=${requestedPage}`);
            setData(result);
            setSettings({ ...initialSettings, ...result.settings, notifications: { ...initialSettings.notifications, ...result.settings.notifications } });
        } catch (requestError) {
            setError(requestError.message || 'Backup management data could not be loaded.');
        } finally {
            setLoading(false);
        }
    }

    useEffect(() => { refresh(page); }, [url, page]);

    async function save(nextSettings = settings, successMessage = 'Backup settings saved.') {
        setSaving(true);
        setError('');
        setNotice('');
        try {
            await requestJson(settingsUrl, { method: 'PUT', body: JSON.stringify(nextSettings) });
            setSettings(nextSettings);
            setNotice(successMessage);
            await refresh();
        } catch (requestError) {
            setError(requestError.message || 'Backup settings could not be saved.');
        } finally {
            setSaving(false);
        }
    }

    async function runBackup(type) {
        setRunning(type);
        setError('');
        setNotice('');
        try {
            const result = await requestJson(runUrl, { method: 'POST', body: JSON.stringify({ type }) });
            setNotice(result.message || 'Backup completed.');
            setPage(1);
            await refresh(1);
        } catch (requestError) {
            await refresh();
            setError(requestError.message || 'Backup failed. Review the execution details below.');
        } finally {
            setRunning('');
        }
    }

    async function deleteBackup(backup) {
        if (!window.confirm(`Permanently delete backup ${backup.identifier}? This cannot be undone.`)) return;
        setError('');
        setNotice('');
        try {
            const result = await requestJson(`${url}/${backup.id}`, {
                method: 'DELETE',
                body: JSON.stringify({ confirmation: `DELETE ${backup.identifier}` }),
            });
            setNotice(result.message || 'Backup deleted.');
            setPage(1);
            await refresh(1);
        } catch (requestError) {
            setError(requestError.message || 'Backup could not be deleted.');
        }
    }

    async function inspectBackup(backup) {
        setExpanded(backup.identifier);
        setInspecting(backup.identifier);
        setError('');
        try {
            const result = await requestJson(`${url}/${backup.id}/inspect`);
            setInspections((current) => ({ ...current, [backup.identifier]: result }));
        } catch (requestError) {
            setInspections((current) => ({ ...current, [backup.identifier]: { error: requestError.message } }));
            setError(requestError.message || 'Backup integrity could not be verified.');
        } finally {
            setInspecting('');
        }
    }

    function openRestore(backup) {
        setSelectedRestore(backup);
        setRestoreConfirmation('');
        setRestoreAcknowledged(false);
        setError('');
    }

    async function restoreBackup() {
        if (!selectedRestore) return;
        setRestoring(true);
        setError('');
        setNotice('');
        try {
            const result = await requestJson(`${url}/${selectedRestore.id}/restore`, {
                method: 'POST',
                body: JSON.stringify({ confirmation: restoreConfirmation }),
            });
            setNotice(result.message || 'Backup restoration completed.');
            setSelectedRestore(null);
            setPage(1);
            await refresh(1);
        } catch (requestError) {
            await refresh();
            setError(requestError.message || 'Backup restoration failed. Review the restoration history.');
        } finally {
            setRestoring(false);
        }
    }

    function update(key, value) {
        setSettings((current) => ({ ...current, [key]: value }));
    }

    async function toggleAutomated(enabled) {
        const next = { ...settings, automated_enabled: enabled };
        await save(next, `Automated backups turned ${enabled ? 'ON' : 'OFF'}.`);
    }

    const inputClass = 'mt-1 min-h-11 w-full rounded-lg border border-[var(--rr-border)] bg-white px-3 text-sm';
    const overview = data?.overview;
    const capabilities = data?.capabilities;
    const history = data?.history?.data ?? [];
    const restorationHistory = data?.restoration_history ?? [];
    const canRestoreType = (type) => type === 'database'
        ? capabilities?.restoration?.database_available === true
        : type === 'storage' && capabilities?.restoration?.storage_available === true;

    if (loading && !data) return <p role="status" className="rounded-xl border border-[var(--rr-border)] bg-white p-6 text-sm">Loading backup management…</p>;

    return (
        <div className="space-y-6">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <p className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--rr-accent)]">Operations and recovery</p>
                    <h2 className="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">Backup Management</h2>
                    <p className="mt-2 max-w-3xl text-sm leading-6 text-[var(--rr-neutral-mid)]">Manage private database and persistent-upload archives, automated scheduling, retention, and destination health.</p>
                </div>
                <button type="button" onClick={() => refresh()} className="min-h-11 rounded-lg border border-[var(--rr-border)] bg-white px-4 text-sm font-semibold hover:bg-[var(--rr-neutral-light)]">Refresh</button>
            </div>

            {error && <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{error}</div>}
            {notice && <div role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{notice}</div>}

            {selectedRestore && <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" role="presentation">
                <section role="dialog" aria-modal="true" aria-labelledby="restore-dialog-title" className="w-full max-w-xl rounded-xl bg-white p-5 shadow-2xl sm:p-6">
                    <h3 id="restore-dialog-title" className="text-xl font-semibold">Confirm backup restoration</h3>
                    <p className="mt-3 text-sm leading-6 text-red-800">
                        {selectedRestore.type === 'database'
                            ? 'This overwrites the current database. A safety database backup will be created first. Pause incoming writes using host-level traffic controls while keeping this administrator route accessible.'
                            : 'Files in the selected upload locations may be overwritten by this archive.'}
                    </p>
                    <p className="mt-3 break-all rounded-lg bg-[var(--rr-neutral-light)] p-3 font-mono text-xs">{selectedRestore.identifier}</p>
                    <label className="mt-4 flex items-start gap-3 text-sm">
                        <input type="checkbox" checked={restoreAcknowledged} onChange={(event) => setRestoreAcknowledged(event.target.checked)} className="mt-1 h-4 w-4 rounded border-[var(--rr-border)] text-[var(--rr-primary)]" />
                        <span>I understand this restoration overwrites existing data and have reviewed the backup details.</span>
                    </label>
                    <Field label={`Type RESTORE ${selectedRestore.identifier} to continue`}>
                        <input className={inputClass} value={restoreConfirmation} onChange={(event) => setRestoreConfirmation(event.target.value)} autoComplete="off" />
                    </Field>
                    <div className="mt-5 flex flex-wrap justify-end gap-2">
                        <button type="button" disabled={restoring} onClick={() => setSelectedRestore(null)} className="min-h-11 rounded-lg border border-[var(--rr-border)] px-4 text-sm font-semibold">Cancel</button>
                        <button type="button" disabled={restoring || !restoreAcknowledged || restoreConfirmation !== `RESTORE ${selectedRestore.identifier}`} onClick={restoreBackup} className="min-h-11 rounded-lg bg-red-700 px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">{restoring ? 'Restoring…' : 'Restore backup'}</button>
                    </div>
                </section>
            </div>}

            {overview && <>
                <section aria-label="Backup overview" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <div className="rounded-xl border border-[var(--rr-border)] bg-white p-4">
                        <p className="text-xs text-[var(--rr-neutral-mid)]">Backup system</p>
                        <p className="mt-2 text-lg font-semibold">{overview.system_enabled ? 'Enabled' : 'Disabled'}</p>
                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">Automated backups {overview.automated_enabled ? 'ON' : 'OFF'}</p>
                    </div>
                    <div className="rounded-xl border border-[var(--rr-border)] bg-white p-4">
                        <p className="text-xs text-[var(--rr-neutral-mid)]">Last successful backup</p>
                        <p className="mt-2 text-sm font-semibold">{formatDate(overview.last_successful_backup)}</p>
                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">Latest status: {overview.latest_backup_status ?? 'No runs yet'}</p>
                    </div>
                    <div className="rounded-xl border border-[var(--rr-border)] bg-white p-4">
                        <p className="text-xs text-[var(--rr-neutral-mid)]">Next scheduled backup</p>
                        <p className="mt-2 text-sm font-semibold">{formatDate(overview.next_scheduled_backup)}</p>
                        {overview.missed_scheduled_backup && <p className="mt-1 text-xs font-semibold text-amber-800">An overdue schedule is waiting for the next scheduler invocation.</p>}
                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">Stored archives: {overview.stored_backup_count} · Latest size: {formatBytes(overview.latest_size_bytes)}</p>
                    </div>
                    <div className="rounded-xl border border-[var(--rr-border)] bg-white p-4">
                        <p className="text-xs text-[var(--rr-neutral-mid)]">Destination</p>
                        <p className={`mt-2 text-sm font-semibold ${overview.destination.available ? 'text-emerald-700' : 'text-red-700'}`}>{overview.destination.available ? 'Available' : 'Unavailable'}</p>
                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">{overview.destination.message}</p>
                    </div>
                </section>

                <section className="rounded-xl border border-[var(--rr-border)] bg-white p-5 sm:p-6">
                    <h3 className="text-lg font-semibold">Hosting capabilities and backup coverage</h3>
                    <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">Persistent private uploads and public assets are archived with their storage-relative paths. Temporary files, caches, sessions, and logs are excluded.</p>
                    <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {[
                            ['PHP CLI', capabilities?.php_cli],
                            ['PHP ZipArchive', { available: capabilities?.zip, message: capabilities?.zip ? 'Archive validation and ZIP operations are available.' : 'Enable the PHP Zip extension.' }],
                            ['Database export', { available: capabilities?.database?.available, message: `${capabilities?.database?.driver ?? 'Database'} · ${capabilities?.database?.utility ?? 'Required export utility unavailable'}` }],
                            ['Database restore', { available: capabilities?.restoration?.database_available, message: capabilities?.restoration?.database_message ?? (capabilities?.database?.restore_utility ? `Restore utility: ${capabilities.database.restore_utility}` : 'The configured database import utility is unavailable.') }],
                            ['Storage restore', { available: capabilities?.restoration?.storage_available, message: capabilities?.workspace?.message }],
                            ['Protected workspace', capabilities?.workspace],
                            ['Process execution', { available: capabilities?.process_control, message: capabilities?.process_control ? 'proc_open is available.' : 'Enable proc_open for database utilities.' }],
                            ['SQLite3', { available: capabilities?.sqlite3, message: capabilities?.sqlite3 ? 'The PHP SQLite3 extension is loaded.' : 'SQLite export and restoration require the PHP SQLite3 extension.' }],
                        ].map(([label, capability]) => <div key={label} className="rounded-lg border border-[var(--rr-border)] p-3">
                            <p className={`text-sm font-semibold ${capability?.available ? 'text-emerald-800' : 'text-amber-800'}`}>{capability?.available ? 'Available' : 'Unavailable'} · {label}</p>
                            <p className="mt-1 break-words text-xs text-[var(--rr-neutral-mid)]">{capability?.message ?? 'Hosting capability could not be confirmed.'}</p>
                        </div>)}
                    </div>
                    <p className="mt-3 text-xs leading-5 text-[var(--rr-neutral-mid)]">PHP limits: {capabilities?.runtime?.max_execution_time ?? 'unknown'}s execution · {capabilities?.runtime?.memory_limit ?? 'unknown'} memory · {formatBytes(capabilities?.runtime?.temporary_disk_free_bytes)} free under storage.</p>
                    <p className="mt-2 break-words text-xs text-[var(--rr-neutral-mid)]">Storage roots: {(capabilities?.storage_roots ?? []).map((root) => `${root.archive_root} (${root.available ? 'writable' : 'unavailable'})`).join(', ') || 'None configured'}</p>
                </section>

                <section className="rounded-xl border border-[var(--rr-border)] bg-white p-5 sm:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 className="text-lg font-semibold">Automated backup schedule</h3>
                            <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">Laravel checks for overdue schedules every minute and claims each intended run once.</p>
                        </div>
                        <span className={`rounded-full px-3 py-1 text-xs font-bold ${settings.automated_enabled ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-700'}`}>Automated backups {settings.automated_enabled ? 'ON' : 'OFF'}</span>
                    </div>

                    <div className="mt-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                        <Field label="Backup frequency">
                            <select className={inputClass} value={settings.frequency} disabled={!canWrite} onChange={(event) => {
                                const frequency = event.target.value;
                                update('frequency', frequency);
                                if (['daily', 'weekly', 'monthly'].includes(frequency)) update('interval', 1);
                            }}>
                                <option value="hours">Every X hours</option>
                                <option value="daily">Daily</option>
                                <option value="days">Every X days</option>
                                <option value="weekly">Weekly</option>
                                <option value="weeks">Every X weeks</option>
                                <option value="monthly">Monthly (first day)</option>
                            </select>
                        </Field>
                        {['hours', 'days', 'weeks'].includes(settings.frequency) && <Field label={`Interval (${settings.frequency})`} hint={settings.frequency === 'hours' ? 'Minimum 2 hours; maximum 24 hours.' : ''}>
                            <input className={inputClass} type="number" min={settings.frequency === 'hours' ? 2 : 1} max={settings.frequency === 'hours' ? 24 : settings.frequency === 'weeks' ? 52 : 365} value={settings.interval} disabled={!canWrite} onChange={(event) => update('interval', Number(event.target.value))} />
                        </Field>}
                        {['weekly', 'weeks'].includes(settings.frequency) && <Field label="Day of week">
                            <select className={inputClass} value={settings.weekday ?? 1} disabled={!canWrite} onChange={(event) => update('weekday', Number(event.target.value))}>
                                {['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'].map((day, index) => <option key={day} value={index + 1}>{day}</option>)}
                            </select>
                        </Field>}
                        <Field label="Execution time" hint="Uses the application timezone (currently UTC).">
                            <input className={inputClass} type="time" value={settings.execution_time} disabled={!canWrite} onChange={(event) => update('execution_time', event.target.value)} />
                        </Field>
                        <Field label="Backup retention period (days)">
                            <input className={inputClass} type="number" min="1" max="3650" value={settings.retention_days} disabled={!canWrite} onChange={(event) => update('retention_days', Number(event.target.value))} />
                        </Field>
                        <Field label="Minimum backups to retain">
                            <input className={inputClass} type="number" min="1" max="1000" value={settings.retention_count} disabled={!canWrite} onChange={(event) => update('retention_count', Number(event.target.value))} />
                        </Field>
                    </div>

                    <div className="mt-4 grid gap-1 sm:grid-cols-2">
                        <Toggle label="Automated backups" checked={settings.automated_enabled} disabled={!canWrite || saving || !settings.enabled} onChange={toggleAutomated} />
                        <Toggle label="Enable backup system (manual and automated)" checked={settings.enabled} disabled={!canWrite} onChange={(value) => setSettings((current) => ({ ...current, enabled: value, automated_enabled: value ? current.automated_enabled : false }))} />
                        <Toggle label="Include database backups" checked={settings.database_enabled} disabled={!canWrite} onChange={(value) => update('database_enabled', value)} />
                        <Toggle label="Include uploaded-file backups" checked={settings.storage_enabled} disabled={!canWrite} onChange={(value) => update('storage_enabled', value)} />
                    </div>

                    <div className="mt-5 grid gap-4 border-t border-[var(--rr-border)] pt-5 sm:grid-cols-2">
                        <Field label="Backup destination" hint={settings.destination === 's3' ? 'S3 credentials are supplied securely through server environment variables and are never returned by this API.' : 'Private server storage under storage/app/private/backups.'}>
                            <select className={inputClass} value={settings.destination} disabled={!canWrite} onChange={(event) => update('destination', event.target.value)}>
                                <option value="local">Local server storage</option>
                                <option value="s3">Remote S3-compatible storage</option>
                            </select>
                        </Field>
                        <div>
                            <Toggle label="Encrypt backup archive entries (AES-256)" checked={settings.encryption_enabled} disabled={!canWrite || !capabilities?.zip_encryption} onChange={(value) => update('encryption_enabled', value)} />
                            {!capabilities?.zip_encryption && <p className="text-xs text-amber-700">Configure a 32+ character BACKUP_ENCRYPTION_KEY and a PHP Zip build with AES-256 support to enable encryption.</p>}
                        </div>
                    </div>

                    <div className="mt-5 border-t border-[var(--rr-border)] pt-5">
                        <h4 className="text-sm font-semibold">Notifications</h4>
                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">{capabilities?.notifications_available ? 'A recipient and non-log Laravel mail transport are selected. Successful delivery still depends on hosting mail configuration; errors are logged.' : capabilities?.notification_email_configured ? 'A recipient is configured, but the current mail transport is set to log or array. Configure Laravel mail to send alerts.' : 'No recipient is configured. Add a notification email and configure Laravel mail to receive alerts.'}</p>
                        <div className="mt-3 grid gap-1 sm:grid-cols-2">
                            <Toggle label="Successful backups" checked={settings.notifications.success} disabled={!canWrite} onChange={(value) => update('notifications', { ...settings.notifications, success: value })} />
                            <Toggle label="Failed backups" checked={settings.notifications.failure} disabled={!canWrite} onChange={(value) => update('notifications', { ...settings.notifications, failure: value })} />
                            <Toggle label="Destination failures" checked={settings.notifications.destination_failure} disabled={!canWrite} onChange={(value) => update('notifications', { ...settings.notifications, destination_failure: value })} />
                            <Toggle label="Cleanup failures" checked={settings.notifications.cleanup_failure} disabled={!canWrite} onChange={(value) => update('notifications', { ...settings.notifications, cleanup_failure: value })} />
                        </div>
                        <Field label="Notification email (optional)">
                            <input className={`${inputClass} sm:max-w-lg`} type="email" value={settings.notification_email ?? ''} disabled={!canWrite} onChange={(event) => update('notification_email', event.target.value)} />
                        </Field>
                    </div>

                    <div className="mt-5 flex flex-wrap items-center gap-3">
                        <button type="button" disabled={!canWrite || saving} onClick={() => save()} className="min-h-11 rounded-lg bg-[var(--rr-primary)] px-5 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">{saving ? 'Saving…' : 'Save Changes'}</button>
                        <p className="text-xs text-[var(--rr-neutral-mid)]">Manual backups remain available when automation is OFF, while the backup system and requested type are enabled.</p>
                    </div>
                </section>

                <section className="rounded-xl border border-[var(--rr-border)] bg-white p-5 sm:p-6">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h3 className="text-lg font-semibold">Run a backup now</h3>
                            <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">Runs synchronously in the web request; no queue worker is required.</p>
                        </div>
                    </div>
                    <div className="mt-4 flex flex-wrap gap-2">
                        {[
                            ['database', 'Database backup', settings.database_enabled, capabilities?.database?.available && capabilities?.workspace?.available],
                            ['storage', 'Uploaded files backup', settings.storage_enabled, capabilities?.zip && capabilities?.workspace?.available],
                            ['full', 'Complete backup', settings.database_enabled || settings.storage_enabled, (!settings.database_enabled || capabilities?.database?.available) && (!settings.storage_enabled || capabilities?.zip) && capabilities?.workspace?.available],
                        ].map(([type, label, enabled, capable]) => <button key={type} type="button" disabled={!canWrite || !settings.enabled || !enabled || !capable || !overview?.destination?.available || running !== ''} onClick={() => runBackup(type)} className="min-h-11 rounded-lg border border-[var(--rr-border)] px-4 text-sm font-semibold hover:bg-[var(--rr-neutral-light)] disabled:cursor-not-allowed disabled:opacity-50">
                            {running === type ? 'Running…' : label}
                        </button>)}
                    </div>
                    {!settings.enabled && <p className="mt-3 text-xs text-amber-700">Enable the backup system to run manual backups. Turning automation off alone does not disable manual backups.</p>}
                    <p className="mt-4 text-xs leading-5 text-[var(--rr-neutral-mid)]">A restore action appears only after an archive passes checksum, format, manifest, and integrity validation. Database restore creates a safety backup and requires typed confirmation.</p>
                </section>
            </>}

            <section className="rounded-xl border border-[var(--rr-border)] bg-white p-5 sm:p-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div><h3 className="text-lg font-semibold">Backup history</h3><p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">Archives are private and available only through this authenticated administrator route.</p></div>
                    {loading && <span role="status" className="text-xs text-[var(--rr-neutral-mid)]">Refreshing…</span>}
                </div>
                {!history.length ? <div className="mt-4 rounded-lg bg-[var(--rr-neutral-light)] p-5 text-center">
                    <p className="font-semibold">No backups yet</p><p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">A completed manual or scheduled backup will appear here.</p>
                </div> : <div className="mt-4 overflow-x-auto">
                    <table className="w-full min-w-[54rem] text-left text-sm">
                        <thead className="border-b border-[var(--rr-border)] text-xs uppercase tracking-wide text-[var(--rr-neutral-mid)]"><tr>
                            <th className="px-2 py-3">Identifier / type</th><th className="px-2 py-3">Created</th><th className="px-2 py-3">Size</th><th className="px-2 py-3">Destination</th><th className="px-2 py-3">Status</th><th className="px-2 py-3">Actions</th>
                        </tr></thead>
                        <tbody className="divide-y divide-[var(--rr-border)]">
                            {history.map((backup) => <React.Fragment key={backup.id}>
                                <tr>
                                    <td className="px-2 py-3"><span className="block font-mono text-xs">{backup.identifier}</span><span className="mt-1 block capitalize text-xs text-[var(--rr-neutral-mid)]">{backup.type}{backup.encrypted ? ' · encrypted' : ''}</span></td>
                                    <td className="px-2 py-3 text-xs">{formatDate(backup.created_at)}</td>
                                    <td className="px-2 py-3">{formatBytes(backup.size_bytes)}</td>
                                    <td className="px-2 py-3 capitalize">{backup.destination ?? '—'}</td>
                                    <td className="px-2 py-3"><span className={`rounded-full px-2 py-1 text-xs font-semibold ${backup.status === 'succeeded' ? 'bg-emerald-100 text-emerald-800' : backup.status === 'failed' ? 'bg-red-100 text-red-800' : 'bg-slate-100 text-slate-700'}`}>{backup.status}</span></td>
                                    <td className="px-2 py-3">
                                        <div className="flex flex-wrap gap-2">
                                            <button type="button" onClick={() => inspectBackup(backup)} className="text-xs font-semibold text-[var(--rr-primary)] underline">{inspecting === backup.identifier ? 'Verifying…' : 'Verify & details'}</button>
                                            {backup.available && <a className="text-xs font-semibold text-[var(--rr-primary)] underline" href={`${url}/${backup.id}/download`}>Download</a>}
                                            {canWrite && backup.available && <button type="button" onClick={() => deleteBackup(backup)} className="text-xs font-semibold text-red-700 underline">Delete</button>}
                                            {canWrite && backup.available && inspections[backup.identifier]?.integrity?.valid && canRestoreType(backup.type) && <button type="button" onClick={() => openRestore(backup)} className="text-xs font-semibold text-red-700 underline">Restore</button>}
                                        </div>
                                    </td>
                                </tr>
                                {expanded === backup.identifier && <tr><td colSpan="6" className="bg-[var(--rr-neutral-light)] px-3 py-4">
                                    <dl className="grid gap-3 text-xs sm:grid-cols-2">
                                        <div><dt className="font-semibold">Finished</dt><dd className="mt-1">{formatDate(backup.completed_at)}</dd></div>
                                        <div><dt className="font-semibold">SHA-256</dt><dd className="mt-1 break-all font-mono">{backup.checksum ?? 'Not available'}</dd></div>
                                        <div><dt className="font-semibold">Triggered by</dt><dd className="mt-1">{backup.created_by ?? 'Scheduler'}</dd></div>
                                        <div><dt className="font-semibold">Intended scheduled execution</dt><dd className="mt-1">{formatDate(backup.intended_scheduled_at)}</dd></div>
                                        <div><dt className="font-semibold">Actual execution</dt><dd className="mt-1">{formatDate(backup.actual_execution_at)}</dd></div>
                                        <div><dt className="font-semibold">Integrity</dt><dd className={`mt-1 font-semibold ${inspections[backup.identifier]?.integrity?.valid ? 'text-emerald-800' : 'text-amber-800'}`}>
                                            {inspections[backup.identifier]?.integrity?.valid
                                                ? `Verified · ${inspections[backup.identifier].manifest.file_count} payload file(s) · ${inspections[backup.identifier].manifest.database_driver ?? backup.type}`
                                                : inspections[backup.identifier]?.error ?? 'Not checked yet'}
                                        </dd></div>
                                        <div><dt className="font-semibold">Execution details</dt><dd className="mt-1 break-words">{backup.error_message ?? backup.details?.cleanup_error ?? backup.details?.recovery_error ?? (backup.details?.partial_cleanup_failure ? 'An incomplete archive could not be removed from its destination.' : null) ?? backup.details?.notification_status ?? 'No errors recorded.'}</dd></div>
                                    </dl>
                                </td></tr>}
                            </React.Fragment>)}
                        </tbody>
                    </table>
                </div>}
                {data?.history?.last_page > 1 && <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
                    <p className="text-xs text-[var(--rr-neutral-mid)]">Page {data.history.current_page} of {data.history.last_page}.</p>
                    <div className="flex gap-2">
                        <button type="button" disabled={page <= 1 || loading} onClick={() => setPage((current) => current - 1)} className="min-h-10 rounded-lg border border-[var(--rr-border)] px-3 text-sm disabled:opacity-50">Previous</button>
                        <button type="button" disabled={page >= data.history.last_page || loading} onClick={() => setPage((current) => current + 1)} className="min-h-10 rounded-lg border border-[var(--rr-border)] px-3 text-sm disabled:opacity-50">Next</button>
                    </div>
                </div>}
            </section>

            <section className="rounded-xl border border-[var(--rr-border)] bg-white p-5 sm:p-6">
                <h3 className="text-lg font-semibold">Restoration history</h3>
                <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">Restoration attempts are recorded in the existing audit log.</p>
                {!restorationHistory.length ? <p className="mt-4 rounded-lg bg-[var(--rr-neutral-light)] p-4 text-sm text-[var(--rr-neutral-mid)]">No restoration activity recorded.</p> : <ul className="mt-4 divide-y divide-[var(--rr-border)]">
                    {restorationHistory.map((entry, index) => <li key={`${entry.action}-${entry.created_at}-${index}`} className="flex flex-wrap justify-between gap-2 py-3 text-sm">
                        <div><p className="font-semibold">{entry.action.replaceAll('.', ' ')}</p><p className="mt-1 break-all font-mono text-xs text-[var(--rr-neutral-mid)]">{entry.details?.identifier ?? 'Backup identifier unavailable'} · {entry.actor ?? 'System'}</p></div>
                        <time className="text-xs text-[var(--rr-neutral-mid)]">{formatDate(entry.created_at)}</time>
                    </li>)}
                </ul>}
            </section>
        </div>
    );
}
