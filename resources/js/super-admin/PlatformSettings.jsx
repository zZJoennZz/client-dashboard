import React, { useCallback, useEffect, useState } from 'react';

const emptyTier = {
    name: '',
    description: '',
    monthly_price: '',
    yearly_price: '',
    currency: 'USD',
    lock_in_months: 0,
    trial_days: 0,
    sort_order: 0,
    is_active: true,
    is_default: false,
    features: [],
    stripe_monthly_price_id: '',
    stripe_yearly_price_id: '',
};

export default function PlatformSettings({ url, updateUrl, membershipPlansUrl, requestJson }) {
    const [data, setData] = useState(null);
    const [form, setForm] = useState({ amount: '', currency_symbol: '$', period: 'year' });
    const [plans, setPlans] = useState([]);
    const [tierForm, setTierForm] = useState(emptyTier);
    const [editingPlanId, setEditingPlanId] = useState(null);
    const [featureInput, setFeatureInput] = useState('');
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [tierSaving, setTierSaving] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');

    const load = useCallback(async () => {
        setLoading(true);
        setError('');
        try {
            const response = await requestJson(url);
            setData(response);
            setPlans(response.membership_plans ?? []);
            setForm({
                amount: response.membership_pricing.amount ?? '',
                currency_symbol: response.membership_pricing.currency_symbol ?? '$',
                period: response.membership_pricing.period === 'month' ? 'month' : 'year',
            });
        } catch (requestError) {
            setError(requestError.message || 'Unable to load platform settings.');
        } finally {
            setLoading(false);
        }
    }, [requestJson, url]);

    useEffect(() => { load(); }, [load]);

    async function save(event) {
        event.preventDefault();
        setSaving(true);
        setError('');
        setMessage('');
        try {
            const response = await requestJson(updateUrl, {
                method: 'PUT',
                body: JSON.stringify({
                    amount: form.amount === '' ? null : form.amount,
                    period: form.period,
                }),
            });
            setData((current) => ({
                ...current,
                membership_pricing: response.membership_pricing,
            }));
            setForm((current) => ({
                ...current,
                amount: response.membership_pricing.amount ?? '',
            }));
            setMessage(response.message);
            await load();
        } catch (requestError) {
            setError(requestError.message || 'Unable to save membership pricing.');
        } finally {
            setSaving(false);
        }
    }

    function addFeature() {
        const trimmed = featureInput.trim();
        if (!trimmed) return;
        setTierForm((current) => ({
            ...current,
            features: [...current.features, trimmed],
        }));
        setFeatureInput('');
    }

    function removeFeature(index) {
        setTierForm((current) => ({
            ...current,
            features: current.features.filter((_, idx) => idx !== index),
        }));
    }

    function startEditPlan(plan) {
        setEditingPlanId(plan.id);
        setTierForm({
            name: plan.name ?? '',
            description: plan.description ?? '',
            monthly_price: plan.monthly_price ?? '',
            yearly_price: plan.yearly_price ?? '',
            currency: plan.currency ?? 'USD',
            lock_in_months: plan.lock_in_months ?? 0,
            trial_days: plan.trial_days ?? 0,
            sort_order: plan.sort_order ?? 0,
            is_active: Boolean(plan.is_active),
            is_default: Boolean(plan.is_default),
            features: Array.isArray(plan.features) ? plan.features : [],
            stripe_monthly_price_id: plan.stripe_monthly_price_id ?? '',
            stripe_yearly_price_id: plan.stripe_yearly_price_id ?? '',
        });
        setFeatureInput('');
        setError('');
        setMessage('');
    }

    function cancelEditPlan() {
        setEditingPlanId(null);
        setTierForm(emptyTier);
        setFeatureInput('');
    }

    async function saveTier(event) {
        event.preventDefault();
        if (!membershipPlansUrl) return;

        setTierSaving(true);
        setError('');
        setMessage('');
        try {
            const payload = {
                name: tierForm.name,
                description: tierForm.description || null,
                monthly_price: tierForm.monthly_price === '' ? null : tierForm.monthly_price,
                yearly_price: tierForm.yearly_price === '' ? null : tierForm.yearly_price,
                currency: (tierForm.currency || 'USD').toUpperCase(),
                lock_in_months: Number(tierForm.lock_in_months || 0),
                trial_days: Number(tierForm.trial_days || 0),
                sort_order: Number(tierForm.sort_order || 0),
                is_active: Boolean(tierForm.is_active),
                is_default: Boolean(tierForm.is_default),
                features: tierForm.features,
                stripe_monthly_price_id: tierForm.stripe_monthly_price_id || null,
                stripe_yearly_price_id: tierForm.stripe_yearly_price_id || null,
            };

            const targetUrl = editingPlanId ? `${membershipPlansUrl}/${editingPlanId}` : membershipPlansUrl;
            const response = await requestJson(targetUrl, {
                method: editingPlanId ? 'PUT' : 'POST',
                body: JSON.stringify(payload),
            });

            setMessage(response.message || 'Membership tier saved.');
            cancelEditPlan();
            await load();
        } catch (requestError) {
            setError(requestError.message || 'Unable to save membership tier.');
        } finally {
            setTierSaving(false);
        }
    }

    async function deletePlan(plan) {
        if (!membershipPlansUrl) return;
        if (!window.confirm(`Delete membership tier "${plan.name}"?`)) return;

        setError('');
        setMessage('');
        try {
            await requestJson(`${membershipPlansUrl}/${plan.id}`, { method: 'DELETE' });
            setMessage(`Deleted tier "${plan.name}".`);
            if (editingPlanId === plan.id) cancelEditPlan();
            await load();
        } catch (requestError) {
            setError(requestError.message || 'Unable to delete membership tier.');
        }
    }

    if (loading && !data) return <p className="rounded-xl border border-[var(--rr-border)] bg-white p-6 text-sm">Loading platform settings…</p>;
    if (error && !data) return <div role="alert" className="rounded-xl border border-red-200 bg-white p-6"><p className="font-semibold text-red-700">Platform settings are unavailable</p><p className="mt-2 text-sm">{error}</p><button type="button" onClick={load} className="mt-4 min-h-11 rounded-lg bg-[var(--rr-primary)] px-4 text-sm font-semibold text-white">Retry</button></div>;

    return (
        <div className="space-y-6">
            <header>
                <p className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--rr-accent)]">Platform control</p>
                <h2 className="mt-2 text-2xl font-semibold tracking-tight sm:text-3xl">Platform settings</h2>
                <p className="mt-2 max-w-3xl text-sm leading-6 text-[var(--rr-neutral-mid)]">Manage membership tiers, monthly/yearly pricing, lock-in commitments, tier features, and platform-wide settings.</p>
            </header>
            {message && <p role="status" className="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-900">{message}</p>}
            {error && <p role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{error}</p>}

            <section className="rounded-xl border border-[var(--rr-border)] bg-white p-5 shadow-sm sm:p-6">
                <div className="max-w-3xl">
                    <p className="text-[10px] font-bold uppercase tracking-[0.15em] text-[var(--rr-accent)]">Membership plans & Stripe tiers</p>
                    <h3 className="mt-1 text-lg font-semibold">{editingPlanId ? 'Edit membership tier' : 'Create membership tier'}</h3>
                    <p className="mt-2 text-sm leading-6 text-[var(--rr-neutral-mid)]">Configure multiple tiers with separate monthly and yearly pricing, lock-in commitment periods, and tier features shown on the public pricing and registration pages.</p>
                </div>

                <form onSubmit={saveTier} className="mt-6 grid gap-4 sm:grid-cols-2">
                    <label className="text-sm font-semibold">Tier name *
                        <input
                            type="text"
                            required
                            className={fieldClass}
                            value={tierForm.name}
                            onChange={(event) => setTierForm((c) => ({ ...c, name: event.target.value }))}
                            placeholder="e.g. Starter, Growth, Premier"
                        />
                    </label>
                    <div className="grid grid-cols-2 gap-3">
                        <label className="text-sm font-semibold">Currency
                            <input
                                type="text"
                                maxLength={3}
                                required
                                className={fieldClass}
                                value={tierForm.currency}
                                onChange={(event) => setTierForm((c) => ({ ...c, currency: event.target.value.toUpperCase() }))}
                            />
                        </label>
                        <label className="text-sm font-semibold">Sort order
                            <input
                                type="number"
                                min="0"
                                max="100000"
                                className={fieldClass}
                                value={tierForm.sort_order}
                                onChange={(event) => setTierForm((c) => ({ ...c, sort_order: event.target.value }))}
                            />
                        </label>
                    </div>

                    <label className="text-sm font-semibold sm:col-span-2">Description
                        <textarea
                            rows="2"
                            className={fieldClass}
                            value={tierForm.description}
                            onChange={(event) => setTierForm((c) => ({ ...c, description: event.target.value }))}
                            placeholder="Short summary of who this tier is built for"
                        />
                    </label>

                    <label className="text-sm font-semibold">Monthly price ($)
                        <input
                            type="number"
                            min="0"
                            max="999999.99"
                            step="0.01"
                            className={fieldClass}
                            value={tierForm.monthly_price}
                            onChange={(event) => setTierForm((c) => ({ ...c, monthly_price: event.target.value }))}
                            placeholder="e.g. 59.00"
                        />
                    </label>
                    <label className="text-sm font-semibold">Yearly price ($)
                        <input
                            type="number"
                            min="0"
                            max="999999.99"
                            step="0.01"
                            className={fieldClass}
                            value={tierForm.yearly_price}
                            onChange={(event) => setTierForm((c) => ({ ...c, yearly_price: event.target.value }))}
                            placeholder="e.g. 590.00"
                        />
                    </label>

                    <label className="text-sm font-semibold">Lock-in period (months)
                        <input
                            type="number"
                            min="0"
                            max="120"
                            className={fieldClass}
                            value={tierForm.lock_in_months}
                            onChange={(event) => setTierForm((c) => ({ ...c, lock_in_months: event.target.value }))}
                        />
                        <span className="mt-1 block text-xs font-normal text-[var(--rr-neutral-mid)]">0 = no lock-in commitment. Prevents self-cancellation until the commitment ends.</span>
                    </label>
                    <label className="text-sm font-semibold">Trial days
                        <input
                            type="number"
                            min="0"
                            max="365"
                            className={fieldClass}
                            value={tierForm.trial_days}
                            onChange={(event) => setTierForm((c) => ({ ...c, trial_days: event.target.value }))}
                        />
                    </label>

                    <div className="sm:col-span-2">
                        <p className="text-sm font-semibold">Tier features</p>
                        <div className="mt-2 flex gap-2">
                            <input
                                type="text"
                                className="min-h-11 flex-1 rounded-lg border border-[var(--rr-border)] bg-white px-3 py-2 text-sm focus:border-[var(--rr-primary)] focus:outline-none focus:ring-2 focus:ring-[var(--rr-primary)]/20"
                                value={featureInput}
                                onChange={(event) => setFeatureInput(event.target.value)}
                                onKeyDown={(event) => {
                                    if (event.key === 'Enter') {
                                        event.preventDefault();
                                        addFeature();
                                    }
                                }}
                                placeholder="Add a tier feature (e.g. Featured directory placement)"
                            />
                            <button type="button" onClick={addFeature} className="min-h-11 rounded-lg border border-[var(--rr-border)] px-4 text-sm font-semibold hover:bg-[var(--rr-neutral-light)]">
                                Add feature
                            </button>
                        </div>
                        {tierForm.features.length > 0 && (
                            <ul className="mt-3 space-y-2">
                                {tierForm.features.map((feat, index) => (
                                    <li key={`${feat}-${index}`} className="flex items-center justify-between gap-3 rounded-lg border border-[var(--rr-border)] bg-[var(--rr-background)] px-3 py-2 text-sm">
                                        <span>✓ {feat}</span>
                                        <button type="button" onClick={() => removeFeature(index)} className="text-xs font-semibold text-red-700 hover:underline">
                                            Remove
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-6 sm:col-span-2">
                        <label className="flex items-center gap-2 text-sm font-semibold">
                            <input
                                type="checkbox"
                                checked={tierForm.is_active}
                                onChange={(event) => setTierForm((c) => ({ ...c, is_active: event.target.checked }))}
                                className="size-4 accent-[var(--rr-primary)]"
                            />
                            Active (available on pricing & registration)
                        </label>
                        <label className="flex items-center gap-2 text-sm font-semibold">
                            <input
                                type="checkbox"
                                checked={tierForm.is_default}
                                onChange={(event) => setTierForm((c) => ({ ...c, is_default: event.target.checked }))}
                                className="size-4 accent-[var(--rr-primary)]"
                            />
                            Recommended / default tier
                        </label>
                    </div>

                    <div className="flex flex-wrap items-center gap-3 sm:col-span-2">
                        <button type="submit" disabled={tierSaving} className="min-h-11 rounded-lg bg-[var(--rr-primary)] px-5 text-sm font-semibold text-white hover:bg-[var(--rr-primary-light)] disabled:opacity-50">
                            {tierSaving ? 'Saving tier…' : editingPlanId ? 'Update tier' : 'Create tier'}
                        </button>
                        {editingPlanId && (
                            <button type="button" onClick={cancelEditPlan} className="min-h-11 rounded-lg border border-[var(--rr-border)] px-4 text-sm font-semibold hover:bg-[var(--rr-neutral-light)]">
                                Cancel edit
                            </button>
                        )}
                    </div>
                </form>

                <div className="mt-8 border-t border-[var(--rr-border)] pt-6">
                    <h4 className="text-sm font-semibold uppercase tracking-wide text-[var(--rr-neutral-mid)]">Configured tiers ({plans.length})</h4>
                    {plans.length === 0 ? (
                        <p className="mt-3 text-sm text-[var(--rr-neutral-mid)]">No membership tiers created yet.</p>
                    ) : (
                        <div className="mt-4 grid gap-4 md:grid-cols-2">
                            {plans.map((plan) => (
                                <article key={plan.id} className="flex flex-col justify-between rounded-xl border border-[var(--rr-border)] p-4">
                                    <div>
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <h5 className="font-semibold">{plan.name}</h5>
                                            <div className="flex flex-wrap gap-1.5 text-[11px] font-semibold">
                                                {plan.is_default && <span className="rounded-full bg-[var(--rr-accent-light)] px-2.5 py-0.5 text-[var(--rr-accent)]">Default</span>}
                                                <span className={`rounded-full px-2.5 py-0.5 ${plan.is_active ? 'bg-green-50 text-green-800' : 'bg-slate-100 text-slate-600'}`}>
                                                    {plan.is_active ? 'Active' : 'Inactive'}
                                                </span>
                                            </div>
                                        </div>
                                        {plan.description && <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">{plan.description}</p>}
                                        <p className="mt-2 text-sm font-semibold text-[var(--rr-primary)]">
                                            Monthly: {plan.monthly_price !== null ? `${plan.currency} ${plan.monthly_price}` : '—'} · Yearly: {plan.yearly_price !== null ? `${plan.currency} ${plan.yearly_price}` : '—'}
                                        </p>
                                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">
                                            Lock-in: {plan.lock_in_months > 0 ? `${plan.lock_in_months} months` : 'None'} · Order: {plan.sort_order}
                                        </p>
                                        {plan.features?.length > 0 && (
                                            <ul className="mt-2 space-y-1 text-xs text-[var(--rr-neutral-mid)]">
                                                {plan.features.map((feat, idx) => <li key={idx}>✓ {feat}</li>)}
                                            </ul>
                                        )}
                                    </div>
                                    <div className="mt-4 flex gap-2 border-t border-[var(--rr-border)] pt-3">
                                        <button type="button" onClick={() => startEditPlan(plan)} className="min-h-9 rounded-lg border border-[var(--rr-border)] px-3 text-xs font-semibold hover:bg-[var(--rr-neutral-light)]">
                                            Edit
                                        </button>
                                        <button type="button" onClick={() => deletePlan(plan)} className="min-h-9 rounded-lg border border-red-200 px-3 text-xs font-semibold text-red-700 hover:bg-red-50">
                                            Delete
                                        </button>
                                    </div>
                                </article>
                            ))}
                        </div>
                    )}
                </div>
            </section>

            <section className="rounded-xl border border-[var(--rr-border)] bg-white p-5 shadow-sm sm:p-6">
                <div className="max-w-2xl">
                    <p className="text-[10px] font-bold uppercase tracking-[0.15em] text-[var(--rr-accent)]">Fallback default pricing</p>
                    <h3 className="mt-1 text-lg font-semibold">Single-plan fallback pricing</h3>
                    <p className="mt-2 text-sm leading-6 text-[var(--rr-neutral-mid)]">Updates the fallback single-plan pricing when no custom tiers are configured, and sets the default plan entry.</p>
                </div>
                <form onSubmit={save} className="mt-6 grid gap-4 sm:grid-cols-2">
                    <label className="text-sm font-semibold">Amount
                        <div className="mt-1 flex min-h-11 items-center overflow-hidden rounded-lg border border-[var(--rr-border)] focus-within:border-[var(--rr-primary)] focus-within:ring-2 focus-within:ring-[var(--rr-primary)]/20">
                            <span className="px-3 text-sm text-[var(--rr-neutral-mid)]">{form.currency_symbol || '$'}</span>
                            <input aria-label="Membership amount" className="min-h-11 w-full border-0 py-2 pl-0 pr-3 text-sm focus:outline-none focus:ring-0" type="number" min="0" max="999999.99" step="0.01" value={form.amount} onChange={(event) => setForm((current) => ({ ...current, amount: event.target.value }))} placeholder="Leave blank to show pricing coming soon" />
                        </div>
                    </label>
                    <label className="text-sm font-semibold">Billing period
                        <select aria-label="Billing period" className={fieldClass} value={form.period} onChange={(event) => setForm((current) => ({ ...current, period: event.target.value }))}>
                            <option value="month">Monthly</option>
                            <option value="year">Yearly</option>
                        </select>
                    </label>
                    <div className="flex flex-wrap items-center gap-3 sm:col-span-2">
                        <button type="submit" disabled={saving} className="min-h-11 rounded-lg bg-[var(--rr-primary)] px-5 text-sm font-semibold text-white hover:bg-[var(--rr-primary-light)] disabled:opacity-50">{saving ? 'Saving…' : 'Save membership pricing'}</button>
                        <button type="button" onClick={load} disabled={saving} className="min-h-11 rounded-lg border border-[var(--rr-border)] px-4 text-sm font-semibold hover:bg-[var(--rr-neutral-light)] disabled:opacity-50">Reload</button>
                    </div>
                </form>
            </section>

            <section className="rounded-xl border border-dashed border-[var(--rr-border)] bg-white p-5 sm:p-6">
                <p className="text-[10px] font-bold uppercase tracking-[0.15em] text-[var(--rr-neutral-mid)]">Later phase</p>
                <h3 className="mt-1 text-lg font-semibold">Public page content management</h3>
                <p className="mt-2 max-w-2xl text-sm leading-6 text-[var(--rr-neutral-mid)]">{data?.website_content?.description || 'Editing public page content will be added in a later phase.'} Public pages remain Blade-rendered.</p>
                <span className="mt-4 inline-flex rounded-full bg-[var(--rr-neutral-light)] px-3 py-1 text-xs font-semibold text-[var(--rr-neutral-mid)]">Not available yet</span>
            </section>
        </div>
    );
}

const fieldClass = 'mt-1 min-h-11 w-full rounded-lg border border-[var(--rr-border)] bg-white px-3 py-2 text-sm focus:border-[var(--rr-primary)] focus:outline-none focus:ring-2 focus:ring-[var(--rr-primary)]/20';
