<script setup lang="ts">
import { ref } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import Dialog from 'primevue/dialog';
import InventoryNav from '../../Components/Common/InventoryNav.vue';

interface Item {
    id: number;
    code: string;
    name: string;
    type: string;
    bank_name: string | null;
    account_number: string | null;
    active: boolean;
    accounting_account_id: number;
    ledger_code: string;
    ledger_name: string;
    balance: string;
}
interface Ledger { id: number; code: string; name: string }

defineProps<{ accounts: Item[]; ledgerAccounts: Ledger[]; canManage: boolean }>();

const page = usePage<{ flash?: { success?: string } }>();
const editing = ref<Item | null>(null);
const showForm = ref(false);
const showInactive = ref(false);
const form = useForm({ code: '', name: '', type: 'cash', accounting_account_id: '' as number | '', bank_name: '', account_number: '' });
const state = useForm({ active: true });
const types: Record<string, string> = { cash: 'Caja', bank: 'Banco', wallet: 'Billetera/POS' };
const formatter = new Intl.NumberFormat('es-HN', { style: 'currency', currency: 'HNL' });

function newAccount() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    showForm.value = true;
}

function edit(item: Item) {
    editing.value = item;
    form.clearErrors();
    form.code = item.code;
    form.name = item.name;
    form.type = item.type;
    form.accounting_account_id = item.accounting_account_id;
    form.bank_name = item.bank_name ?? '';
    form.account_number = item.account_number ?? '';
    showForm.value = true;
}

function save() {
    const options = { preserveScroll: true, onSuccess: () => { showForm.value = false; } };
    if (editing.value) {
        form.put(`/accounting/treasury/${editing.value.id}`, options);
    } else {
        form.post('/accounting/treasury', options);
    }
}

function toggle(item: Item) {
    if (item.active && !confirm(`¿Desactivar la cuenta ${item.name}?`)) return;
    state.active = !item.active;
    state.patch(`/accounting/treasury/${item.id}/active`, { preserveScroll: true });
}
</script>

<template>
    <Head title="Caja y bancos"/>
    <main class="page">
        <InventoryNav/>
        <p class="eyebrow">TESORERÍA</p>
        <h1>Caja y cuentas bancarias</h1>
        <p>Los saldos se calculan desde las partidas contables publicadas.</p>
        <p v-if="page.props.flash?.success" class="success" role="status">{{ page.props.flash.success }}</p>
        <Dialog v-if="canManage" v-model:visible="showForm" modal
            :header="editing ? 'Editar cuenta de tesorería' : 'Nueva cuenta de tesorería'"
            :style="{ width: '34rem', maxWidth: 'calc(100vw - 2rem)' }"
            :closable="!form.processing" :close-on-escape="!form.processing">
            <form class="form" @submit.prevent="save">
                <p v-if="editing">{{ editing.code }} — {{ editing.name }}</p>
                <label>Código *<input v-model="form.code" maxlength="30" required></label>
                <label>Nombre *<input v-model="form.name" maxlength="150" required></label>
                <label>Tipo
                    <select v-model="form.type">
                        <option v-for="(label, value) in types" :key="value" :value="value">{{ label }}</option>
                    </select>
                </label>
                <label>Cuenta contable *
                    <select v-model="form.accounting_account_id" required>
                        <option value="">Selecciona</option>
                        <option v-if="editing && !ledgerAccounts.some(a => a.id === editing?.accounting_account_id)" :value="editing.accounting_account_id">
                            {{ editing.ledger_code }} — {{ editing.ledger_name }}
                        </option>
                        <option v-for="a in ledgerAccounts.filter(a => !accounts.some(t => t.accounting_account_id === a.id && t.id !== editing?.id))" :key="a.id" :value="a.id">
                            {{ a.code }} — {{ a.name }}
                        </option>
                    </select>
                </label>
                <label>Banco<input v-model="form.bank_name" maxlength="120"></label>
                <label>Número de cuenta<input v-model="form.account_number" maxlength="80"></label>
                <p v-if="Object.values(form.errors)[0]" class="error" role="alert">{{ Object.values(form.errors)[0] }}</p>
                <div class="actions">
                    <button :disabled="form.processing">{{ editing ? 'Guardar cambios' : 'Guardar cuenta' }}</button>
                    <button type="button" class="secondary" :disabled="form.processing" @click="showForm = false">Cancelar</button>
                </div>
            </form>
        </Dialog>
        <section class="card table">
            <div class="section-header">
                <h2>Saldos actuales</h2>
                <button v-if="canManage" type="button" @click="newAccount">Nueva cuenta</button>
            </div>
            <label class="check"><input v-model="showInactive" type="checkbox">Mostrar cuentas inactivas</label>
            <p v-if="Object.values(state.errors)[0]" class="error" role="alert">{{ Object.values(state.errors)[0] }}</p>
            <table>
                <thead><tr><th>Código</th><th>Cuenta</th><th>Tipo</th><th>Cuenta contable</th><th class="right">Saldo</th><th>Estado</th><th v-if="canManage">Acciones</th></tr></thead>
                <tbody>
                    <tr v-for="a in accounts.filter(a => a.active || showInactive)" :key="a.id">
                        <td>{{ a.code }}</td>
                        <td><strong>{{ a.name }}</strong><small>{{ a.bank_name || '' }} {{ a.account_number || '' }}</small></td>
                        <td>{{ types[a.type] ?? a.type }}</td>
                        <td>{{ a.ledger_code }} — {{ a.ledger_name }}</td>
                        <td class="right">{{ formatter.format(Number(a.balance)) }}</td>
                        <td>{{ a.active ? 'Activa' : 'Inactiva' }}</td>
                        <td v-if="canManage"><div class="actions">
                            <button type="button" class="secondary" @click="edit(a)">Editar</button>
                            <button type="button" class="secondary" :disabled="state.processing" @click="toggle(a)">{{ a.active ? 'Desactivar' : 'Activar' }}</button>
                        </div></td>
                    </tr>
                    <tr v-if="!accounts.some(a => a.active || showInactive)"><td :colspan="canManage ? 7 : 6">No hay cuentas para mostrar.</td></tr>
                </tbody>
            </table>
        </section>
    </main>
</template>

<style scoped>
.page{max-width:1500px;margin:auto;padding:2rem}.eyebrow{color:var(--p-primary-color);font-weight:800;font-size:.75rem;letter-spacing:.15em}.section-header{display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap}.card{padding:1.5rem;border:1px solid var(--p-content-border-color);border-radius:1rem;background:var(--p-content-background);margin-top:1rem}.form{display:grid;gap:.8rem;align-self:start}.form label{display:grid;gap:.35rem;font-weight:600}input,select{padding:.7rem;border:1px solid var(--p-content-border-color);border-radius:.5rem;background:transparent;color:inherit;min-width:0}button{padding:.65rem .8rem;border:0;border-radius:.55rem;background:var(--p-primary-color);color:var(--p-primary-contrast-color);font-weight:700}.secondary{background:transparent;color:inherit;border:1px solid var(--p-content-border-color)}.check{display:flex;align-items:center;gap:.4rem;margin-bottom:.5rem}.actions{display:flex;align-items:center;flex-wrap:wrap;gap:.45rem}.table{overflow:auto}table{width:100%;border-collapse:collapse}td,th{padding:.65rem;border-bottom:1px solid var(--p-content-border-color);text-align:left}small{display:block;color:var(--p-text-muted-color)}.right{text-align:right}.success{padding:.75rem;background:#dcfce7;color:#166534;border-radius:.5rem}.error{color:#dc2626}@media(max-width:1100px){.page{padding:1rem}}
</style>
