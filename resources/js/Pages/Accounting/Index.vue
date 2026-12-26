<script setup lang="ts">
import { nextTick, ref } from 'vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import Dialog from 'primevue/dialog';
import InventoryNav from '../../Components/Common/InventoryNav.vue';

interface Account { id: number; code: string; name: string; type: string; active: boolean; accepts_entries: boolean; parent_id: number | null }
interface Period { id: number; year: number; month: number; starts_on: string; ends_on: string; status: string }
interface Entry { id: number; number: string; entry_date: string; description: string; reference: string | null; source_type: string; status: string; reversal_number: string | null }
interface Balance { id: number; code: string; name: string; type: string; debit: string; credit: string }
interface Statements { debits: string; credits: string; difference: string; revenue: string; expenses: string; profit: string; assets: string; liabilities: string; equity: string; equation_difference: string }
type Line = { account_id: number | string; description: string; debit: number; credit: number };

defineProps<{
    filters: { from: string; to: string };
    accounts: Account[];
    periods: Period[];
    entries: Entry[];
    trialBalance: Balance[];
    statements: Statements;
    canManageAccounts: boolean;
    canManagePeriods: boolean;
    canPostEntries: boolean;
}>();

const page = usePage<{flash?: {success?: string}}>();
const types: Record<string, string> = { asset: 'Activo', liability: 'Pasivo', equity: 'Patrimonio', revenue: 'Ingreso', expense: 'Gasto' };
const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Tegucigalpa', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const editing = ref<Account | null>(null);
const showAccountForm = ref(false);
const showInactiveAccounts = ref(false);
const account = useForm({ code: '', name: '', type: 'asset', parent_id: '' as number | '', accepts_entries: true });
const state = useForm({ active: true });
const period = useForm({ year: new Date().getFullYear(), month: new Date().getMonth() + 1, starts_on: new Date().toISOString().slice(0, 8) + '01', ends_on: '' });
const journal = useForm({ entry_date: today, description: '', reference: '', lines: [
    { account_id: '', description: '', debit: 0, credit: 0 },
    { account_id: '', description: '', debit: 0, credit: 0 },
] as Line[] });
const reversal = useForm({ entry_date: today, reason: '' });
const reversing = ref<Entry | null>(null);
const reversalPanel = ref<HTMLFormElement | null>(null);

function newAccount() {
    editing.value = null;
    account.reset();
    account.clearErrors();
    showAccountForm.value = true;
}

function editAccount(item: Account) {
    editing.value = item;
    account.clearErrors();
    account.code = item.code;
    account.name = item.name;
    account.type = item.type;
    account.parent_id = item.parent_id ?? '';
    account.accepts_entries = Boolean(item.accepts_entries);
    showAccountForm.value = true;
}

function saveAccount() {
    const options = { preserveScroll: true, onSuccess: () => { showAccountForm.value = false; } };
    if (editing.value) {
        account.put(`/accounting/accounts/${editing.value.id}`, options);
    } else {
        account.post('/accounting/accounts', options);
    }
}

function toggleAccount(item: Account) {
    if (item.active && !confirm(`¿Desactivar la cuenta ${item.code} — ${item.name}?`)) return;
    state.active = !item.active;
    state.patch(`/accounting/accounts/${item.id}/active`, { preserveScroll: true });
}

async function openReversal(entry: Entry) {
    reversing.value = entry;
    reversal.reset();
    reversal.clearErrors();
    await nextTick();
    reversalPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function reverseJournal() {
    if (!reversing.value) return;
    reversal.post(`/accounting/journal/${reversing.value.id}/reverse`, {
        preserveScroll: true,
        onSuccess: () => { reversing.value = null; reversal.reset(); },
    });
}

const savePeriod = () => period.post('/accounting/periods', { onSuccess: () => period.reset() });
const addLine = () => journal.lines.push({ account_id: '', description: '', debit: 0, credit: 0 });
const postJournal = () => journal.post('/accounting/journal', { onSuccess: () => journal.reset() });
const periodClose = useForm({});
const close = (p: Period) => {
    if (confirm(`¿Cerrar ${p.month}/${p.year}?`)) periodClose.patch(`/accounting/periods/${p.id}/close`, { preserveScroll: true });
};
const filter = (event: Event) => {
    const data = new FormData(event.target as HTMLFormElement);
    router.get('/accounting', { from: String(data.get('from')), to: String(data.get('to')) }, { preserveState: true });
};
</script>
<template><Head title="Contabilidad"/><main class="page"><InventoryNav/><h1>Contabilidad empresarial</h1><p>Plan de cuentas, períodos, diario, estados financieros y comprobación de partida doble.</p><p v-if="page.props.flash?.success" class="success" role="status">{{ page.props.flash.success }}</p><section class="statement-cards"><article><small>Débitos / créditos</small><strong>{{Number(statements.debits).toFixed(2)}} / {{Number(statements.credits).toFixed(2)}}</strong><span :class="Number(statements.difference)===0?'ok':'bad'">{{Number(statements.difference)===0?'Libro cuadrado':'Diferencia '+statements.difference}}</span></article><article><small>Ingresos del período</small><strong>{{Number(statements.revenue).toFixed(2)}}</strong><span>Ventas e ingresos contabilizados</span></article><article><small>Gastos y costos</small><strong>{{Number(statements.expenses).toFixed(2)}}</strong><span>Incluye costo de ventas y gastos</span></article><article><small>Resultado</small><strong>{{Number(statements.profit).toFixed(2)}}</strong><span :class="Number(statements.profit)>=0?'ok':'bad'">{{Number(statements.profit)>=0?'Utilidad':'Pérdida'}}</span></article></section><div class="columns">
<Dialog v-if="canManageAccounts" v-model:visible="showAccountForm" modal
    :header="editing ? 'Editar cuenta contable' : 'Nueva cuenta contable'"
    :style="{ width: '34rem', maxWidth: 'calc(100vw - 2rem)' }"
    :closable="!account.processing" :close-on-escape="!account.processing">
<form class="account-form" @submit.prevent="saveAccount">
    <p v-if="editing" class="full">{{ editing.code }} — {{ editing.name }}</p>
    <label>Código<input v-model="account.code" maxlength="30" required></label>
    <label>Nombre<input v-model="account.name" maxlength="150" required></label>
    <label>Tipo<select v-model="account.type"><option v-for="(label, value) in types" :key="value" :value="value">{{ label }}</option></select></label>
    <label>Cuenta superior
        <select v-model="account.parent_id">
            <option value="">Sin cuenta superior</option>
            <option v-for="a in accounts.filter(a => a.id !== editing?.id && (a.active || a.id === editing?.parent_id))" :key="a.id" :value="a.id">{{ a.code }} — {{ a.name }}</option>
        </select>
    </label>
    <label class="check"><input v-model="account.accepts_entries" type="checkbox">Acepta movimientos</label>
    <p v-if="Object.values(account.errors)[0]" class="error full" role="alert">{{ Object.values(account.errors)[0] }}</p>
    <div class="actions full">
        <button :disabled="account.processing">{{ editing ? 'Guardar cambios' : 'Guardar cuenta' }}</button>
        <button type="button" class="secondary" :disabled="account.processing" @click="showAccountForm = false">Cancelar</button>
    </div>
</form>
</Dialog>
<form v-if="canManagePeriods" class="card form" @submit.prevent="savePeriod"><h2>Nuevo período</h2><label>Año<input v-model.number="period.year" type="number" required></label><label>Mes<input v-model.number="period.month" type="number" min="1" max="12" required></label><label>Desde<input v-model="period.starts_on" type="date" required></label><label>Hasta<input v-model="period.ends_on" type="date" required></label><button>Abrir período</button><p v-if="Object.values(period.errors)[0]" class="error" role="alert">{{Object.values(period.errors)[0]}}</p></form></div><section class="card table"><div class="section-header"><h2>Plan de cuentas</h2>
    <button v-if="canManageAccounts" type="button" @click="newAccount">Nueva cuenta</button>
</div>
<label class="check"><input v-model="showInactiveAccounts" type="checkbox">Mostrar cuentas inactivas</label>
<p v-if="Object.values(state.errors)[0]" class="error" role="alert">{{ Object.values(state.errors)[0] }}</p>
<table>
    <thead><tr><th>Código</th><th>Cuenta</th><th>Tipo</th><th>Movimientos</th><th>Estado</th><th v-if="canManageAccounts">Acciones</th></tr></thead>
    <tbody>
        <tr v-for="a in accounts.filter(a => a.active || showInactiveAccounts)" :key="a.id">
            <td>{{ a.code }}</td><td>{{ a.name }}</td><td>{{ types[a.type] ?? a.type }}</td>
            <td>{{ a.accepts_entries ? 'Sí' : 'No' }}</td><td>{{ a.active ? 'Activa' : 'Inactiva' }}</td>
            <td v-if="canManageAccounts"><div class="actions">
                <button type="button" class="secondary" @click="editAccount(a)">Editar</button>
                <button type="button" class="secondary" :disabled="state.processing" @click="toggleAccount(a)">{{ a.active ? 'Desactivar' : 'Activar' }}</button>
            </div></td>
        </tr>
    </tbody>
</table>
<h2>Períodos</h2><p v-if="Object.values(periodClose.errors)[0]" class="error" role="alert">{{Object.values(periodClose.errors)[0]}}</p><table><tbody><tr v-for="p in periods" :key="p.id"><td>{{p.month}}/{{p.year}}</td><td>{{p.starts_on}} — {{p.ends_on}}</td><td>{{p.status==='open'?'Abierto':'Cerrado'}}</td><td><button v-if="canManagePeriods && p.status==='open'" class="danger" @click="close(p)">Cerrar</button></td></tr></tbody></table></section><form v-if="canPostEntries" class="card" @submit.prevent="postJournal"><h2>Asiento manual</h2><div class="header"><label>Fecha<input v-model="journal.entry_date" type="date" required></label><label>Descripción<input v-model="journal.description" required></label><label>Referencia<input v-model="journal.reference"></label></div><div v-for="(l,i) in journal.lines" :key="i" class="line"><select v-model="l.account_id" required><option value="">Cuenta</option><option v-for="a in accounts.filter(x=>x.active&&x.accepts_entries)" :key="a.id" :value="a.id">{{a.code}} — {{a.name}}</option></select><input v-model="l.description" placeholder="Detalle"><input v-model.number="l.debit" type="number" min="0" step=".01" placeholder="Débito"><input v-model.number="l.credit" type="number" min="0" step=".01" placeholder="Crédito"></div><button type="button" class="secondary" @click="addLine">+ Línea</button> <button>Publicar asiento</button><p class="error">{{Object.values(journal.errors)[0]}}</p></form><section class="card"><form class="filters" @submit.prevent="filter"><label>Desde<input name="from" type="date" :value="filters.from"></label><label>Hasta<input name="to" type="date" :value="filters.to"></label><button>Consultar</button></form><h2>Balance de comprobación</h2><div class="table"><table><thead><tr><th>Código</th><th>Cuenta</th><th>Débito</th><th>Crédito</th><th>Saldo</th></tr></thead><tbody><tr v-for="b in trialBalance" :key="b.id"><td>{{b.code}}</td><td>{{b.name}}</td><td>{{Number(b.debit).toFixed(2)}}</td><td>{{Number(b.credit).toFixed(2)}}</td><td>{{(Number(b.debit)-Number(b.credit)).toFixed(2)}}</td></tr></tbody></table></div><h2>Libro diario</h2>
<form v-if="reversing && canPostEntries" ref="reversalPanel" class="reversal" @submit.prevent="reverseJournal">
    <h3>Revertir {{ reversing.number }}</h3>
    <p>Se publicará una contrapartida en el período abierto de la fecha elegida.</p>
    <label>Fecha de reversión<input v-model="reversal.entry_date" type="date" :min="reversing.entry_date.slice(0, 10)" required></label>
    <label>Motivo<input v-model="reversal.reason" maxlength="180" required></label>
    <p v-if="Object.values(reversal.errors)[0]" class="error" role="alert">{{ Object.values(reversal.errors)[0] }}</p>
    <div class="actions">
        <button :disabled="reversal.processing">Publicar reversión</button>
        <button type="button" class="secondary" @click="reversing = null">Cancelar</button>
    </div>
</form>
<div class="table">
    <table>
        <thead><tr><th>Número</th><th>Fecha</th><th>Descripción</th><th>Origen</th><th>Referencia</th><th>Estado</th><th v-if="canPostEntries">Acciones</th></tr></thead>
        <tbody>
            <tr v-for="e in entries" :key="e.id">
                <td>{{ e.number }}</td><td>{{ e.entry_date }}</td><td>{{ e.description }}</td>
                <td>{{ e.source_type === 'manual_reversal' ? 'Reversión manual' : e.source_type }}</td>
                <td>{{ e.reference || '—' }}</td>
                <td>{{ e.reversal_number ? 'Revertido con ' + e.reversal_number : (e.status === 'posted' ? 'Publicado' : e.status) }}</td>
                <td v-if="canPostEntries">
                    <button v-if="e.status === 'posted' && e.source_type === 'manual' && !e.reversal_number" type="button" class="secondary" @click="openReversal(e)">Revertir</button>
                </td>
            </tr>
        </tbody>
    </table>
</div>
</section></main></template>
<style scoped>.page{max-width:1500px;margin:auto;padding:2rem}.statement-cards{display:grid;grid-template-columns:repeat(4,1fr);gap:1rem;margin:1rem 0}.statement-cards article{display:grid;gap:.35rem;padding:1rem;border:1px solid var(--p-content-border-color);border-radius:.8rem;background:var(--p-content-background)}.statement-cards strong{font-size:1.25rem}.statement-cards small,.statement-cards span{color:var(--p-text-muted-color)}.statement-cards .ok{color:#16a34a}.statement-cards .bad{color:#dc2626}.columns{display:grid;grid-template-columns:1fr 1fr;gap:1rem}.card{padding:1.5rem;border:1px solid var(--p-content-border-color);border-radius:1rem;margin:1rem 0;background:var(--p-content-background)}.form,.header,.filters{display:flex;gap:1rem;flex-wrap:wrap}.line{display:grid;grid-template-columns:2fr 2fr 1fr 1fr;gap:.7rem;margin:.7rem 0}label{display:grid;gap:.3rem;font-weight:600}.check{display:flex;align-items:center}input,select{padding:.7rem;border:1px solid var(--p-content-border-color);border-radius:.5rem;background:transparent;color:inherit}button{padding:.65rem .9rem;border:0;border-radius:.5rem;background:var(--p-primary-color);color:var(--p-primary-contrast-color);font-weight:700}.secondary{background:transparent;color:inherit;border:1px solid var(--p-content-border-color)}.danger{background:#ef4444}.table{overflow:auto}table{width:100%;border-collapse:collapse}td,th{padding:.7rem;border-bottom:1px solid var(--p-content-border-color);text-align:left}.error{color:#ef4444}@media(max-width:1000px){.statement-cards{grid-template-columns:repeat(2,1fr)}}@media(max-width:850px){.columns,.statement-cards{grid-template-columns:1fr}.line{grid-template-columns:1fr 1fr}.page{padding:1rem}}.actions{display:flex;align-items:center;flex-wrap:wrap;gap:.5rem}.full{width:100%}.reversal{display:grid;gap:.65rem;padding:1rem;border:1px solid var(--p-content-border-color);border-radius:.5rem;margin-bottom:1rem}.success{padding:.75rem;background:#dcfce7;color:#166534}.account-form{display:grid;gap:.8rem}.section-header{display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap}</style>
