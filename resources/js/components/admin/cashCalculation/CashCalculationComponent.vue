<template>
    <LoadingComponent :props="loading" />
    <div class="col-12">
        <!-- Header: branch tabs, date, settings -->
        <div class="db-card mb-6">
            <div class="db-card-header border-none flex-wrap gap-3">
                <h3 class="db-card-title flex items-center gap-2">
                    {{ tr('title') }}
                    <!-- A fresh answer is on its way; the figures shown may be a few minutes old. -->
                    <span v-if="updating && summary" class="cash-updating inline-flex items-center gap-1.5 text-xs font-normal text-gray-500" role="status">
                        <span class="cash-spinner" aria-hidden="true"></span>{{ tr('updating') }}
                    </span>
                </h3>
                <div class="db-card-filter flex-wrap gap-2">
                    <!-- The admin's own date picker, as on the other report screens,
                         rather than a native date input: the site-wide custom.css
                         restyles native date inputs so any click on one opens the
                         browser calendar. -->
                    <template v-if="canSeeBalance">
                        <button type="button" class="db-btn py-2 px-3 bg-gray-100" @click="shiftDay(-1)" aria-label="Previous day">‹</button>
                        <div class="w-40">
                            <Datepicker v-model="pickerDate" hideInputIcon autoApply :enableTimePicker="false" :clearable="false"
                                :maxDate="maxDate" format="dd-MM-yyyy" utc="false" />
                        </div>
                        <button type="button" class="db-btn py-2 px-3 bg-gray-100" :disabled="date >= today" @click="shiftDay(1)" aria-label="Next day">›</button>
                        <button v-if="date !== today" type="button" class="db-btn py-2 bg-gray-100" @click="date = today; load()">{{ tr('today') }}</button>
                    </template>
                    <button v-if="summary" type="button" class="db-btn py-2 text-white bg-primary" @click="open({ type: 'settings' })">
                        <i class="lab lab-line-settings"></i>
                        <span>{{ tr('settings') }}</span>
                    </button>
                </div>
            </div>
            <div class="px-4 pb-4 flex flex-wrap gap-2">
                <button v-for="outlet in outlets" :key="outlet.id" type="button" @click="selectOutlet(outlet.id)"
                    class="px-4 py-2 rounded-lg text-sm font-medium border transition"
                    :class="outlet.id === outletId ? 'bg-primary text-white border-primary' : 'bg-white text-heading border-gray-200 hover:border-primary'">
                    {{ outlet.name }}
                    <span v-if="outlet.mfs_enabled" class="ml-1 text-[10px] opacity-80">MFS</span>
                </button>
                <span v-if="loaded && outlets.length === 0" class="text-sm text-gray-500">{{ tr('no_branch') }}</span>
            </div>
        </div>

        <!-- No internet, or no answer: say what is on screen and offer to try again. -->
        <div v-if="!online || failed" class="cash-net mb-4 rounded-lg p-3 text-sm flex flex-wrap items-center justify-between gap-2"
            :class="online ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'" role="alert">
            <span v-if="!online">{{ shownTime ? tr('offline_banner', { t: shownTime }) : tr('offline_short') }}</span>
            <span v-else>{{ tr('load_failed') }} <template v-if="summary && shownTime">{{ tr('figures_from', { t: shownTime }) }}</template></span>
            <button v-if="online" type="button" class="db-btn py-1.5 text-white bg-red-600" :disabled="updating" @click="retry">{{ tr('try_again') }}</button>
        </div>

        <div v-if="summary && summary.pin_locked_minutes > 0" class="mb-4 rounded-lg bg-red-50 text-red-700 p-3 text-sm font-medium">
            {{ tr('pin_locked', { n: summary.pin_locked_minutes }) }}
        </div>

        <template v-if="summary">
            <!-- Cashier: record only, no figures -->
            <div v-if="!canSeeBalance" class="db-card p-4 mb-6">
                <!-- What the drawer holds now, and nothing else - no sales,
                     profit, agent balances or totals. A balance viewer can open
                     the rest with the branch PIN; a cashier cannot. -->
                <div class="cash-locked mb-5 rounded-xl border border-gray-100 bg-gray-50 p-4 flex flex-wrap items-center justify-between gap-4">
                    <div class="min-w-0">
                        <div class="text-sm font-medium text-gray-500">{{ tr('shop_cash') }} · {{ tr('available_cash') }}</div>
                        <div class="cash-available text-4xl sm:text-5xl font-extrabold text-primary tabular-nums leading-tight break-all">{{ money(summary.available_cash) }}</div>
                        <p class="text-xs text-gray-500 mt-2 max-w-xl">
                            <i class="fa-solid fa-lock mr-1" aria-hidden="true"></i>{{ summary.can_unlock ? tr('locked_help', { n: summary.unlock_minutes || 10 }) : tr('cashier_help') }}
                        </p>
                    </div>
                    <button v-if="summary.can_unlock" type="button" class="cash-unlock-btn db-btn py-3 px-4 text-white bg-primary shadow-md disabled:opacity-50"
                        :disabled="summary.pin_locked_minutes > 0" @click="unlocking = true">
                        <i class="fa-solid fa-lock-open" aria-hidden="true"></i>
                        <span>{{ tr('unlock_figures') }}</span>
                    </button>
                </div>
                <!-- The one count: every note in the drawer, the shop's and the agent cash together. -->
                <button type="button" class="cash-count-btn db-btn w-full sm:w-auto mb-4 justify-center py-3 text-base font-semibold text-white bg-emerald-600 hover:bg-emerald-700 shadow-md ring-4 ring-emerald-100"
                    @click="open({ type: 'count', account: ACCOUNT.DRAWER })">
                    <i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i>
                    <span>{{ tr('count_all_cash') }}</span>
                </button>
                <h4 class="font-semibold mb-2">{{ tr('shop_cash') }}</h4>
                <div class="flex flex-wrap gap-2 mb-5">
                    <button type="button" class="db-btn py-2 text-white bg-primary" @click="open({ type: 'add', account: ACCOUNT.DRAWER })">{{ tr('add_money') }}</button>
                    <button type="button" class="db-btn py-2 bg-gray-100" @click="open({ type: 'withdraw', account: ACCOUNT.DRAWER })">🔒 {{ tr('withdraw') }}</button>
                    <button v-if="summary.outlet.mfs_enabled" type="button" class="db-btn py-2 bg-gray-100" @click="open({ type: 'transfer' })">🔒 {{ tr('transfer') }}</button>
                </div>
                <div v-if="summary.outlet.mfs_enabled" class="grid gap-4 lg:grid-cols-3">
                    <div v-for="provider in PROVIDERS" :key="provider">
                        <CashMfsQuickComponent :provider="provider" :outlet-id="summary.outlet.id" @saved="(detail) => saved(true, detail)" />
                    </div>
                </div>

                <!-- Their own counts today: notes, total and matched or not.
                     Never the expected amount - the count stays blind. -->
                <div v-if="summary.counts && summary.counts.length" class="mt-6">
                    <h4 class="font-semibold mb-2">{{ tr('my_counts_today') }}</h4>
                    <div class="db-table-responsive border rounded-md">
                        <table class="db-table">
                            <thead class="db-table-head border-t-0">
                                <tr class="db-table-head-tr">
                                    <th class="db-table-head-th">{{ tr('date') }}</th>
                                    <th class="db-table-head-th">{{ tr('account') }}</th>
                                    <th class="db-table-head-th">{{ tr('notes_counted') }}</th>
                                    <th class="db-table-head-th text-right">{{ tr('counted_word') }}</th>
                                    <th class="db-table-head-th">{{ tr('result_col') }}</th>
                                </tr>
                            </thead>
                            <tbody class="db-table-body">
                                <tr v-for="count in summary.counts" :key="count.id" class="db-table-body-tr">
                                    <td class="db-table-body-td whitespace-nowrap">{{ count.at }}</td>
                                    <td class="db-table-body-td whitespace-nowrap">{{ tr('acc_' + count.account) }}</td>
                                    <td class="db-table-body-td text-xs">{{ count.denominations.length ? notesText(count.denominations) : tr('typed_balance') }}</td>
                                    <td class="db-table-body-td text-right whitespace-nowrap">{{ money(count.counted) }}</td>
                                    <td class="db-table-body-td whitespace-nowrap font-semibold" :class="count.matched ? 'text-green-700' : 'text-amber-700'">
                                        {{ count.matched ? '✓ ' + tr('matched_word') : '✗ ' + tr('not_matched_word') }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Owner / manager: the statements -->
            <template v-else>
                <!-- Opened with the branch PIN, for a few minutes. -->
                <div v-if="summary.can_unlock" class="cash-unlocked mb-4 rounded-lg bg-emerald-50 text-emerald-800 px-3 py-2 text-sm flex flex-wrap items-center justify-between gap-2" role="status">
                    <span class="flex items-center gap-2"><i class="fa-solid fa-lock-open" aria-hidden="true"></i>{{ unlockedUntilText }}</span>
                    <button type="button" class="cash-lock-btn db-btn py-1.5 text-white bg-emerald-700" @click="lock()">
                        <i class="fa-solid fa-lock" aria-hidden="true"></i>
                        <span>{{ tr('lock_now') }}</span>
                    </button>
                </div>

                <!-- The day's till sale, big, with its profit; and the month so far. -->
                <div v-if="sales" class="cash-sale-hero db-card p-4 sm:p-5 mb-6">
                    <div class="grid gap-5 lg:grid-cols-5">
                        <div class="lg:col-span-3 min-w-0">
                            <div class="text-sm font-medium text-gray-500">{{ summary.is_today ? tr('todays_sale') : tr('sale_on', { d: shownDate }) }}</div>
                            <div class="flex flex-wrap items-end gap-x-4 gap-y-1 mt-1">
                                <div class="cash-sale-total text-4xl sm:text-5xl font-extrabold text-primary tabular-nums leading-none break-all">{{ money(sales.day.total) }}</div>
                                <div class="text-sm text-gray-500 pb-1">{{ tr('sales_count', { n: sales.day.count }) }}</div>
                            </div>
                            <div class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-sm">
                                <span class="cash-sale-profit rounded-full px-3 py-1 font-semibold"
                                    :class="sales.day.profit < 0 ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700'">
                                    {{ sales.day.profit < 0 ? tr('loss') : tr('profit') }} {{ money(Math.abs(sales.day.profit)) }}
                                </span>
                                <span class="text-gray-500">{{ tr('buying_cost', { amount: money(sales.day.cost) }) }}</span>
                                <span v-if="sales.day.discount > 0" class="text-gray-500">{{ tr('discount_given') }} {{ money(sales.day.discount) }}</span>
                            </div>
                            <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-2">
                                <div v-for="method in METHODS" :key="method" class="rounded-lg bg-gray-50 px-3 py-2 min-w-0">
                                    <div class="text-[11px] text-gray-500">{{ tr('method_' + method) }}</div>
                                    <div class="text-base font-semibold tabular-nums truncate">{{ money(sales.day.methods[method]) }}</div>
                                </div>
                            </div>
                            <p v-if="sales.reversed.count > 0" class="mt-3 text-xs font-medium text-red-600">
                                {{ tr('reversed_line', { n: sales.reversed.count, amount: money(sales.reversed.total) }) }}
                            </p>
                        </div>
                        <div class="lg:col-span-2 rounded-lg border border-gray-100 p-4 min-w-0">
                            <div class="text-sm font-medium text-gray-500">{{ tr('month_to_date', { from: dmy(sales.month.from), to: dmy(sales.month.to) }) }}</div>
                            <div class="cash-month-total text-2xl font-bold tabular-nums mt-1 break-all">{{ money(sales.month.total) }}</div>
                            <div class="text-xs text-gray-500">{{ tr('sales_count', { n: sales.month.count }) }}</div>
                            <div class="mt-2 text-sm font-semibold" :class="sales.month.profit < 0 ? 'text-red-700' : 'text-emerald-700'">
                                {{ sales.month.profit < 0 ? tr('loss') : tr('profit') }} {{ money(Math.abs(sales.month.profit)) }}
                                <span class="font-normal text-gray-500">· {{ tr('buying_cost', { amount: money(sales.month.cost) }) }}</span>
                            </div>
                            <table class="w-full text-sm mt-3">
                                <tbody>
                                    <tr v-for="method in METHODS" :key="method" class="border-b border-gray-100 last:border-0">
                                        <td class="py-1 text-gray-600">{{ tr('method_' + method) }}</td>
                                        <td class="py-1 text-right tabular-nums">{{ money(sales.month.methods[method]) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <p v-if="sales.month.missing_cost > 0" class="mt-4 rounded-md bg-amber-50 text-amber-800 p-2 text-xs">
                        {{ tr('missing_cost_note', { n: sales.month.missing_cost }) }}
                    </p>
                </div>

                <div class="grid gap-6 mb-6 lg:grid-cols-2 2xl:grid-cols-3">
                    <!-- Cash drawer: notes and coins only -->
                    <div class="db-card p-4 flex flex-col" :class="{ 'cash-flash': flashKey === 'drawer' }">
                        <div class="flex items-start justify-between gap-2 mb-3">
                            <div>
                                <h4 class="text-base font-semibold">{{ tr('shop_cash') }}</h4>
                                <p class="text-[11px] text-gray-500 mt-0.5">{{ tr('drawer_help') }}</p>
                            </div>
                            <div class="text-right">
                                <div class="text-xs text-gray-500">{{ summary.is_today ? tr('available_cash') : tr('closing_balance') }}</div>
                                <div class="text-2xl font-bold text-primary">{{ money(summary.drawer.closing) }}</div>
                            </div>
                        </div>
                        <table class="w-full text-sm">
                            <tbody>
                                <tr v-for="line in drawerLines" :key="line.key" class="border-b border-gray-100 last:border-0">
                                    <td class="py-1.5" :class="line.strong ? 'font-semibold' : 'text-gray-600'">{{ line.label }}</td>
                                    <td class="py-1.5 text-right" :class="lineClass(line)">{{ money(line.value) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <!-- With agent service on, the drawer also holds the bKash, Nagad
                             and Recharge cash: this total is what a count should find. -->
                        <div v-if="summary.outlet.mfs_enabled" class="cash-all-notes mt-3 flex items-center justify-between gap-3 rounded-md bg-emerald-50 px-3 py-2">
                            <div>
                                <div class="text-sm font-medium text-emerald-800">{{ tr('all_cash_in_drawer') }}</div>
                                <div class="text-[11px] text-emerald-700">{{ tr('all_cash_help') }}</div>
                            </div>
                            <div class="text-lg font-bold text-emerald-800 whitespace-nowrap">{{ money(summary.grand_total.notes) }}</div>
                        </div>
                        <p class="text-xs text-gray-500 mt-3">{{ tr('last_count') }}: {{ countText(summary.drawer.last_count) }}</p>
                        <div class="mt-auto pt-4 space-y-3" v-if="summary.is_today">
                            <!-- The one count: every note in the drawer, the shop's and the agent cash together. -->
                            <button type="button" class="cash-count-btn db-btn w-full justify-center py-3 text-base font-semibold text-white bg-emerald-600 hover:bg-emerald-700 shadow-md ring-4 ring-emerald-100"
                                @click="open({ type: 'count', account: ACCOUNT.DRAWER })">
                                <i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i>
                                <span>{{ tr('count_all_cash') }}</span>
                            </button>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" class="db-btn py-2 text-white bg-primary" @click="open({ type: 'add', account: ACCOUNT.DRAWER })">{{ tr('add_money') }}</button>
                                <button type="button" class="db-btn py-2 bg-gray-100" @click="open({ type: 'withdraw', account: ACCOUNT.DRAWER })">🔒 {{ tr('withdraw') }}</button>
                                <button v-if="summary.outlet.mfs_enabled" type="button" class="db-btn py-2 bg-gray-100" @click="open({ type: 'transfer' })">🔒 {{ tr('transfer') }}</button>
                            </div>
                        </div>
                    </div>

                    <!-- Till sales paid by card or MFS: the day's and the month's,
                         never a balance - that money never passes through the branch. -->
                    <div v-if="sales" class="cash-emoney db-card p-4 flex flex-col">
                        <div class="flex items-start justify-between gap-2 mb-3">
                            <div>
                                <h4 class="text-base font-semibold text-sky-700">{{ tr('emoney_title') }}</h4>
                                <p class="text-[11px] text-gray-500 mt-0.5">{{ tr('emoney_help') }}</p>
                            </div>
                            <div class="text-right shrink-0">
                                <div class="text-xs text-gray-500">{{ summary.is_today ? tr('emoney_day') : tr('emoney_that_day') }} · {{ tr('total_card_mfs') }}</div>
                                <div class="text-2xl font-bold tabular-nums">{{ money(sales.day.methods.card + sales.day.methods.mfs) }}</div>
                            </div>
                        </div>
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-xs text-gray-500 border-b border-gray-200">
                                    <th class="py-1.5 text-left font-medium"></th>
                                    <th class="py-1.5 text-right font-medium">{{ tr('card_col') }}</th>
                                    <th class="py-1.5 text-right font-medium">{{ tr('mfs_col') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="border-b border-gray-100">
                                    <td class="py-1.5 font-semibold">{{ summary.is_today ? tr('emoney_day') : tr('emoney_that_day') }}</td>
                                    <td class="py-1.5 text-right font-semibold tabular-nums">{{ money(sales.day.methods.card) }}</td>
                                    <td class="py-1.5 text-right font-semibold tabular-nums">{{ money(sales.day.methods.mfs) }}</td>
                                </tr>
                                <tr>
                                    <td class="py-1.5 text-gray-600">{{ tr('emoney_month') }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ money(sales.month.methods.card) }}</td>
                                    <td class="py-1.5 text-right tabular-nums">{{ money(sales.month.methods.mfs) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <div class="mt-3 flex justify-between text-sm">
                            <span class="text-gray-600">{{ tr('emoney_month') }} · {{ tr('total_card_mfs') }}</span>
                            <span class="font-semibold tabular-nums">{{ money(sales.month.methods.card + sales.month.methods.mfs) }}</span>
                        </div>
                    </div>

                    <!-- bKash agent, Nagad agent and Recharge, each on its own -->
                    <div v-for="(pot, provider) in summary.mfs" :key="provider" class="db-card p-4 flex flex-col" :class="{ 'cash-flash': flashKey === provider }">
                        <div class="flex items-start justify-between gap-2 mb-3">
                            <h4 class="text-base font-semibold" :class="theme(provider).title">{{ tr(provider + '_agent') }}</h4>
                            <div class="text-right">
                                <div class="text-xs text-gray-500">{{ simLabel(provider) }} + {{ tr('cash') }}</div>
                                <div class="text-2xl font-bold">{{ money(pot.total_closing) }}</div>
                            </div>
                        </div>
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-xs text-gray-500 border-b border-gray-200">
                                    <th class="py-1.5 text-left font-medium"></th>
                                    <th class="py-1.5 text-right font-medium">{{ simLabel(provider) }}</th>
                                    <th class="py-1.5 text-right font-medium">{{ tr('cash') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="line in mfsLines(pot, provider)" :key="line.key" class="border-b border-gray-100 last:border-0">
                                    <td class="py-1.5" :class="line.strong ? 'font-semibold' : 'text-gray-600'">{{ line.label }}</td>
                                    <td class="py-1.5 text-right" :class="lineClass({ ...line, value: line.sim })">{{ money(line.sim) }}</td>
                                    <td class="py-1.5 text-right" :class="lineClass({ ...line, value: line.cash })">{{ money(line.cash) }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <div class="mt-auto pt-4" v-if="summary.is_today">
                            <CashMfsQuickComponent :provider="provider" :outlet-id="summary.outlet.id" @saved="(detail) => saved(true, detail)" />
                        </div>
                        <div class="flex flex-wrap gap-2 pt-3" v-if="summary.is_today">
                            <button type="button" class="db-btn py-2 bg-gray-100" @click="open({ type: 'add', account: MFS[provider].sim })">{{ tr('add_money') }}</button>
                            <button type="button" class="db-btn py-2 bg-gray-100" @click="open({ type: 'withdraw', account: MFS[provider].cash })">🔒 {{ tr('withdraw') }}</button>
                        </div>
                    </div>

                </div>

                <!-- Grand total: the only place they are all added up -->
                <div class="db-card p-4 mb-6">
                    <h4 class="text-base font-semibold mb-3">{{ tr('grand_total') }}</h4>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <div class="rounded-lg bg-gray-50 p-3">
                            <div class="text-xs text-gray-500">{{ tr('notes_total') }}</div>
                            <div class="text-lg font-semibold">{{ money(summary.grand_total.notes) }}</div>
                        </div>
                        <div class="rounded-lg bg-gray-50 p-3">
                            <div class="text-xs text-gray-500">{{ tr('emoney_total') }}</div>
                            <div class="text-lg font-semibold">{{ money(summary.grand_total.emoney) }}</div>
                        </div>
                        <div class="rounded-lg bg-primary/10 p-3">
                            <div class="text-xs text-gray-600">{{ tr('total_branch_money') }}</div>
                            <div class="text-2xl font-bold text-primary">{{ money(summary.grand_total.total) }}</div>
                        </div>
                    </div>
                </div>

                <!-- Every count of the day: the notes counted, what was expected
                     and the difference. -->
                <div class="db-card p-4 mb-6">
                    <h4 class="text-base font-semibold mb-3">{{ tr('counts_title') }}</h4>
                    <p v-if="!summary.counts || summary.counts.length === 0" class="text-sm text-gray-500">{{ tr('no_counts') }}</p>
                    <div v-else class="db-table-responsive">
                        <table class="db-table">
                            <thead class="db-table-head">
                                <tr class="db-table-head-tr">
                                    <th class="db-table-head-th">{{ tr('date') }}</th>
                                    <th class="db-table-head-th">{{ tr('account') }}</th>
                                    <th class="db-table-head-th">{{ tr('notes_counted') }}</th>
                                    <th class="db-table-head-th text-right">{{ tr('counted_word') }}</th>
                                    <th class="db-table-head-th text-right">{{ tr('expected') }}</th>
                                    <th class="db-table-head-th text-right">{{ tr('difference') }}</th>
                                    <th class="db-table-head-th">{{ tr('result_col') }}</th>
                                    <th class="db-table-head-th">{{ tr('by') }}</th>
                                </tr>
                            </thead>
                            <tbody class="db-table-body">
                                <tr v-for="count in summary.counts" :key="count.id" class="db-table-body-tr">
                                    <td class="db-table-body-td whitespace-nowrap">{{ count.at }}</td>
                                    <td class="db-table-body-td whitespace-nowrap">{{ tr('acc_' + count.account) }}</td>
                                    <td class="db-table-body-td text-xs">
                                        <span v-if="count.denominations.length">
                                            {{ count.denominations.map((line) => line.note + '×' + line.pieces).join(' · ') }}
                                        </span>
                                        <span v-else class="text-gray-400">{{ tr('typed_balance') }}</span>
                                    </td>
                                    <td class="db-table-body-td text-right whitespace-nowrap">{{ money(count.counted) }}</td>
                                    <td class="db-table-body-td text-right whitespace-nowrap">{{ money(count.expected) }}</td>
                                    <td class="db-table-body-td text-right whitespace-nowrap font-semibold"
                                        :class="count.variance < 0 ? 'text-red-600' : count.variance > 0 ? 'text-amber-700' : 'text-green-700'">
                                        {{ money(count.variance, true) }}
                                        <span class="text-[10px] font-normal">{{ count.variance < 0 ? tr('short') : count.variance > 0 ? tr('over') : tr('exact') }}</span>
                                    </td>
                                    <td class="db-table-body-td whitespace-nowrap">
                                        <span :class="count.matched ? 'text-green-700' : 'text-amber-700'" class="font-semibold">
                                            {{ count.matched ? '✓ ' + tr('matched_word') : '✗ ' + tr('not_matched_word') }}
                                        </span>
                                    </td>
                                    <td class="db-table-body-td whitespace-nowrap">{{ count.by }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Watch list: today, or the last 7 days -->
                <div class="db-card p-4 mb-6" v-if="alerts">
                    <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                        <h4 class="text-base font-semibold">{{ tr('watch_list') }}</h4>
                        <div class="inline-flex rounded-lg border border-gray-200 p-0.5 bg-gray-50" role="group">
                            <button v-for="option in [{ key: 'today', label: tr('today') }, { key: 'week', label: tr('last_7_days') }]"
                                :key="option.key" type="button" :aria-pressed="alertsPeriod === option.key"
                                @click="setAlertsPeriod(option.key)"
                                class="watch-period px-3 h-8 rounded-md text-sm font-medium transition"
                                :class="alertsPeriod === option.key ? 'bg-white shadow-sm text-primary' : 'text-gray-500 hover:text-heading'">
                                {{ option.label }}
                            </button>
                        </div>
                    </div>
                    <p v-if="quietWeek" class="text-sm text-gray-500">{{ alertsPeriod === 'today' ? tr('nothing_today') : tr('nothing_to_watch') }}</p>
                    <div class="grid gap-4 lg:grid-cols-3" v-else>
                        <div v-if="alerts.pos_reversals.length">
                            <div class="text-sm font-medium text-red-700 mb-2">{{ tr('pos_reversals_alert') }}</div>
                            <ul class="text-xs space-y-1.5">
                                <li v-for="row in alerts.pos_reversals" :key="row.id" class="rounded bg-red-50 p-2">
                                    <b>{{ money(row.amount) }}</b>
                                    <span v-if="row.reference"> · {{ tr('order') }} #{{ row.reference }}</span>
                                    · {{ row.by }} · {{ row.at }}
                                    <span v-if="row.minutes_after_sale !== null"> · {{ tr('minutes_after_sale', { n: row.minutes_after_sale }) }}</span>
                                    <div v-if="row.reason" class="mt-0.5 text-gray-600">{{ tr('reason_word') }}: {{ row.reason }}</div>
                                </li>
                            </ul>
                        </div>
                        <div v-if="alerts.method_changes && alerts.method_changes.length">
                            <div class="text-sm font-medium text-red-700 mb-2">{{ tr('method_changes_alert') }}</div>
                            <ul class="text-xs space-y-1.5">
                                <li v-for="row in alerts.method_changes" :key="row.id" class="rounded bg-amber-50 p-2">
                                    <b>{{ money(row.amount) }}</b>
                                    <span v-if="row.reference"> · {{ tr('order') }} #{{ row.reference }}</span>
                                    · {{ row.from }} → {{ row.to }} · {{ row.by }} · {{ row.at }}
                                    <div v-if="row.reason" class="mt-0.5 text-gray-600">{{ tr('reason_word') }}: {{ row.reason }}</div>
                                </li>
                            </ul>
                        </div>
                        <div v-if="alerts.pin_failures.length">
                            <div class="text-sm font-medium text-red-700 mb-2">{{ tr('wrong_pin_alert') }}</div>
                            <ul class="text-xs space-y-1.5">
                                <li v-for="(row, index) in alerts.pin_failures" :key="index" class="rounded bg-red-50 p-2">
                                    <b>{{ row.by }}</b> · {{ tr('tries', { n: row.count }) }} · {{ row.last_at }}
                                </li>
                            </ul>
                        </div>
                        <div v-if="alerts.shortages.length">
                            <div class="text-sm font-medium text-red-700 mb-2">{{ tr('short_counts_alert') }}</div>
                            <ul class="text-xs space-y-1.5">
                                <li v-for="(row, index) in alerts.shortages" :key="index" class="rounded bg-red-50 p-2">
                                    <b>{{ money(row.variance) }}</b> · {{ tr('acc_' + row.account) }} · {{ row.by }} · {{ row.at }}
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </template>

            <!-- The chosen day's transactions (owner) / my entries today (cashier).
                 The day is the one picked at the top, so changing the date
                 shows that day's statement, counts and transactions together.
                 Locked, a balance viewer has none: the server sends none. -->
            <div class="db-card" v-if="canSeeBalance || !summary.can_unlock">
                <div class="db-card-header border-none flex-wrap gap-3">
                    <h3 class="db-card-title">{{ canSeeBalance ? tr('transactions_on', { d: shownDate }) : tr('my_entries_today') }}</h3>
                    <div class="db-card-filter flex-wrap gap-2" v-if="canSeeBalance">
                        <select v-model="filters.account" class="db-field-control h-10 w-auto" @change="listEntries(1)">
                            <option value="">{{ tr('all_accounts') }}</option>
                            <option v-for="account in ALL_ACCOUNTS" :key="account" :value="account">{{ tr('acc_' + account) }}</option>
                        </select>
                        <select v-model="filters.type" class="db-field-control h-10 w-auto" @change="listEntries(1)">
                            <option value="">{{ tr('all_types') }}</option>
                            <option v-for="type in TYPES" :key="type" :value="type">{{ tr('type_' + type) }}</option>
                        </select>
                    </div>
                </div>
                <div class="db-table-responsive">
                    <table class="db-table stripe">
                        <thead class="db-table-head">
                            <tr class="db-table-head-tr">
                                <th class="db-table-head-th">{{ tr('date') }}</th>
                                <th class="db-table-head-th">{{ tr('account') }}</th>
                                <th class="db-table-head-th">{{ tr('type') }}</th>
                                <th class="db-table-head-th text-right">{{ tr('amount') }}</th>
                                <th class="db-table-head-th text-right" v-if="canSeeBalance">{{ tr('balance_after') }}</th>
                                <th class="db-table-head-th">{{ tr('by') }}</th>
                                <th class="db-table-head-th">{{ tr('details') }}</th>
                                <th class="db-table-head-th" v-if="canSeeBalance"></th>
                            </tr>
                        </thead>
                        <tbody class="db-table-body">
                            <tr v-for="entry in entries" :key="entry.id" class="db-table-body-tr" :class="{ 'opacity-50': entry.reversed }">
                                <td class="db-table-body-td whitespace-nowrap">{{ entry.converted_date }}</td>
                                <td class="db-table-body-td whitespace-nowrap">{{ tr('acc_' + entry.account) }}</td>
                                <td class="db-table-body-td whitespace-nowrap">
                                    <span :class="{ 'line-through': entry.reversed }">{{ tr('type_' + entry.type) }}</span>
                                    <span v-if="entry.reversed" class="ml-1 text-[10px] text-red-600">({{ tr('reversed') }})</span>
                                </td>
                                <td class="db-table-body-td text-right font-medium whitespace-nowrap" :class="entry.amount < 0 ? 'text-red-600' : 'text-green-700'">
                                    {{ money(entry.amount, true) }}
                                </td>
                                <td class="db-table-body-td text-right whitespace-nowrap" v-if="canSeeBalance">{{ money(entry.balance_after) }}</td>
                                <td class="db-table-body-td whitespace-nowrap">{{ entry.creator }}</td>
                                <td class="db-table-body-td text-xs">{{ details(entry) }}</td>
                                <td class="db-table-body-td" v-if="canSeeBalance">
                                    <button v-if="entry.reversible && !entry.reversed" type="button"
                                        class="text-xs px-2 py-1 rounded border border-red-200 text-red-600 whitespace-nowrap"
                                        @click="open({ type: 'reverse', entry })">🔒 {{ tr('reverse') }}</button>
                                </td>
                            </tr>
                            <tr v-if="entries.length === 0" class="db-table-body-tr">
                                <td class="db-table-body-td text-center text-gray-500" :colspan="canSeeBalance ? 8 : 6">{{ tr('no_entries') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="flex items-center justify-between border-t border-gray-200 bg-white px-4 py-6" v-if="entries.length > 0 && pagination.meta">
                    <PaginationSMBox :pagination="pagination" :method="listEntries" />
                    <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                        <PaginationTextComponent :props="{ page: pagination.meta }" />
                        <PaginationBox :pagination="pagination" :method="listEntries" />
                    </div>
                </div>
            </div>
        </template>

        <CashActionModalComponent v-if="action && summary" :action="action" :outlet="summary.outlet"
            :denominations="summary.denominations" :money="money" :employees="branchEmployees"
            :uses-default-pin="!!summary.uses_default_pin" @close="action = null" @saved="saved" />
        <CashUnlockModalComponent v-if="unlocking && summary" :outlet="summary.outlet" :minutes="summary.unlock_minutes || 10"
            @close="unlocking = false" @unlocked="unlocked" />
        <CashSuccessBurst ref="burst" />
    </div>
</template>

<script>
import axios from "axios";
import LoadingComponent from "../components/LoadingComponent";
import PaginationTextComponent from "../components/pagination/PaginationTextComponent";
import PaginationBox from "../components/pagination/PaginationBox";
import PaginationSMBox from "../components/pagination/PaginationSMBox";
import CashActionModalComponent from "./CashActionModalComponent";
import CashMfsQuickComponent from "./CashMfsQuickComponent";
import CashSuccessBurst from "./CashSuccessBurst";
import CashUnlockModalComponent from "./CashUnlockModalComponent";
import Datepicker from "@vuepic/vue-datepicker";
import "@vuepic/vue-datepicker/dist/main.css";
import appService from "../../../services/appService";
import currencyPositionEnum from "../../../enums/modules/currencyPositionEnum";
import { tr, ACCOUNT, ALL_ACCOUNTS, MFS, PROVIDERS, KINDS, THEME } from "./cashCalculationText";
import { READ_TIMEOUT } from "./cashHttp";
import { setUnlock, clearUnlock, activeUnlock, unlockHeaders } from "./cashUnlock";

const STORAGE_KEY = "cash_calculation_outlet";
const PERIOD_KEY = "cash_calculation_watch_period";

// The history's type filter: every type but the old "count difference",
// which counts no longer write.
const TYPES = [1, 2, 3, 4, 5, 6, 7, 8, 9, 11, 12, 13, 14];

// The till's payment methods, as the sales figures name them.
const METHODS = ["cash", "card", "mfs", "other"];

// The last answer for each view (branch, day, filters), shown at once while
// the fresh one loads - on a slow line the page is readable immediately
// instead of behind a spinner. In memory for this visit (back from another
// admin screen) and in sessionStorage for a reload of this tab; never in
// localStorage, so nothing stays on a shared computer after the tab closes.
// Only locked answers are kept: figures opened with the branch PIN are never
// shown from a copy or written to one. "v2": copies made before the lock held
// the figures, and are dropped below.
const CACHE_PREFIX = "cash_page_v2:";
const OLD_CACHE_PREFIX = "cash_page:";
const CACHE_LIMIT = 30;
const memory = new Map();

try {
    Object.keys(window.sessionStorage)
        .filter((name) => name.startsWith(OLD_CACHE_PREFIX))
        .forEach((name) => window.sessionStorage.removeItem(name));
} catch (e) {
    // Storage refused: there is nothing of ours in it either.
}

// An answer that carries the figures.
function opened(data) {
    return !!(data && data.summary && data.summary.can_see_balance);
}

function readCache(key) {
    if (memory.has(key)) {
        return memory.get(key);
    }
    try {
        const raw = window.sessionStorage.getItem(CACHE_PREFIX + key);
        if (raw) {
            const value = JSON.parse(raw);
            if (opened(value && value.data)) {
                return null;
            }
            memory.set(key, value);
            return value;
        }
    } catch (e) {
        // Storage refused or a broken copy: load as if there were none.
    }
    return null;
}

function writeCache(key, data) {
    if (opened(data)) {
        return;
    }
    const value = { at: Date.now(), data };
    memory.delete(key);
    memory.set(key, value);
    if (memory.size > CACHE_LIMIT) {
        memory.delete(memory.keys().next().value);
    }
    try {
        window.sessionStorage.setItem(CACHE_PREFIX + key, JSON.stringify(value));
    } catch (e) {
        // Full: drop the older copies; the page works without them.
        try {
            Object.keys(window.sessionStorage)
                .filter((name) => name.startsWith(CACHE_PREFIX))
                .forEach((name) => window.sessionStorage.removeItem(name));
        } catch (e2) {
            // Storage refused altogether.
        }
    }
}

// The watch-list period this viewer last chose on this device; Today if none.
function storedPeriod() {
    try {
        return window.localStorage.getItem(PERIOD_KEY) === "week" ? "week" : "today";
    } catch (e) {
        return "today";
    }
}

function storedOutlet() {
    try {
        return parseInt(window.localStorage.getItem(STORAGE_KEY), 10) || null;
    } catch (e) {
        return null;
    }
}

// YYYY-MM-DD in the browser's own time zone - the shop's day, not UTC's.
function localDate(date = new Date()) {
    const pad = (n) => String(n).padStart(2, "0");
    return date.getFullYear() + "-" + pad(date.getMonth() + 1) + "-" + pad(date.getDate());
}

function parseDate(value) {
    const [y, m, d] = value.split("-").map(Number);
    return new Date(y, m - 1, d);
}

function clock(time) {
    const d = new Date(time);
    return d.toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
}

export default {
    name: "CashCalculationComponent",
    components: {
        LoadingComponent, PaginationTextComponent, PaginationBox, PaginationSMBox,
        CashActionModalComponent, CashMfsQuickComponent, CashSuccessBurst, CashUnlockModalComponent, Datepicker,
    },
    data() {
        return {
            ACCOUNT: ACCOUNT,
            ALL_ACCOUNTS: ALL_ACCOUNTS,
            MFS: MFS,
            PROVIDERS: PROVIDERS,
            TYPES: TYPES,
            METHODS: METHODS,
            // The full-screen loader: only while there is nothing at all to show.
            loading: { isActive: false },
            loaded: false,
            // A fresh answer is on its way; what is on screen may be older.
            updating: false,
            // The last try failed; what is on screen is from `shownAt`.
            failed: false,
            online: typeof navigator === "undefined" || navigator.onLine !== false,
            shownAt: null,
            outlets: [],
            employees: [],
            outletId: storedOutlet(),
            // Both come from the server (summary.today / summary.date): the
            // device clock may be on the wrong day. Empty until the first
            // answer, which is then the shop's today.
            today: "",
            date: "",
            summary: null,
            alerts: null,
            alertsPeriod: storedPeriod(),
            // The card that just changed, glowing for a moment after a save.
            flashKey: null,
            entries: [],
            pagination: {},
            filters: { account: "", type: "" },
            action: null,
            // The branch PIN box, and until when its unlock lasts (ms).
            unlocking: false,
            unlockedUntil: null,
        };
    },
    computed: {
        setting: function () {
            return this.$store.getters["frontendSetting/lists"] || {};
        },
        canSeeBalance: function () {
            return !!(this.summary && this.summary.can_see_balance);
        },
        // "Counted by": the people of this branch - assigned to it, or to no
        // branch at all - rather than the whole company.
        branchEmployees: function () {
            const outletId = this.summary ? this.summary.outlet.id : null;
            if (!outletId) {
                return this.employees;
            }
            return this.employees.filter((employee) => {
                const branches = employee.outlet_ids || [];
                return branches.length === 0 || branches.includes(outletId);
            });
        },
        shownTime: function () {
            return this.shownAt ? clock(this.shownAt) : "";
        },
        unlockedUntilText: function () {
            return this.unlockedUntil ? tr("unlocked_until", { t: clock(this.unlockedUntil) }) : "";
        },
        // The statement date as the picker wants it (a Date), kept in `date`
        // as YYYY-MM-DD for the API.
        pickerDate: {
            get: function () {
                return this.date ? parseDate(this.date) : null;
            },
            set: function (value) {
                if (!value) {
                    return;
                }
                this.date = localDate(value);
                this.load();
            },
        },
        drawerLines: function () {
            const d = this.summary.drawer;
            return [
                { key: "opening", label: tr("opening_balance"), value: d.opening, strong: true, always: true },
                { key: "pos", label: tr("pos_cash_sales"), value: d.pos_sales, always: true },
                { key: "pos_rev", label: tr("pos_reversed"), value: d.pos_reversals },
                { key: "pos_method", label: tr("pos_method_line"), value: d.pos_method },
                { key: "added", label: tr("money_added"), value: d.added, always: true },
                { key: "withdrawn", label: tr("withdrawn"), value: d.withdrawn, always: true },
                { key: "t_in", label: tr("transfer_in"), value: d.transfer_in },
                { key: "t_out", label: tr("transfer_out"), value: d.transfer_out },
                { key: "variance", label: tr("count_difference"), value: d.variance },
                { key: "reversals", label: tr("reversals"), value: d.reversals },
                { key: "reset", label: tr("reset_line"), value: d.reset },
                {
                    key: "closing", label: this.summary.is_today ? tr("available_cash") : tr("closing_balance"),
                    value: d.closing, strong: true, always: true,
                },
            ].filter((line) => line.always || Number(line.value || 0) !== 0);
        },
        // dd-mm-yyyy, as the date picker shows it.
        shownDate: function () {
            return this.date ? this.date.split("-").reverse().join("-") : "";
        },
        maxDate: function () {
            return this.today ? parseDate(this.today) : new Date();
        },
        quietWeek: function () {
            return this.alerts
                && this.alerts.pos_reversals.length === 0
                && (this.alerts.method_changes || []).length === 0
                && this.alerts.pin_failures.length === 0
                && this.alerts.shortages.length === 0;
        },
        // The day's and the month's till sales, by payment method.
        sales: function () {
            return (this.summary && this.summary.sales) || null;
        },
    },
    created() {
        // Bumped whenever the page locks or unlocks, so an answer asked for
        // in the other state is dropped (not reactive: nothing shows it).
        this.lockEpoch = 0;
        this.relockTimer = null;
    },
    mounted() {
        window.addEventListener("online", this.wentOnline);
        window.addEventListener("offline", this.wentOffline);
        document.addEventListener("visibilitychange", this.cameBack);
        this.load();
    },
    beforeUnmount() {
        clearTimeout(this.flashTimer);
        // Leaving the page locks it: back here means the PIN again.
        clearTimeout(this.relockTimer);
        clearUnlock();
        window.removeEventListener("online", this.wentOnline);
        window.removeEventListener("offline", this.wentOffline);
        document.removeEventListener("visibilitychange", this.cameBack);
        if (this.request) {
            this.request.abort();
        }
    },
    methods: {
        tr: tr,
        theme: function (provider) {
            return THEME[provider] || THEME.bkash;
        },
        // A Recharge "SIM" is the recharge balance.
        simLabel: function (provider) {
            return provider === "recharge" ? tr("balance") : tr("sim");
        },
        // YYYY-MM-DD as the page shows dates: dd-mm-yyyy.
        dmy: function (value) {
            return value ? value.split("-").reverse().join("-") : "";
        },
        shiftDay: function (days) {
            const next = parseDate(this.date);
            next.setDate(next.getDate() + days);
            const value = localDate(next);
            if (value > this.today) {
                return;
            }
            this.date = value;
            this.load();
        },
        money: function (value, signed = false) {
            const amount = Number(value) || 0;
            const text = appService.currencyFormat(
                Math.abs(amount),
                this.setting.site_digit_after_decimal_point ?? 2,
                this.setting.site_default_currency_symbol ?? "৳",
                this.setting.site_currency_position ?? currencyPositionEnum.LEFT
            );
            if (amount < 0) {
                return "-" + text;
            }
            return signed && amount > 0 ? "+" + text : text;
        },
        lineClass: function (line) {
            if (line.strong) {
                return "font-semibold";
            }
            const value = Number(line.value) || 0;
            return value < 0 ? "text-red-600" : value > 0 ? "text-green-700" : "text-gray-400";
        },
        // A service's own transactions always show; anything else only when it
        // happened (e.g. an old bKash recharge from before Recharge had its own
        // card).
        mfsLines: function (pot, provider) {
            const s = pot.sim;
            const c = pot.cash;
            const own = KINDS[provider] || [];
            const row = (key, label, field, strong = false, always = false) => ({
                key, label, sim: s[field], cash: c[field], strong, always,
            });
            return [
                row("opening", tr("opening_balance"), "opening", true, true),
                row("cash_in", tr("cash_in"), "cash_in", false, own.includes("cash_in")),
                row("cash_out", tr("cash_out"), "cash_out", false, own.includes("cash_out")),
                row("recharge", tr("recharge"), "recharge", false, own.includes("recharge")),
                row("added", tr("money_added"), "added"),
                row("withdrawn", tr("withdrawn"), "withdrawn"),
                row("t_in", tr("transfer_in"), "transfer_in"),
                row("t_out", tr("transfer_out"), "transfer_out"),
                row("variance", tr("count_difference"), "variance"),
                row("reversals", tr("reversals"), "reversals"),
                row("reset", tr("reset_line"), "reset"),
                row("closing", this.summary.is_today ? tr("closing") : tr("closing_balance"), "closing", true, true),
            ].filter((line) => line.always || Number(line.sim || 0) !== 0 || Number(line.cash || 0) !== 0);
        },
        // "11:00 AM · Karim · 1000×5 · 20×2 · ✗ Not matched (৳10.00 short)"
        countText: function (count) {
            if (!count) {
                return tr("never_counted");
            }
            const parts = [count.at, count.by];
            if (count.denominations && count.denominations.length) {
                parts.push(this.notesText(count.denominations));
            }
            const variance = Number(count.variance) || 0;
            parts.push(count.matched
                ? "✓ " + tr("matched_word")
                : "✗ " + tr("not_matched_word") + " (" + this.money(Math.abs(variance)) + " " + (variance < 0 ? tr("short") : tr("over")) + ")");
            return parts.join(" · ");
        },
        notesText: function (lines) {
            return lines.map((line) => line.note + "×" + line.pieces).join(" · ");
        },
        details: function (entry) {
            const parts = [];
            if (entry.order_id) {
                parts.push(tr("order") + " #" + (entry.reference || entry.order_id));
            } else if (entry.reference) {
                parts.push("TrxID " + entry.reference);
            }
            if (entry.party) {
                parts.push(entry.party);
            }
            if (entry.note) {
                parts.push(entry.note);
            }
            return parts.join(" · ");
        },
        selectOutlet: function (id) {
            if (id === this.outletId && this.summary) {
                return;
            }
            // One branch open at a time: each opens with its own PIN.
            const unlock = activeUnlock();
            if (unlock && unlock.outletId !== id) {
                this.lock(false);
            }
            this.outletId = id;
            try {
                window.localStorage.setItem(STORAGE_KEY, String(id));
            } catch (e) {
                // A private window may refuse storage; the page works without it.
            }
            this.load();
        },
        pageParams: function () {
            const params = { period: this.alertsPeriod };
            if (this.outletId) {
                params.outlet_id = this.outletId;
            }
            if (this.date) {
                params.date = this.date;
            }
            Object.keys(this.filters).forEach((key) => {
                if (this.filters[key] !== "") {
                    params[key] = this.filters[key];
                }
            });
            return params;
        },
        // Per signed-in person, so someone else signing in on this tab never
        // sees the previous person's figures, not even for a moment.
        cacheKey: function (params) {
            const user = (this.$store.getters.authInfo || {}).id || 0;
            return [user, params.outlet_id || "first", params.date || "latest", params.period,
                params.account || "", params.type || ""].join("|");
        },
        /**
         * The whole page in one request. The last answer for the same view
         * shows at once; the fresh one replaces it when it lands. A newer load
         * cancels an older one still on its way, so switching branches or days
         * quickly on a slow line never shows the wrong one last.
         * quiet: refresh behind an open modal, without the full-screen loader.
         */
        load: function (quiet = false) {
            const params = this.pageParams();
            const key = this.cacheKey(params);
            // Unlocked, a locked copy would only flash the wrong view first.
            const cached = activeUnlock() ? null : readCache(key);

            if (cached) {
                this.apply(cached.data);
                this.shownAt = cached.at;
            }
            this.loading.isActive = quiet !== true && !cached && !this.summary;
            this.updating = true;

            if (this.request) {
                this.request.abort();
            }
            const request = new AbortController();
            this.request = request;

            axios.get("admin/cash-calculation/page", {
                params, timeout: READ_TIMEOUT, signal: request.signal, headers: unlockHeaders(params.outlet_id),
            }).then((res) => {
                if (this.request !== request) {
                    return;
                }
                const data = res.data.data;
                // The server no longer takes the unlock (run out, or another
                // branch answered): the page is locked.
                if (!opened(data) && activeUnlock()) {
                    this.forgetUnlock();
                }
                this.apply(data);
                this.shownAt = Date.now();
                this.failed = false;
                this.online = true;
                // Under the day it is for, and - for today - under "latest",
                // which is what the page asks for when it opens.
                writeCache(key, data);
                if (data.summary) {
                    const own = { ...params, outlet_id: data.summary.outlet.id, date: data.summary.date };
                    writeCache(this.cacheKey(own), data);
                    if (data.summary.is_today) {
                        writeCache(this.cacheKey({ ...own, date: "" }), data);
                    }
                }
            }).catch((err) => {
                if (this.request !== request || axios.isCancel(err)) {
                    return;
                }
                // A remembered branch this person may no longer open (their
                // assignment changed): forget it and open on the first allowed.
                if (err.response && err.response.status === 403 && params.outlet_id) {
                    this.outletId = null;
                    try {
                        window.localStorage.removeItem(STORAGE_KEY);
                    } catch (e) {
                        // Storage blocked: the id is already dropped from the page.
                    }
                    this.load(quiet);
                    return;
                }
                this.failed = true;
            }).finally(() => {
                if (this.request === request) {
                    this.request = null;
                    this.updating = false;
                    this.loading.isActive = false;
                    this.loaded = true;
                }
            });
        },
        apply: function (data) {
            this.outlets = data.outlets || [];
            this.employees = data.employees || [];
            this.summary = data.summary;
            this.alerts = data.alerts;
            this.entries = (data.entries && data.entries.data) || [];
            this.pagination = data.entries || {};
            this.loaded = true;
            if (data.summary) {
                this.outletId = data.summary.outlet.id;
                this.date = data.summary.date;
                if (data.summary.today) {
                    this.today = data.summary.today;
                }
            }
        },
        retry: function () {
            this.load(true);
        },
        wentOnline: function () {
            this.online = true;
            this.load(true);
        },
        wentOffline: function () {
            this.online = false;
        },
        // Back to a tab left open for a while: bring the figures up to date.
        cameBack: function () {
            if (document.visibilityState !== "visible") {
                return;
            }
            // The unlock ran out while the tab was hidden (timers sleep there).
            if (this.unlockedUntil && !activeUnlock()) {
                this.lock();
                return;
            }
            if (this.shownAt && Date.now() - this.shownAt > 60000 && !this.action) {
                this.load(true);
            }
        },
        // The branch PIN was right: this branch's figures, for a few minutes.
        unlocked: function (data) {
            setUnlock(this.summary ? this.summary.outlet.id : this.outletId, data.token, data.expires_in);
            this.lockEpoch++;
            this.unlocking = false;
            const unlock = activeUnlock();
            this.unlockedUntil = unlock ? unlock.expiresAt : null;
            clearTimeout(this.relockTimer);
            if (unlock) {
                this.relockTimer = setTimeout(() => this.lock(), Math.max(0, unlock.expiresAt - Date.now()));
            }
            this.load(true);
        },
        forgetUnlock: function () {
            clearUnlock();
            clearTimeout(this.relockTimer);
            this.lockEpoch++;
            this.unlockedUntil = null;
        },
        /**
         * Back to the drawer's available cash only. The figures leave the
         * screen at once rather than when the locked answer lands, and the
         * day and the filters go back to today's.
         * reload = false: the caller loads (another branch).
         */
        lock: function (reload = true) {
            this.forgetUnlock();
            if (this.canSeeBalance) {
                this.summary = null;
                this.alerts = null;
                this.entries = [];
                this.pagination = {};
                this.action = null;
            }
            this.date = "";
            this.filters = { account: "", type: "" };
            if (reload) {
                this.load();
            }
        },
        loadAlerts: function () {
            const epoch = this.lockEpoch;
            axios.get("admin/cash-calculation/alerts", {
                params: { outlet_id: this.outletId, period: this.alertsPeriod },
                timeout: READ_TIMEOUT,
                headers: unlockHeaders(this.outletId),
            }).then((res) => {
                if (epoch === this.lockEpoch) {
                    this.alerts = res.data.data;
                }
            }).catch(() => {});
        },
        setAlertsPeriod: function (period) {
            if (period === this.alertsPeriod) {
                return;
            }
            this.alertsPeriod = period;
            try {
                window.localStorage.setItem(PERIOD_KEY, period);
            } catch (e) {
                // A private window may refuse storage; the choice just is not remembered.
            }
            const cached = readCache(this.cacheKey(this.pageParams()));
            if (cached && cached.data.alerts) {
                this.alerts = cached.data.alerts;
            }
            this.loadAlerts();
        },
        // Another page of the history, or a filter: only the list reloads.
        listEntries: function (page = 1) {
            if (page === 1) {
                this.load(true);
                return;
            }
            const params = { outlet_id: this.outletId, page: page, per_page: 25 };
            if (this.canSeeBalance) {
                // One day at a time: the day picked at the top.
                params.from = this.date;
                params.to = this.date;
                Object.keys(this.filters).forEach((key) => {
                    if (this.filters[key] !== "") {
                        params[key] = this.filters[key];
                    }
                });
            }
            this.updating = true;
            const epoch = this.lockEpoch;
            axios.get("admin/cash-calculation/entries", { params, timeout: READ_TIMEOUT, headers: unlockHeaders(this.outletId) }).then((res) => {
                // Locked or unlocked since it was asked: an answer for the other view.
                if (epoch !== this.lockEpoch) {
                    return;
                }
                this.entries = res.data.data;
                this.pagination = res.data;
            }).catch(() => {
                this.failed = true;
            }).finally(() => {
                this.updating = false;
            });
        },
        open: function (action) {
            this.action = action;
        },
        // close = false keeps the modal up (an owner reading a count result)
        // while the figures behind it refresh.
        // detail: { kind: add | cash_in | cash_out | recharge, provider?, account?, amount }
        saved: function (close = true, detail = null) {
            if (close) {
                this.action = null;
            }
            if (detail) {
                this.celebrate(detail);
            }
            this.load(true);
        },
        // The big green tick, saying what happened and which pots moved, and
        // a glow on the card whose figures just changed.
        celebrate: function (detail) {
            const amount = this.money(detail.amount);
            let effect = "";
            let card = null;

            if (detail.kind === "add") {
                effect = tr("acc_" + detail.account) + " +" + amount;
                card = detail.account === ACCOUNT.DRAWER ? "drawer"
                    : Object.keys(MFS).find((provider) => [MFS[provider].sim, MFS[provider].cash].includes(detail.account)) || null;
            } else {
                const pots = MFS[detail.provider];
                const simUp = detail.kind === "cash_out";
                effect = tr("acc_" + pots.sim) + " " + (simUp ? "+" : "−") + amount
                    + " · " + tr("acc_" + pots.cash) + " " + (simUp ? "−" : "+") + amount;
                card = detail.provider;
            }

            this.$refs.burst.show({ title: tr("success_" + detail.kind), amount, effect });

            this.flashKey = null;
            this.$nextTick(() => {
                this.flashKey = card;
                clearTimeout(this.flashTimer);
                this.flashTimer = setTimeout(() => { this.flashKey = null; }, 1600);
            });
        },
    },
};
</script>

<style scoped>
/* "Updating…": a small ring, so the page never hides behind a full-screen
   loader while it already has figures to show. */
.cash-spinner {
    width: 12px;
    height: 12px;
    border-radius: 9999px;
    border: 2px solid currentColor;
    border-right-color: transparent;
    animation: cash-spin 0.8s linear infinite;
}

@keyframes cash-spin {
    to { transform: rotate(360deg); }
}

/* A card whose figures a save just changed: a soft green ring that spreads
   and fades, twice, so the eye finds the new numbers. */
.cash-flash {
    animation: cash-flash 0.8s ease-out 2;
}

@keyframes cash-flash {
    0% { box-shadow: 0 0 0 0 rgba(22, 163, 74, 0.45); background-color: rgba(22, 163, 74, 0.06); }
    100% { box-shadow: 0 0 0 14px rgba(22, 163, 74, 0); background-color: transparent; }
}

@media (prefers-reduced-motion: reduce) {
    .cash-spinner {
        animation-duration: 2.4s;
    }

    .cash-flash {
        animation: none;
        box-shadow: 0 0 0 2px rgba(22, 163, 74, 0.5);
    }
}
</style>
