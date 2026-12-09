@extends('layouts.app')

@section('title', 'Membership')
@section('description', 'Explore The Argyle Buzz membership tiers and join a community committed to local business growth.')

@section('content')
    <section class="bg-[var(--rr-accent-light)]">
        <div class="mx-auto max-w-7xl px-5 py-16 text-center sm:px-8 sm:py-20">
            <p class="text-xs font-bold uppercase tracking-[0.18em] text-[var(--rr-highlight)]">A place at the local table</p>
            <h1 class="mx-auto mt-4 max-w-3xl text-5xl font-semibold tracking-[-0.05em] sm:text-6xl">Invest in a more <span class="font-serif font-normal italic text-[var(--rr-accent)]">local</span> future.</h1>
            <p class="mx-auto mt-5 max-w-2xl text-lg leading-8 text-[var(--rr-neutral-mid)]">Choose the membership tier that fits your business and join a community committed to helping Argyle thrive.</p>

            @if (!empty($plans))
                <div class="mt-8 inline-flex items-center rounded-full border border-[var(--rr-border)] bg-white p-1.5 shadow-sm" role="group" aria-label="Billing interval">
                    <button type="button" data-billing-toggle="month" aria-pressed="true" class="billing-toggle min-h-10 rounded-full bg-[var(--rr-primary)] px-5 py-2 text-sm font-semibold text-white transition">
                        Monthly billing
                    </button>
                    <button type="button" data-billing-toggle="year" aria-pressed="false" class="billing-toggle min-h-10 rounded-full px-5 py-2 text-sm font-semibold text-[var(--rr-neutral-dark)] transition hover:bg-[var(--rr-neutral-light)]">
                        Yearly billing
                    </button>
                </div>
            @endif
        </div>
    </section>

    <section class="mx-auto max-w-6xl px-5 py-14 sm:px-8 sm:py-20">
        @if (!empty($plans))
            <div class="grid gap-6 {{ count($plans) === 1 ? 'mx-auto max-w-xl' : (count($plans) === 2 ? 'mx-auto max-w-4xl md:grid-cols-2' : 'md:grid-cols-2 lg:grid-cols-3') }}">
                @foreach ($plans as $plan)
                    @php
                        $monthly = $plan['monthly_price'];
                        $yearly = $plan['yearly_price'];
                        $savings = ($monthly !== null && $yearly !== null && ((float) $monthly * 12) > (float) $yearly)
                            ? number_format(((float) $monthly * 12) - (float) $yearly, 2)
                            : null;
                    @endphp
                    <article
                        class="tier-card flex flex-col overflow-hidden rounded-[2rem] border {{ $plan['is_default'] ? 'border-[var(--rr-primary)] ring-2 ring-[var(--rr-primary)]/15' : 'border-[var(--rr-border)]' }} bg-white shadow-xl shadow-[var(--rr-primary)]/5"
                        data-monthly-price="{{ $monthly ?? '' }}"
                        data-yearly-price="{{ $yearly ?? '' }}"
                        data-plan-slug="{{ $plan['slug'] }}"
                    >
                        <div class="{{ $plan['is_default'] ? 'bg-[var(--rr-primary)] text-white' : 'bg-[var(--rr-neutral-light)] text-[var(--rr-neutral-dark)]' }} px-7 py-7">
                            <div class="flex items-center justify-between gap-3">
                                <p class="text-xs font-bold uppercase tracking-[0.16em] {{ $plan['is_default'] ? 'text-[var(--rr-accent-light)]' : 'text-[var(--rr-accent)]' }}">Membership tier</p>
                                @if ($plan['is_default'])
                                    <span class="rounded-full bg-[var(--rr-highlight)] px-3 py-1 text-[11px] font-bold uppercase tracking-wide text-white">Recommended</span>
                                @endif
                            </div>
                            <h2 class="mt-2 text-2xl font-semibold tracking-tight">{{ $plan['name'] }}</h2>
                            @if (!empty($plan['description']))
                                <p class="mt-2 text-sm leading-6 {{ $plan['is_default'] ? 'text-[var(--rr-accent-light)]' : 'text-[var(--rr-neutral-mid)]' }}">{{ $plan['description'] }}</p>
                            @endif
                        </div>

                        <div class="flex flex-1 flex-col p-7">
                            <div class="tier-price-block">
                                <p class="tier-price-amount text-4xl font-semibold tracking-tight text-[var(--rr-neutral-dark)]">
                                    @if ($monthly !== null)
                                        ${{ number_format((float) $monthly, 2) }} / month
                                    @elseif ($yearly !== null)
                                        ${{ number_format((float) $yearly, 2) }} / year
                                    @else
                                        Pricing coming soon
                                    @endif
                                </p>
                                <p class="tier-price-note mt-2 text-xs text-[var(--rr-neutral-mid)]">
                                    @if ($yearly !== null && $monthly !== null)
                                        Yearly option: ${{ number_format((float) $yearly, 2) }}/year @if ($savings)(save ${{ $savings }}/year)@endif
                                    @elseif ($yearly !== null)
                                        Billed yearly
                                    @else
                                        Billed monthly
                                    @endif
                                </p>
                            </div>

                            @if (($plan['lock_in_months'] ?? 0) > 0)
                                <p class="mt-4 inline-flex w-fit items-center rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-900">
                                    {{ $plan['lock_in_months'] }}-month lock-in commitment
                                </p>
                            @else
                                <p class="mt-4 inline-flex w-fit items-center rounded-full border border-[var(--rr-border)] bg-[var(--rr-neutral-light)] px-3 py-1 text-xs font-medium text-[var(--rr-neutral-mid)]">
                                    Flexible · No lock-in period
                                </p>
                            @endif

                            @if (!empty($plan['features']))
                                <ul class="mt-6 flex-1 space-y-3 text-sm leading-6 text-[var(--rr-neutral-mid)]">
                                    @foreach ($plan['features'] as $feature)
                                        <li class="flex gap-3">
                                            <span class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-[var(--rr-accent-light)] text-xs font-bold text-[var(--rr-accent)]" aria-hidden="true">✓</span>
                                            <span>{{ $feature }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif

                            <a
                                href="{{ route('register', ['plan' => $plan['slug'], 'interval' => $monthly !== null ? 'month' : 'year']) }}"
                                class="tier-cta mt-8 flex min-h-11 w-full items-center justify-center rounded-lg bg-[var(--rr-highlight)] px-6 py-3.5 text-sm font-bold text-white transition hover:bg-[var(--rr-highlight-hover)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--rr-highlight)]"
                            >
                                Choose {{ $plan['name'] }} <span class="ml-2" aria-hidden="true">→</span>
                            </a>
                        </div>
                    </article>
                @endforeach
            </div>

            <div class="mx-auto mt-10 max-w-3xl rounded-2xl border border-[var(--rr-border)] bg-[var(--rr-neutral-light)] p-6 text-center">
                <p class="text-sm font-semibold text-[var(--rr-neutral-dark)]">Looking for add-ons or individual marketing services?</p>
                <p class="mt-1 text-sm text-[var(--rr-neutral-mid)]">Once your business becomes an active member, you can purchase add-ons and one-time promotional services anytime from your Member Dashboard.</p>
            </div>
        @else
            <article class="mx-auto max-w-2xl overflow-hidden rounded-[2rem] border border-[var(--rr-border)] bg-white shadow-xl shadow-[var(--rr-primary)]/5">
                <div class="bg-[var(--rr-primary)] px-8 py-8 text-white sm:px-10">
                    <p class="text-xs font-bold uppercase tracking-[0.17em] text-[var(--rr-accent-light)]">The Argyle Buzz membership</p>
                    <h2 class="mt-3 text-3xl font-semibold tracking-tight">Rooted in community.</h2>
                    <p class="mt-2 text-sm text-[var(--rr-accent-light)]">For independent businesses ready to grow together.</p>
                </div>
                <div class="p-8 sm:p-10">
                    <p class="text-4xl font-semibold tracking-tight text-[var(--rr-neutral-dark)]">{{ $membership['price_label'] }}</p>
                    @if (is_numeric($membership['amount']))
                        <p class="mt-2 text-sm text-[var(--rr-neutral-mid)]">Membership contribution, billed {{ $membership['period'] }}.</p>
                    @endif
                    <ul class="mt-8 space-y-4 text-sm leading-6 text-[var(--rr-neutral-mid)]">
                        @foreach (['A business profile in the local directory', 'A place in a connected community of local owners', 'More ways for Argyle neighbors to discover your business', 'A shared voice for local economic growth'] as $benefit)
                            <li class="flex gap-3"><span class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full bg-[var(--rr-accent-light)] text-xs font-bold text-[var(--rr-accent)]" aria-hidden="true">✓</span>{{ $benefit }}</li>
                        @endforeach
                    </ul>
                    <a href="{{ route('register') }}" class="mt-9 flex min-h-11 w-full items-center justify-center rounded-lg bg-[var(--rr-highlight)] px-6 py-3.5 text-sm font-bold text-white transition hover:bg-[var(--rr-highlight-hover)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--rr-highlight)]">Join now <span class="ml-2" aria-hidden="true">→</span></a>
                </div>
            </article>
        @endif

        <p class="mx-auto mt-10 max-w-xl text-center text-sm leading-6 text-[var(--rr-neutral-mid)]">Questions about membership? <a href="{{ route('contact') }}" class="font-semibold text-[var(--rr-primary)] underline decoration-[var(--rr-highlight)] underline-offset-4 hover:text-[var(--rr-highlight)]">We'd love to hear from you.</a></p>
    </section>

    @if (!empty($plans))
        <script>
            (() => {
                const buttons = document.querySelectorAll('.billing-toggle');
                const cards = document.querySelectorAll('.tier-card');
                const registerBase = @json(route('register'));

                function formatMoney(value) {
                    return '$' + Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                }

                function setIntervalMode(interval) {
                    buttons.forEach((button) => {
                        const active = button.dataset.billingToggle === interval;
                        button.setAttribute('aria-pressed', active ? 'true' : 'false');
                        button.className = active
                            ? 'billing-toggle min-h-10 rounded-full bg-[var(--rr-primary)] px-5 py-2 text-sm font-semibold text-white transition'
                            : 'billing-toggle min-h-10 rounded-full px-5 py-2 text-sm font-semibold text-[var(--rr-neutral-dark)] transition hover:bg-[var(--rr-neutral-light)]';
                    });

                    cards.forEach((card) => {
                        const monthly = card.dataset.monthlyPrice;
                        const yearly = card.dataset.yearlyPrice;
                        const priceEl = card.querySelector('.tier-price-amount');
                        const noteEl = card.querySelector('.tier-price-note');
                        const ctaEl = card.querySelector('.tier-cta');
                        const slug = card.dataset.planSlug;

                        const chosenPrice = interval === 'year'
                            ? (yearly || monthly)
                            : (monthly || yearly);
                        const actualInterval = interval === 'year'
                            ? (yearly ? 'year' : 'month')
                            : (monthly ? 'month' : 'year');

                        if (chosenPrice) {
                            priceEl.textContent = `${formatMoney(chosenPrice)} / ${actualInterval}`;
                        }

                        if (interval === 'year' && !yearly && monthly) {
                            noteEl.textContent = 'Monthly billing only for this tier';
                        } else if (interval === 'month' && !monthly && yearly) {
                            noteEl.textContent = 'Yearly billing only for this tier';
                        } else if (monthly && yearly) {
                            const savings = (Number(monthly) * 12) - Number(yearly);
                            noteEl.textContent = interval === 'year'
                                ? (savings > 0 ? `Billed annually · Save ${formatMoney(savings)} vs. monthly` : 'Billed annually')
                                : `Billed monthly · Yearly option available at ${formatMoney(yearly)}/year`;
                        } else {
                            noteEl.textContent = actualInterval === 'year' ? 'Billed annually' : 'Billed monthly';
                        }

                        ctaEl.href = `${registerBase}?plan=${encodeURIComponent(slug)}&interval=${encodeURIComponent(actualInterval)}`;
                    });
                }

                buttons.forEach((button) => {
                    button.addEventListener('click', () => setIntervalMode(button.dataset.billingToggle));
                });
            })();
        </script>
    @endif
@endsection
