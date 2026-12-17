@extends('brackets/admin-ui::admin.layout.default')

@section('title', 'Consulta de Subsidios por Proyecto')

@section('body')
    <div class="row">
        <div class="col">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>
                        <i class="fa fa-id-card-o"></i> CONSULTA DE SUBSIDIOS POR PROYECTO (SHMCER)
                    </span>
                    <span class="badge badge-info px-2 py-1" style="color: white;">
                        Total encontrados: {{ number_format($projects->total(), 0, ',', '.') }}
                    </span>
                </div>
                <div class="card-body">
                    <div class="card-block">
                        {{-- Buscador de proyectos --}}
                        <form method="GET" action="{{ route('admin.subsidios.index') }}" class="mb-3">
                            <div class="row justify-content-between align-items-center">
                                <div class="col-md-5 form-group mb-2 mb-md-0">
                                    <div class="input-group">
                                        <input type="text" name="search" class="form-control"
                                            placeholder="Buscar por código, nombre de proyecto, SAT, líder o localidad..."
                                            value="{{ $search }}" autofocus>
                                        <span class="input-group-append">
                                            <button type="submit" class="btn btn-primary">
                                                <i class="fa fa-search"></i>&nbsp; BUSCAR
                                            </button>
                                            @if ($search !== '' || $stageId !== '')
                                                <a href="{{ route('admin.subsidios.index') }}" class="btn btn-secondary" title="Limpiar filtros">
                                                    <i class="fa fa-times"></i>
                                                </a>
                                            @endif
                                        </span>
                                    </div>
                                </div>
                                <div class="col-md-4 form-group mb-2 mb-md-0">
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-filter"></i>&nbsp;Estado</span>
                                        </div>
                                        <select id="stage_id" name="stage_id" class="form-control" onchange="this.form.submit()">
                                            <option value="">Todos los estados</option>
                                            <option value="pendiente" {{ $stageId === 'pendiente' ? 'selected' : '' }}>
                                                PENDIENTE
                                            </option>
                                            @foreach ($stagesFilter as $stage)
                                                <option value="{{ $stage->id }}"
                                                    {{ (string) $stageId === (string) $stage->id ? 'selected' : '' }}>
                                                    {{ $stage->name }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-auto form-group mb-0 d-flex align-items-center">
                                    <label for="per_page" class="mr-2 mb-0 text-muted">Mostrar:</label>
                                    <select id="per_page" name="per_page" class="form-control" onchange="this.form.submit()">
                                        @foreach ([15, 25, 50, 100] as $option)
                                            <option value="{{ $option }}" {{ $perPage == $option ? 'selected' : '' }}>
                                                {{ $option }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </form>

                        {{-- Tabla de proyectos --}}
                        <div class="table-responsive">
                            <table class="table table-hover table-striped table-bordered">
                                <thead class="thead-light">
                                    <tr>
                                        <th style="width: 85px;">CÓDIGO</th>
                                        <th>PROYECTO</th>
                                        <th>SAT</th>
                                        <th>DEPARTAMENTO / CIUDAD</th>
                                        <th>MODALIDAD</th>
                                        <th>ESTADO</th>
                                        <th class="text-center" style="width: 110px;">POSTULANTES</th>
                                        <th class="text-center" style="width: 150px;">ACCIONES</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($projects as $project)
                                        <tr>
                                            <td class="align-middle font-weight-bold">{{ $project->id }}</td>
                                            <td class="align-middle">
                                                <a href="{{ route('admin.subsidios.show', $project->id) }}" class="font-weight-bold text-primary">
                                                    {{ $project->name }}
                                                </a>
                                                @if (!empty($project->leader_name))
                                                    <div class="small text-muted">Líder: {{ $project->leader_name }}</div>
                                                @endif
                                            </td>
                                            <td class="align-middle">
                                                <span class="font-weight-bold">{{ trim((string) $project->sat_id) }}</span>
                                                @if ($project->getSat)
                                                    <div class="small text-muted">{{ $project->getSat->NucNomSat }}</div>
                                                @endif
                                            </td>
                                            <td class="align-middle">
                                                {{ $project->getState ? $project->getState->DptoNom : '-' }}
                                                @if ($project->getCity)
                                                    <div class="small text-muted">{{ $project->getCity->CiuNom }}</div>
                                                @endif
                                            </td>
                                            <td class="align-middle">
                                                {{ $project->getModality ? $project->getModality->name : '-' }}
                                            </td>
                                            <td class="align-middle">
                                                @if ($project->getEstado && $project->getEstado->stage_id)
                                                    <span class="btn btn-sm"
                                                        style="{{ \App\Http\Controllers\Admin\SubsidioConsultaController::getProjectStageStyle((int) $project->getEstado->stage_id) }} cursor: default; white-space: normal;">
                                                        {{ $project->getEstado->getStage ? $project->getEstado->getStage->name : 'ESTADO ' . $project->getEstado->stage_id }}
                                                    </span>
                                                @else
                                                    <span class="btn btn-sm"
                                                        style="{{ \App\Http\Controllers\Admin\SubsidioConsultaController::getProjectStageStyle(null) }} cursor: default;">
                                                        <i class="fa fa-clock-o mr-1"></i> PENDIENTE
                                                    </span>
                                                @endif
                                            </td>
                                            <td class="align-middle text-center">
                                                <span class="badge badge-primary px-2 py-1" style="font-size: 0.9em; color: white;">
                                                    {{ $project->postulantes_count ?? 0 }}
                                                </span>
                                            </td>
                                            <td class="align-middle text-center">
                                                <a href="{{ route('admin.subsidios.show', $project->id) }}"
                                                    class="btn btn-sm btn-primary"
                                                    title="Ver postulantes y subsidios del proyecto">
                                                    <i class="fa fa-users"></i> Ver Subsidios
                                                </a>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="8" class="text-center text-muted py-4">
                                                <i class="fa fa-search fa-2x d-block mb-2"></i>
                                                No se encontraron proyectos con el criterio ingresado.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>

                        {{-- Paginación --}}
                        <div class="row justify-content-between align-items-center mt-3">
                            <div class="col-sm text-muted small">
                                @if ($projects->total() > 0)
                                    Mostrando {{ $projects->firstItem() }} a {{ $projects->lastItem() }} de {{ $projects->total() }} proyectos
                                @endif
                            </div>
                            <div class="col-sm-auto">
                                {{ $projects->appends(request()->query())->links() }}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
