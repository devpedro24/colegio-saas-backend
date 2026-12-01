@extends('pdf.school-certificate')
@section('title', 'Certificado final de notas')
@section('signerLabel', 'Firmante del certificado')
@section('decision')
<p>{{ $school }} certifica que <strong>{{ $student }}</strong> obtuvo las siguientes definitivas anuales en el grado <strong>{{ $grade }}</strong>, grupo <strong>{{ $group }}</strong>, durante el año lectivo <strong>{{ $year }}</strong>.</p>
<table>
    <thead><tr><th style="width:70%">{{ $scope === 'area' ? 'Área' : 'Asignatura' }}</th><th style="width:30%">Definitiva anual</th></tr></thead>
    <tbody>
    @foreach ($grades as $row)
        <tr><td>{{ $row['nombre'] }}</td><td>{{ str_replace('.', ',', $row['valor']) }}</td></tr>
    @endforeach
    </tbody>
</table>
@endsection
