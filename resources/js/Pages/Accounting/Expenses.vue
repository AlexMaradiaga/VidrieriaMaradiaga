<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';

interface Expense {
    id: number;
    number: string;
    expense_date: string;
    payee: string;
    category: string;
    branch: string | null;
    document_number: string | null;
    subtotal: string;
    tax: string;
    exempt_amount: string | null;
    total: string;
    paid_amount: string;
    status: string;
    initial_payment_method: string | null;
    vehicle: string | null;
    plate: string | null;
    project: string | null;
    notes: string | null;
}

interface Account { id: number; code: string; name: string }
interface Treasury { id: number; name: string }

const props = defineProps<{
    expenses: Expense[];
    expenseAccounts: Account[];
    treasuryAccounts: Treasury[];
    filters: { month: string; branch?: string; category?: string };
    categories: Record<string, string>;
    branches: Record<string, string>;
    methods: Record<string, string>;
    canManage: boolean;
}>();

const page = usePage<{ flash?: { success?: string } }>();
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Tegucigalpa' }).format(new Date());
const formatter = new Intl.NumberFormat('es-HN', { style: 'currency', currency: 'HNL' });
const money = (value: string | number) => formatter.format(Number(value));
const filters = ref({ month: props.filters.month, category: props.filters.category ?? '', branch: props.filters.branch ?? '' });
const filter = () => router.get('/accounting/expenses', filters.value, { preserveScroll: true });
const selected = ref<Expense | null>(null);
const showForm = ref(false);
const form = useForm({
    operation_key: crypto.randomUUID(),
    expense_date: today(),
    due_date: '',
    payee: '',
    category: '',
    branch: '',
    report_group: 'operating',
    expense_account_id: '',
    document_number: '',
    payment_type: 'cash',
    treasury_account_id: '',
    initial_payment_method: 'cash',
    subtotal: 0,
    tax: 0,
    exempt_amount: 0,
    paid_amount: 0,
    vehicle: '',
    plate: '',
    project: '',
    notes: '',
});
const taxApplies = ref(false);
const total = computed(() => Math.round((Number(form.subtotal) + Number(form.tax) + Number(form.exempt_amount)) * 100) / 100);
const balance = (expense: Expense) => Math.round((Number(expense.total) - Number(expense.paid_amount)) * 100) / 100;
const exempt = (expense: Expense) => Number(expense.exempt_amount ?? (Number(expense.tax) ? 0 : expense.subtotal));
const save = () => {
    form.paid_amount = form.payment_type === 'cash' ? total.value : 0;
    form.post('/accounting/expenses', {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.operation_key = crypto.randomUUID();
            taxApplies.value = false;
            showForm.value = false;
        },
    });
};
const pay = useForm({ payment_date: today(), amount: 0, treasury_account_id: '', method: 'bank_transfer', reference: '' });
function openPay(expense: Expense) {
    pay.reset();
    pay.clearErrors();
    selected.value = expense;
    pay.amount = balance(expense);
}
function submitPay() {
    if (!selected.value) return;
    pay.post(`/accounting/expenses/${selected.value.id}/payments`, { preserveScroll: true, onSuccess: () => { selected.value = null; } });
}
</script>

<template>
    <Head title="Gastos y servicios" />
    <main class="page">
        <header class="toolbar">
            <h1>Gastos y servicios</h1>
            <button v-if="canManage" type="button" @click="showForm = !showForm">{{ showForm ? 'Ocultar formulario' : 'Nuevo gasto' }}</button>
        </header>
        <p v-if="page.props.flash?.success" class="success">{{ page.props.flash.success }}</p>

        <form v-if="canManage && showForm" class="card grid" @submit.prevent="save">
            <h2 class="wide">Registrar gasto</h2>
            <label>Fecha *<input v-model="form.expense_date" type="date" required /></label>
            <label>Proveedor o beneficiario *<input v-model="form.payee" maxlength="150" required /></label>
            <label>Factura SAR o recibo<input v-model="form.document_number" maxlength="100" /></label>
            <label>Categoría *
                <select v-model="form.category" required>
                    <option value="">Selecciona</option>
                    <option v-for="(name, key) in categories" :key="key" :value="key">{{ name }}</option>
                </select>
            </label>
            <label>Sucursal *
                <select v-model="form.branch" required>
                    <option value="">Selecciona</option>
                    <option v-for="(name, key) in branches" :key="key" :value="key">{{ name }}</option>
                </select>
            </label>
            <label>Clasificación en el cierre
                <select v-model="form.report_group">
                    <option value="operating">Gasto operativo</option>
                    <option value="financial">Gasto financiero</option>
                    <option value="investment">Inversión</option>
                </select>
            </label>
            <label>Cuenta contable *
                <select v-model="form.expense_account_id" required>
                    <option value="">Selecciona</option>
                    <option v-for="account in expenseAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option>
                </select>
            </label>
            <label>Condición
                <select v-model="form.payment_type"><option value="cash">Pagado</option><option value="credit">Pendiente</option></select>
            </label>
            <label v-if="form.payment_type === 'credit'">Vencimiento<input v-model="form.due_date" type="date" :min="form.expense_date" /></label>
            <template v-else>
                <label>Caja o banco *
                    <select v-model="form.treasury_account_id" required>
                        <option value="">Selecciona</option>
                        <option v-for="account in treasuryAccounts" :key="account.id" :value="account.id">{{ account.name }}</option>
                    </select>
                </label>
                <label>Medio de pago
                    <select v-model="form.initial_payment_method">
                        <option v-for="(name, key) in methods" :key="key" :value="key">{{ name }}</option>
                    </select>
                </label>
            </template>
            <label class="check wide"><input v-model="taxApplies" type="checkbox" @change="!taxApplies && (form.subtotal = form.tax = 0)" /> El gasto incluye impuesto</label>
            <label v-if="taxApplies">Valor antes de impuesto<input v-model.number="form.subtotal" type="number" min="0.01" step="0.01" required /></label>
            <label v-if="taxApplies">Impuesto (ISV)<input v-model.number="form.tax" type="number" min="0.01" step="0.01" required /></label>
            <label>{{ taxApplies ? 'Compra exenta' : 'Monto sin impuesto *' }}
                <input v-model.number="form.exempt_amount" type="number" :min="taxApplies ? 0 : 0.01" step="0.01" required />
            </label>
            <template v-if="['fuel', 'vehicle_maintenance', 'vehicle_registration'].includes(form.category)">
                <label>Vehículo<input v-model="form.vehicle" maxlength="120" /></label>
                <label>Placa<input v-model="form.plate" maxlength="30" /></label>
            </template>
            <label v-if="form.category === 'contractors'">Proyecto o trabajo<input v-model="form.project" maxlength="150" /></label>
            <label class="wide">Observaciones<textarea v-model="form.notes" maxlength="1000" /></label>
            <div class="wide toolbar">
                <strong>Total {{ money(total) }}</strong>
                <span class="error" role="alert">{{ Object.values(form.errors)[0] }}</span>
                <button :disabled="form.processing">Guardar gasto</button>
            </div>
        </form>

        <form class="card toolbar" @submit.prevent="filter">
            <label>Mes<input v-model="filters.month" type="month" required /></label>
            <label>Sucursal
                <select v-model="filters.branch">
                    <option value="">Todas</option><option value="unassigned">Sin asignar</option>
                    <option v-for="(name, key) in branches" :key="key" :value="key">{{ name }}</option>
                </select>
            </label>
            <label>Categoría
                <select v-model="filters.category">
                    <option value="">Todas</option>
                    <option v-for="(name, key) in categories" :key="key" :value="key">{{ name }}</option>
                </select>
            </label>
            <button>Filtrar</button>
            <Link :href="'/accounting/monthly-close?year=' + filters.month.slice(0, 4) + '&month=' + Number(filters.month.slice(5))">Ver resumen mensual</Link>
        </form>

        <section class="card table" aria-label="Gastos del mes">
            <table>
                <thead><tr><th>Fecha</th><th>Factura o recibo</th><th>Proveedor</th><th>Categoría</th><th>Sucursal</th><th>Antes de impuesto</th><th>Impuesto</th><th>Exento</th><th>Total</th><th>Medio inicial</th><th>Observación</th><th>Saldo</th><th>Acción</th></tr></thead>
                <tbody>
                    <tr v-for="expense in expenses" :key="expense.id">
                        <td>{{ expense.expense_date }}</td><td>{{ expense.document_number || expense.number }}</td><td>{{ expense.payee }}</td>
                        <td>{{ categories[expense.category] ?? expense.category }}</td><td>{{ expense.branch ? branches[expense.branch] : 'Sin asignar' }}</td>
                        <td>{{ money(Number(expense.subtotal) - exempt(expense)) }}</td><td>{{ money(expense.tax) }}</td>
                        <td>{{ money(exempt(expense)) }}</td><td>{{ money(expense.total) }}</td>
                        <td>{{ expense.initial_payment_method ? methods[expense.initial_payment_method] : '—' }}</td>
                        <td>{{ [expense.project, expense.vehicle, expense.plate, expense.notes].filter(Boolean).join(' · ') || '—' }}</td>
                        <td>{{ money(balance(expense)) }}</td>
                        <td><button v-if="canManage && expense.status === 'posted' && balance(expense) > 0" type="button" @click="openPay(expense)">Pagar</button></td>
                    </tr>
                    <tr v-if="!expenses.length"><td colspan="13">No hay gastos para este filtro.</td></tr>
                </tbody>
            </table>
        </section>

        <div v-if="selected" class="overlay" @click.self="selected = null">
            <form class="card modal" role="dialog" aria-modal="true" aria-label="Registrar pago" @submit.prevent="submitPay">
                <h2>Pagar {{ selected.number }}</h2>
                <label>Fecha<input v-model="pay.payment_date" type="date" :min="selected.expense_date" required /></label>
                <label>Monto<input v-model.number="pay.amount" type="number" min="0.01" :max="balance(selected)" step="0.01" required /></label>
                <label>Cuenta
                    <select v-model="pay.treasury_account_id" required><option value="">Selecciona</option><option v-for="account in treasuryAccounts" :key="account.id" :value="account.id">{{ account.name }}</option></select>
                </label>
                <label>Medio
                    <select v-model="pay.method"><option v-for="(name, key) in methods" :key="key" :value="key">{{ name }}</option></select>
                </label>
                <label>Referencia<input v-model="pay.reference" maxlength="100" /></label>
                <p class="error" role="alert">{{ Object.values(pay.errors)[0] }}</p>
                <div class="toolbar"><button type="button" class="secondary" @click="selected = null">Cancelar</button><button :disabled="pay.processing">Confirmar pago</button></div>
            </form>
        </div>
    </main>
</template>

<style scoped>
.page { max-width: 1500px; margin: auto; padding: 2rem; }
.card { padding: 1.25rem; border: 1px solid var(--p-content-border-color); border-radius: .8rem; background: var(--p-content-background); margin-top: 1rem; }
.grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 15rem), 1fr)); gap: 1rem; }
.wide { grid-column: 1 / -1; }
.toolbar { display: flex; flex-wrap: wrap; align-items: end; gap: .9rem; }
header { justify-content: space-between; }
label { display: grid; gap: .3rem; font-weight: 600; }
.check { display: flex; align-items: center; }
input, select, textarea { padding: .6rem; border: 1px solid var(--p-content-border-color); border-radius: .45rem; background: var(--p-content-background); color: inherit; }
button { padding: .6rem .9rem; border-radius: .45rem; background: var(--p-primary-color); color: var(--p-primary-contrast-color); font-weight: 650; }
button:disabled { opacity: .55; }
.secondary { color: var(--p-primary-color); background: transparent; }
.table { overflow: auto; }
table { width: 100%; border-collapse: collapse; }
td, th { padding: .7rem; border-bottom: 1px solid var(--p-content-border-color); text-align: left; white-space: nowrap; }
.success { color: #166534; background: #dcfce7; padding: .7rem; border-radius: .45rem; }
.error { color: var(--p-red-500, #b91c1c); }
.overlay { position: fixed; inset: 0; background: #0008; display: grid; place-items: center; padding: 1rem; z-index: 50; }
.modal { width: min(34rem, 100%); display: grid; gap: .75rem; max-height: 90vh; overflow: auto; }
a { color: var(--p-primary-color); }
@media (max-width: 720px) { .page { padding: 1rem; } }
</style>
