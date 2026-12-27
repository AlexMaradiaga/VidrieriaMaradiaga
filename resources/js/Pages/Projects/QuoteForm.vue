<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import InventoryNav from '../../Components/Common/InventoryNav.vue';
type Line = {section:string;description:string;width:number|string;height:number|string;measure_unit:string;quantity:number|string;unit_price:number|string};
const props = defineProps<{
    customers:{id:number;name:string;code:string}[];
    validities:{id:number;days:number}[];
    seller:string;
    copy:null | {id:number;reference:string;customer_id:number;branch:string;area:string;name:string;site:string;seller_phone:string|null;notes:string|null;valid_days:number;lines:Line[]};
}>();
const blank = ():Line => ({section:'General',description:'',width:'',height:'',measure_unit:'',quantity:1,unit_price:''});
const copy = props.copy;
const form = useForm({
    operation_key: crypto.randomUUID(), copied_from:copy?.id ?? null,
    customer_id:props.customers.some(c=>c.id===copy?.customer_id) ? copy?.customer_id ?? '' : '',
    validity_id:(props.validities.find(x=>x.days===(copy?.valid_days ?? 15)) ?? props.validities[0])?.id ?? '',
    branch:copy?.branch ?? '',area:copy?.area ?? '',name:copy?.name ?? '',site:copy?.site ?? '',
    seller:props.seller,seller_phone:copy?.seller_phone ?? '', notes:copy?.notes ?? '', due_on:'',
    lines:copy?.lines.map(({section,description,width,height,measure_unit,quantity,unit_price}) =>
        ({section,description,width:width ?? '',height:height ?? '',measure_unit:measure_unit ?? '',quantity,unit_price})) ?? [blank()],
});
const money = new Intl.NumberFormat('es-HN',{style:'currency',currency:'HNL'});
const cents = (l:Line) => Math.round((Number(l.quantity) * Number(l.unit_price) + Number.EPSILON) * 100);
function add() { const line=blank(); line.section=form.lines.at(-1)?.section ?? line.section; form.lines.push(line); }
</script>

<template>
    <Head title="Nueva cotización"/>
    <main class="workspace">
        <InventoryNav/>
        <div class="heading"><h1>Nueva cotización</h1><Link href="/projects">Volver a cotizaciones</Link></div>
        <p v-if="copy">Nueva cotización a partir de {{ copy.reference }}. Revisá cantidades, precios y fechas antes de emitir.</p>
        <p v-if="!validities.length">Activá un plazo de vigencia en Cotizaciones y proyectos.</p>
        <form class="stack" @submit.prevent="form.post('/projects')">
            <section class="card grid" aria-label="Datos del proyecto">
                <label>Cliente<select v-model="form.customer_id" required><option value="">Seleccioná un cliente</option><option v-for="c in customers" :key="c.id" :value="c.id">{{ c.code }} · {{ c.name }}</option></select></label>
                <label>Sucursal<select v-model="form.branch" required><option value="">Seleccioná una sucursal</option><option value="SL">San Lorenzo</option><option value="CH">Choluteca</option></select></label>
                <label>Área<input v-model="form.area" required maxlength="80" placeholder="Vidrio, soldadura u otra"></label>
                <label>Proyecto<input v-model="form.name" required maxlength="150"></label>
                <label>Lugar de la obra<input v-model="form.site" required maxlength="255"></label>
                <label>Vendedor<input v-model="form.seller" required maxlength="150"></label>
                <label>Teléfono del vendedor<input v-model="form.seller_phone" maxlength="40"></label>
                <label>Entrega propuesta<input v-model="form.due_on" type="date"></label>
                <label>Validez<select v-model="form.validity_id" required><option value="">Seleccioná un plazo</option><option v-for="v in validities" :key="v.id" :value="v.id">{{ v.days }} días</option></select></label>
            </section>
            <section class="card stack">
                <h2>Partidas de la cotización</h2>
                <fieldset v-for="(line,index) in form.lines" :key="index" class="stack">
                    <legend>Partida {{ index+1 }}</legend>
                    <label>Descripción<textarea v-model="line.description" required maxlength="550" rows="2"/></label>
                    <div class="grid">
                        <label>Local, ambiente o etapa<input v-model="line.section" required maxlength="120"></label>
                        <label>Ancho<input v-model="line.width" type="number" min=".0001" step=".0001"></label>
                        <label>Alto<input v-model="line.height" type="number" min=".0001" step=".0001"></label>
                        <label>Unidad de medida<select v-model="line.measure_unit" :required="!!line.width || !!line.height"><option value="">—</option><option>mm</option><option>cm</option><option>m</option><option>in</option></select></label>
                        <label>Cantidad<input v-model="line.quantity" type="number" min=".0001" step=".0001" required></label>
                        <label>Precio unitario (L)<input v-model="line.unit_price" type="number" min="0" step=".01" required></label>
                    </div>
                    <div class="heading"><span>Subtotal {{ money.format(cents(line)/100) }}</span><button type="button" class="secondary" :disabled="form.lines.length===1" @click="form.lines.splice(index,1)">Quitar partida</button></div>
                </fieldset>
                <div class="heading"><button type="button" class="secondary" :disabled="form.lines.length>=200" @click="add">Agregar partida</button>
                    <strong>Total {{ money.format(form.lines.reduce((sum,l)=>sum+cents(l),0)/100) }}</strong>
                </div>
                <label>Observaciones o condiciones<textarea v-model="form.notes" maxlength="2000" rows="3"/></label>
                <ul v-if="Object.keys(form.errors).length" class="error" role="alert"><li v-for="(error,key) in form.errors" :key="key">{{ error }}</li></ul>
                <button :disabled="form.processing || !validities.length">Emitir cotización</button>
            </section>
        </form>
    </main>
</template>
<style scoped src="./project.css"></style>
