<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }} | Vidriería Maradiaga</title>
<style>
@page { size: {{ ($landscape ?? false) ? 'letter landscape' : 'letter portrait' }}; margin: 12mm; }
* { box-sizing:border-box }
body { font-family:Arial, Helvetica, sans-serif; color:#182737; margin:0;background:#eef2f4;font-size:12px; }
.sheet { max-width:{{ ($landscape ?? false) ? '1050px' : '816px' }}; margin:24px auto;padding:24px;background:white; }
.toolbar { display:flex;justify-content:flex-end;gap:12px;margin-bottom:20px;align-items:center }
button { border:0;border-radius:6px;padding:10px 16px;background:#075b54;color:white;font-weight:bold;cursor:pointer }
.brand { display:flex;align-items:center;gap:12px;padding-bottom:12px;border-bottom:2px solid #075b54 }
.brand .logo { display:block;width:48px;height:48px;flex:0 0 48px;print-color-adjust:exact;-webkit-print-color-adjust:exact }
.brand strong { font-size:20px;color:#075b54 }
.brand small { display:block;margin-top:3px }
h1 { font-size:20px;margin:18px 0 8px; }
h2 { font-size:14px;margin:20px 0 8px }
.meta { display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px 16px;margin:12px 0 16px }
.meta div { overflow-wrap:anywhere; }
.meta span { font-weight:bold; }
table { width:100%;border-collapse:collapse;table-layout:auto;font-size:10.5px; }
th,td { border:1px solid #b7c4c9;padding:6px;text-align:left;vertical-align:top;overflow-wrap:anywhere;white-space:pre-line }
th { background:#e6efed;color:#143e39;font-weight:bold }
thead { display:table-header-group }
tr { break-inside:avoid }
.notes { white-space:pre-wrap;overflow-wrap:anywhere;border:1px solid #b7c4c9;padding:10px;margin-top:14px }
.signatures { display:flex;justify-content:space-between;gap:28px;margin-top:48px;break-inside:avoid; }
.signature { flex:1;text-align:center;border-top:1px solid #334155;padding-top:6px; }
.footer { border-top:1px solid #b7c4c9;margin-top:22px;padding-top:8px;color:#536477;font-size:10px; }
@media print {
body { background:white;color:#000 }
.sheet { width:auto;max-width:none;margin:0;padding:0; }
.toolbar { display:none }
th { background:#e6efed; print-color-adjust:exact; -webkit-print-color-adjust:exact }
h1,h2 { break-after:avoid }
}
</style>
</head>
<body>
<main class="sheet">
<div class="toolbar"><span>Selecciona tu impresora o «Guardar como PDF».</span><button type="button" onclick="window.print()">Imprimir / Guardar PDF</button></div>
<header class="brand"><svg class="logo" role="img" aria-label="Logo de Vidriería Maradiaga" width="48" height="48" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
    <rect width="512" height="512" rx="112" fill="#0f172a"/>
    <path d="M105 109h302v294H105z" fill="#34d399"/>
    <path d="M137 141h104v230H137zm134 0h104v230H271z" fill="#e0f2fe"/>
    <path d="M241 141h30v230h-30z" fill="#0f172a"/>
    <path d="M137 241h238v30H137z" fill="#0f172a"/>
    <circle cx="350" cy="256" r="12" fill="#34d399"/>
</svg><div><strong>Vidriería Maradiaga</strong><small>Sistema empresarial · Inventario</small></div></header>
<h1>{{ $title }}</h1>
<div class="meta">
<div><span>Generado:</span> {{ now()->timezone('America/Tegucigalpa')->format('d/m/Y H:i') }}</div>
<div><span>Impreso por:</span> {{ auth()->user()?->name ?? '—' }}</div>
@foreach ($meta ?? [] as $label => $value)
<div><span>{{ $label }}:</span> {{ $value === null || $value === '' ? '—' : $value }}</div>
@endforeach
</div>
@foreach ($sections as $section)
@if (!empty($section['title']))<h2>{{ $section['title'] }}</h2>@endif
<table>
<thead><tr>@foreach($section['columns'] as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead>
<tbody>
@forelse($section['rows'] as $row)
<tr>@foreach($row as $value)<td>{{ $value === null || $value === '' ? '—' : $value }}</td>@endforeach</tr>
@empty
<tr><td colspan="{{ count($section['columns']) }}">No hay registros para los filtros seleccionados.</td></tr>
@endforelse
</tbody>
</table>
@endforeach
@if (!empty($notes))<div class="notes">{{ $notes }}</div>@endif
@if (!empty($signatures))
<div class="signatures">@foreach($signatures as $signature)<div class="signature">{{ $signature }}</div>@endforeach</div>
@endif
<footer class="footer">Documento generado a partir de los registros del ERP. {{ $footer ?? '' }}</footer>
</main>
</body>
</html>

