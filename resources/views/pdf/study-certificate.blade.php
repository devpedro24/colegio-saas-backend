@extends('pdf.school-certificate')
@section('title', 'Constancia de estudio')
@section('decision')
<p>{{ $school }} hace constar que <strong>{{ $student }}</strong> tiene matrícula activa en esta institución para el año lectivo <strong>{{ $year }}</strong>.</p>
<table>
    <tr><th>Grado</th><td>{{ $grade }}</td></tr>
    <tr><th>Grupo</th><td>{{ $group }}</td></tr>
</table>
@endsection
