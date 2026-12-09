@extends('pdf.school-certificate')
@section('title', 'Constancia de promoción anticipada')
@section('decision')
<p>El Consejo Directivo aprobó la promoción anticipada de <strong>{{ $student }}</strong> durante el primer periodo del año lectivo {{ $year }}.</p>
<table>
    <tr><th>Grado y grupo de origen</th><td>{{ $origin }}</td></tr>
    <tr><th>Grado y grupo de destino</th><td><strong>{{ $destination }}</strong></td></tr>
    <tr><th>Fecha de promoción</th><td>{{ $decisionDate }}</td></tr>
    <tr><th>Acta del Consejo Directivo</th><td>{{ $minutes }}</td></tr>
</table>
@endsection
