import React, { useMemo, useState } from 'react';
import { Card, DashboardLink, EmptyState, PageHeading, Status } from '../components/UI';

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

function formatMoney(amount, currency = 'USD') {
    if (amount === null || amount === undefined || amount === '') return 'N/A';
    return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(Number(amount));
}

export default function Addons({ data, navigate, onRefresh }) {
    const membership = data.membership;
    const services = data.addon_services ?? [];
    const orders = data.addon_orders ?? [];
    const addonProducts = data.addon_products ?? [];
    const memberAddons = data.member_addons ?? [];
    const transactions = data.transactions ?? [];
    const stripeConfigured = Boolean(data.stripe_configured);
    const canWriteAddons = data.module_permissions?.addons?.write !== false;
    const canManageBusiness = Boolean(data.business?.can_manage_profile);
    const isActiveMember = membership?.status === 'active';

    const checkoutStatus = useMemo(() => {
        const params = new URLSearchParams(window.location.search);
        return {
            status: params.get('checkout'),
            order: params.get('order'),
            reason: params.get('reason'),
        };
    }, []);

    const [quantities, setQuantities] = useState({});
    const [notesByService, setNotesByService] = useState({});
    const [busyServiceId, setBusyServiceId] = useState(null);
    const [busyAddonId, setBusyAddonId] = useState(null);
    const [quoteDetails, setQuoteDetails] = useState({});
    const [error, setError] = useState('');

    async function addonRequest(url, body = {}) {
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

    async function purchaseAddon(product) {
        setBusyAddonId(product.id);
        setError('');
        try {
            if (product.pricing_type === 'rfq') {
                await addonRequest(`/dashboard/addons/${product.id}/quote`, {
                    business_id: data.business?.id,
                    details: quoteDetails[product.id] || null,
                });
                await onRefresh?.();
                return;
            }

            const result = await addonRequest(`/dashboard/addons/${product.id}/purchase`, {
                business_id: data.business?.id,
            });
            if (result.url) window.location.assign(result.url);
        } catch (requestError) {
            setError(requestError.message);
        } finally {
            setBusyAddonId(null);
        }
    }

    async function updateMemberAddon(memberAddon, action) {
        setBusyAddonId(`member-${memberAddon.id}`);
        setError('');
        try {
            const result = await addonRequest(`/dashboard/member-addons/${memberAddon.id}/${action}`);
            if (result.url) {
                window.location.assign(result.url);
                return;
            }
            await onRefresh?.();
        } catch (requestError) {
            setError(requestError.message);
        } finally {
            setBusyAddonId(null);
        }
    }

    async function purchaseService(service) {
        setBusyServiceId(service.id);
        setError('');
        try {
            const response = await fetch('/dashboard/addons/checkout', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({
                    service_id: service.id,
                    quantity: Number(quantities[service.id] ?? 1),
                    notes: notesByService[service.id] || null,
                    business_id: data.business?.id ?? null,
                }),
            });

            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                const errors = Object.values(payload.errors ?? {}).flat();
                throw new Error(errors.join(' ') || payload.message || `Checkout failed (HTTP ${response.status}).`);
            }

            if (payload.url) {
                window.location.assign(payload.url);
            }
        } catch (requestError) {
            setError(requestError.message);
            setBusyServiceId(null);
        }
    }

    return (
        <div className="space-y-6">
            <PageHeading eyebrow="Member marketplace" title="Add-ons & individual products">
                Purchase one-time promotional add-ons, spotlights, and premium services for your business.
            </PageHeading>

            {checkoutStatus.status === 'success' && (
                <div role="status" className="rounded-xl border border-green-200 bg-green-50 p-4 text-sm text-green-900">
                    Payment received! Order {checkoutStatus.order ? <strong>{checkoutStatus.order}</strong> : ''} has been submitted for fulfillment.
                </div>
            )}
            {checkoutStatus.status === 'cancelled' && (
                <div role="status" className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    Checkout was cancelled. Your order has not been paid.
                </div>
            )}
            {checkoutStatus.status === 'failed' && (
                <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                    <strong>Payment not completed.</strong> {checkoutStatus.reason || 'Stripe could not confirm your payment. Please retry when you are ready.'}
                </div>
            )}
            {data.payment_error && (
                <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
                    <strong>Payment issue.</strong> {data.payment_error.message}
                </div>
            )}
            {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{error}</div>}

            {isActiveMember && !data.user.is_super_admin && (
                <Card eyebrow="New add-on products" title="Subscriptions, one-time purchases & quotes">
                    {addonProducts.length === 0 ? (
                        <EmptyState title="No add-on products available">New products from the team will appear here.</EmptyState>
                    ) : (
                        <div className="mt-4 grid gap-5 md:grid-cols-2 lg:grid-cols-3">
                            {addonProducts.map((product) => (
                                <article key={product.id} className="flex flex-col rounded-xl border border-[var(--rr-border)] bg-white p-5">
                                    <h3 className="font-semibold">{product.name}</h3>
                                    {product.description && <p className="mt-2 flex-1 text-sm leading-6 text-[var(--rr-neutral-mid)]">{product.description}</p>}
                                    <p className="mt-4 text-sm font-semibold text-[var(--rr-primary)]">
                                        {product.pricing_type === 'rfq'
                                            ? 'Request a quote'
                                            : product.pricing_type === 'one_time'
                                                ? formatMoney(product.base_price, product.currency)
                                                : `${formatMoney(product.base_price, product.currency)} / month`}
                                    </p>
                                    {product.pricing_type === 'monthly_lockin' && (
                                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">{product.lock_in_period_months}-month minimum commitment</p>
                                    )}
                                    {product.pricing_type === 'monthly_setup_fee' && (
                                        <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">One-time setup fee: {formatMoney(product.setup_fee, product.currency)}</p>
                                    )}
                                    {product.pricing_type === 'rfq' && (
                                        <label className="mt-3 block text-xs font-semibold">
                                            Request details (optional)
                                            <textarea
                                                value={quoteDetails[product.id] ?? ''}
                                                onChange={(event) => setQuoteDetails((current) => ({ ...current, [product.id]: event.target.value }))}
                                                maxLength={5000}
                                                rows="3"
                                                className="mt-1 block w-full rounded-lg border border-[var(--rr-border)] px-3 py-2 text-sm font-normal"
                                            />
                                        </label>
                                    )}
                                    {canWriteAddons && canManageBusiness && (
                                        <button
                                            type="button"
                                            disabled={!stripeConfigured && product.pricing_type !== 'rfq' || busyAddonId !== null}
                                            onClick={() => purchaseAddon(product)}
                                            className="mt-4 min-h-11 rounded-lg bg-[var(--rr-highlight)] px-4 text-sm font-semibold text-white hover:bg-[var(--rr-highlight-hover)] disabled:opacity-50"
                                        >
                                            {busyAddonId === product.id
                                                ? 'Working…'
                                                : product.pricing_type === 'rfq'
                                                    ? 'Request quote'
                                                    : stripeConfigured
                                                        ? 'Continue to Stripe'
                                                        : 'Stripe checkout not configured'}
                                        </button>
                                    )}
                                </article>
                            ))}
                        </div>
                    )}
                </Card>
            )}

            <Card eyebrow="Subscriptions & quote requests" title="My add-ons">
                {memberAddons.length === 0 ? (
                    <EmptyState title="No add-ons yet">Your add-on subscriptions, purchases, and quote requests will appear here.</EmptyState>
                ) : (
                    <div className="divide-y divide-[var(--rr-border)]">
                        {memberAddons.map((memberAddon) => (
                            <article key={memberAddon.id} className="flex flex-col gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="font-semibold">{memberAddon.product_name}</h3>
                                        <Status tone={memberAddon.status === 'active' ? 'success' : 'warning'}>{memberAddon.status.replaceAll('_', ' ')}</Status>
                                    </div>
                                    {memberAddon.request_details && <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">{memberAddon.request_details}</p>}
                                    {memberAddon.quoted_price && <p className="mt-1 text-sm">{formatMoney(memberAddon.quoted_price, memberAddon.currency)}{memberAddon.quote_expires_at ? ` · Expires ${memberAddon.quote_expires_at}` : ''}</p>}
                                    {memberAddon.is_locked_in && <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">Locked in until {memberAddon.lock_in_until}</p>}
                                    {memberAddon.status === 'active' && memberAddon.pricing_type === 'monthly_lockin' && !memberAddon.lock_in_until && <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">Lock-in period confirmation is pending.</p>}
                                    {memberAddon.cancel_at_period_end && <p className="mt-1 text-xs text-amber-800">Cancellation scheduled for the end of the billing period.</p>}
                                </div>
                                {canWriteAddons && canManageBusiness && (
                                    <div className="flex flex-wrap gap-2">
                                        {memberAddon.status === 'quoted' && <>
                                            <button type="button" disabled={busyAddonId !== null} onClick={() => updateMemberAddon(memberAddon, 'accept')} className="min-h-10 rounded-lg bg-[var(--rr-primary)] px-3 text-xs font-semibold text-white">Accept & pay</button>
                                            <button type="button" disabled={busyAddonId !== null} onClick={() => updateMemberAddon(memberAddon, 'decline')} className="min-h-10 rounded-lg border border-[var(--rr-border)] px-3 text-xs font-semibold">Decline</button>
                                        </>}
                                        {memberAddon.status === 'accepted' && memberAddon.pricing_type === 'rfq' && (
                                            <button type="button" disabled={busyAddonId !== null} onClick={() => updateMemberAddon(memberAddon, 'accept')} className="min-h-10 rounded-lg bg-[var(--rr-primary)] px-3 text-xs font-semibold text-white">Retry payment</button>
                                        )}
                                        {memberAddon.can_cancel && (
                                            <button type="button" disabled={busyAddonId !== null} onClick={() => updateMemberAddon(memberAddon, 'cancel')} className="min-h-10 rounded-lg border border-red-200 px-3 text-xs font-semibold text-red-700">Cancel at period end</button>
                                        )}
                                    </div>
                                )}
                            </article>
                        ))}
                    </div>
                )}
            </Card>

            {!isActiveMember && !data.user.is_super_admin && (
                <Card>
                    <EmptyState title="Active membership required">
                        Add-ons and individual products are available exclusively once your business has an active membership.
                    </EmptyState>
                    <div className="mt-4 flex justify-center">
                        <DashboardLink
                            href="/dashboard/membership"
                            navigate={navigate}
                            className="inline-flex min-h-11 items-center rounded-lg bg-[var(--rr-primary)] px-5 text-sm font-semibold text-white hover:bg-[var(--rr-primary-light)]"
                        >
                            Go to Membership →
                        </DashboardLink>
                    </div>
                </Card>
            )}

            {(isActiveMember || data.user.is_super_admin) && (
                <Card eyebrow="Catalog" title="Available add-ons & services">
                    {services.length === 0 ? (
                        <EmptyState title="No add-ons available yet">
                            Individual products and promotional add-ons added by the team will appear here.
                        </EmptyState>
                    ) : (
                        <div className="mt-4 grid gap-5 md:grid-cols-2 lg:grid-cols-3">
                            {services.map((service) => {
                                const quantity = Number(quantities[service.id] ?? 1);
                                const lineTotal = Number(service.price) * quantity;

                                return (
                                    <article key={service.id} className="flex flex-col rounded-xl border border-[var(--rr-border)] bg-white p-5">
                                        <div className="flex items-start justify-between gap-2">
                                            <h3 className="text-base font-semibold text-[var(--rr-neutral-dark)]">{service.name}</h3>
                                            {service.is_featured && <Status tone="success">Featured</Status>}
                                        </div>
                                        {service.description && (
                                            <p className="mt-2 flex-1 text-sm leading-6 text-[var(--rr-neutral-mid)]">{service.description}</p>
                                        )}
                                        <p className="mt-4 text-2xl font-bold text-[var(--rr-primary)]">
                                            {formatMoney(service.price, service.currency)}
                                        </p>

                                        {canWriteAddons && !data.user.is_super_admin && (
                                            <div className="mt-4 space-y-3 border-t border-[var(--rr-border)] pt-4">
                                                <div className="flex items-center gap-3">
                                                    <label className="text-xs font-semibold text-[var(--rr-neutral-dark)]">
                                                        Quantity
                                                        <input
                                                            type="number"
                                                            min="1"
                                                            max="100"
                                                            value={quantity}
                                                            onChange={(event) => setQuantities((current) => ({
                                                                ...current,
                                                                [service.id]: Math.max(1, Math.min(100, Number(event.target.value) || 1)),
                                                            }))}
                                                            className="mt-1 block min-h-10 w-24 rounded-lg border border-[var(--rr-border)] px-3 text-sm"
                                                        />
                                                    </label>
                                                    <div className="pt-4 text-xs text-[var(--rr-neutral-mid)]">
                                                        Total: <strong className="text-[var(--rr-neutral-dark)]">{formatMoney(lineTotal, service.currency)}</strong>
                                                    </div>
                                                </div>
                                                <label className="block text-xs font-semibold text-[var(--rr-neutral-dark)]">
                                                    Notes (optional)
                                                    <input
                                                        type="text"
                                                        value={notesByService[service.id] ?? ''}
                                                        onChange={(event) => setNotesByService((current) => ({
                                                            ...current,
                                                            [service.id]: event.target.value,
                                                        }))}
                                                        placeholder="Campaign details or preferred dates"
                                                        className="mt-1 block min-h-10 w-full rounded-lg border border-[var(--rr-border)] px-3 text-sm font-normal"
                                                    />
                                                </label>
                                                <button
                                                    type="button"
                                                    disabled={!stripeConfigured || busyServiceId !== null || Number(service.price) <= 0}
                                                    onClick={() => purchaseService(service)}
                                                    className="min-h-11 w-full rounded-lg bg-[var(--rr-highlight)] px-4 text-sm font-semibold text-white hover:bg-[var(--rr-highlight-hover)] disabled:opacity-50"
                                                >
                                                    {busyServiceId === service.id
                                                        ? 'Redirecting to Stripe…'
                                                        : stripeConfigured
                                                            ? `Buy with Stripe · ${formatMoney(lineTotal, service.currency)}`
                                                            : 'Stripe checkout not configured'}
                                                </button>
                                            </div>
                                        )}
                                    </article>
                                );
                            })}
                        </div>
                    )}
                </Card>
            )}

            <Card eyebrow="Purchase history" title="Your add-on orders">
                {orders.length === 0 ? (
                    <EmptyState title="No add-on orders yet">
                        Completed and pending add-on orders for your business will appear here.
                    </EmptyState>
                ) : (
                    <div className="mt-4 divide-y divide-[var(--rr-border)]">
                        {orders.map((order) => (
                            <article key={order.id} className="flex flex-col gap-3 py-4 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="font-semibold">{order.order_number}</h3>
                                        <Status tone={order.payment_status === 'paid' ? 'success' : 'warning'}>{order.payment_status.replaceAll('_', ' ')}</Status>
                                        <Status tone="neutral">{order.status.replaceAll('_', ' ')}</Status>
                                    </div>
                                    <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">
                                        {order.items.map((item) => `${item.quantity}× ${item.service_name}`).join(', ')} · {formatMoney(order.total, order.currency)}
                                    </p>
                                    {order.notes && <p className="mt-1 text-xs text-[var(--rr-neutral-mid)]">Notes: {order.notes}</p>}
                                </div>
                                <p className="text-xs text-[var(--rr-neutral-mid)]">{order.submitted_at}</p>
                            </article>
                        ))}
                    </div>
                )}
            </Card>

            <Card eyebrow="Payments" title="Transaction history">
                {transactions.length === 0 ? (
                    <EmptyState title="No transactions recorded">Subscription and add-on payments will appear here after Stripe confirms them.</EmptyState>
                ) : (
                    <div className="divide-y divide-[var(--rr-border)]">
                        {transactions.map((transaction) => (
                            <article key={transaction.id} className="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p className="font-semibold">{transaction.type.replaceAll('_', ' ')}</p>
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
