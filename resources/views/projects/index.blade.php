@extends('adminlte::page')

@section('title', 'FONAVIS')

@section('css')
    <style>
        @media (max-width: 767.98px) {
            .projects-page {
                padding: .75rem;
            }

            .projects-heading {
                display: flex;
                align-items: center;
                justify-content: space-between;
                flex-wrap: wrap;
                gap: .75rem;
            }

            .projects-heading .announce .btn {
                float: none !important;
            }

            .projects-search button {
                width: 100%;
            }

            .projects-table,
            .projects-table tbody,
            .projects-table tr,
            .projects-table td {
                display: block;
                width: 100%;
            }

            .projects-table thead {
                display: none;
            }

            .projects-table tr {
                margin-bottom: 1rem;
                border: 1px solid #dee2e6;
                border-radius: .25rem;
                background: #fff;
            }

            .projects-table td {
                display: flex;
                justify-content: space-between;
                gap: .75rem;
                padding: .5rem .75rem;
                border-top: 1px solid #dee2e6;
                overflow-wrap: anywhere;
                text-align: right;
            }

            .projects-table td:first-child {
                border-top: 0;
            }

            .projects-table td::before {
                content: attr(data-label);
                flex: 0 0 38%;
                font-weight: 600;
                text-align: left;
            }

            .projects-table td:last-child {
                align-items: center;
            }
        }
    </style>
@stop

@section('content')
    <br>
    <div class="invoice p-3 mb-3 projects-page">
        <div class="row">
            <div class="col-12">
                <h4 class="projects-heading">
                    <i class="fas fa-university"></i> Proyectos
                    <a href="{{ url('projects/create') }}" class="announce">
                        <button class="btn btn-primary float-right" type="button"><i class="fa fa-fw fa-plus"></i> Crear
                            Proyecto</button>
                    </a>
                </h4>
            </div>
        </div>
        <br>

        <!-- Formulario de búsqueda -->
        <form method="GET" action="{{ url('projects') }}" class="projects-search">
            <div class="row mb-3">
                <div class="col-md-6">
                    <input type="text" name="search" class="form-control"
                        placeholder="Buscar proyecto por código o nombre" value="{{ request('search') }}">
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary">Buscar</button>
                </div>
            </div>
        </form>

        <div class="row invoice-info">
            <table class="table table-striped projects-table">
                <thead>
                    <tr>
                        <th>Codigo Proyecto</th>
                        <th>Proyecto</th>
                        <th>Empresa/Sat</th>
                        <th>Terreno</th>
                        <th>Departamento</th>
                        <th>Distrito</th>
                        <th>Modalidad</th>
                        <th>Estado</th>
                        <th style="width: 160px;">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($projects as $project)
                        <tr>
                            <td data-label="Código Proyecto">{{ $project->id }}</td>
                            <td data-label="Proyecto">{{ $project->name }}</td>
                            <td data-label="Empresa/SAT">{{ $project->sat_id ? $project->getSat->NucNomSat : '' }}</td>
                            <td data-label="Terreno">{{ $project->land_id ? $project->getLand->name : '' }}</td>
                            <td data-label="Departamento">{{ $project->state_id ? $project->getState->DptoNom : '' }}</td>
                            <td data-label="Distrito">{{ $project->city_id ? $project->getCity->CiuNom : '' }}</td>
                            <td data-label="Modalidad">{{ $project->modalidad_id ? $project->getModality->name : '' }}</td>
                            <td data-label="Estado">
                                @if (isset($project->getEstado->stage_id))
                                    <label for="" class="text-green">
                                        {{ $project->getEstado->stage_id ? $project->getEstado->getStage->name : '' }}</label>
                                @else
                                    <label for="" class="text-yellow">Pendiente</label>
                                @endif
                            </td>
                            <td data-label="Acciones">
                                <div class="btn-group">
                                    <button type="button" class="btn btn-info">Acciones</button>
                                    <button type="button" class="btn btn-info dropdown-toggle dropdown-icon"
                                        data-toggle="dropdown" aria-expanded="false">
                                        <span class="sr-only">Toggle Dropdown</span>
                                    </button>
                                    <div class="dropdown-menu" role="menu" style="">
                                        @if (isset($project->getEstado->stage_id) && $project->getEstado->stage_id == 10)
                                            <a class="dropdown-item"
                                                href="{{ url('projectsDocTec/' . $project->id) }}">Documentos VTA y ETH</a>
                                        @elseif (isset($project->getEstado->stage_id) && $project->getEstado->stage_id == 14)
                                            <a class="dropdown-item"
                                                href="{{ url('docObservados/' . $project->id) }}">Documentos obs. DIGH</a>
                                        @elseif (isset($project->getEstado->stage_id) && $project->getEstado->stage_id == 17)
                                            <a class="dropdown-item"
                                                href="{{ url('docObservadosDSGO/' . $project->id) }}">Documentos obs.
                                                DSGO</a>
                                        @else
                                            <a class="dropdown-item" href="{{ url('projects/' . $project->id) }}">Ver</a>
                                        @endif
                                        <a class="dropdown-item {{ ($project->getEstado && $project->getEstado->stage_id != 22) ? 'disabled' : '' }}"
                                            href="{{ url('projects/' . $project->id . '/edit') }}">Editar</a>
                                        <div class="dropdown-divider"></div>
                                        <a class="dropdown-item {{ ($project->getEstado && !in_array($project->getEstado->stage_id, [7, 22])) ? 'disabled' : '' }}"
                                            href="{{ url('projects/' . $project->id . '/postulantes') }}">Grupo Familiar</a>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

@stop
