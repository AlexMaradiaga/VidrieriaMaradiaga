<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import Button from 'primevue/button';
import Dialog from 'primevue/dialog';
import Select from 'primevue/select';
import Tag from 'primevue/tag';
import Paginator from 'primevue/paginator';
import Toast from 'primevue/toast';
import { useToast } from 'primevue/usetoast';
import InventoryNav from '../../../Components/Common/InventoryNav.vue';

interface Option { id: number; name: string }
interface Employee extends Option { code: string }
type Distribution = 'personal' | 'workshop' | 'reserve';
interface Assignment { id: number; employee: string; external: boolean; employee_code: string | null; employee_id: number | null; assigned_at: string; expected_return_at: string | null; condition_out: string; notes: string | null }
interface Tool { notes:string|null; source_document:string|null; review_required:boolean; initial_eligible:boolean; group_name: string | null; category: string | null; replacement_required: boolean; id: number; code: string; name: string; brand: string | null; model: string | null; serial_number: string | null; condition: string; status: string; distribution_type: Distribution; assignable: boolean; location: string | null; location_id: number | null; active: boolean; assignment: Assignment | null }
interface HistoryRow { id: number; tool: string; employee: string; external: boolean; distribution_type: Distribution; assigned_at: string; expected_return_at: string | null; returned_at: string | null; closed_at: string | null; closure_reason: string | null; condition_out: string; condition_return: string | null; deteriorated: boolean; notes: string | null; assigned_by: string; returned_by: string | null }

const props = defineProps<{ tools: Tool[]; employees: Employee[]; locations: Option[]; history: HistoryRow[]; groups: string[]; categories: string[]; events: {id:number;code:string;name:string;event_type:string;notes:string|null;created_at:string;user_name:string}[]; today: string }>();
const page = usePage<{ auth: { permissions: string[] }; flash?: { success?: string; warning?: string; error?: string } }>();
const toast = useToast();

const canManage = computed(() => page.props.auth.permissions.includes('inventory.tools.manage'));
const canAssign = computed(() => page.props.auth.permissions.includes('inventory.tools.assign'));
const employeeOptions = computed(() => props.employees.map((item) => ({ ...item, label: `${item.code} — ${item.name}` })));
const distributions = [
    { value: 'personal', label: 'Equipo personal', description: 'Herramientas asignadas a cada empleado.' },
    { value: 'workshop', label: 'Fijas de taller', description: 'Permanecen en el taller y no se prestan.' },
    { value: 'reserve', label: 'Reserva', description: 'Disponibles para préstamo a empleados o subcontratistas.' },
] as const;
const distributionFilter = ref<Distribution | 'all'>('all');
const availabilityFilter = ref('all');
const search = ref('');
const groupFilter = ref('');
const categoryFilter = ref('');
const employeeFilter = ref<number | ''>('');
const selectedIds = ref<number[]>([]);
const showBatch = ref(false);
const showBatchAssign = ref(false);
const batchText = ref('');
const batch = useForm({ distribution_type:'personal' as Distribution, group_name:'',category:'',location_id:null as number|null,source_document:'',source_date:'',employee_id:null as number|null,rows:[] as {code:string;name:string;brand:string;condition:string;notes:string;replacement_required:boolean}[] });
const batchRows = computed(() => batchText.value.split(/\r?\n/).filter(l=>l.trim()).map(l=>{
    const [code='',name='',brand='',condition='good',notes='',replacement=''] = l.split('\t').map(v=>v.trim());
    const conditions:Record<string,string> = {bueno:'good',buena:'good',regular:'fair',malo:'damaged',mala:'damaged',dañado:'damaged',dañada:'damaged',extraviado:'lost',extraviada:'lost',mantenimiento:'maintenance'};
    return {code,name,brand,condition:conditions[condition.toLowerCase()] ?? condition.toLowerCase(),notes,replacement_required:['si','sí','1'].includes(replacement.toLowerCase())};
}));
const batchValid = computed(()=>batchRows.value.length>0 && batchRows.value.length<=500 && batchRows.value.every(r=>r.code&&r.name&&['good','fair','damaged','maintenance','lost'].includes(r.condition)) && new Set(batchRows.value.map(r=>r.code.toLowerCase())).size===batchRows.value.length);
function registerBatch(){
    if (!batchValid.value || !confirm(`¿Confirmar el registro de ${batchRows.value.length} herramientas? Verifica códigos y custodia.`)) return;
    batch.rows=batchRows.value;
    if(batch.distribution_type!=='personal') batch.employee_id=null;
    batch.post('/inventory/tools/batch-register',{preserveScroll:true,onSuccess:()=>{showBatch.value=false;batch.reset();batchText.value='';}});
}
const batchAssignment=useForm({initial_custody:false,tool_ids:[] as number[],employee_id:null as number|null,assigned_at:props.today,expected_return_at:'',notes:''});
function selectInitial(){selectedIds.value=scopedTools.value.filter(t=>t.initial_eligible).map(t=>t.id);batchAssignment.initial_custody=true;showBatchAssign.value=true;}
const metadata = useForm({name:'',brand:'',model:'',serial_number:'',location_id:null as number|null,notes:'',resolve_review:false,resolution:''});
const metadataTool=ref<Tool|null>(null);
const showMetadata=ref(false);
const metadataLocations = computed(() => {
    const current = metadataTool.value;
    if (current?.location_id != null && !props.locations.some(location => location.id === current.location_id)) {
        return [...props.locations, { id: current.location_id, name: (current.location ?? 'Ubicación anterior') + ' (no activa)' }];
    }
    return props.locations;
});
const reviewCount=computed(()=>props.tools.filter(t=>t.review_required).length);
function openMetadata(t:Tool){metadata.reset();metadata.clearErrors();metadataTool.value=t;Object.assign(metadata,{name:t.name,brand:t.brand??'',model:t.model??'',serial_number:t.serial_number??'',location_id:t.location_id,notes:t.notes??'',resolve_review:false,resolution:''});showMetadata.value=true;}
function saveMetadata(){if(!metadataTool.value)return;metadata.patch(`/inventory/tools/${metadataTool.value.id}/metadata`,{preserveScroll:true,onSuccess:()=>{showMetadata.value=false;metadata.reset();}});}
function assignBatch(){batchAssignment.tool_ids=[...selectedIds.value];batchAssignment.post('/inventory/tools/batch-assign',{preserveScroll:true,onSuccess:()=>{showBatchAssign.value=false;selectedIds.value=[];batchAssignment.reset();}});}
const incident=useForm({notes:'',close_custody:false,required:true});
const incidentTool=ref<Tool|null>(null);
const incidentKind=ref<'loss'|'replacement'>('loss');
const showIncident=ref(false);
function openIncident(item:Tool,kind:'loss'|'replacement',close=false){incident.reset();incident.clearErrors();incidentTool.value=item;incidentKind.value=kind;incident.close_custody=close;incident.required=!item.replacement_required;showIncident.value=true;}
function saveIncident(){
    if(!incidentTool.value)return;
    const options={preserveScroll:true,onSuccess:()=>{showIncident.value=false;incident.reset();}};
    if(incidentKind.value==='loss')incident.post(`/inventory/tools/${incidentTool.value.id}/loss`,options);
    else incident.patch(`/inventory/tools/${incidentTool.value.id}/replacement`,options);
}

const availableTools = computed(() => props.tools.filter(item => item.assignable));
const assignedTools = computed(() => props.tools.filter(item => item.assignment || item.status === 'assigned'));
const workshopTools = computed(() => props.tools.filter(item => item.distribution_type === 'workshop'));
const visibleTools = computed(() => props.tools.filter(item => {
    if(groupFilter.value && item.group_name!==groupFilter.value)return false;
    if(categoryFilter.value && item.category!==categoryFilter.value)return false;
    if(employeeFilter.value!=='' && item.assignment?.employee_id!==employeeFilter.value)return false;
    if(availabilityFilter.value==='review' && !item.review_required)return false;
    if(availabilityFilter.value==='lost' && item.status!=='lost')return false;
    if(availabilityFilter.value==='replacement' && !item.replacement_required)return false;
    if (distributionFilter.value !== 'all' && item.distribution_type !== distributionFilter.value) return false;
    if (availabilityFilter.value === 'available' && !item.assignable) return false;
    if (availabilityFilter.value === 'assigned' && !item.assignment && item.status !== 'assigned') return false;
    if (availabilityFilter.value === 'blocked' && !['damaged', 'maintenance', 'lost'].includes(item.status)) return false;
    const term = search.value.trim().toLocaleLowerCase();
    return !term || [item.code, item.name, item.brand, item.model, item.serial_number, item.location, item.assignment?.employee]
        .filter(Boolean).join(' ').toLocaleLowerCase().includes(term);
}));
type ViewMode = 'responsible' | 'state' | 'all';
const section = ref<'inventory' | 'history' | 'events'>('inventory');
const viewMode = ref<ViewMode>('responsible');
const selectedGroup = ref<{ key: string; label: string } | null>(null);
const first = ref(0);
const rows = ref(10);
const groupFirst = ref(0);
const historyFirst = ref(0);
const eventFirst = ref(0);
const historyRows = computed(() => props.history.slice(historyFirst.value, historyFirst.value + 10));
const eventRows = computed(() => props.events.slice(eventFirst.value, eventFirst.value + 10));
function responsibleGroup(item: Tool): { key: string; label: string } {
    if (item.assignment?.external) return { key: 'external:' + item.assignment.employee, label: item.assignment.employee + ' (Subcontratista)' };
    if (item.assignment?.employee_id != null) return { key: 'employee:' + item.assignment.employee_id, label: item.assignment.employee };
    if (item.distribution_type === 'workshop') return { key: 'workshop', label: 'Taller · Herramientas fijas' };
    if (item.distribution_type === 'reserve') return { key: 'reserve', label: 'Reserva · Sin préstamo' };
    return { key: 'unassigned', label: 'Equipo personal sin responsable' };
}
function grouping(item: Tool) {
    return viewMode.value === 'state' ? { key: displayStatus(item), label: statusLabel(displayStatus(item)) } : responsibleGroup(item);
}
const groupCards = computed(() => {
    const result = new Map<string, { key: string; label: string; count: number; blocked: number; review: number; available: number }>();
    for (const item of visibleTools.value) {
        const group = grouping(item);
        const card = result.get(group.key) ?? { ...group, count: 0, blocked: 0, review: 0, available: 0 };
        card.count++;
        if (['damaged', 'maintenance', 'lost'].includes(item.status)) card.blocked++;
        if (item.review_required) card.review++;
        if (item.assignable) card.available++;
        result.set(group.key, card);
    }
    return [...result.values()].sort((a, b) => a.label.localeCompare(b.label, 'es'));
});
const pageGroups = computed(() => groupCards.value.slice(groupFirst.value, groupFirst.value + 12));
const showTable = computed(() => viewMode.value === 'all' || selectedGroup.value !== null);
const scopedTools = computed(() => {
    if (selectedGroup.value && viewMode.value !== 'all') return visibleTools.value.filter(item => grouping(item).key === selectedGroup.value?.key);
    if (viewMode.value !== 'all') return visibleTools.value;
    return [...visibleTools.value].sort((a,b) => {
        const ga = responsibleGroup(a), gb = responsibleGroup(b);
        return ga.label.localeCompare(gb.label, 'es') || ga.key.localeCompare(gb.key) || a.name.localeCompare(b.name, 'es') || a.code.localeCompare(b.code);
    });
});
function responsibleCount(item: Tool) {
    return groupCards.value.find(card => card.key === responsibleGroup(item).key)?.count ?? 0;
}
const pageTools = computed(() => scopedTools.value.slice(first.value, first.value + rows.value));
function changeMode(mode: ViewMode) {
    viewMode.value = mode;
    selectedGroup.value = null;
    groupFirst.value = 0;
}
function clearFilters() {
    distributionFilter.value = 'all';
    availabilityFilter.value = 'all';
    search.value = '';
    groupFilter.value = '';
    categoryFilter.value = '';
    employeeFilter.value = '';
}
function showAlert(filter: string) {
    section.value = 'inventory';
    clearFilters();
    availabilityFilter.value = filter;
    changeMode('all');
}
watch([viewMode, selectedGroup, distributionFilter, availabilityFilter, search, groupFilter, categoryFilter, employeeFilter], () => {
    first.value = 0;
    selectedIds.value = [];
});
watch([distributionFilter, availabilityFilter, search, groupFilter, categoryFilter, employeeFilter], () => { groupFirst.value = 0; });
watch(rows, () => { first.value = 0; });
watch(scopedTools, (items) => {
    if (first.value >= items.length) first.value = Math.max(0, Math.floor((items.length - 1) / rows.value) * rows.value);
    const eligible = new Set(items.filter(t => t.assignable || (showBatchAssign.value && batchAssignment.initial_custody && t.initial_eligible)).map(t => t.id));
    selectedIds.value = selectedIds.value.filter(id => eligible.has(id));
});
watch(groupCards, (cards) => { if (groupFirst.value >= cards.length) groupFirst.value = Math.max(0, Math.floor((cards.length - 1) / 12) * 12); });
watch(() => props.history.length, length => { if (historyFirst.value >= length) historyFirst.value = Math.max(0, Math.floor((length - 1) / 10) * 10); });
watch(() => props.events.length, length => { if (eventFirst.value >= length) eventFirst.value = Math.max(0, Math.floor((length - 1) / 10) * 10); });
const printInventoryUrl = computed(() => {
    const params = new URLSearchParams({ distribution: distributionFilter.value, availability: availabilityFilter.value, search: search.value.trim(), group_name:groupFilter.value, category:categoryFilter.value, employee_id:String(employeeFilter.value) });
    if (selectedGroup.value && viewMode.value !== 'all') {
        params.set('view_group', viewMode.value);
        params.set('view_key', selectedGroup.value.key);
    } else {
        params.set('view_group', viewMode.value === 'state' ? 'state' : 'responsible');
    }
    return `/inventory/tools/print?${params.toString()}`;
});
const blockedTools = computed(() => props.tools.filter((item) => ['damaged', 'maintenance', 'lost'].includes(item.status)));

const showCreate = ref(false);
const showAssign = ref(false);
const showReturn = ref(false);
const showStatus = ref(false);
const selected = ref<Tool | null>(null);

const tool = useForm({group_name:'',category:'',replacement_required:false, code: '', name: '', distribution_type: '' as Distribution | '', brand: '', model: '', serial_number: '', condition: 'good', location_id: '' as number | '', description: '', notes: '' });
const borrowerType = ref<'employee' | 'external'>('employee');
const assignment = useForm({ employee_id: null as number | null, external_borrower: '', assigned_at: props.today, expected_return_at: '', condition_out: 'good', notes: '' });
const returning = useForm({ assignment_id: null as number | null, returned_at: props.today, condition_return: 'good', notes: '' });
const statusForm = useForm({group_name:'',category:'',replacement_required:false, condition: 'good', distribution_type: 'personal' as Distribution, notes: '' });

const conditionRank = (condition: string): number => ({ good: 0, fair: 1, maintenance: 2, damaged: 3, lost:4 })[condition] ?? 0;
const returnDeteriorated = computed(() => {
    const conditionOut = selected.value?.assignment?.condition_out;
    return conditionOut ? conditionRank(returning.condition_return) > conditionRank(conditionOut) : false;
});

watch(() => page.props.flash?.success, (message) => {
    if (message) toast.add({ severity: 'success', summary: 'Herramientas', detail: message, life: 5000 });
}, { immediate: true });
watch(() => page.props.flash?.warning, (message) => {
    if (message) toast.add({ severity: 'warn', summary: 'Alerta de herramienta', detail: message, life: 10000 });
}, { immediate: true });
watch(() => page.props.flash?.error, (message) => {
    if (message) toast.add({ severity: 'error', summary: 'Herramientas', detail: message, life: 8000 });
}, { immediate: true });

function create(): void {
    tool.post('/inventory/tools', { preserveScroll: true, onSuccess: () => { showCreate.value = false; tool.reset(); } });
}
function openAssign(item: Tool): void {
    if (!item.assignable) return;
    selected.value = item;
    assignment.reset();
    assignment.clearErrors();
    borrowerType.value = 'employee';
    assignment.condition_out = ['good', 'fair'].includes(item.condition) ? item.condition : 'good';
    showAssign.value = true;
}
function assign(): void {
    if (!selected.value) return;
    assignment.employee_id = borrowerType.value === 'external' ? null : assignment.employee_id;
    assignment.external_borrower = borrowerType.value === 'employee' ? '' : assignment.external_borrower.trim();
    assignment.post(`/inventory/tools/${selected.value.id}/assign`, { preserveScroll: true, onSuccess: () => { showAssign.value = false; selected.value = null; assignment.reset(); } });
}
function openReturn(item: Tool): void {
    if (!item.assignment) return;
    selected.value = item;
    returning.reset();
    returning.assignment_id = item.assignment.id;
    returning.condition_return = item.assignment.condition_out;
    showReturn.value = true;
}
function returnTool(): void {
    if (!selected.value) return;
    returning.post(`/inventory/tools/${selected.value.id}/return`, { preserveScroll: true, onSuccess: () => { showReturn.value = false; selected.value = null; returning.reset(); } });
}
function openStatus(item: Tool): void {
    if (!item.active || item.assignment || item.status === 'assigned') return;
    selected.value = item;
    statusForm.reset();
    statusForm.condition = item.condition;
    statusForm.group_name=item.group_name??'';statusForm.category=item.category??'';statusForm.replacement_required=item.replacement_required;
    statusForm.distribution_type = item.distribution_type;
    showStatus.value = true;
}
function updateStatus(): void {
    if (!selected.value) return;
    statusForm.patch(`/inventory/tools/${selected.value.id}/status`, { preserveScroll: true, onSuccess: () => { showStatus.value = false; selected.value = null; statusForm.reset(); } });
}
function distributionLabel(value: Distribution): string {
    return distributions.find(item => item.value === value)?.label ?? value;
}
function displayStatus(item: Tool): string {
    if (['damaged','maintenance','lost'].includes(item.status))return item.status;
    if (item.assignment || item.status === 'assigned') return item.distribution_type === 'reserve' ? 'loaned' : 'assigned';
    if (!item.active) return 'inactive';
    if (['damaged', 'maintenance', 'lost'].includes(item.status)) return item.status;
    if (item.distribution_type === 'workshop') return 'workshop';
    return item.assignable ? 'available' : 'blocked';
}
function severity(status: string): 'success' | 'info' | 'warn' | 'danger' {
    if (status === 'available') return 'success';
    if (status === 'assigned' || status === 'loaned' || status === 'workshop') return 'info';
    if (status === 'maintenance') return 'warn';
    return 'danger';
}
function statusLabel(status: string): string {
    return ({ available: 'Disponible', assigned: 'Asignada', loaned: 'Prestada', maintenance: 'Mantenimiento', damaged: 'Dañada', lost:'Extraviada', workshop: 'Fija en taller', inactive: 'Inactiva', blocked: 'No disponible' } as Record<string, string>)[status] ?? status;
}
function conditionLabel(condition: string | null): string {
    if (!condition) return 'Pendiente';
    return ({ good: 'Buena', fair: 'Regular', maintenance: 'Mantenimiento', damaged: 'Dañada' } as Record<string, string>)[condition] ?? condition;
}
</script>

<template>
    <Head title="Control de herramientas | Vidriería Maradiaga" />
    <Toast position="top-right" />
    <main class="page">
        <InventoryNav />
        <header>
            <div>
                <h1>Control y asignación de herramientas</h1>
                <p>Organiza el equipo personal, las herramientas fijas del taller y las de reserva. Controla las entregas, préstamos y devoluciones.</p>
            </div>
            <div class="row-actions"><Button v-if="canManage" label="Nueva herramienta" icon="pi pi-plus" @click="showCreate = true" /><Button v-if="canManage" label="Carga inicial por lote" icon="pi pi-upload" @click="showBatch=true" /></div>
        </header>

        <section class="summary">
            <article><span>Total</span><strong>{{ tools.length }}</strong></article>
            <article><span>Asignadas o prestadas</span><strong>{{ assignedTools.length }}</strong></article>
            <article><span>Disponibles para asignar</span><strong>{{ availableTools.length }}</strong></article>
            <article><span>Fijas de taller</span><strong>{{ workshopTools.length }}</strong></article>
            <article :class="{ danger: blockedTools.length > 0 }"><span>Bloqueadas / extraviadas</span><strong>{{ blockedTools.length }}</strong></article>
        </section>

        <nav class="section-tabs" aria-label="Secciones de herramientas">
            <button type="button" :class="{active:section==='inventory'}" :aria-pressed="section==='inventory'" @click="section='inventory'">Inventario</button>
            <button type="button" :class="{active:section==='history'}" :aria-pressed="section==='history'" @click="section='history'">Historial</button>
            <button type="button" :class="{active:section==='events'}" :aria-pressed="section==='events'" @click="section='events'">Incidencias</button>
        </nav>
        <div v-if="section==='inventory' && (reviewCount || blockedTools.length)" class="compact-alerts">
            <div v-if="reviewCount" class="damage-alert"><i class="pi pi-exclamation-triangle" aria-hidden="true"/><div><strong>{{reviewCount}} pendientes de revisión documental</strong><p>Verifica las observaciones del inventario inicial.</p><Button label="Ver pendientes" size="small" severity="danger" outlined @click="showAlert('review')"/></div></div>
            <div v-if="blockedTools.length" class="damage-alert"><i class="pi pi-exclamation-triangle" aria-hidden="true"/><div><strong>{{blockedTools.length}} herramientas bloqueadas</strong><p>Dañadas: {{blockedTools.filter(t=>t.status==='damaged').length}} · Extraviadas: {{blockedTools.filter(t=>t.status==='lost').length}} · Mantenimiento: {{blockedTools.filter(t=>t.status==='maintenance').length}}</p><Button label="Ver bloqueadas" size="small" severity="danger" outlined @click="showAlert('blocked')"/></div></div>
        </div>
        <section v-if="section==='inventory'" class="panel">
            <div class="print-heading"><h2>Inventario de herramientas</h2><a :href="printInventoryUrl" target="_blank" rel="noopener" class="print-link"><i class="pi pi-print" aria-hidden="true"/> {{selectedGroup ? 'Imprimir grupo / PDF' : 'Imprimir resultados / PDF'}}</a></div>
            <div class="distribution-guide">
                <button v-for="group in distributions" :key="group.value" type="button" :aria-pressed="distributionFilter === group.value" :class="{ chosen: distributionFilter === group.value }" @click="distributionFilter = distributionFilter === group.value ? 'all' : group.value">
                    <strong>{{ group.label }} · {{ tools.filter(item => item.distribution_type === group.value).length }}</strong>
                    <small>{{ group.description }}</small>
                </button>
            </div>
            <div class="filters">
                <label>Buscar herramienta<input v-model="search" maxlength="250" placeholder="Código, nombre o responsable" /></label>
                <label>Distribución<select v-model="distributionFilter"><option value="all">Todas las distribuciones</option><option v-for="group in distributions" :key="group.value" :value="group.value">{{ group.label }}</option></select></label>
                <label>Disponibilidad<select v-model="availabilityFilter"><option value="all">Todo el inventario</option><option value="available">Disponibles para asignar</option><option value="assigned">Asignadas o prestadas</option><option value="blocked">Bloqueadas / extraviadas</option><option value="lost">Extraviadas</option><option value="replacement">Por reemplazar</option><option value="review">Pendientes de revisión</option></select></label>
                <label>Cajón / grupo<select v-model="groupFilter"><option value="">Todos</option><option v-for="g in groups" :key="g">{{g}}</option></select></label>
                <label>Categoría<select v-model="categoryFilter"><option value="">Todas</option><option v-for="g in categories" :key="g">{{g}}</option></select></label>
                <label>Empleado<select v-model="employeeFilter"><option value="">Todos</option><option v-for="e in employeeOptions" :key="e.id" :value="e.id">{{e.label}}</option></select></label>
            </div>
            <div class="view-options">
                <div class="section-tabs mode-tabs" aria-label="Agrupar herramientas">
                    <button type="button" :class="{active:viewMode==='responsible'}" :aria-pressed="viewMode==='responsible'" @click="changeMode('responsible')">Por responsable</button>
                    <button type="button" :class="{active:viewMode==='state'}" :aria-pressed="viewMode==='state'" @click="changeMode('state')">Por estado</button>
                    <button type="button" :class="{active:viewMode==='all'}" :aria-pressed="viewMode==='all'" @click="changeMode('all')">Listado general</button>
                </div>
                <Button label="Limpiar filtros" text severity="secondary" size="small" @click="clearFilters"/>
            </div>
            <div v-if="!showTable">
                <p class="filter-count">{{visibleTools.length}} de {{tools.length}} herramientas en {{groupCards.length}} grupos. Selecciona un grupo para ver su inventario.</p>
                <div class="responsible-cards">
                    <button v-for="card in pageGroups" :key="card.key" type="button" class="responsible-card" @click="selectedGroup={key:card.key,label:card.label}">
                        <div class="card-title"><strong>{{card.label}}</strong><i class="pi pi-chevron-right" aria-hidden="true"/></div>
                        <div class="card-count">{{card.count}} <small>herramientas</small></div>
                        <div class="card-badges"><Tag v-if="card.available" :value="card.available+' disponibles'" severity="success"/><Tag v-if="card.blocked" :value="card.blocked+' bloqueadas'" severity="danger"/><Tag v-if="card.review" :value="card.review+' por revisar'" severity="warn"/></div>
                    </button>
                </div>
                <p v-if="!groupCards.length" class="filter-count">No hay herramientas que coincidan con los filtros.</p>
                <Paginator v-if="groupCards.length>12" v-model:first="groupFirst" :rows="12" :total-records="groupCards.length" template="PrevPageLink PageLinks NextPageLink"/>
            </div>
            <template v-else>
            <div v-if="selectedGroup" class="group-heading"><Button label="Volver a grupos" icon="pi pi-arrow-left" text size="small" @click="selectedGroup=null"/><h3>{{selectedGroup.label}}</h3></div>
            <div v-if="canAssign" class="row-actions"><Button :label="'Seleccionar disponibles del listado ('+scopedTools.filter(t=>t.assignable).length+')'" size="small" :disabled="!scopedTools.some(t=>t.assignable)" @click="selectedIds=scopedTools.filter(t=>t.assignable).map(t=>t.id)" /><Button :label="'Asignar seleccionadas ('+selectedIds.length+')'" :disabled="!selectedIds.length" @click="batchAssignment.initial_custody=false;showBatchAssign=true" /><Button v-if="canManage" label="Regularizar custodia inicial (listado)" severity="warn" size="small" :disabled="!scopedTools.some(t=>t.initial_eligible)" @click="selectInitial"/><Button label="Limpiar selección" severity="secondary" text @click="selectedIds=[]"/></div>
            <p class="filter-count">{{scopedTools.length ? first+1 : 0}}–{{Math.min(first+rows,scopedTools.length)}} de {{scopedTools.length}} herramientas del listado ({{tools.length}} en total). Las asignadas o prestadas no aparecen en el filtro de disponibles.</p>
            <div class="table"><table><thead><tr><th>Código</th><th>Herramienta</th><th>Distribución</th><th>Ubicación</th><th>Estado</th><th>Responsable / préstamo</th><th>Acciones</th></tr></thead><tbody>
                <template v-for="(item, index) in pageTools" :key="item.id">
                <tr v-if="viewMode==='all' && (index===0 || responsibleGroup(pageTools[index-1]).key!==responsibleGroup(item).key)" class="group-row"><th colspan="7" scope="rowgroup">{{responsibleGroup(item).label}} · {{responsibleCount(item)}} herramientas</th></tr>
                <tr>
                    <td><input v-if="canAssign && item.assignable" type="checkbox" v-model="selectedIds" :value="item.id" :aria-label="'Seleccionar '+item.code" style="width:auto;margin-right:6px" />{{ item.code }}</td>
                    <td><strong>{{ item.name }}</strong><small>{{ [item.brand, item.model, item.serial_number].filter(Boolean).join(' · ') || 'Sin datos adicionales' }}</small></td>
                    <td>{{ distributionLabel(item.distribution_type) }}<small>{{item.group_name ?? 'Sin cajón'}} / {{item.category ?? 'Sin categoría'}}</small></td>
                    <td>{{ item.location ?? 'Sin ubicación' }}</td>
                    <td><Tag :severity="severity(displayStatus(item))" :value="statusLabel(displayStatus(item))" /><small>Condición: {{ conditionLabel(item.condition) }}</small><small v-if="item.replacement_required">Reemplazo pendiente</small><Tag v-if="item.review_required" value="Revisión pendiente" severity="danger"/><small v-if="item.review_required">{{item.notes}}</small></td>
                    <td><template v-if="item.assignment"><strong>{{ item.assignment.employee }}</strong><small v-if="item.assignment.external">Subcontratista</small><small>Desde {{ item.assignment.assigned_at }}<template v-if="item.assignment.expected_return_at"> · Prevista {{ item.assignment.expected_return_at }}</template></small><small>Salió en condición {{ conditionLabel(item.assignment.condition_out) }}</small></template><span v-else>{{ item.distribution_type === 'workshop' ? 'Uso fijo de taller' : 'Sin asignar' }}</span></td>
                    <td><div class="row-actions"><Button v-if="canManage" :label="item.review_required ? 'Subsanar revisión' : 'Editar datos'" :severity="item.review_required ? 'danger' : 'secondary'" size="small" outlined @click="openMetadata(item)"/>
                        <Button v-if="canAssign && item.assignable" :label="item.distribution_type === 'reserve' ? 'Prestar' : 'Asignar'" icon="pi pi-user-plus" size="small" @click="openAssign(item)" />
                        <Button v-if="canAssign && item.assignment" label="Recibir" icon="pi pi-replay" severity="success" size="small" @click="openReturn(item)" />
                        <Button v-if="canManage && item.active && item.status!=='lost'" label="Extravío" severity="danger" size="small" outlined @click="openIncident(item,'loss')" />
                        <Button v-if="canManage && canAssign && item.status==='lost' && item.assignment" label="Cerrar custodia perdida" severity="danger" size="small" outlined @click="openIncident(item,'loss',true)" />
                        <Button v-if="canManage" :label="item.replacement_required?'Resolver reemplazo':'Solicitar reemplazo'" severity="secondary" size="small" outlined @click="openIncident(item,'replacement')" />
                        <Button v-if="canManage && item.active && !item.assignment && item.status !== 'assigned'" label="Estado / distribución" icon="pi pi-wrench" severity="secondary" size="small" outlined @click="openStatus(item)" />
                    </div></td>
                </tr>
                </template>
                <tr v-if="!scopedTools.length"><td colspan="7">{{ tools.length ? 'No hay herramientas que coincidan con los filtros.' : 'Todavía no hay herramientas registradas.' }}</td></tr>
            </tbody></table></div>
            <Paginator v-model:first="first" v-model:rows="rows" :total-records="scopedTools.length" :rows-per-page-options="[10,15,25,50]" template="PrevPageLink PageLinks NextPageLink RowsPerPageDropdown"/>
            </template>
        </section>

        <section v-if="section==='history'" class="panel history-panel">
            <div class="print-heading"><h2>Historial de asignaciones y devoluciones</h2><a href="/inventory/tools/history/print" target="_blank" rel="noopener" class="print-link"><i class="pi pi-print" aria-hidden="true"/> Imprimir historial completo</a></div><div><p>Compara la condición de salida con la condición de retorno y conserva quién realizó cada operación.</p></div>
            <div class="table"><table><thead><tr><th>Herramienta</th><th>Responsable</th><th>Asignación</th><th>Devolución</th><th>Condición</th><th>Registrado por</th><th>Comprobantes</th></tr></thead><tbody>
                <tr v-for="row in historyRows" :key="row.id">
                    <td>{{ row.tool }}<small>{{ distributionLabel(row.distribution_type) }}</small></td><td>{{ row.employee }}<small v-if="row.external">Subcontratista</small></td>
                    <td>{{ row.assigned_at }}<small v-if="row.expected_return_at">Prevista: {{ row.expected_return_at }}</small></td>
                    <td>{{ row.returned_at ?? (row.closed_at ? 'Cerrada por extravío' : 'Pendiente') }}<small v-if="row.closure_reason">{{row.closure_reason}}</small></td>
                    <td><span>{{ conditionLabel(row.condition_out) }} → {{ conditionLabel(row.condition_return) }}</span><Tag v-if="row.deteriorated" value="Deterioro detectado" severity="danger" /><small v-if="row.notes">{{ row.notes }}</small></td>
                    <td>Entregó: {{ row.assigned_by }}<small v-if="row.returned_by">Recibió: {{ row.returned_by }}</small></td>
                    <td><div class="row-actions"><a :href="`/inventory/tools/assignments/${row.id}/print/delivery`" target="_blank" rel="noopener" class="print-link"><i class="pi pi-print" aria-hidden="true"/> Entrega</a><a v-if="row.returned_at" :href="`/inventory/tools/assignments/${row.id}/print/return`" target="_blank" rel="noopener" class="print-link"><i class="pi pi-print" aria-hidden="true"/> Devolución</a></div></td>
                </tr>
                <tr v-if="!history.length"><td colspan="7">No hay asignaciones registradas.</td></tr>
            </tbody></table></div>
            <p class="filter-count">Mostrando los registros más recientes (hasta 100). El PDF incluye el historial completo.</p>
            <Paginator v-model:first="historyFirst" :rows="10" :total-records="history.length" template="PrevPageLink PageLinks NextPageLink"/>
        </section>

        <Dialog v-model:visible="showCreate" modal header="Registrar herramienta" :style="{ width: '52rem', maxWidth: 'calc(100vw - 2rem)' }">
            <form class="grid" @submit.prevent="create">
                <label>Código *<input v-model.trim="tool.code" required maxlength="50" /></label><label>Nombre *<input v-model.trim="tool.name" required maxlength="180" /></label>
                <label>Marca<input v-model.trim="tool.brand" maxlength="100" /></label><label>Modelo<input v-model.trim="tool.model" maxlength="100" /></label>
                <label>Número de serie<input v-model.trim="tool.serial_number" maxlength="100" /></label><label>Condición *<select v-model="tool.condition"><option value="good">Buena</option><option value="fair">Regular</option><option value="maintenance">Mantenimiento</option><option value="damaged">Dañada</option></select></label>
                <label class="wide">Distribución *<select v-model="tool.distribution_type" required><option value="" disabled>Selecciona una distribución</option><option v-for="group in distributions" :key="group.value" :value="group.value">{{ group.label }}</option></select></label>
                <label>Cajón / grupo<input v-model.trim="tool.group_name" maxlength="120" /></label><label>Categoría<input v-model.trim="tool.category" maxlength="100" /></label><label class="wide">Ubicación<Select v-model="tool.location_id" :options="locations" option-label="name" option-value="id" filter show-clear placeholder="Selecciona una ubicación" /></label>
                <label class="wide">Descripción<textarea v-model.trim="tool.description" maxlength="1000" /></label><label class="wide">Notas<textarea v-model.trim="tool.notes" maxlength="1000" /></label>
                <ul v-if="Object.keys(tool.errors).length" class="errors wide"><li v-for="(message, key) in tool.errors" :key="key">{{ message }}</li></ul>
                <div class="actions wide"><Button type="button" label="Cancelar" severity="secondary" text @click="showCreate = false" /><Button type="submit" label="Guardar herramienta" icon="pi pi-save" :loading="tool.processing" /></div>
            </form>
        </Dialog>

        <Dialog v-model:visible="showAssign" modal :header="`${selected?.distribution_type === 'reserve' ? 'Prestar' : 'Asignar'} ${selected?.name ?? ''}`" :style="{ width: '40rem', maxWidth: 'calc(100vw - 2rem)' }">
            <form class="grid" @submit.prevent="assign">
                <label v-if="selected?.distribution_type === 'reserve'" class="wide">Tipo de responsable<select v-model="borrowerType"><option value="employee">Empleado</option><option value="external">Subcontratista / persona externa</option></select></label>
                <label v-if="borrowerType === 'external'" class="wide">Nombre del subcontratista *<input v-model.trim="assignment.external_borrower" required maxlength="180" /></label>
                <label v-else class="wide">Empleado responsable *<Select v-model="assignment.employee_id" :options="employeeOptions" option-label="label" option-value="id" filter placeholder="Busca por nombre o código" required /></label>
                <label>Fecha de asignación *<input v-model="assignment.assigned_at" type="date" :max="today" required /></label><label>Devolución prevista<input v-model="assignment.expected_return_at" type="date" :min="assignment.assigned_at" /></label>
                <label>Condición de entrega *<select v-model="assignment.condition_out"><option value="good">Buena</option><option value="fair">Regular</option></select></label><label class="wide">Notas<textarea v-model.trim="assignment.notes" maxlength="1000" /></label>
                <ul v-if="Object.keys(assignment.errors).length" class="errors wide"><li v-for="(message, key) in assignment.errors" :key="key">{{ message }}</li></ul>
                <div class="actions wide"><Button type="button" label="Cancelar" severity="secondary" text @click="showAssign = false" /><Button type="submit" :label="selected?.distribution_type === 'reserve' ? 'Confirmar préstamo' : 'Confirmar asignación'" icon="pi pi-check" :loading="assignment.processing" /></div>
            </form>
        </Dialog>

        <Dialog v-model:visible="showReturn" modal :header="`Recibir ${selected?.name ?? ''}`" :style="{ width: '40rem', maxWidth: 'calc(100vw - 2rem)' }">
            <form class="grid" @submit.prevent="returnTool">
                <p class="wide condition-out">Responsable: <strong>{{ selected?.assignment?.employee }}</strong>. La herramienta salió en condición <strong>{{ conditionLabel(selected?.assignment?.condition_out ?? null) }}</strong>.</p>
                <label>Fecha de devolución *<input v-model="returning.returned_at" type="date" :max="today" required /></label><label>Condición al recibir *<select v-model="returning.condition_return"><option value="good">Buena</option><option value="fair">Regular</option><option value="maintenance">Requiere mantenimiento</option><option value="damaged">Dañada</option></select></label>
                <div v-if="returnDeteriorated" class="return-warning wide" role="alert"><i class="pi pi-exclamation-triangle" />Se detectó deterioro respecto a la condición de salida. La herramienta quedará bloqueada si requiere mantenimiento o está dañada.</div>
                <label class="wide">Observación de devolución<textarea v-model.trim="returning.notes" maxlength="1000" :required="returnDeteriorated" placeholder="Describe la avería, daño o diferencia encontrada" /></label>
                <ul v-if="Object.keys(returning.errors).length" class="errors wide"><li v-for="(message, key) in returning.errors" :key="key">{{ message }}</li></ul>
                <div class="actions wide"><Button type="button" label="Cancelar" severity="secondary" text @click="showReturn = false" /><Button type="submit" label="Registrar devolución" icon="pi pi-check" :severity="returnDeteriorated ? 'danger' : 'success'" :loading="returning.processing" /></div>
            </form>
        </Dialog>

        <Dialog v-model:visible="showStatus" modal :header="`Actualizar estado y distribución de ${selected?.name ?? ''}`" :style="{ width: '40rem', maxWidth: 'calc(100vw - 2rem)' }">
            <form class="grid" @submit.prevent="updateStatus">
                <label class="wide">Distribución *<select v-model="statusForm.distribution_type" required><option v-for="group in distributions" :key="group.value" :value="group.value">{{ group.label }}</option></select></label>
                <label class="wide">Condición actual *<select v-model="statusForm.condition"><option value="good">Buena</option><option value="fair">Regular</option><option value="maintenance">En mantenimiento — bloqueada</option><option value="damaged">Dañada — bloqueada</option><option value="lost">Extraviada — bloqueada</option></select></label>
                <label>Cajón / grupo<input v-model.trim="statusForm.group_name" maxlength="120" /></label><label>Categoría<input v-model.trim="statusForm.category" maxlength="100" /></label><label class="wide">Observación<textarea v-model.trim="statusForm.notes" maxlength="1000" placeholder="Ejemplo: reparada y probada por mantenimiento" /></label>
                <ul v-if="Object.keys(statusForm.errors).length" class="errors wide"><li v-for="(message, key) in statusForm.errors" :key="key">{{ message }}</li></ul>
                <div class="actions wide"><Button type="button" label="Cancelar" severity="secondary" text @click="showStatus = false" /><Button type="submit" label="Guardar cambios" icon="pi pi-save" :loading="statusForm.processing" /></div>
            </form>
        </Dialog>
        <section v-if="section==='events'" class="panel"><h2>Incidencias recientes</h2><div class="table"><table><thead><tr><th>Fecha</th><th>Herramienta</th><th>Evento</th><th>Observaciones</th><th>Usuario</th></tr></thead><tbody><tr v-for="e in eventRows" :key="e.id"><td>{{e.created_at}}</td><td>{{e.code}} — {{e.name}}</td><td>{{({initial_inventory:'Carga inicial',loss_reported:'Extravío',loss_closed:'Cierre por extravío',replacement_requested:'Reemplazo solicitado',replacement_resolved:'Reemplazo resuelto',status_updated:'Actualización de estado',metadata_updated:'Datos actualizados',document_review_resolved:'Revisión documental resuelta'} as Record<string,string>)[e.event_type] ?? e.event_type}}</td><td>{{e.notes}}</td><td>{{e.user_name}}</td></tr><tr v-if="!events.length"><td colspan="5">No hay incidencias registradas.</td></tr></tbody></table></div><p class="filter-count">Últimas {{events.length}} incidencias (hasta 100).</p><Paginator v-model:first="eventFirst" :rows="10" :total-records="events.length" template="PrevPageLink PageLinks NextPageLink"/></section>
        <Dialog v-model:visible="showBatch" modal header="Carga inicial de herramientas" :style="{width:'56rem',maxWidth:'95vw'}">
            <form class="grid" @submit.prevent="registerBatch">
                <label>Distribución<select v-model="batch.distribution_type"><option v-for="g in distributions" :key="g.value" :value="g.value">{{g.label}}</option></select></label>
                <label>Cajón / grupo *<input v-model.trim="batch.group_name" required maxlength="120"/></label>
                <label>Categoría<input v-model.trim="batch.category" maxlength="100"/></label>
                <label>Ubicación<Select v-model="batch.location_id" :options="locations" option-label="name" option-value="id" show-clear filter/></label>
                <label>Documento de origen *<input v-model.trim="batch.source_document" required maxlength="200"/></label>
                <label>Fecha del inventario original<input v-model="batch.source_date" type="date" :max="today"/></label>
                <label v-if="batch.distribution_type==='personal' && canAssign" class="wide">Custodia inicial (opcional, solo si está confirmada)<Select v-model="batch.employee_id" :options="employeeOptions" option-label="label" option-value="id" show-clear filter/></label>
                <label class="wide">Pega filas de Excel, una unidad por fila, sin encabezados: Código, Nombre, Marca, Estado (bueno/regular/dañado/extraviado/mantenimiento), Notas, Reemplazar (sí/no). Separar columnas con tabulaciones.<textarea v-model="batchText" rows="8" placeholder="Pega las filas aquí"/></label>
                <div class="wide table"><p>{{batchRows.length}} unidades. {{batchValid ? 'Vista previa válida' : 'Revisa códigos únicos, nombres y estados.'}}</p><table><thead><tr><th>Código</th><th>Nombre</th><th>Marca</th><th>Estado</th></tr></thead><tbody><tr v-for="(r,i) in batchRows" :key="i"><td>{{r.code}}</td><td>{{r.name}}</td><td>{{r.brand}}</td><td>{{conditionLabel(r.condition)}}</td></tr></tbody></table></div>
                <ul v-if="Object.keys(batch.errors).length" class="errors wide"><li v-for="(m,k) in batch.errors" :key="k">{{m}}</li></ul>
                <div class="actions wide"><Button type="button" label="Cancelar" text @click="showBatch=false"/><Button type="submit" label="Confirmar carga" :disabled="!batchValid" :loading="batch.processing"/></div>
            </form>
        </Dialog>
        <Dialog v-model:visible="showBatchAssign" modal header="Asignación múltiple" :style="{width:'40rem',maxWidth:'95vw'}">
            <form class="grid" @submit.prevent="assignBatch">
                <p class="wide">{{selectedIds.length}} herramientas seleccionadas. {{batchAssignment.initial_custody ? 'Regularización de custodia inicial, no una nueva entrega.' : 'Solo se registrará si todas están disponibles.'}}</p>
                <label class="wide">Empleado *<Select v-model="batchAssignment.employee_id" :options="employeeOptions" option-label="label" option-value="id" filter required/></label>
                <label>Fecha<input v-model="batchAssignment.assigned_at" type="date" :max="today" required/></label>
                <label>Devolución prevista<input v-model="batchAssignment.expected_return_at" type="date" :min="batchAssignment.assigned_at"/></label>
                <label class="wide">Notas<textarea v-model.trim="batchAssignment.notes" maxlength="1000"/></label>
                <ul v-if="Object.keys(batchAssignment.errors).length" class="errors wide"><li v-for="(m,k) in batchAssignment.errors" :key="k">{{m}}</li></ul>
                <div class="actions wide"><Button type="button" label="Cancelar" text @click="showBatchAssign=false"/><Button type="submit" label="Confirmar asignación" :disabled="!batchAssignment.employee_id || !selectedIds.length" :loading="batchAssignment.processing"/></div>
            </form>
        </Dialog>
        <Dialog v-model:visible="showIncident" modal :header="incidentKind==='replacement'?'Seguimiento de reemplazo':incident.close_custody?'Cerrar custodia por extravío':'Reportar extravío'" :style="{width:'40rem',maxWidth:'95vw'}">
            <form class="grid" @submit.prevent="saveIncident"><p class="wide">{{incidentTool?.code}} — {{incidentTool?.name}}</p><p v-if="incident.close_custody" class="wide">Este cierre no registra una devolución física; conserva el extravío y su historial.</p><label class="wide">Motivo *<textarea v-model.trim="incident.notes" required maxlength="1000"/></label><ul v-if="Object.keys(incident.errors).length" class="errors wide"><li v-for="(m,k) in incident.errors" :key="k">{{m}}</li></ul><div class="actions wide"><Button type="button" label="Cancelar" text @click="showIncident=false"/><Button type="submit" label="Confirmar" :loading="incident.processing"/></div></form>
        </Dialog>
        <Dialog v-model:visible="showMetadata" modal header="Editar datos y revisión documental" :style="{width:'48rem',maxWidth:'95vw'}"><form class="grid" @submit.prevent="saveMetadata"><p class="wide">{{metadataTool?.code}}. No cambia la custodia ni el estado físico.</p><label>Nombre *<input v-model.trim="metadata.name" required maxlength="180"/></label><label>Marca<input v-model.trim="metadata.brand" maxlength="100"/></label><label>Modelo<input v-model.trim="metadata.model" maxlength="100"/></label><label>Número de serie<input v-model.trim="metadata.serial_number" maxlength="100"/></label><div class="wide"><label for="metadata-location">Ubicación</label><Select input-id="metadata-location" v-model="metadata.location_id" :options="metadataLocations" option-label="name" option-value="id" filter show-clear placeholder="Sin ubicación" class="w-full"/><small class="filter-count">Selecciona una ubicación del catálogo de inventario. Puedes dejarla sin ubicación.</small></div><label class="wide">Notas<textarea v-model.trim="metadata.notes" maxlength="1000"/></label><label v-if="metadataTool?.review_required" class="wide"><span><input v-model="metadata.resolve_review" type="checkbox" style="width:auto"/> Confirmar revisión documental resuelta</span></label><label v-if="metadata.resolve_review" class="wide">Resolución *<textarea v-model.trim="metadata.resolution" required maxlength="700"/></label><ul v-if="Object.keys(metadata.errors).length" class="errors wide"><li v-for="(m,k) in metadata.errors" :key="k">{{m}}</li></ul><div class="actions wide"><Button type="button" label="Cancelar" text @click="showMetadata=false"/><Button type="submit" label="Guardar cambios" :loading="metadata.processing"/></div></form></Dialog>
    </main>
</template>

<style scoped>
.page{max-width:1500px;margin:auto;padding:clamp(1rem,3vw,2.5rem);font-family:system-ui,sans-serif}header,.row-actions,.actions{display:flex;align-items:center;gap:.75rem}header{justify-content:space-between}header p,.history-panel>div>p{color:var(--p-text-muted-color)}.summary{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:1rem;margin:1.5rem 0}.summary article,.panel{padding:1.25rem;border:1px solid var(--p-content-border-color);border-radius:1rem;background:var(--p-content-background)}.summary article{display:grid;gap:.35rem}.summary article.danger{border-color:#ef4444;background:color-mix(in srgb,#ef4444 8%,var(--p-content-background))}.summary strong{font-size:1.7rem}.damage-alert,.return-warning{display:flex;align-items:flex-start;gap:.8rem;padding:1rem;border:1px solid #ef4444;border-left-width:5px;border-radius:.75rem;background:color-mix(in srgb,#ef4444 8%,var(--p-content-background));color:var(--p-text-color)}.damage-alert{margin-bottom:1.25rem}.damage-alert i,.return-warning i{color:#dc2626;font-size:1.2rem}.damage-alert p{margin:.25rem 0}.panel+.panel{margin-top:1.25rem}.table{overflow:auto}table{width:100%;border-collapse:collapse}th,td{padding:.8rem;border-bottom:1px solid var(--p-content-border-color);text-align:left;vertical-align:top}td small{display:block;margin-top:.35rem;color:var(--p-text-muted-color);white-space:pre-line}td .p-tag{margin-top:.35rem}.row-actions{align-items:flex-start;flex-wrap:wrap}.grid{display:grid;grid-template-columns:1fr 1fr;gap:1rem}.wide{grid-column:1/-1}label{display:grid;gap:.4rem;font-weight:650}input,select,textarea{width:100%;padding:.72rem;border:1px solid var(--p-content-border-color);border-radius:.5rem;background:var(--p-form-field-background);color:var(--p-text-color)}textarea{min-height:5rem}.actions{justify-content:flex-end}.errors{color:var(--p-red-400,#dc2626)}.condition-out{margin:0;padding:.8rem;border-radius:.5rem;background:var(--p-content-hover-background)}@media(max-width:950px){.summary{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:700px){header{align-items:flex-start;flex-direction:column}.summary,.grid{grid-template-columns:1fr}.wide{grid-column:auto}}

.distribution-guide,.filters{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1rem;margin:1rem 0}
.distribution-guide button{border:1px solid var(--p-content-border-color);border-radius:.75rem;background:var(--p-content-background);color:var(--p-text-color);text-align:left;padding:1rem;cursor:pointer;display:grid;gap:.35rem}
.distribution-guide button.chosen{border-color:var(--p-primary-color);box-shadow:inset 0 0 0 1px var(--p-primary-color)}
.distribution-guide small,.filter-count{color:var(--p-text-muted-color)}
.filters label{min-width:0}
@media(max-width:800px){.distribution-guide,.filters{grid-template-columns:1fr}}
.print-heading{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem}.print-link{display:inline-flex;align-items:center;gap:.35rem;padding:.5rem .7rem;border:1px solid var(--p-primary-color);border-radius:.5rem;color:var(--p-primary-color);font-weight:600;text-decoration:none;font-size:.85rem}

.section-tabs{display:flex;flex-wrap:wrap;gap:.4rem;margin-bottom:1rem;border-bottom:1px solid var(--p-content-border-color)}
.section-tabs button{border:0;border-bottom:3px solid transparent;padding:.65rem .9rem;background:transparent;color:var(--p-text-muted-color);font-weight:650;cursor:pointer}
.section-tabs button.active{border-bottom-color:var(--p-primary-color);color:var(--p-primary-color)}
.compact-alerts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.75rem;margin-bottom:1rem}
.compact-alerts .damage-alert{margin:0;padding:.75rem;align-items:flex-start}.compact-alerts .damage-alert p{font-size:.83rem}.compact-alerts .damage-alert .p-button{margin-top:.3rem}
.view-options{display:flex;justify-content:space-between;align-items:center;gap:.5rem;flex-wrap:wrap}.mode-tabs{margin:0}
.responsible-cards{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.75rem}
.responsible-card{display:grid;gap:.6rem;align-content:start;min-width:0;padding:1rem;border:1px solid var(--p-content-border-color);border-radius:.75rem;background:var(--p-content-background);color:var(--p-text-color);text-align:left;cursor:pointer}
.responsible-card:hover,.responsible-card:focus-visible{border-color:var(--p-primary-color);background:var(--p-content-hover-background)}
.card-title{display:flex;justify-content:space-between;align-items:center;gap:.5rem;overflow-wrap:anywhere}.card-title i{color:var(--p-primary-color);font-size:.8rem}
.card-count{font-size:1.5rem;font-weight:700}.card-count small{font-size:.85rem;font-weight:400;color:var(--p-text-muted-color)}.card-badges{display:flex;flex-wrap:wrap;gap:.3rem}.card-badges :deep(.p-tag){font-size:.72rem}
.group-heading{display:flex;align-items:center;gap:.8rem;flex-wrap:wrap;margin:.6rem 0}.group-heading h3{margin:0}.group-row th{background:var(--p-content-hover-background);color:var(--p-text-color);font-weight:700}
@media(max-width:950px){.responsible-cards{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:650px){.compact-alerts,.responsible-cards{grid-template-columns:1fr}}
</style>





