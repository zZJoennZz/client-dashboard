import React, { useMemo, useState } from 'react';
import { Card, DashboardLink, EmptyState, PageHeading, Status } from '../components/UI';

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

async function postJson(url, body = {}) {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        body: JSON.stringify(body),
    });

    const payload = await response.json().catch(() => ({}));
    if (!response.ok) {
        const errors = Object.values(payload.errors ?? {}).flat();
        throw new Error(errors.join(' ') || payload.message || `Request failed (HTTP ${response.status}).`);
    }

    return payload;
}

function formatMoney(amount, currency = 'USD') {
    if (amount === null || amount === undefined || amount === '') return 'N/A';
    return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(Number(amount));
}

export default function Membership({ data, navigate, onRefresh }) {
    const membership = data.membership;
    const plans = data.membership_plans ?? [];
    const stripeConfigured = Boolean(data.stripe_configured);
    const canWriteMembership = data.module_permissions?.membership?.write !== false;

    const checkoutStatus = useMemo(() => {
        const params = new URLSearchParams(window.location.search);
        return { status: params.get('checkout'), reason: params.get('reason') };
    }, []);

    const [interval, setInterval] = useState(
        membership?.billing_interval === 'year' ? 'year' : 'month'
    );
    const [busyKey, setBusyKey] = useState('');
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [cancelReason, setCancelReason] = useState('');
    const [cancelOpen, setCancelOpen] = useState(false);

    if (data.user.is_super_admin) {
        const businessesWithMemberships = data.businesses.filter((business) => business.membership);

        return (
            <div>
                <PageHeading eyebrow="System Administrator" title="Memberships">
                    Membership plans and status across all businesses.
                </PageHeading>
                <Card>
                    {businessesWithMemberships.length === 0 ? (
                        <EmptyState title="No membership records found">Membership records will appear here as businesses join.</EmptyState>
                    ) : (
                        <div className="divide-y divide-[var(--rr-border)]">
                            {businessesWithMemberships.map((business) => (
                                <article key={business.id} className="flex flex-col gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <h2 className="font-semibold">{business.name}</h2>
                                        <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">
                                            {business.membership.plan || 'Membership plan'} ({business.membership.billing_interval === 'year' ? 'Yearly' : 'Monthly'}) · Started {business.membership.start_date || 'date not recorded'} · Renewal {business.membership.end_date || 'not set'}
                                        </p>
                                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">
                                            Payment: {business.membership.payment_is_simulated ? 'simulated for testing; no payment collected' : business.membership.payment_status || 'not recorded'}
                                            {business.membership.lock_in_ends_at && ` · Lock-in until ${business.membership.lock_in_ends_at}`}
                                        </p>
                                    </div>
                                    <Status tone={business.membership.status === 'active' ? 'success' : 'neutral'}>{business.membership.status}</Status>
                                </article>
                            ))}
                        </div>
                    )}
                </Card>
            </div>
        );
    }

    async function startCheckout(planId, chosenInterval, key) {
        setBusyKey(key);
        setError('');
        setNotice('');
        try {
            const result = await postJson('/dashboard/billing/membership/checkout', {
                plan_id: planId,
                billing_interval: chosenInterval,
                business_id: data.business?.id ?? null,
            });
            if (result.url) {
                window.location.assign(result.url);
            }
        } catch (requestError) {
            setError(requestError.message);
            setBusyKey('');
        }
    }

    async function openBillingPortal() {
        setBusyKey('portal');
        setError('');
        setNotice('');
        try {
            const result = await postJson('/dashboard/billing/portal', {
                business_id: data.business?.id ?? null,
            });
            if (result.url) {
                window.location.assign(result.url);
            }
        } catch (requestError) {
            setError(requestError.message);
            setBusyKey('');
        }
    }

    async function submitCancel(event) {
        event.preventDefault();
        setBusyKey('cancel');
        setError('');
        setNotice('');
        try {
            const result = await postJson('/dashboard/billing/membership/cancel', {
                business_id: data.business?.id ?? null,
                reason: cancelReason || null,
            });
            setNotice(result.message);
            setCancelOpen(false);
            setCancelReason('');
            await onRefresh();
        } catch (requestError) {
            setError(requestError.message);
        } finally {
            setBusyKey('');
        }
    }

    const currentPlanPrice = membership?.price !== null && membership?.price !== undefined
        ? Number(membership.price)
        : null;

    return (
        <div className="space-y-6">
            <PageHeading eyebrow="Your account" title="Membership & billing">
                Manage your membership tier, billing interval, lock-in commitment, and Stripe billing details.
            </PageHeading>

            {checkoutStatus.status === 'success' && (
                <div role="status" className="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-900">
                    Your Stripe payment succeeded and your membership is now active.
                </div>
            )}
            {checkoutStatus.status === 'cancelled' && (
                <div role="status" className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    Stripe checkout was cancelled. You can complete payment anytime below.
                </div>
            )}
            {checkoutStatus.status === 'failed' && (
                <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                    <strong>Payment not completed.</strong> {checkoutStatus.reason || 'Stripe could not confirm the payment. You can retry membership checkout below.'}
                </div>
            )}
            {data.payment_error && (
                <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                    <strong>Payment issue.</strong> {data.payment_error.message}
                </div>
            )}
            {notice && <div role="status" className="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-900">{notice}</div>}
            {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{error}</div>}

            {!membership ? (
                <Card>
                    <EmptyState title="No membership record found">
                        There is currently no membership associated with your active business account. Choose a tier below to subscribe.
                    </EmptyState>
                </Card>
            ) : (
                <Card
                    eyebrow="Current membership"
                    title={membership.plan || 'Membership plan'}
                    action={
                        <div className="flex flex-wrap items-center gap-2">
                            <Status tone={membership.status === 'active' ? 'success' : 'warning'}>{membership.status.replaceAll('_', ' ')}</Status>
                            {membership.cancel_at_period_end && <Status tone="warning">Cancels at period end</Status>}
                        </div>
                    }
                >
                    <div className="mt-4 flex flex-wrap items-center gap-3 text-sm text-[var(--rr-neutral-mid)]">
                        <span>
                            {membership.price !== null && membership.price !== undefined
                                ? `${formatMoney(membership.price, membership.currency)} / ${membership.billing_interval === 'year' ? 'year' : 'month'}`
                                : 'Pricing not set'}
                        </span>
                        <span>· Started {membership.start_date || 'pending activation'}</span>
                        <span>· Renewal {membership.end_date || 'not set'}</span>
                    </div>

                    <div className="mt-6 grid gap-5 border-t border-[var(--rr-border)] pt-5 sm:grid-cols-3">
                        <div>
                            <p className="text-[10px] font-bold uppercase tracking-[0.13em] text-[var(--rr-neutral-mid)]">Payment status</p>
                            <p className="mt-1 text-sm font-medium">
                                {membership.payment_is_simulated ? 'Simulated for testing' : (membership.payment_status || 'Not recorded')}
                            </p>
                        </div>
                        <div>
                            <p className="text-[10px] font-bold uppercase tracking-[0.13em] text-[var(--rr-neutral-mid)]">Billing cycle</p>
                            <p className="mt-1 text-sm font-medium capitalize">{membership.billing_interval === 'year' ? 'Yearly' : 'Monthly'}</p>
                        </div>
                        <div>
                            <p className="text-[10px] font-bold uppercase tracking-[0.13em] text-[var(--rr-neutral-mid)]">Lock-in commitment</p>
                            <p className="mt-1 text-sm font-medium">
                                {membership.is_locked_in
                                    ? `Locked in until ${membership.lock_in_ends_at}`
                                    : membership.lock_in_months > 0
                                        ? `${membership.lock_in_months}-month commitment completed`
                                        : 'No lock-in period'}
                            </p>
                        </div>
                    </div>

                    {membership.features?.length > 0 && (
                        <div className="mt-5 border-t border-[var(--rr-border)] pt-5">
                            <p className="text-xs font-semibold uppercase tracking-wide text-[var(--rr-neutral-mid)]">Included in your tier</p>
                            <ul className="mt-3 grid gap-2 text-sm text-[var(--rr-neutral-dark)] sm:grid-cols-2">
                                {membership.features.map((feature, index) => (
                                    <li key={`${feature}-${index}`} className="flex items-start gap-2">
                                        <span className="text-[var(--rr-accent)]" aria-hidden="true">✓</span>
                                        <span>{feature}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <div className="mt-6 flex flex-wrap items-center gap-3 border-t border-[var(--rr-border)] pt-5">
                        {stripeConfigured && canWriteMembership && membership.plan_id && (membership.status !== 'active' || membership.payment_status !== 'paid') && (
                            <button
                                type="button"
                                disabled={busyKey !== ''}
                                onClick={() => startCheckout(membership.plan_id, membership.billing_interval || 'month', 'complete-current')}
                                className="min-h-11 rounded-lg bg-[var(--rr-highlight)] px-5 text-sm font-semibold text-white hover:bg-[var(--rr-highlight-hover)] disabled:opacity-50"
                            >
                                {busyKey === 'complete-current' ? 'Redirecting to Stripe…' : 'Complete payment with Stripe'}
                            </button>
                        )}

                        {stripeConfigured && canWriteMembership && membership.has_stripe_customer && (
                            <button
                                type="button"
                                disabled={busyKey !== ''}
                                onClick={openBillingPortal}
                                className="min-h-11 rounded-lg border border-[var(--rr-border)] px-4 text-sm font-semibold hover:bg-[var(--rr-neutral-light)] disabled:opacity-50"
                            >
                                {busyKey === 'portal' ? 'Opening Stripe…' : 'Manage payment method & invoices'}
                            </button>
                        )}

                        {membership.status === 'active' && (
                            <DashboardLink
                                href="/dashboard/addons"
                                navigate={navigate}
                                className="inline-flex min-h-11 items-center rounded-lg border border-[var(--rr-border)] px-4 text-sm font-semibold text-[var(--rr-primary)] hover:bg-[var(--rr-neutral-light)]"
                            >
                                Browse member add-ons & products →
                            </DashboardLink>
                        )}

                        {canWriteMembership && membership.can_self_cancel && (
                            <button
                                type="button"
                                onClick={() => setCancelOpen((open) => !open)}
                                className="min-h-11 rounded-lg border border-red-200 px-4 text-sm font-semibold text-red-700 hover:bg-red-50"
                            >
                                Cancel membership
                            </button>
                        )}
                    </div>

                    {membership.is_locked_in && (
                        <p className="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900">
                            Your plan includes a {membership.lock_in_months}-month commitment through {membership.lock_in_ends_at}. Self-cancellation and downgrades are disabled during the lock-in period.
                        </p>
                    )}

                    {cancelOpen && (
                        <form onSubmit={submitCancel} className="mt-4 space-y-3 rounded-xl border border-red-200 bg-red-50/50 p-4">
                            <p className="text-sm font-semibold text-red-900">Confirm membership cancellation</p>
                            <p className="text-xs text-red-800">Your membership will remain active through the end of the current billing period.</p>
                            <label className="block text-xs font-semibold text-[var(--rr-neutral-dark)]">
                                Reason (optional)
                                <input
                                    type="text"
                                    value={cancelReason}
                                    onChange={(event) => setCancelReason(event.target.value)}
                                    className="mt-1 min-h-10 w-full rounded-lg border border-[var(--rr-border)] bg-white px-3 text-sm"
                                    placeholder="Share why you're cancelling"
                                />
                            </label>
                            <div className="flex gap-2">
                                <button type="submit" disabled={busyKey !== ''} className="min-h-10 rounded-lg bg-red-700 px-4 text-xs font-semibold text-white hover:bg-red-800 disabled:opacity-50">
                                    {busyKey === 'cancel' ? 'Cancelling…' : 'Confirm cancellation'}
                                </button>
                                <button type="button" onClick={() => setCancelOpen(false)} className="min-h-10 rounded-lg border border-[var(--rr-border)] bg-white px-4 text-xs font-semibold">
                                    Keep membership
                                </button>
                            </div>
                        </form>
                    )}
                </Card>
            )}

            {plans.length > 0 && (
                <Card
                    eyebrow="Membership tiers"
                    title="Available plans"
                    action={
                        <div className="inline-flex rounded-full border border-[var(--rr-border)] bg-[var(--rr-neutral-light)] p-1" role="group" aria-label="Billing interval">
                            <button
                                type="button"
                                aria-pressed={interval === 'month'}
                                onClick={() => setInterval('month')}
                                className={`min-h-9 rounded-full px-4 text-xs font-semibold transition ${interval === 'month' ? 'bg-[var(--rr-primary)] text-white' : 'text-[var(--rr-neutral-dark)]'}`}
                            >
                                Monthly
                            </button>
                            <button
                                type="button"
                                aria-pressed={interval === 'year'}
                                onClick={() => setInterval('year')}
                                className={`min-h-9 rounded-full px-4 text-xs font-semibold transition ${interval === 'year' ? 'bg-[var(--rr-primary)] text-white' : 'text-[var(--rr-neutral-dark)]'}`}
                            >
                                Yearly
                            </button>
                        </div>
                    }
                >
                    <div className="mt-5 grid gap-5 md:grid-cols-2 lg:grid-cols-3">
                        {plans.map((plan) => {
                            const monthly = plan.monthly_price;
                            const yearly = plan.yearly_price;
                            const actualInterval = interval === 'year'
                                ? (yearly !== null ? 'year' : 'month')
                                : (monthly !== null ? 'month' : 'year');
                            const price = actualInterval === 'year' ? yearly : monthly;
                            const isCurrent = membership?.status === 'active'
                                && membership?.plan_id === plan.id
                                && membership?.billing_interval === actualInterval;
                            const isLockedDowngrade = Boolean(
                                membership?.status === 'active'
                                && membership?.is_locked_in
                                && currentPlanPrice !== null
                                && price !== null
                                && Number(price) < currentPlanPrice
                            );

                            return (
                                <article
                                    key={plan.id}
                                    className={`flex flex-col rounded-xl border p-5 ${isCurrent ? 'border-[var(--rr-primary)] bg-[var(--rr-accent-light)]/20' : 'border-[var(--rr-border)] bg-white'}`}
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <h3 className="text-lg font-semibold">{plan.name}</h3>
                                        {isCurrent && <Status tone="success">Current</Status>}
                                    </div>
                                    {plan.description && <p className="mt-1 text-xs leading-5 text-[var(--rr-neutral-mid)]">{plan.description}</p>}
                                    <p className="mt-4 text-2xl font-bold text-[var(--rr-primary)]">
                                        {price !== null ? `${formatMoney(price, plan.currency)} / ${actualInterval}` : 'Unavailable'}
                                    </p>
                                    <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">
                                        {plan.lock_in_months > 0 ? `${plan.lock_in_months}-month lock-in period` : 'No lock-in period'}
                                    </p>

                                    {plan.features?.length > 0 && (
                                        <ul className="mt-4 flex-1 space-y-2 text-xs text-[var(--rr-neutral-dark)]">
                                            {plan.features.map((feature, index) => (
                                                <li key={`${plan.id}-feat-${index}`} className="flex items-start gap-2">
                                                    <span className="text-[var(--rr-accent)]" aria-hidden="true">✓</span>
                                                    <span>{feature}</span>
                                                </li>
                                            ))}
                                        </ul>
                                    )}

                                    {canWriteMembership && (
                                        <div className="mt-5 pt-3">
                                            {!stripeConfigured ? (
                                                <p className="text-xs text-[var(--rr-neutral-mid)]">Stripe checkout is not configured yet.</p>
                                            ) : isCurrent ? (
                                                <span className="inline-flex min-h-10 w-full items-center justify-center rounded-lg border border-[var(--rr-border)] bg-[var(--rr-neutral-light)] px-4 text-xs font-semibold text-[var(--rr-neutral-mid)]">
                                                    Active plan
                                                </span>
                                            ) : isLockedDowngrade ? (
                                                <span className="inline-flex min-h-10 w-full items-center justify-center rounded-lg border border-amber-200 bg-amber-50 px-3 text-center text-xs font-medium text-amber-900">
                                                    Locked in until {membership.lock_in_ends_at}
                                                </span>
                                            ) : (
                                                <button
                                                    type="button"
                                                    disabled={busyKey !== '' || price === null || Number(price) <= 0}
                                                    onClick={() => startCheckout(plan.id, actualInterval, `plan-${plan.id}-${actualInterval}`)}
                                                    className="min-h-10 w-full rounded-lg bg-[var(--rr-primary)] px-4 text-xs font-semibold text-white hover:bg-[var(--rr-primary-light)] disabled:opacity-50"
                                                >
                                                    {busyKey === `plan-${plan.id}-${actualInterval}`
                                                        ? 'Redirecting to Stripe…'
                                                        : membership?.status === 'active'
                                                            ? `Switch to ${plan.name}`
                                                            : `Subscribe with Stripe`}
                                                </button>
                                            )}
                                        </div>
                                    )}
                                </article>
                            );
                        })}
                    </div>
                </Card>
            )}

            <Card eyebrow="Payment history" title="Subscription and add-on transactions">
                {(data.transactions ?? []).length === 0 ? (
                    <EmptyState title="No transactions recorded">Confirmed and failed Stripe billing attempts will appear here.</EmptyState>
                ) : (
                    <div className="divide-y divide-[var(--rr-border)]">
                        {data.transactions.map((transaction) => (
                            <article key={transaction.id} className="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p className="font-semibold capitalize">{transaction.type.replaceAll('_', ' ')}</p>
                                    <p className="text-xs text-[var(--rr-neutral-mid)]">{transaction.paid_at || transaction.created_at || 'Payment pending'}</p>
                                    {(transaction.subscription_id || transaction.payment_intent_id) && (
                                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">
                                            {transaction.subscription_id ? `Subscription ${transaction.subscription_id}` : `Payment ${transaction.payment_intent_id}`}
                                        </p>
                                    )}
                                    {transaction.status === 'failed' && (transaction.failure_code || transaction.failure_message) && (
                                        <p className="mt-1 text-xs text-red-700">{transaction.failure_code ? `${transaction.failure_code}: ` : ''}{transaction.failure_message}</p>
                                    )}
                                </div>
                                <div className="flex items-center gap-3">
                                    <Status tone={transaction.status === 'succeeded' ? 'success' : 'warning'}>{transaction.status}</Status>
                                    <strong>{formatMoney(transaction.amount, transaction.currency)}</strong>
                                </div>
                            </article>
                        ))}
                    </div>
                )}
            </Card>
        </div>
    );
}
