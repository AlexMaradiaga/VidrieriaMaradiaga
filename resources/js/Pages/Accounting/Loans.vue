<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';

interface Payment {
    id: number;
    payment_date: string;
    principal_amount: string;
    interest_amount: string;
    late_fee: string;
    other_charges: string;
    total: string;
    reference: string | null;
}
interface Loan {
    id: number;
    number: string;
    creditor: string;
    description: string;
    start_date: string;
    loan_type: string;
    vehicle: string | null;
    plate: string | null;
    principal: string;
    total_paid: string;
    outstanding_principal: string;
    monthly_installment: string | null;
    down_payment: string | null;
    insurance_gps: string | null;
    installments: number;
    status: string;
    payments: Payment[];
}
interface Account { id: number; code: string; name: string }
interface Treasury { id: number; name: string }

defineProps<{
    loans: Loan[];
    liabilityAccounts: Account[];
    expenseAccounts: Account[];
    treasuryAccounts: Treasury[];
    canManage: boolean;
}>();

const types: Record<string, string> = { vehicle: 'Vehicular', personal: 'Personal / prestamista', other: 'Otro' };
const page = usePage<{ flash?: { success?: string } }>();
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Tegucigalpa' }).format(new Date());
const formatter = new Intl.NumberFormat('es-HN', { style: 'currency', currency: 'HNL' });
const money = (value: string | number) => formatter.format(Number(value));
const showForm = ref(false);
const form = useForm({
    creditor: '', description: '', reference: '', start_date: today(), loan_type: 'vehicle',
    vehicle: '', plate: '', principal: '', annual_interest_rate: 0, installments: 1,
    monthly_installment: '', down_payment: '', insurance_gps: '',
    liability_account_id: '', interest_expense_account_id: '', treasury_account_id: '',
});
const save = () => form.post('/accounting/loans', {
    preserveScroll: true,
    onSuccess: () => { form.reset(); showForm.value = false; },
});
const selected = ref<Loan | null>(null);
const detail = ref<number | null>(null);
const month = ref('');
const pay = useForm({
    operation_key: '', payment_date: today(), principal_amount: 0, interest_amount: 0,
    late_fee: 0, other_charges: 0, treasury_account_id: '', reference: '',
});
const total = computed(() => Number(pay.principal_amount) + Number(pay.interest_amount) + Number(pay.late_fee) + Number(pay.other_charges));
function openPay(loan: Loan) {
    pay.reset();
    pay.clearErrors();
    pay.operation_key = crypto.randomUUID();
    selected.value = loan;
}
function submitPay() {
    if (!selected.value) return;
    pay.post(`/accounting/loans/${selected.value.id}/payments`, { preserveScroll: true, onSuccess: () => { selected.value = null; } });
}
</script>

<template>
    <Head title="Préstamos y vehículos" />
    <main class="page">
        <header class="toolbar">
            <h1>Préstamos y vehículos</h1>
            <button v-if="canManage" type="button" @click="showForm = !showForm">{{ showForm ? 'Ocultar formulario' : 'Nuevo préstamo' }}</button>
        </header>
        <p v-if="page.props.flash?.success" class="success">{{ page.props.flash.success }}</p>
        <form v-if="canManage && showForm" class="card grid" @submit.prevent="save">
            <h2 class="wide">Registrar financiamiento</h2>
            <label>Tipo<select v-model="form.loan_type"><option v-for="(name, key) in types" :key="key" :value="key">{{ name }}</option></select></label>
            <label>Banco o prestamista *<input v-model="form.creditor" maxlength="150" required /></label>
            <label>Descripción *<input v-model="form.description" maxlength="250" required /></label>
            <label>Contrato o referencia<input v-model="form.reference" maxlength="100" /></label>
            <template v-if="form.loan_type === 'vehicle'">
                <label>Vehículo *<input v-model="form.vehicle" maxlength="120" required /></label>
                <label>Placa<input v-model="form.plate" maxlength="30" /></label>
                <label>Prima<input v-model.number="form.down_payment" type="number" min="0" step="0.01" /></label>
                <label>Seguro y GPS<input v-model.number="form.insurance_gps" type="number" min="0" step="0.01" /></label>
            </template>
            <label>Fecha de desembolso *<input v-model="form.start_date" type="date" required /></label>
            <label>Capital financiado *<input v-model.number="form.principal" type="number" min="0.01" step="0.01" required /></label>
            <label>Tasa anual (%)<input v-model.number="form.annual_interest_rate" type="number" min="0" max="100" step="0.01" required /></label>
            <label>Número de cuotas<input v-model.number="form.installments" type="number" min="1" max="600" required /></label>
            <label>Cuota mensual pactada<input v-model.number="form.monthly_installment" type="number" min="0" step="0.01" /></label>
            <label>Cuenta de pasivo *
                <select v-model="form.liability_account_id" required><option value="">Selecciona</option><option v-for="account in liabilityAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option></select>
            </label>
            <label>Cuenta de intereses *
                <select v-model="form.interest_expense_account_id" required><option value="">Selecciona</option><option v-for="account in expenseAccounts" :key="account.id" :value="account.id">{{ account.code }} · {{ account.name }}</option></select>
            </label>
            <label>Cuenta que recibió el dinero *
                <select v-model="form.treasury_account_id" required><option value="">Selecciona</option><option v-for="account in treasuryAccounts" :key="account.id" :value="account.id">{{ account.name }}</option></select>
            </label>
            <div class="wide toolbar"><span class="error" role="alert">{{ Object.values(form.errors)[0] }}</span><button :disabled="form.processing">Guardar préstamo</button></div>
        </form>

        <section class="card table" aria-label="Préstamos registrados">
            <table>
                <thead><tr><th>Préstamo</th><th>Tipo</th><th>Acreedor</th><th>Concepto</th><th>Capital inicial</th><th>Total abonado</th><th>Saldo de capital</th><th>Acciones</th></tr></thead>
                <tbody>
                    <template v-for="loan in loans" :key="loan.id">
                        <tr>
                            <td>{{ loan.number }}</td><td>{{ types[loan.loan_type] }}</td><td>{{ loan.creditor }}</td>
                            <td>{{ loan.description }}<small v-if="loan.vehicle">{{ loan.vehicle }} {{ loan.plate }}</small></td>
                            <td>{{ money(loan.principal) }}</td><td>{{ money(loan.total_paid) }}</td><td>{{ money(loan.outstanding_principal) }}</td>
                            <td class="toolbar">
                                <button type="button" class="secondary" :aria-expanded="detail === loan.id" @click="detail = detail === loan.id ? null : loan.id; month = ''">Ver cuotas</button>
                                <button v-if="canManage && loan.status === 'active'" type="button" @click="openPay(loan)">Registrar cuota</button>
                                <span v-if="loan.status === 'paid'">Pagado</span>
                            </td>
                        </tr>
                        <tr v-if="detail === loan.id">
                            <td colspan="8">
                                <div class="toolbar">
                                    <p>Inicio {{ loan.start_date }} · {{ loan.installments }} cuotas pactadas<span v-if="loan.monthly_installment"> de {{ money(loan.monthly_installment) }}</span></p>
                                    <p v-if="loan.down_payment">Prima {{ money(loan.down_payment) }}</p>
                                    <p v-if="loan.insurance_gps">Seguro y GPS {{ money(loan.insurance_gps) }}</p>
                                    <label>Mes de pago<input v-model="month" type="month" /></label>
                                    <button v-if="month" type="button" class="secondary" @click="month = ''">Todos los meses</button>
                                </div>
                                <table>
                                    <thead><tr><th>Fecha</th><th>Capital</th><th>Intereses</th><th>Mora</th><th>Otros cargos</th><th>Total</th><th>Referencia</th></tr></thead>
                                    <tbody>
                                        <tr v-for="payment in loan.payments.filter(item => item.payment_date.startsWith(month))" :key="payment.id">
                                            <td>{{ payment.payment_date }}</td><td>{{ money(payment.principal_amount) }}</td><td>{{ money(payment.interest_amount) }}</td>
                                            <td>{{ money(payment.late_fee) }}</td><td>{{ money(payment.other_charges) }}</td><td>{{ money(payment.total) }}</td>
                                            <td>{{ payment.reference || '—' }}</td>
                                        </tr>
                                        <tr v-if="!loan.payments.some(item => item.payment_date.startsWith(month))"><td colspan="7">No hay cuotas registradas para este período.</td></tr>
                                    </tbody>
                                </table>
                            </td>
                        </tr>
                    </template>
                    <tr v-if="!loans.length"><td colspan="8">No hay préstamos registrados.</td></tr>
                </tbody>
            </table>
        </section>

        <div v-if="selected" class="overlay" @click.self="selected = null">
            <form class="card modal" role="dialog" aria-modal="true" aria-label="Registrar cuota" @submit.prevent="submitPay">
                <h2>Cuota de {{ selected.number }}</h2>
                <p>Capital pendiente <strong>{{ money(selected.outstanding_principal) }}</strong></p>
                <label>Fecha<input v-model="pay.payment_date" type="date" :min="selected.start_date" required /></label>
                <label>Abono a capital<input v-model.number="pay.principal_amount" type="number" min="0" :max="Number(selected.outstanding_principal)" step="0.01" required /></label>
                <label>Intereses<input v-model.number="pay.interest_amount" type="number" min="0" step="0.01" required /></label>
                <label>Mora<input v-model.number="pay.late_fee" type="number" min="0" step="0.01" required /></label>
                <label>Otros cargos<input v-model.number="pay.other_charges" type="number" min="0" step="0.01" /></label>
                <label>Cuenta de pago<select v-model="pay.treasury_account_id" required><option value="">Selecciona</option><option v-for="account in treasuryAccounts" :key="account.id" :value="account.id">{{ account.name }}</option></select></label>
                <label>Referencia<input v-model="pay.reference" maxlength="100" /></label>
                <strong>Total de la cuota {{ money(total) }}</strong>
                <p class="error" role="alert">{{ Object.values(pay.errors)[0] }}</p>
                <div class="toolbar"><button type="button" class="secondary" @click="selected = null">Cancelar</button><button :disabled="pay.processing || total <= 0">Confirmar cuota</button></div>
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
input, select { padding: .6rem; border: 1px solid var(--p-content-border-color); border-radius: .45rem; background: var(--p-content-background); color: inherit; }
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
small { display: block; }
@media (max-width: 720px) { .page { padding: 1rem; } }
</style>
