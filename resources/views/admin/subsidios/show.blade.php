@extends('brackets/admin-ui::admin.layout.default')

@section('title', 'Subsidios del Proyecto #' . $project->id)

@section('body')
    <div class="row">
        <div class="col">
            {{-- Encabezado y datos del proyecto --}}
            <div class="card mb-3">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>
                        <i class="fa fa-building"></i>
                        PROYECTO #{{ $project->id }} — <strong>{{ $project->name }}</strong>
                    </span>
                    <a href="{{ route('admin.subsidios.index') }}" class="btn btn-sm btn-secondary">
                        <i class="fa fa-arrow-left"></i> Volver al Buscador
                    </a>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-4">
                            <strong>SAT:</strong>
                            {{ trim((string) $project->sat_id) }}
                            @if ($project->getSat)
                                - {{ $project->getSat->NucNomSat }}
                            @endif
                            <br>
                            <strong>Líder:</strong> {{ $project->leader_name ?: '-' }}
                        </div>
                        <div class="col-md-4">
                            <strong>Departamento:</strong> {{ $project->getState ? $project->getState->DptoNom : '-' }}<br>
                            <strong>Ciudad:</strong> {{ $project->getCity ? $project->getCity->CiuNom : '-' }}
                        </div>
                        <div class="col-md-4">
                            <strong>Modalidad:</strong> {{ $project->getModality ? $project->getModality->name : '-' }}<br>
                            <strong>Estado:</strong>
                            @if ($project->getEstado && $project->getEstado->stage_id)
                                <span class="badge px-2 py-1"
                                    style="{{ \App\Http\Controllers\Admin\SubsidioConsultaController::getProjectStageStyle((int) $project->getEstado->stage_id) }}">
                                    {{ $project->getEstado->getStage ? $project->getEstado->getStage->name : 'ESTADO ' . $project->getEstado->stage_id }}
                                </span>
                            @else
                                <span class="badge px-2 py-1"
                                    style="{{ \App\Http\Controllers\Admin\SubsidioConsultaController::getProjectStageStyle(null) }}">
                                    <i class="fa fa-clock-o mr-1"></i> PENDIENTE
                                </span>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            {{-- Resumen de subsidios --}}
            <div class="row mb-3">
                <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                    <div class="card border-primary h-100">
                        <div class="card-body text-center py-3">
                            <div class="text-muted small text-uppercase font-weight-bold">Total Postulantes</div>
                            <div class="h3 mb-0 font-weight-bold text-primary">{{ $totalPostulantes }}</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                    <div class="card border-success h-100">
                        <div class="card-body text-center py-3">
                            <div class="text-muted small text-uppercase font-weight-bold">Con Subsidio Vigente</div>
                            <div class="h3 mb-0 font-weight-bold text-success">{{ $conSubsidio }}</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6 mb-2 mb-md-0">
                    <div class="card border-warning h-100">
                        <div class="card-body text-center py-3">
                            <div class="text-muted small text-uppercase font-weight-bold">Anulado / No Vigente</div>
                            <div class="h3 mb-0 font-weight-bold text-warning">{{ $conSubsidioInactivo }}</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-3 col-sm-6">
                    <div class="card border-secondary h-100">
                        <div class="card-body text-center py-3">
                            <div class="text-muted small text-uppercase font-weight-bold">Sin Subsidio</div>
                            <div class="h3 mb-0 font-weight-bold text-secondary">{{ $sinSubsidio }}</div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Error de conexión a SQL Server (si ocurre) --}}
            @if (!empty($sqlError))
                <div class="alert alert-danger" role="alert">
                    <i class="fa fa-exclamation-triangle"></i> {{ $sqlError }}
                </div>
            @endif

            {{-- Listado de postulantes --}}
            <div class="card">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                    <span>
                        <i class="fa fa-users"></i> POSTULANTES DEL PROYECTO Y VERIFICACIÓN EN SHMCER
                    </span>
                    <div class="btn-group btn-group-sm mt-2 mt-md-0" role="group" aria-label="Filtrar por subsidio">
                        <button type="button" class="btn btn-outline-primary active filter-subsidio-btn" data-filter="all">
                            Todos ({{ $totalPostulantes }})
                        </button>
                        <button type="button" class="btn btn-outline-success filter-subsidio-btn" data-filter="activo">
                            Con Subsidio ({{ $conSubsidio }})
                        </button>
                        <button type="button" class="btn btn-outline-warning filter-subsidio-btn" data-filter="inactivo">
                            Anulado / No Vigente ({{ $conSubsidioInactivo }})
                        </button>
                        <button type="button" class="btn btn-outline-secondary filter-subsidio-btn" data-filter="sin">
                            Sin Subsidio ({{ $sinSubsidio }})
                        </button>
                    </div>
                </div>
                <div class="card-body">
                    <div class="row mb-3">
                        <div class="col-md-5">
                            <div class="input-group">
                                <div class="input-group-prepend">
                                    <span class="input-group-text"><i class="fa fa-search"></i></span>
                                </div>
                                <input type="text" id="postulanteSearch" class="form-control"
                                    placeholder="Filtrar por cédula, nombre, N° de subsidio o estado...">
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-hover table-striped table-bordered" id="subsidiosTable">
                            <thead class="thead-light">
                                <tr>
                                    <th style="width: 60px;" class="text-center">#</th>
                                    <th style="width: 155px;" class="text-center">CÉDULA</th>
                                    <th>APELLIDO Y NOMBRE</th>
                                    <th style="width: 175px;" class="text-center">TIENE SUBSIDIO</th>
                                    <th style="width: 195px;" class="text-center">N° DE SUBSIDIO (CerNro)</th>
                                    <th style="width: 240px;" class="text-center">ESTADO SUBSIDIO (CerEst)</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($rows as $index => $row)
                                    <tr data-subsidio="{{ $row->estado_subsidio }}">
                                        <td class="text-center align-middle">{{ $index + 1 }}</td>
                                        <td class="text-center align-middle font-weight-bold">
                                            @if ($row->cedula_limpia !== '' && ctype_digit($row->cedula_limpia))
                                                {{ number_format((int) $row->cedula_limpia, 0, ',', '.') }}
                                            @else
                                                {{ $row->cedula_original ?: '-' }}
                                            @endif
                                        </td>
                                        <td class="align-middle">
                                            {{ trim(($row->last_name ?? '') . ' ' . ($row->first_name ?? '')) ?: '-' }}
                                        </td>
                                        <td class="text-center align-middle">
                                            @if ($row->estado_subsidio === 'activo')
                                                <span class="badge badge-success px-3 py-1" style="font-size: 0.9em; color: white;">
                                                    <i class="fa fa-check-circle"></i> SÍ
                                                </span>
                                                @if ($row->cantidad_inactivos > 0)
                                                    <div class="small text-warning font-weight-bold mt-1">
                                                        (+{{ $row->cantidad_inactivos }} no vigente{{ $row->cantidad_inactivos > 1 ? 's' : '' }})
                                                    </div>
                                                @endif
                                            @elseif ($row->estado_subsidio === 'inactivo')
                                                <span class="badge badge-warning px-2 py-1 text-dark" style="font-size: 0.88em;">
                                                    <i class="fa fa-ban"></i> SÍ ({{ $row->inactivo_resumen }})
                                                </span>
                                            @else
                                                <span class="badge badge-secondary px-3 py-1" style="font-size: 0.9em; color: white;">
                                                    <i class="fa fa-times-circle"></i> NO
                                                </span>
                                            @endif
                                        </td>
                                        <td class="text-center align-middle">
                                            @if (!empty($row->subsidios))
                                                @foreach ($row->subsidios as $sub)
                                                    <div class="{{ !$loop->last ? 'mb-1' : '' }}">
                                                        @if ($sub['cer_nro'] !== '')
                                                            <span class="badge {{ $sub['inactivo'] ? 'badge-warning text-dark' : 'badge-primary' }} px-2 py-1"
                                                                style="font-size: 0.92em; {{ $sub['inactivo'] ? '' : 'color: white;' }}"
                                                                @if ($sub['cer_pos_cod'] !== '') title="CerPosCod en SQL: {{ $sub['cer_pos_cod'] }}" @endif>
                                                                {{ $sub['cer_nro'] }}
                                                            </span>
                                                        @else
                                                            <span class="text-muted">S/N</span>
                                                        @endif
                                                    </div>
                                                @endforeach
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                        <td class="text-center align-middle">
                                            @if (!empty($row->subsidios))
                                                @foreach ($row->subsidios as $sub)
                                                    <div class="{{ !$loop->last ? 'mb-1' : '' }}">
                                                        <span class="badge {{ $sub['badge_class'] }} px-2 py-1"
                                                            style="font-size: 0.85em; {{ $sub['text_white'] ? 'color: white;' : '' }}">
                                                            @if ($sub['inactivo'])
                                                                <i class="fa fa-ban"></i>
                                                            @endif
                                                            {{ $sub['cer_est_label'] }}@if ($sub['cer_est'] !== null) ({{ $sub['cer_est'] }})@endif
                                                        </span>
                                                    </div>
                                                @endforeach
                                            @else
                                                <span class="text-muted">—</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-4">
                                            <i class="fa fa-user-times fa-2x d-block mb-2"></i>
                                            Este proyecto no tiene postulantes registrados.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var searchInput = document.getElementById('postulanteSearch');
            var filterButtons = document.querySelectorAll('.filter-subsidio-btn');
            var tableRows = document.querySelectorAll('#subsidiosTable tbody tr[data-subsidio]');
            var activeFilter = 'all';

            function applyFilters() {
                var query = searchInput ? searchInput.value.toLowerCase().trim() : '';
                var queryDigits = query.replace(/[\s.,-]+/g, '');

                tableRows.forEach(function (row) {
                    var subsidioStatus = row.getAttribute('data-subsidio');
                    var matchesFilter = (activeFilter === 'all') || (subsidioStatus === activeFilter);

                    var text = row.textContent.toLowerCase();
                    var textDigits = text.replace(/[\s.,-]+/g, '');
                    var matchesSearch = (query === '') ||
                        text.indexOf(query) !== -1 ||
                        (queryDigits !== '' && textDigits.indexOf(queryDigits) !== -1);

                    row.style.display = (matchesFilter && matchesSearch) ? '' : 'none';
                });
            }

            if (searchInput) {
                searchInput.addEventListener('input', applyFilters);
            }

            filterButtons.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    filterButtons.forEach(function (b) { b.classList.remove('active'); });
                    btn.classList.add('active');
                    activeFilter = btn.getAttribute('data-filter');
                    applyFilters();
                });
            });
        });
    </script>
@endsection
