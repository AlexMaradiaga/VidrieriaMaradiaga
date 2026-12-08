<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';

type Amounts = Record<string, string | null>;
interface CategoryTotal {
    category: string;
    branch: string | null;
    group: string;
    taxable: string;
    tax: string;
    exempt: string;
    total: string;
}
interface MonthReport {
    amounts: Amounts;
    categories: CategoryTotal[];
    hasActivity: boolean;
    finalized: boolean;
    status: 'open' | 'closed' | null;
    closedAt: string | null;
    closablePeriodId: number | null;
}

const props = defineProps<{
    year: number;
    selectedMonth: number;
    months: Record<number, MonthReport>;
    annual: { totals: Amounts; average: Amounts; monthsCount: number } | null;
    rows: Record<string, string>;
    branches: Record<string, string>;
    categories: Record<string, string>;
    canManagePeriods: boolean;
    canViewExpenses: boolean;
}>();
const monthNames = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
const yearInput = ref(props.year);
const monthInput = ref(props.selectedMonth);
watch(() => [props.year, props.selectedMonth] as const, ([year, month]) => {
    yearInput.value = year;
    monthInput.value = month;
});

const page = usePage<{ flash?: { success?: string } }>();
const selected = computed(() => props.months[props.selectedMonth]);
const visibleCategories = computed(() => {
    const rows = new Map<string, { name: string; group: string; branches: Record<string, number>; taxable: number; tax: number; exempt: number; total: number }>();
    for (const expense of selected.value.categories) {
        const key = `${expense.category}:${expense.group}`;
        const row = rows.get(key) ?? {
            name: props.categories[expense.category] ?? expense.category,
            group: expense.group,
            branches: {},
            taxable: 0, tax: 0, exempt: 0, total: 0,
        };
        const branch = expense.branch ?? 'unassigned';
        row.branches[branch] = (row.branches[branch] ?? 0) + Math.round(Number(expense.total) * 100);
        row.taxable += Math.round(Number(expense.taxable) * 100);
        row.tax += Math.round(Number(expense.tax) * 100);
        row.exempt += Math.round(Number(expense.exempt) * 100);
        row.total += Math.round(Number(expense.total) * 100);
        rows.set(key, row);
    }
    return [...rows.entries()].sort(([, a], [, b]) => a.name.localeCompare(b.name, 'es'));
});
const totals = computed(() => {
    const amounts = { branches: {} as Record<string, number>, taxable: 0, tax: 0, exempt: 0, total: 0 };
    for (const [, row] of visibleCategories.value) {
        for (const [branch, amount] of Object.entries(row.branches)) {
            amounts.branches[branch] = (amounts.branches[branch] ?? 0) + amount;
        }
        amounts.taxable += row.taxable;
        amounts.tax += row.tax;
        amounts.exempt += row.exempt;
        amounts.total += row.total;
    }

    return amounts;
});
const groups: Record<string, string> = { operating: 'Operativo', financial: 'Financiero', investment: 'Inversión' };
const currency = new Intl.NumberFormat('es-HN', { style: 'currency', currency: 'HNL' });
const percent = new Intl.NumberFormat('es-HN', { style: 'percent', maximumFractionDigits: 2 });
const money = (amount: number) => currency.format(amount);
const format = (amount: string | null | undefined, key: string) => amount == null
    ? '—'
    : key.endsWith('_percent') ? percent.format(Number(amount) / 100) : money(Number(amount));
const status = computed(() => {
    if (selected.value.finalized) return 'Cierre guardado';
    if (selected.value.status === 'closed') return 'Período cerrado antes de esta versión';
    return selected.value.status === 'open' ? 'Período abierto' : 'Sin período contable';
});
const apply = () => router.get('/accounting/monthly-close', { year: yearInput.value, month: monthInput.value }, { preserveScroll: true });
const close = useForm({});
function finalize() {
    const id = selected.value.closablePeriodId;
    if (!id || !window.confirm(`¿Cerrar ${monthNames[props.selectedMonth - 1]} de ${props.year}? El sistema guardará el resumen y bloqueará nuevos asientos en ese período.`)) return;
    close.patch(`/accounting/periods/${id}/close`, { preserveScroll: true });
}
</script>

<template>
    <Head :title="annual ? 'Cierre contable mensual' : 'Resumen mensual de gastos'" />
    <main class="page">
        <h1>{{ annual ? 'Cierre contable mensual' : 'Resumen mensual de gastos' }}</h1>
        <form class="toolbar filters" @submit.prevent="apply">
            <label>Año<input v-model.number="yearInput" type="number" min="2000" max="2200" required /></label>
            <label>Mes<select v-model.number="monthInput"><option v-for="(name, index) in monthNames" :key="name" :value="index + 1">{{ name }}</option></select></label>
            <button>Consultar</button>
        </form>
        <p v-if="page.props.flash?.success" class="success" role="status">{{ page.props.flash.success }}</p>
        <p v-if="Object.values(close.errors)[0]" class="error" role="alert">{{ Object.values(close.errors)[0] }}</p>

        <section v-if="annual" class="card">
            <header class="toolbar">
                <div><h2>{{ monthNames[selectedMonth - 1] }} {{ year }}</h2><p>{{ status }}<span v-if="selected.finalized && selected.closedAt"> · {{ selected.closedAt.slice(0, 10) }}</span></p></div>
                <button v-if="selected.closablePeriodId" type="button" :disabled="close.processing" @click="finalize">Cerrar mes</button>
                <Link v-else-if="canManagePeriods && !selected.status" href="/accounting">Abrir período en Contabilidad</Link>
            </header>
            <div class="metrics">
                <div v-for="key in ['receipts', 'outflows', 'profit']" :key="key">
                    <span>{{ rows[key] }}</span><strong>{{ format(selected.amounts[key], key) }}</strong>
                </div>
            </div>
        </section>

        <section class="card">
            <header class="toolbar">
                <h2>Gastos por categoría y sucursal</h2>
                <Link v-if="canViewExpenses" :href="'/accounting/expenses?month=' + year + '-' + String(selectedMonth).padStart(2, '0')">Ver registros de gastos</Link>
            </header>
            <div class="table">
                <table>
                    <thead><tr><th scope="col">Categoría</th><th scope="col">Clasificación</th><th v-for="name in branches" :key="name" scope="col">{{ name }}</th><th scope="col">Sin asignar</th><th scope="col">Antes de impuesto</th><th scope="col">Impuesto</th><th scope="col">Exento</th><th scope="col">Total</th></tr></thead>
                    <tbody>
                        <tr v-for="[key, row] in visibleCategories" :key="key">
                            <th scope="row">{{ row.name }}</th><td>{{ groups[row.group] }}</td>
                            <td v-for="(_, branch) in branches" :key="branch">{{ money((row.branches[branch] ?? 0) / 100) }}</td>
                            <td>{{ money((row.branches.unassigned ?? 0) / 100) }}</td>
                            <td>{{ money(row.taxable / 100) }}</td><td>{{ money(row.tax / 100) }}</td><td>{{ money(row.exempt / 100) }}</td><td>{{ money(row.total / 100) }}</td>
                        </tr>
                        <tr v-if="!visibleCategories.length"><td colspan="9">No hay gastos registrados para este mes.</td></tr>
                    </tbody>
                    <tfoot v-if="visibleCategories.length">
                        <tr>
                            <th scope="row" colspan="2">Total registrado en gastos y servicios</th>
                            <th v-for="(_, branch) in branches" :key="branch">{{ money((totals.branches[branch] ?? 0) / 100) }}</th>
                            <th>{{ money((totals.branches.unassigned ?? 0) / 100) }}</th>
                            <th>{{ money(totals.taxable / 100) }}</th><th>{{ money(totals.tax / 100) }}</th>
                            <th>{{ money(totals.exempt / 100) }}</th><th>{{ money(totals.total / 100) }}</th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>

        <section v-if="annual" class="card">
            <h2>Cierre anual {{ year }}</h2>
            <p>Promedio calculado sobre {{ annual.monthsCount }} {{ annual.monthsCount === 1 ? 'mes con movimientos o cierre guardado' : 'meses con movimientos o cierre guardado' }}.</p>
            <div class="table">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Resumen</th>
                            <th v-for="(name, index) in monthNames" :key="name" scope="col" :class="{ selected: index + 1 === selectedMonth }">
                                <Link :href="`/accounting/monthly-close?year=${year}&month=${index + 1}`" preserve-scroll>{{ name }}</Link>
                            </th>
                            <th scope="col">Cierre anual</th><th scope="col">Promedio mensual</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(label, key) in rows" :key="key">
                            <th scope="row">{{ label }}</th>
                            <td v-for="(name, index) in monthNames" :key="name" :class="{ selected: index + 1 === selectedMonth }">
                                {{ months[index + 1].hasActivity || months[index + 1].finalized ? format(months[index + 1].amounts[key], key) : '—' }}
                            </td>
                            <td>{{ format(annual.totals[key], key) }}</td><td>{{ format(annual.average[key], key) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p>La utilidad del cierre es la diferencia entre los ingresos cobrados por ventas y los egresos pagados. Los porcentajes se calculan sobre los ingresos cobrados.</p>
        </section>
    </main>
</template>

<style scoped>
.page { max-width: 1500px; margin: auto; padding: 2rem; }
.card { padding: 1.25rem; border: 1px solid var(--p-content-border-color); border-radius: .8rem; background: var(--p-content-background); margin-top: 1rem; }
.toolbar { display: flex; flex-wrap: wrap; align-items: end; gap: .9rem; }
header { justify-content: space-between; align-items: center; }
.filters { margin-top: .75rem; }
label { display: grid; gap: .3rem; font-weight: 600; }
input, select { padding: .6rem; border: 1px solid var(--p-content-border-color); border-radius: .45rem; background: var(--p-content-background); color: inherit; }
button { padding: .6rem .9rem; border-radius: .45rem; background: var(--p-primary-color); color: var(--p-primary-contrast-color); font-weight: 650; }
button:disabled { opacity: .55; }
a { color: var(--p-primary-color); }
.table { overflow: auto; }
table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
td, th { padding: .65rem; border-bottom: 1px solid var(--p-content-border-color); text-align: right; white-space: nowrap; }
th:first-child, td:first-child { text-align: left; }
.selected { background: var(--p-highlight-background); color: var(--p-highlight-color); }
.metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); gap: .75rem; margin-top: 1rem; }
.metrics div { display: grid; gap: .3rem; border: 1px solid var(--p-content-border-color); border-radius: .6rem; padding: .85rem; }
.metrics strong { font-size: 1.25rem; }
.success { color: #166534; background: #dcfce7; padding: .7rem; border-radius: .45rem; }
.error { color: var(--p-red-500, #b91c1c); }
@media (max-width: 720px) { .page { padding: 1rem; } }
</style>
