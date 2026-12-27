<script setup lang="ts">
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InventoryNav from '../../Components/Common/InventoryNav.vue';

type Quantity = string | number;
type Line = {id:number;quote_line_id?:number;fabrication_line_id?:number|null;section:string;description:string;width:Quantity|null;height:Quantity|null;measure_unit:string|null;quantity:Quantity;subtotal?:string};
type Order = {id:number;number:string;kind:'fabrication'|'delivery';status:string;responsible:string;issued_on:string;due_on:string|null;completed_on:string|null;received_by:string|null;completion_notes:string|null;lines:Line[]};
type Option = {id:number;name:string};
const props = defineProps<{
    quote:{id:number;reference:string;customer:{name:string};name:string;area:string;branch:string;site:string;expires_on:string;due_on:string|null;total:string;expired:boolean};
    lines:Line[]; project:{id:number;sold_on:string;required_advance:string;material_status:string}|null; orders:Order[];
    payments:{id:number;paid_on:string;amount:string;method:string;reference:string|null;treasury:string}[];
    purchases:{number:string;document_date:string;supplier:string;total:string;subtotal:string;discount:string}[];
    issues:{id:number;order_id:number;movement_id:number;sku:string;name:string;total_cost:string}[];
    paid:string;balance:string; fiscal:{id:number;fiscal_number:string;modality:string;total:string;issued_on:string;verification_url:string|null}[];
    treasury:Option[]; products:(Option & {sku:string})[]; locations:(Option & {warehouse:string})[];
    canSell:boolean;canOperate:boolean;canBuy:boolean;canViewSales:boolean;advanceReady:boolean;canPay:boolean;canInvoice:boolean;today:string;
}>();
const page = usePage<{flash?:{success?:string}}>();
const money = new Intl.NumberFormat('es-HN',{style:'currency',currency:'HNL'});
const amount = (value:Quantity) => money.format(Number(value));
const date = (value:string|null) => value?.slice(0,10) ?? '—';
const materials:Record<string,string> = {pending:'Pendiente',partial:'Parcial',ready:'Listo'};
const labels:Record<string,string> = {issued:'Emitida',in_progress:'En fabricación',completed:'Finalizada',cancelled:'Anulada'};
const methodLabels:Record<string,string> = {cash:'Efectivo',bank_transfer:'Transferencia',card:'Tarjeta',check:'Cheque',other:'Otro'};
const errors = computed(()=>Object.values(page.props.errors ?? {}).flat());
const base = computed(()=>'/projects/'+props.project?.id);
const sale = useForm({sold_on:props.today,required_advance:''});
const payment = useForm({operation_key:crypto.randomUUID(),paid_on:props.today,amount:'',treasury_account_id:'' as number|'',method:'cash',reference:''});
const material = useForm({material_status:props.project?.material_status ?? 'pending'});
const order = useForm({operation_key:crypto.randomUUID(),responsible:'',due_on:'',notes:'',lines:[] as {line_id:number;quantity:Quantity}[]});
const transition = useForm({status:'',received_by:'',completion_notes:''});
const consume = useForm({operation_key:crypto.randomUUID(),product_id:'' as number|'',location_id:'' as number|'',quantity:''});
const fiscalForm = useForm({modality:'cai',fiscal_number:'',authorization_code:'',issued_on:props.today,total:'',verification_url:''});
const kind = ref<Order['kind']>('fabrication');
const selections = ref<Record<number,Quantity>>({});
const activeOrder = ref<Order|null>(null);
const consumeOrder = ref<Order|null>(null);
const liveOrders = computed(()=>props.orders.filter(o=>o.status!=='cancelled'));
const delivered = computed(()=>liveOrders.value.filter(o=>o.kind==='delivery' && o.status==='completed')
    .flatMap(o=>o.lines).reduce((sum,l)=>sum+units(l.quantity),0));
const scope = computed(()=>props.lines.reduce((sum,l)=>sum+units(l.quantity),0));
function units(quantity:Quantity) { return Math.round(Number(quantity)*10000); }
const sources = computed(()=>{
    const allocated=liveOrders.value.filter(o=>o.kind===kind.value).flatMap(o=>o.lines);
    const key=kind.value==='fabrication' ? 'quote_line_id' : 'fabrication_line_id';
    const candidates=kind.value==='fabrication' ? props.lines : liveOrders.value.filter(o=>o.kind==='fabrication' && o.status==='completed')
        .flatMap(o=>o.lines.map(l=>({...l,sourceOrder:o.number})));
    return candidates.map(line=>({...line,available:(units(line.quantity)-allocated.filter(a=>a[key]===line.id).reduce((n,a)=>n+units(a.quantity),0))/10000}))
        .filter(line=>line.available>0);
});
function createOrder() {
    order.lines=sources.value.filter(l=>Number(selections.value[l.id])>0)
        .map(l=>({line_id:l.id,quantity:selections.value[l.id]}));
    order.post(`${base.value}/orders/${kind.value}`,{preserveScroll:true,onSuccess:()=>{
        order.reset(); order.operation_key=crypto.randomUUID(); selections.value={};
    }});
}
function changeStatus(item:Order, next:string) {
    activeOrder.value=item;
    transition.reset();
    transition.status=next;
}
function saveStatus() {
    if (!activeOrder.value) return;
    transition.patch(`${base.value}/orders/${activeOrder.value.id}`,{preserveScroll:true,onSuccess:()=>{activeOrder.value=null;}});
}
function savePayment() {
    payment.post(`${base.value}/payments`,{preserveScroll:true,onSuccess:()=>{payment.reset();payment.operation_key=crypto.randomUUID();}});
}
function saveIssue() {
    if (!consumeOrder.value) return;
    consume.post(`${base.value}/orders/${consumeOrder.value.id}/materials`,{preserveScroll:true,onSuccess:()=>{consume.reset();consume.operation_key=crypto.randomUUID();consumeOrder.value=null;}});
}
</script>

<template>
    <Head :title="quote.reference+' · '+quote.name"/>
    <main class="workspace">
        <InventoryNav/>
        <div class="heading">
            <div><Link href="/projects">Volver a proyectos</Link><h1>{{ quote.name }}</h1><p>{{ quote.reference }} · {{ quote.customer.name }} · {{ quote.branch==='SL' ? 'San Lorenzo' : 'Choluteca' }} · {{ quote.area }}</p></div>
            <div v-if="canViewSales" class="actions">
                <a class="button secondary" :href="'/projects/quotes/'+quote.id+'/print'" target="_blank" rel="noopener">Imprimir cotización</a>
                <Link v-if="canSell" class="button secondary" :href="'/projects/create?copy='+quote.id">Crear nueva a partir de esta</Link>
            </div>
        </div>
        <p v-if="page.props.flash?.success" class="status" role="status">{{ page.props.flash.success }}</p>
        <ul v-if="errors.length" class="error" role="alert"><li v-for="(error,index) in errors" :key="index">{{ error }}</li></ul>
        <section class="card">
            <div class="grid">
                <div><strong>Lugar de la obra</strong><br>{{ quote.site }}</div>
                <div><strong>Estado</strong><br>{{ project ? (scope && delivered>=scope ? 'Entregado' : delivered>0 ? 'Entrega parcial' : 'Vendido') : quote.expired ? 'Vencida' : 'Vigente' }}</div>
                <div><strong>Entrega pactada</strong><br>{{ date(quote.due_on) }}</div>
                <div v-if="!project"><strong>Válida hasta</strong><br>{{ date(quote.expires_on) }}</div>
                <div v-if="canViewSales"><strong>Valor del proyecto</strong><br>{{ amount(quote.total) }}</div>
                <div v-if="project && canViewSales"><strong>Saldo pendiente</strong><br>{{ amount(balance) }}</div>
            </div>
        </section>
        <section class="card table">
            <h2>Alcance cotizado</h2>
            <table>
                <thead><tr><th>Grupo</th><th>Descripción</th><th>Medidas</th><th>Cantidad</th><th v-if="canViewSales">Subtotal</th></tr></thead>
                <tbody><tr v-for="line in lines" :key="line.id">
                    <td>{{ line.section }}</td><td>{{ line.description }}</td>
                    <td>{{ line.width || '—' }} × {{ line.height || '—' }} {{ line.measure_unit }}</td>
                    <td>{{ Number(line.quantity) }}</td><td v-if="canViewSales">{{ amount(line.subtotal ?? 0) }}</td>
                </tr></tbody>
            </table>
        </section>
        <form v-if="canSell && !project && !quote.expired" class="card stack" @submit.prevent="sale.post('/projects/quotes/'+quote.id+'/sell')">
            <h2>Confirmar venta del proyecto</h2>
            <div class="grid">
                <label>Fecha de venta<input v-model="sale.sold_on" type="date" :max="today" required></label>
                <label>Anticipo acordado (L)<input v-model="sale.required_advance" type="number" min=".01" step=".01" required></label>
            </div>
            <button :disabled="sale.processing">Confirmar venta</button>
        </form>
        <template v-if="project">
            <section v-if="canViewSales" class="card">
                <h2>Anticipo y cobros</h2>
                <p>Venta del {{ date(project.sold_on) }}. Anticipo acordado {{ amount(project.required_advance) }}. Cobrado {{ amount(paid) }}.</p>
                <form v-if="canPay" class="stack" @submit.prevent="savePayment">
                    <div class="grid">
                        <label>Fecha de cobro<input v-model="payment.paid_on" type="date" :max="today" required></label>
                        <label>Importe (L)<input v-model="payment.amount" type="number" min=".01" step=".01" required></label>
                        <label>Caja o banco<select v-model="payment.treasury_account_id" required><option value="">Seleccioná una cuenta</option><option v-for="t in treasury" :key="t.id" :value="t.id">{{ t.name }}</option></select></label>
                        <label>Medio<select v-model="payment.method"><option v-for="(name,key) in methodLabels" :key="key" :value="key">{{ name }}</option></select></label>
                        <label>Referencia bancaria o recibo<input v-model="payment.reference" maxlength="100"></label>
                    </div>
                    <button :disabled="payment.processing || Number(balance)<=0">Registrar cobro</button>
                    <p class="muted">Estos cobros figuran en el expediente. La contabilización del anticipo se concilia por separado.</p>
                </form>
                <div v-if="payments.length" class="table"><table>
                    <thead><tr><th>Fecha</th><th>Medio</th><th>Cuenta</th><th>Importe</th><th>Recibo interno</th></tr></thead>
                    <tbody><tr v-for="p in payments" :key="p.id"><td>{{ date(p.paid_on) }}</td><td>{{ methodLabels[p.method] }} {{ p.reference }}</td><td>{{ p.treasury }}</td><td>{{ amount(p.amount) }}</td>
                        <td v-if="canPay"><a :href="'/projects/receipts/'+p.id+'/print'" target="_blank" rel="noopener">Imprimir</a></td><td v-else>—</td></tr></tbody>
                </table></div>
            </section>
            <section class="card">
                <div class="heading"><h2>Materiales y compras</h2><Link v-if="canBuy" class="button secondary" :href="'/purchases/create?project='+project.id">Registrar compra del proyecto</Link></div>
                <p>Disponibilidad {{ materials[project.material_status] }}. {{ purchases.length }} compras vinculadas.</p>
                <form v-if="canOperate" class="actions" @submit.prevent="material.patch(base+'/materials',{preserveScroll:true})">
                    <label>Disponibilidad<select v-model="material.material_status"><option v-for="(name,key) in materials" :key="key" :value="key">{{ name }}</option></select></label>
                    <button :disabled="material.processing">Actualizar disponibilidad</button>
                </form>
                <ul v-if="purchases.length"><li v-for="p in purchases" :key="p.number">{{ p.number }} · {{ date(p.document_date) }} · {{ p.supplier }}<span v-if="canViewSales"> · Neto {{ amount(Number(p.subtotal)-Number(p.discount)) }}</span></li></ul>
                <h3 v-if="issues.length">Consumo registrado</h3>
                <ul v-if="issues.length"><li v-for="i in issues" :key="i.id">{{ orders.find(o=>o.id===i.order_id)?.number }} · {{ i.sku }} {{ i.name }} · Movimiento {{ i.movement_id }}<span v-if="canViewSales"> · {{ amount(i.total_cost) }}</span></li></ul>
            </section>
            <section class="card stack">
                <h2>Fabricación y entregas</h2>
                <details v-if="canOperate">
                    <summary>Emitir una orden</summary>
                    <form class="stack" @submit.prevent="createOrder">
                        <div class="grid">
                            <label>Tipo<select v-model="kind" @change="selections={}"><option value="fabrication">Fabricación</option><option value="delivery">Entrega</option></select></label>
                            <label>{{ kind==='fabrication' ? 'Fabricador' : 'Encargado de entrega' }}<input v-model="order.responsible" maxlength="150" required></label>
                            <label>Fecha límite<input v-model="order.due_on" type="date" :min="today"></label>
                        </div>
                        <p v-if="kind==='fabrication' && !advanceReady">Falta completar el anticipo acordado.</p>
                        <p v-if="!sources.length">No hay partidas disponibles para esta orden.</p>
                        <div v-if="sources.length" class="table"><table>
                            <thead><tr><th>Partida</th><th>Disponible</th><th>Cantidad en esta orden</th></tr></thead>
                            <tbody><tr v-for="line in sources" :key="line.id">
                                <td>{{ line.section }} · {{ line.description }}<template v-if="'sourceOrder' in line"> · {{ line.sourceOrder }}</template></td>
                                <td>{{ line.available }}</td>
                                <td><input v-model="selections[line.id]" type="number" min="0" :max="line.available" step=".0001" :aria-label="'Cantidad de '+line.description"></td>
                            </tr></tbody>
                        </table></div>
                        <label>Observaciones<textarea v-model="order.notes" maxlength="2000" rows="2"/></label>
                        <button :disabled="order.processing || !sources.length || !Object.values(selections).some(x=>Number(x)>0) || (kind==='fabrication' && !advanceReady)">Emitir orden</button>
                    </form>
                </details>
                <article v-for="o in orders" :key="o.id" class="card stack">
                    <div class="heading"><strong>{{ o.number }} · {{ o.kind==='fabrication' ? 'Fabricación' : 'Entrega' }} · {{ o.kind==='delivery' && o.status==='completed' ? 'Conformada' : labels[o.status] }}</strong>
                        <a class="button secondary" :href="'/projects/orders/'+o.id+'/print'" target="_blank" rel="noopener">Imprimir orden</a>
                    </div>
                    <div>{{ o.responsible }} · Emisión {{ date(o.issued_on) }} · Límite {{ date(o.due_on) }}</div>
                    <div v-if="o.completed_on">Finalización {{ date(o.completed_on) }}<template v-if="o.received_by"> · Recibió {{ o.received_by }}</template></div>
                    <p v-if="o.completion_notes">{{ o.completion_notes }}</p>
                    <ul><li v-for="l in o.lines" :key="l.id">{{ Number(l.quantity) }} · {{ l.description }}</li></ul>
                    <div v-if="canOperate" class="actions">
                        <button v-if="o.kind==='fabrication' && o.status==='issued'" type="button" :disabled="project.material_status!=='ready'" @click="changeStatus(o,'in_progress')">Iniciar fabricación</button>
                        <button v-if="o.kind==='fabrication' && o.status==='in_progress'" type="button" @click="consume.reset(); consumeOrder=o">Registrar consumo</button>
                        <button v-if="(o.kind==='delivery' && o.status==='issued') || (o.kind==='fabrication' && o.status==='in_progress')" type="button" @click="changeStatus(o,'completed')">{{ o.kind==='delivery' ? 'Registrar conformidad' : 'Finalizar fabricación' }}</button>
                        <button v-if="o.status==='issued'" class="secondary" type="button" @click="changeStatus(o,'cancelled')">Anular orden</button>
                    </div>
                    <form v-if="activeOrder?.id===o.id" class="stack" @submit.prevent="saveStatus">
                        <label v-if="o.kind==='delivery' && transition.status==='completed'">Recibido conforme por<input v-model="transition.received_by" maxlength="150" required></label>
                        <label>{{ transition.status==='cancelled' ? 'Motivo de anulación' : 'Observaciones' }}<textarea v-model="transition.completion_notes" maxlength="2000" :required="transition.status==='cancelled'"/></label>
                        <div class="actions"><button :disabled="transition.processing">Confirmar estado</button><button type="button" class="secondary" @click="activeOrder=null">Cancelar</button></div>
                    </form>
                    <form v-if="consumeOrder?.id===o.id" class="stack" @submit.prevent="saveIssue">
                        <div class="grid">
                            <label>Material<select v-model="consume.product_id" required><option value="">Seleccioná un producto</option><option v-for="p in products" :key="p.id" :value="p.id">{{ p.sku }} · {{ p.name }}</option></select></label>
                            <label>Ubicación<select v-model="consume.location_id" required><option value="">Seleccioná una ubicación</option><option v-for="l in locations" :key="l.id" :value="l.id">{{ l.warehouse }} / {{ l.name }}</option></select></label>
                            <label>Cantidad en unidad base<input v-model="consume.quantity" type="number" min=".0001" step=".0001" required></label>
                        </div>
                        <div class="actions"><button :disabled="consume.processing">Confirmar salida</button><button type="button" class="secondary" @click="consumeOrder=null">Cancelar</button></div>
                    </form>
                </article>
            </section>
            <section v-if="canViewSales" class="card">
                <h2>Facturas vinculadas</h2>
                <p>Referencia comercial {{ quote.reference }}. Registrá aquí únicamente facturas ya emitidas por el medio autorizado.</p>
                <form v-if="canInvoice" class="stack" @submit.prevent="fiscalForm.post(base+'/fiscal',{preserveScroll:true,onSuccess:()=>fiscalForm.reset()})">
                    <div class="grid">
                        <label>Modalidad<select v-model="fiscalForm.modality"><option value="cai">Factura con CAI</option><option value="dfe">Documento fiscal electrónico externo</option></select></label>
                        <label>Correlativo fiscal<input v-model="fiscalForm.fiscal_number" maxlength="40" required></label>
                        <label>{{ fiscalForm.modality==='cai' ? 'CAI' : 'CAEE' }}<input v-model="fiscalForm.authorization_code" maxlength="150" required></label>
                        <label>Fecha de emisión<input v-model="fiscalForm.issued_on" type="date" :max="today" required></label>
                        <label>Importe (L)<input v-model="fiscalForm.total" type="number" min=".01" step=".01" required></label>
                        <label v-if="fiscalForm.modality==='dfe'">Enlace oficial de verificación<input v-model="fiscalForm.verification_url" type="url" maxlength="500" required></label>
                    </div>
                    <button :disabled="fiscalForm.processing">Vincular factura emitida</button>
                </form>
                <ul v-if="fiscal.length"><li v-for="f in fiscal" :key="f.id">{{ f.fiscal_number }} · {{ date(f.issued_on) }} · {{ amount(f.total) }}<a v-if="f.verification_url" :href="f.verification_url" target="_blank" rel="noopener"> Verificar</a></li></ul>
            </section>
        </template>
    </main>
</template>
<style scoped src="./project.css"></style>
