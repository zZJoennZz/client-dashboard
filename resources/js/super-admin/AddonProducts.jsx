import React, { useEffect, useState } from 'react';

const fieldClass = 'mt-1 min-h-10 w-full rounded-lg border border-[var(--rr-border)] bg-white px-3 text-sm';
const buttonClass = 'min-h-10 rounded-lg bg-[var(--rr-primary)] px-4 text-xs font-semibold text-white disabled:opacity-50';
const secondaryClass = 'min-h-10 rounded-lg border border-[var(--rr-border)] px-3 text-xs font-semibold disabled:opacity-50';

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
}

async function requestJson(url, options = {}) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(options.body ? { 'X-CSRF-TOKEN': csrfToken(), 'Content-Type': 'application/json' } : {}),
            ...options.headers,
        },
    });
    const payload = response.status === 204 ? null : await response.json().catch(() => ({}));
    if (!response.ok) {
        const errors = Object.values(payload.errors ?? {}).flat();
        throw new Error(errors.join(' ') || payload.message || `Request failed (HTTP ${response.status}).`);
    }

    return payload;
}

const blankProduct = {
    name: '',
    description: '',
    pricing_type: 'one_time',
    base_price: '',
    lock_in_period_months: '',
    setup_fee: '',
    currency: 'USD',
    is_active: true,
};

export default function AddonProducts({ productsUrl, quotesUrl, canManage }) {
    const [products, setProducts] = useState([]);
    const [quotes, setQuotes] = useState([]);
    const [product, setProduct] = useState(blankProduct);
    const [editingId, setEditingId] = useState(null);
    const [quotePrices, setQuotePrices] = useState({});
    const [quoteExpiries, setQuoteExpiries] = useState({});
    const [loading, setLoading] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');

    async function refresh() {
        setLoading(true);
        setError('');
        try {
            const [productPayload, quotePayload] = await Promise.all([
                requestJson(productsUrl),
                requestJson(quotesUrl),
            ]);
            setProducts(productPayload.data ?? []);
            setQuotes(quotePayload.data ?? []);
        } catch (requestError) {
            setError(requestError.message);
        } finally {
            setLoading(false);
        }
    }

    useEffect(() => { refresh(); }, [productsUrl, quotesUrl]);

    function editProduct(row) {
        setEditingId(row.id);
        setProduct({
            name: row.name,
            description: row.description ?? '',
            pricing_type: row.pricing_type,
            base_price: row.base_price ?? '',
            lock_in_period_months: row.lock_in_period_months ?? '',
            setup_fee: row.setup_fee ?? '',
            currency: row.currency ?? 'USD',
            is_active: row.is_active,
        });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    async function saveProduct(event) {
        event.preventDefault();
        setBusy(true);
        setError('');
        setNotice('');
        const payload = {
            ...product,
            base_price: product.pricing_type === 'rfq' ? null : product.base_price,
            lock_in_period_months: product.pricing_type === 'monthly_lockin' ? Number(product.lock_in_period_months) : null,
            setup_fee: product.pricing_type === 'monthly_setup_fee' ? product.setup_fee : null,
        };
        try {
            await requestJson(editingId ? `${productsUrl}/${editingId}` : productsUrl, {
                method: editingId ? 'PUT' : 'POST',
                body: JSON.stringify(payload),
            });
            setProduct(blankProduct);
            setEditingId(null);
            setNotice(editingId ? 'Add-on product updated.' : 'Add-on product created.');
            await refresh();
        } catch (requestError) {
            setError(requestError.message);
        } finally {
            setBusy(false);
        }
    }

    async function deactivate(row) {
        if (!window.confirm(`Deactivate ${row.name}? Existing member subscriptions will remain unchanged.`)) return;
        setBusy(true);
        setError('');
        try {
            await requestJson(`${productsUrl}/${row.id}/deactivate`, { method: 'PATCH' });
            setNotice('Add-on product deactivated.');
            await refresh();
        } catch (requestError) {
            setError(requestError.message);
        } finally {
            setBusy(false);
        }
    }

    async function submitQuote(row) {
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await requestJson(`${quotesUrl.replace(/\/quotes$/, '')}/${row.id}/quote`, {
                method: 'PUT',
                body: JSON.stringify({
                    quoted_price: quotePrices[row.id],
                    expires_at: quoteExpiries[row.id] || null,
                }),
            });
            setNotice(`Quote sent to ${row.business_name}.`);
            await refresh();
        } catch (requestError) {
            setError(requestError.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <section className="space-y-5 rounded-xl border border-[var(--rr-border)] bg-white p-5">
            <header>
                <h2 className="text-lg font-semibold">Add-on products & quote requests</h2>
                <p className="mt-1 text-sm text-[var(--rr-neutral-mid)]">Manage one-time, recurring, and quote-based products. Existing subscriptions are not changed when a product is deactivated.</p>
            </header>

            {error && <div role="alert" className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{error}</div>}
            {notice && <div role="status" className="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-900">{notice}</div>}

            {canManage && (
                <form onSubmit={saveProduct} className="grid gap-3 rounded-xl border border-[var(--rr-border)] bg-[var(--rr-background)] p-4 md:grid-cols-2">
                    <label className="text-xs font-semibold">Name
                        <input required maxLength="255" className={fieldClass} value={product.name} onChange={(event) => setProduct({ ...product, name: event.target.value })} />
                    </label>
                    <label className="text-xs font-semibold">Pricing type
                        <select className={fieldClass} value={product.pricing_type} onChange={(event) => setProduct({ ...product, pricing_type: event.target.value })}>
                            <option value="one_time">One-time</option>
                            <option value="monthly_lockin">Monthly with lock-in</option>
                            <option value="monthly_setup_fee">Monthly plus setup fee</option>
                            <option value="rfq">Request for quote</option>
                        </select>
                    </label>
                    {product.pricing_type !== 'rfq' && (
                        <label className="text-xs font-semibold">Price {product.pricing_type.startsWith('monthly') ? '(per month)' : ''}
                            <input required type="number" step="0.01" min="0.01" className={fieldClass} value={product.base_price} onChange={(event) => setProduct({ ...product, base_price: event.target.value })} />
                        </label>
                    )}
                    {product.pricing_type === 'monthly_lockin' && (
                        <label className="text-xs font-semibold">Lock-in months
                            <input required type="number" min="1" max="120" className={fieldClass} value={product.lock_in_period_months} onChange={(event) => setProduct({ ...product, lock_in_period_months: event.target.value })} />
                        </label>
                    )}
                    {product.pricing_type === 'monthly_setup_fee' && (
                        <label className="text-xs font-semibold">One-time setup fee
                            <input required type="number" step="0.01" min="0" className={fieldClass} value={product.setup_fee} onChange={(event) => setProduct({ ...product, setup_fee: event.target.value })} />
                        </label>
                    )}
                    <label className="text-xs font-semibold">Currency
                        <input required minLength="3" maxLength="3" className={fieldClass} value={product.currency} onChange={(event) => setProduct({ ...product, currency: event.target.value.toUpperCase() })} />
                    </label>
                    <label className="text-xs font-semibold md:col-span-2">Description
                        <textarea rows="3" maxLength="10000" className={`${fieldClass} py-2`} value={product.description} onChange={(event) => setProduct({ ...product, description: event.target.value })} />
                    </label>
                    <label className="flex items-center gap-2 text-xs font-semibold">
                        <input type="checkbox" checked={Boolean(product.is_active)} onChange={(event) => setProduct({ ...product, is_active: event.target.checked })} />
                        Active in the member catalog
                    </label>
                    <div className="flex gap-2 md:col-span-2">
                        <button className={buttonClass} disabled={busy}>{editingId ? 'Save changes' : 'Create product'}</button>
                        {editingId && <button type="button" className={secondaryClass} onClick={() => { setEditingId(null); setProduct(blankProduct); }}>Cancel edit</button>}
                    </div>
                </form>
            )}

            <div>
                <h3 className="font-semibold">Product catalog</h3>
                {loading ? <p className="py-4 text-sm text-[var(--rr-neutral-mid)]">Loading add-ons…</p> : products.length === 0 ? (
                    <p className="py-4 text-sm text-[var(--rr-neutral-mid)]">No add-on products yet.</p>
                ) : (
                    <div className="mt-2 divide-y divide-[var(--rr-border)]">
                        {products.map((row) => (
                            <article key={row.id} className="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p className="font-semibold">{row.name} <span className="font-normal text-[var(--rr-neutral-mid)]">· {row.pricing_type.replaceAll('_', ' ')}</span></p>
                                    <p className="text-xs text-[var(--rr-neutral-mid)]">
                                        {row.pricing_type === 'rfq' ? 'Quote-based' : `${row.currency} ${row.base_price}${row.pricing_type.startsWith('monthly') ? ' / month' : ''}`}
                                        {row.lock_in_period_months ? ` · ${row.lock_in_period_months}-month lock-in` : ''}
                                        {row.setup_fee ? ` · ${row.currency} ${row.setup_fee} setup fee` : ''}
                                        {` · ${row.member_addons_count} member add-on(s) · ${row.is_active ? 'Active' : 'Inactive'}`}
                                    </p>
                                </div>
                                {canManage && (
                                    <div className="flex gap-2">
                                        <button type="button" className={secondaryClass} onClick={() => editProduct(row)}>Edit</button>
                                        {row.is_active && <button type="button" className={secondaryClass} disabled={busy} onClick={() => deactivate(row)}>Deactivate</button>}
                                    </div>
                                )}
                            </article>
                        ))}
                    </div>
                )}
            </div>

            <div>
                <h3 className="font-semibold">Quote requests</h3>
                {quotes.length === 0 ? <p className="py-4 text-sm text-[var(--rr-neutral-mid)]">No quote requests waiting for action.</p> : (
                    <div className="mt-2 divide-y divide-[var(--rr-border)]">
                        {quotes.map((row) => (
                            <article key={row.id} className="grid gap-3 py-4 md:grid-cols-[1fr_auto]">
                                <div>
                                    <p className="font-semibold">{row.product_name} · {row.business_name}</p>
                                    <p className="text-xs text-[var(--rr-neutral-mid)]">{row.request_details || 'No request details provided.'}</p>
                                    <p className="mt-1 text-xs capitalize text-[var(--rr-neutral-mid)]">Status: {row.status.replaceAll('_', ' ')}{row.quoted_price ? ` · Current quote ${row.currency} ${row.quoted_price}` : ''}</p>
                                </div>
                                {canManage && row.status === 'pending_quote' && (
                                    <div className="flex flex-wrap items-end gap-2">
                                        <label className="text-xs font-semibold">Quote ({row.currency})
                                            <input required type="number" min="0.01" step="0.01" className={fieldClass} value={quotePrices[row.id] ?? ''} onChange={(event) => setQuotePrices({ ...quotePrices, [row.id]: event.target.value })} />
                                        </label>
                                        <label className="text-xs font-semibold">Expires at (optional)
                                            <input type="datetime-local" className={fieldClass} value={quoteExpiries[row.id] ?? ''} onChange={(event) => setQuoteExpiries({ ...quoteExpiries, [row.id]: event.target.value })} />
                                        </label>
                                        <button type="button" className={buttonClass} disabled={busy || !quotePrices[row.id]} onClick={() => submitQuote(row)}>Send quote</button>
                                    </div>
                                )}
                            </article>
                        ))}
                    </div>
                )}
            </div>
        </section>
    );
}
