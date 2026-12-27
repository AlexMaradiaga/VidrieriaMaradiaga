<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { reactive } from 'vue';
import InventoryNav from '../../Components/Common/InventoryNav.vue';

interface Order { id: number; kind: string; number: string; status: string; issued_on: string; due_on: string | null }
interface Quote {
    id: number; reference: string; customer: {name:string}; name: string; branch: string; area: string;
    issued_on: string; expires_on: string; due_on: string | null; sold_on: string | null;
    total: string; paid: string; balance: string; project_id: number | null;
    expired: boolean; material_status: string | null; orders: Order[]; material_cost: string;
    purchases: {number:string;supplier:string}[];
}
interface Validity {id:number;days:number;active:boolean}
const props = defineProps<{
    quotes: {data: Quote[]; prev_page_url: string | null; next_page_url: string | null; total: number};
    filters: {view:string;branch?:string;month?:string;pending?:boolean};
    validities: Validity[]; canSell:boolean; canViewSales:boolean;
}>();
const page = usePage<{flash?:{success?:string}}>();
const filter = reactive({view:props.filters.view,branch:props.filters.branch ?? '',month:props.filters.month ?? '',pending:!!props.filters.pending});
const validity = useForm({days:15});
const state = useForm({active:true});
const format = new Intl.NumberFormat('es-HN',{style:'currency',currency:'HNL'});
const amount = (value:string) => format.format(Number(value));
const date = (value:string|null) => value?.slice(0,10) ?? '—';
const names:Record<string,string> = {issued:'Emitida',in_progress:'En fabricación',completed:'Finalizada',cancelled:'Anulada',pending:'Pendiente',partial:'Parcial',ready:'Listo'};
function search(view = filter.view) {
    filter.view = view;
    if (view === 'quotes') filter.pending = false;
    router.get('/projects', {...filter, pending:filter.pending ? 1 : 0}, {preserveScroll:true});
}
function changeValidity(option:Validity) {
    state.active = !option.active;
    state.patch(`/projects/validities/${option.id}`, {preserveScroll:true});
}
</script>

<template>
    <Head title="Cotizaciones y proyectos"/>
    <main class="workspace">
        <InventoryNav/>
        <div class="heading">
            <h1>Cotizaciones y proyectos</h1>
            <Link v-if="canSell" class="button" href="/projects/create">Nueva cotización</Link>
        </div>
        <p v-if="page.props.flash?.success" class="status" role="status">{{ page.props.flash.success }}</p>
        <div class="actions">
            <button v-if="canViewSales" type="button" :class="{secondary:filter.view!=='quotes'}" @click="search('quotes')">Cotizaciones</button>
            <button v-if="canViewSales" type="button" :class="{secondary:filter.view!=='sold'}" @click="search('sold')">Proyectos vendidos</button>
            <button type="button" :class="{secondary:filter.view!=='control'}" @click="search('control')">Control de proyectos</button>
        </div>
        <form class="card grid" @submit.prevent="search()">
            <label>Sucursal<select v-model="filter.branch"><option value="">Todas</option><option value="SL">San Lorenzo</option><option value="CH">Choluteca</option></select></label>
            <label>Mes<input v-model="filter.month" type="month"></label>
            <label v-if="filter.view!=='quotes'" class="inline"><input v-model="filter.pending" type="checkbox">Pendientes, incluidos meses anteriores</label>
            <div class="actions"><button>Consultar</button></div>
        </form>
        <section class="card table">
            <table>
                <thead>
                    <tr><th>Referencia</th><th>Cliente y proyecto</th><th>Sucursal / área</th>
                        <template v-if="filter.view==='quotes'"><th>Emisión</th><th>Vencimiento</th><th>Estado</th><th>Total</th></template>
                        <template v-else-if="filter.view==='sold'"><th>Fecha de venta</th><th>Valor</th><th>Cobrado</th><th>Saldo</th><th>Compras y costo neto</th></template>
                        <template v-else><th>Fecha límite</th><th>Material comprado</th><th>En fabricación</th><th>Finalizado</th><th>Entrega</th></template>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="q in quotes.data" :key="q.id">
                        <td><Link :href="'/projects/quotes/'+q.id">{{ q.reference }}</Link></td>
                        <td><strong>{{ q.customer.name }}</strong><br>{{ q.name }}</td>
                        <td>{{ q.branch }} / {{ q.area }}</td>
                        <template v-if="filter.view==='quotes'">
                            <td>{{ date(q.issued_on) }}</td><td>{{ date(q.expires_on) }}</td>
                            <td>{{ q.project_id ? 'Convertida' : q.expired ? 'Vencida' : 'Vigente' }}</td><td>{{ amount(q.total) }}</td>
                        </template>
                        <template v-else-if="filter.view==='sold'">
                            <td>{{ date(q.sold_on) }}</td><td>{{ amount(q.total) }}</td><td>{{ amount(q.paid) }}</td><td>{{ amount(q.balance) }}</td>
                            <td>{{ amount(q.material_cost) }}<div v-for="p in q.purchases" :key="p.number">{{ p.number }} · {{ p.supplier }}</div></td>
                        </template>
                        <template v-else>
                            <td>{{ date(q.due_on) }}</td>
                            <td>{{ q.purchases.length ? 'Sí' : 'Sin compra vinculada' }}<br>{{ names[q.material_status ?? 'pending'] }}</td>
                            <td><div v-for="o in q.orders.filter(o=>o.kind==='fabrication' && o.status!=='completed' && o.status!=='cancelled')" :key="o.id">{{ o.number }} · {{ names[o.status] }} · {{ date(o.issued_on) }}{{ o.due_on ? ' / ' + date(o.due_on) : '' }}</div></td>
                            <td><div v-for="o in q.orders.filter(o=>o.kind==='fabrication' && o.status==='completed')" :key="o.id">{{ o.number }}</div></td>
                            <td><div v-for="o in q.orders.filter(o=>o.kind==='delivery' && o.status!=='cancelled')" :key="o.id">{{ o.number }} · {{ o.status==='completed' ? 'Conformada' : 'Emitida' }}</div></td>
                        </template>
                    </tr>
                </tbody>
            </table>
            <p v-if="!quotes.data.length">No hay registros para estos filtros.</p>
            <nav class="actions" aria-label="Paginación">
                <Link v-if="quotes.prev_page_url" :href="quotes.prev_page_url">Anterior</Link>
                <Link v-if="quotes.next_page_url" :href="quotes.next_page_url">Siguiente</Link>
                <span>{{ quotes.total }} registros</span>
            </nav>
        </section>
        <details v-if="canSell" class="card">
            <summary>Configurar plazos de cotización</summary>
            <ul><li v-for="option in validities" :key="option.id">{{ option.days }} días
                <button type="button" class="secondary" :disabled="state.processing" @click="changeValidity(option)">{{ option.active ? 'Desactivar' : 'Activar' }}</button>
            </li></ul>
            <form class="actions" @submit.prevent="validity.post('/projects/validities',{preserveScroll:true,onSuccess:()=>validity.reset()})">
                <label>Días de vigencia<input v-model.number="validity.days" type="number" min="1" max="3650" required></label>
                <button :disabled="validity.processing">Agregar plazo</button>
                <p v-if="validity.errors.days" class="error" role="alert">{{ validity.errors.days }}</p>
            </form>
        </details>
    </main>
</template>
<style scoped src="./project.css"></style>
