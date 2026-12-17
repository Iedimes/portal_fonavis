<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Project\BulkDestroyProject;
use App\Http\Requests\Admin\Project\DestroyProject;
use App\Http\Requests\Admin\Project\IndexProject;
use App\Http\Requests\Admin\Project\StoreProject;
use App\Http\Requests\Admin\Project\UpdateProject;
use App\Http\Requests\Admin\ProjectStatus\StoreProjectStatusE;
use App\Models\Project;
use App\Models\Land_project;
use App\Models\Assignment;
use App\Models\Stage;
use App\Models\ProjectStatus;
use App\Models\ProjectStatusF;
use App\Models\Sat;
use App\Models\AdminUser;
use App\Models\Dependency;
use App\Models\Departamento;
use App\Models\ProjectHasPostulantes;
use App\Models\ProjectHasExpediente;
use App\Models\Documents;
use App\Models\Documentsmissing;
use App\Services\SHDMigrationService;
use App\Services\ProjectStatusRecorder;
use App\Models\Medium;
use App\Models\Modality;
use App\Models\Land;
use App\Models\Typology;
use App\Models\Distrito;
use App\Models\User;
use App\Models\DighObservation;
use App\Models\SIG005;
use App\Models\SIG006;
use App\Models\SHMCER;
use App\Models\PRMCLI;
use App\Models\IVMSOL;
use App\Models\Postulante;
use App\Models\Usuario;
use Carbon\Carbon;
use App\Models\Discapacidad;
use App\Models\Parentesco;
use App\Models\PostulanteHasBeneficiary;
use Brackets\AdminListing\Facades\AdminListing;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use ZipArchive;
use Illuminate\Http\Request;

class ProjectsController extends Controller
{

    /**
     * Display a listing of the resource.
     *
     * @param IndexProject $request
     * @return array|Factory|View
     */
    public function index(IndexProject $request)
    {
        // Obtener el rol del usuario
        $usuario = Auth::user()->id;
        $usuarioRol = Auth::user()->rol_app->dependency_id;
        $dependencia = Dependency::where('id', $usuarioRol)->first();

        // Crear una instancia de AdminListing
        $listing = AdminListing::create(Project::class);

        // Configuración de etapas por rol: 'active' (donde actúa) y 'visible' (etapas activas + próximos estados)
        $stagesConfigByRole = [
            2 => [
                'active'  => [2, 5],
                'visible' => [2, 3, 4, 5, 6, 21],
            ],
            3 => [
                'active'  => [8],
                'visible' => [],
            ],
            4 => [
                'active'  => [11, 12],
                'visible' => [11, 12, 13, 14, 15],
            ],
            5 => [
                'active'  => [11, 16],
                'visible' => [11, 16, 17, 18, 19, 21],
            ],
        ];

        $roleConfig = $stagesConfigByRole[$usuarioRol] ?? null;
        $hasRestrictedVisibility = !in_array($usuarioRol, [1, 3, 7]) && $roleConfig && !empty($roleConfig['visible']);
        $stageFilter = $request->input('stage_id');

        // Procesar listado de proyectos
        $data = $listing->processRequestAndGet(
            $request,
            ['id', 'name', 'phone', 'sat_id', 'state_id', 'city_id', 'modalidad_id', 'leader_name', 'localidad', 'calificacion_finalizada', 'shd_migrated'],
            ['id', 'name', 'sat_id', 'city_id', 'modalidad_id', 'leader_name', 'localidad'],
            function ($query) use ($roleConfig, $hasRestrictedVisibility, $stageFilter) {
                // Filtro para dependencias (DGFO [1], DGSO [3] y DGTI [7] ven todos los proyectos)
                if ($hasRestrictedVisibility) {
                    $visibleList = implode(',', array_map('intval', $roleConfig['visible']));
                    $query->whereIn('id', function ($q) use ($visibleList) {
                        $q->select('project_id')
                            ->from('project_status as ps1')
                            ->whereRaw('ps1.id = (select max(id) from project_status as ps2 where ps2.project_id = ps1.project_id)')
                            ->whereRaw("ps1.stage_id IN ($visibleList)");
                    });
                }

                // Filtro opcional por estado seleccionado en la vista
                if ($stageFilter === 'pendiente') {
                    $query->whereNotExists(function ($q) {
                        $q->select(DB::raw(1))
                            ->from('project_status as ps')
                            ->whereColumn('ps.project_id', 'projects.id')
                            ->whereNotNull('ps.stage_id');
                    });
                } elseif ($stageFilter !== null && $stageFilter !== '' && ctype_digit((string) $stageFilter)) {
                    $stageId = (int) $stageFilter;
                    $query->whereIn('projects.id', function ($q) use ($stageId) {
                        $q->select('ps1.project_id')
                            ->from('project_status as ps1')
                            ->whereRaw('ps1.id = (select max(ps2.id) from project_status as ps2 where ps2.project_id = ps1.project_id)')
                            ->where('ps1.stage_id', $stageId);
                    });
                }

                // Prioridad arriba para los proyectos en los que la dependencia puede actuar actualmente
                if ($roleConfig && !empty($roleConfig['active'])) {
                    $activeList = implode(',', array_map('intval', $roleConfig['active']));
                    $query->orderByRaw("CASE WHEN (SELECT ps.stage_id FROM project_status ps WHERE ps.project_id = projects.id ORDER BY ps.id DESC LIMIT 1) IN ($activeList) THEN 0 ELSE 1 END ASC");
                }
            }
        );

        // Transformar la colección para corregir caracteres especiales/encoding y eliminar espacios de relleno
        $data->getCollection()->transform(function ($project) {
            $project->name = $this->fixUtf8($project->name);
            $project->leader_name = $this->fixUtf8($project->leader_name);
            $project->localidad = $this->fixUtf8($project->localidad);

            if ($project->getSat) {
                $project->getSat->NucNomSat = $this->fixUtf8($project->getSat->NucNomSat);
            }
            if ($project->getState) {
                $project->getState->DptoNom = $this->fixUtf8($project->getState->DptoNom);
            }
            if ($project->getCity) {
                $project->getCity->CiuNom = $this->fixUtf8($project->getCity->CiuNom);
            }
            if ($project->getModality) {
                $project->getModality->name = $this->fixUtf8($project->getModality->name);
            }

            return $project;
        });

        // Comprobamos si es una solicitud AJAX
        if ($request->ajax()) {
            if ($request->has('bulk')) {
                return [
                    'bulkItems' => $data->pluck('id')
                ];
            }

            return ['data' => $data];
        }

        // Estados disponibles para el selector de filtro según visibilidad de la dependencia
        $stagesFilter = $hasRestrictedVisibility
            ? Stage::whereIn('id', $roleConfig['visible'])->orderBy('id')->get()
            : Stage::orderBy('id')->get();

        $stagesFilter->transform(function ($stage) {
            $stage->name = $this->fixUtf8($stage->name);
            return $stage;
        });

        // Retornar la vista con los datos
        return view('admin.project.index', [
            'data' => $data,
            'usuarioRol' => $usuarioRol,
            'dependencia' => $dependencia,
            'stagesFilter' => $stagesFilter,
            'canFilterPendiente' => !$hasRestrictedVisibility,
            'selectedStage' => $stageFilter,
        ]);
    }

    /**
     * Auxiliar para limpiar y corregir problemas de encoding (UTF-8 / ISO-8859-1 / caracteres especiales)
     */
    private function fixUtf8($string)
    {
        return \App\Traits\CleansUtf8Encoding::fixUtf8($string);
    }









    /**
     * Show the form for creating a new resource.
     *
     * @throws AuthorizationException
     * @return Factory|View
     */
    public function create()
    {
        $this->authorize('admin.project.create');

        $sat = Sat::where('NucRuc', '!=', null)
            ->where('NucEst', '=', 'H')
            ->select('NucNomSat', 'NucCod', 'NucCont')
            ->get();

        $modalidad = Modality::all();

        $dep = [18, 19, 20, 21, 999];

        // Solo departamentos, sin localidades
        $departamentos = Departamento::whereNotIn('DptoId', $dep)
            ->orderBy('DptoNom', 'asc')
            ->get();

        return view('admin.project.create', compact('sat', 'modalidad', 'departamentos'));
    }


    /**
     * Store a newly created resource in storage.
     *
     * @param StoreProject $request
     * @return array|RedirectResponse|Redirector
     */
    public function store(StoreProject $request)
    {
        // Sanitize input
        $sanitized = $request->getSanitized();

        // Reemplazar sat_id con el código real
        $sanitized['sat_id'] = $request->getSatId();
        $sanitized['modalidad_id'] = $request->getModalidadId();
        $sanitized['land_id'] = $request->getLandId();
        $sanitized['typology_id'] = $request->getTypologyId();

        // Agregar state_id y city_id igual que los anteriores
        $sanitized['state_id'] = $request->getStateId();
        $sanitized['city_id'] = $request->getCityId();

        // Store the Project
        $project = Project::create($sanitized);

        if ($request->ajax()) {
            return ['redirect' => url('admin/projects'), 'message' => trans('brackets/admin-ui::admin.operation.succeeded')];
        }

        return redirect('admin/projects');
    }

    /**
     * Display the specified resource.
     *
     * @param Project $project
     * @throws AuthorizationException
     * @return void
     */
    public function show(Project $project)
    {
        $this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 1)
            ->get();

        $docproyectoNoExcluyentes = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 4)
            ->get();

        $docproyectoCondominio = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 5)
            ->get();

        $docproyectoIndi = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 6)
            ->get();

        $docproyectoResolucion = Assignment::where('project_type_id', $project_type->project_type_id)
            //  ->where('category_id', 4)
            ->where('document_id', 11)
            ->get();



        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile ? $uploadedFile->file_path : false;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles1 = [];
        foreach ($docproyectoNoExcluyentes as $item) {
            $uploadedFile1 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile1 ? $uploadedFile1->file_path : false;
            $uploadedFiles1[$item->document_id] = $documentExists;
        }

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles2 = [];
        foreach ($docproyectoCondominio as $item) {
            $uploadedFile2 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile2 ? $uploadedFile2->file_path : false;
            $uploadedFiles2[$item->document_id] = $documentExists;
        }

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles3 = [];
        foreach ($docproyectoIndi as $item) {
            $uploadedFile3 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile3 ? $uploadedFile3->file_path : false;
            $uploadedFiles3[$item->document_id] = $documentExists;
        }

        $uploadedFiles4 = [];
        foreach ($docproyectoResolucion as $item) {
            $uploadedFile4 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile4 ? $uploadedFile4->file_path : false;
            $uploadedFiles4[$item->document_id] = $documentExists;
        }

        // Obtener los documentos no excluyentes faltantes
        $missingDocuments = [];
        foreach ($docproyectoNoExcluyentes as $item) {
            if (!isset($uploadedFiles1[$item->document_id]) || !$uploadedFiles1[$item->document_id]) {
                $missingDocuments[] = $item->document->name;
            }
        }

        return view('admin.project.show', compact('project', 'docproyecto', 'history', 'postulantes', 'uploadedFiles', 'docproyectoNoExcluyentes', 'docproyectoCondominio', 'docproyectoIndi', 'uploadedFiles1', 'uploadedFiles2', 'uploadedFiles3', 'uploadedFiles4', 'missingDocuments'));
    }

    public function showDGJN(Project $project)
    {
        $this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 1)
            ->get();
        $docproyectoNoExcluyentes = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 4)
            ->get();

        $docproyectoCondominio = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 5)
            ->get();

        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile ? $uploadedFile->file_path : false;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles1 = [];
        foreach ($docproyectoNoExcluyentes as $item) {
            $uploadedFile1 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile1 ? $uploadedFile1->file_path : false;
            $uploadedFiles1[$item->document_id] = $documentExists;
        }

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles2 = [];
        foreach ($docproyectoCondominio as $item) {
            $uploadedFile2 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile2 ? $uploadedFile2->file_path : false;
            $uploadedFiles2[$item->document_id] = $documentExists;
        }
        // Obtener los documentos no excluyentes faltantes
        $missingDocuments = [];
        foreach ($docproyectoNoExcluyentes as $item) {
            if (!isset($uploadedFiles1[$item->document_id]) || !$uploadedFiles1[$item->document_id]) {
                $missingDocuments[] = $item->document->name;
            }
        }

        //return $history;

        return view('admin.project.DGJN.show', compact('project', 'docproyecto', 'history', 'postulantes', 'uploadedFiles', 'docproyectoNoExcluyentes', 'docproyectoCondominio', 'uploadedFiles1', 'uploadedFiles2', 'missingDocuments'));
    }

    public function showDGJNFALTANTE(Project $project)
    {
        // $this->authorize('admin.project.show', $project);
        //return "DOCUMENTO FALTANTE";
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $documentos = Documentsmissing::where('project_id', $id)->get();
        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles = [];
        foreach ($documentos as $item) {
            $uploadedFile = Documentsmissing::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            //return $uploadedFile;
            $documentExists = /*$uploadedFile &&*/ $uploadedFile  ? $uploadedFile->file_path : false;
            //return $documentExists;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        //return $history;

        return view('admin.project.DGJN.showFaltante', compact('project', 'history', 'postulantes', 'uploadedFiles', 'documentos'));
    }

    public function showFONAVIS(Project $project)
    {
        // $this->authorize('admin.project.show', $project);
        $id = $project->id;
        $stageId = $project->getestado ? $project->getestado->stage_id : null;
        $dependencia = optional(Auth::user()->rol_app)->dependency_id;

        // DGFO no puede acceder al proyecto en estado OBSERVADO DGJN
        if ($dependencia == 1 && $stageId == 4) {
            abort(403, 'DGFO no tiene autorización para acceder a proyectos en estado OBSERVADO DGJN.');
        }

        // Modificar esta línea para incluir los nuevos estados 4 y 6
        if ($stageId == 3 || $stageId == 4 || $stageId == 6 || $stageId == 13 || $stageId == 18) {
            // Aquí se obtiene el estado del proyecto con la relación a la imagen
            $proyectoEstado = ProjectStatus::with('imagen')->where('project_id', $id)
                ->where('stage_id', $stageId)
                ->get();
        } else {
            $proyectoEstado = collect();
        }

        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();

        return view('admin.project.FONAVIS.show', compact('project', 'postulantes', 'proyectoEstado'));
    }

    public function showVERDOCFONAVIS(Project $project)
    {
        $this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 1)
            ->get();
        $docproyectoNoExcluyentes = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 4)
            ->get();

        $docproyectoCondominio = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 5)
            ->get();

        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile ? $uploadedFile->file_path : false;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles1 = [];
        foreach ($docproyectoNoExcluyentes as $item) {
            $uploadedFile1 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile1 ? $uploadedFile1->file_path : false;
            $uploadedFiles1[$item->document_id] = $documentExists;
        }

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles2 = [];
        foreach ($docproyectoCondominio as $item) {
            $uploadedFile2 = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            $documentExists = $uploadedFile2 ? $uploadedFile2->file_path : false;
            $uploadedFiles2[$item->document_id] = $documentExists;
        }
        // Obtener los documentos no excluyentes faltantes
        $missingDocuments = [];
        foreach ($docproyectoNoExcluyentes as $item) {
            if (!isset($uploadedFiles1[$item->document_id]) || !$uploadedFiles1[$item->document_id]) {
                $missingDocuments[] = $item->document->name;
            }
        }

        //return $history;

        return view('admin.project.FONAVIS.showVerDocFonavis', compact('project', 'docproyecto', 'history', 'postulantes', 'uploadedFiles', 'docproyectoNoExcluyentes', 'docproyectoCondominio', 'uploadedFiles1', 'uploadedFiles2', 'missingDocuments'));
    }


    public function showFONAVISSOCIAL(Project $project)
    {
        // $this->authorize('admin.project.show', $project);
        $id = $project->id;
        $proyectoEstado = ProjectStatus::where('project_id', $id)->where('stage_id', 9)->get();
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();





        //return $history;

        return view('admin.project.FONAVIS.showSocial', compact('project', 'postulantes', 'proyectoEstado'));
    }

    public function showDGSO(Project $project, SHDMigrationService $migrationService)
    {
        //$this->authorize('admin.project.show', $project);

        // Optimización: Cargar relaciones del proyecto de una vez
        $project->load(['getCity', 'getState', 'getSat', 'getLand']);

        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();

        // Optimización: Cargar relaciones de postulantes y familiares de una vez
        $postulantes = ProjectHasPostulantes::where('project_id', $id)
            ->with(['getPostulante', 'getMembers.getPostulante'])
            ->get();

        if (config('app.dgso_planilla_calificacion_enabled')) {
            // Establecer califica='S' por defecto para postulantes sin calificar
            foreach ($postulantes as $php) {
                $p = $php->getPostulante;
                if ($p && $p->califica === null) {
                    $p->califica = 'S';
                    $p->save();
                }
            }
        }

        // Obtener IDs para cálculos en lote
        $postulanteIds = $postulantes->pluck('postulante_id')->toArray();

        // Pre-calculo optimizado
        $ingresosTotales = ProjectHasPostulantes::getIngresosBatch($postulanteIds);
        $otrosIngresos = ProjectHasPostulantes::getOtrosIngresosBatch($postulanteIds);
        $niveles = ProjectHasPostulantes::getNivelesBatch($postulanteIds);

        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 1)
            ->get();

        $history = ProjectStatus::where('project_id', $id)
            ->orderBy('created_at')
            ->get();

        // Optimización: Traer todos los documentos de una sola consulta
        $uploadedFiles = Documents::where('project_id', $id)
            ->whereIn('document_id', $docproyecto->pluck('document_id'))
            ->pluck('file_path', 'document_id')
            ->toArray();

        $planilla = null;
        if (config('app.dgso_planilla_calificacion_enabled')) {
            $email = Auth::user()->email ?? '';
            $username = strstr($email, '@', true) ?: 'PORTAL';
            $planilla = $migrationService->getOrRegisterPlanillaNumber($project, $username);
        }

        return view('admin.project.DGSO.show', compact(
            'project',
            'docproyecto',
            'history',
            'postulantes',
            'uploadedFiles',
            'ingresosTotales',
            'otrosIngresos',
            'niveles',
            'planilla'
        ));
    }

    public function finalizarCalificacion(Project $project, SHDMigrationService $migrationService)
    {
        abort_unless(config('app.dgso_planilla_calificacion_enabled'), 403, 'La planilla de calificación está deshabilitada.');

        if ($project->calificacion_finalizada) {
            return redirect('admin/projects/' . $project->id . '/showDGSO')
                ->with('status', 'La calificación ya está finalizada.');
        }

        $project->calificacion_finalizada = true;
        $project->shd_migrated = false;
        $project->save();

        // Obtener datos del usuario para SIG006
        $user = Auth::user();
        $email = $user->email;
        $username = strtoupper(explode('@', $email)[0]);
        $usuario = Usuario::where('UsuCod', $username)->first();
        $dependencia = $usuario ? $usuario->DepenCod : '';
        $nombreusuario = $usuario ? $usuario->UsuNombre : '';

        $messages = [];

        // Sincronizar califica a SIG006 (SQL Server)
        $sig006Result = $migrationService->syncCalificaSIG006($project, $username, $dependencia, $nombreusuario);
        $messages[] = "Estado de calificación sincronizado: {$sig006Result['processed']}/{$sig006Result['total']} registros.";

        // Actualizar datos locales en PostgreSQL
        $tipoterreno = Land::find($project->land_id);
        if ($tipoterreno) {
            $result = $migrationService->refreshPostgresData($project, $tipoterreno);
            $messages[] = "Datos locales actualizados: {$result['processed']}/{$result['total']} registros.";
            if ($result['errors'] > 0) {
                $messages[] = "Algunos registros no pudieron actualizarse.";
            }
        } else {
            $messages[] = 'No se encontró el tipo de terreno para actualizar los datos locales.';
        }

        return redirect('admin/projects/' . $project->id . '/showDGSO')
            ->with('success', 'Calificación finalizada. ' . implode(' ', $messages));
    }

    public function migrarSHD(Request $request, Project $project, SHDMigrationService $migrationService)
    {
        abort_unless(config('app.dgso_planilla_calificacion_enabled'), 403, 'La planilla de calificación está deshabilitada.');

        if (!$project->calificacion_finalizada) {
            return redirect('admin/projects/' . $project->id . '/showDGSO')
                ->with('error', 'Debe finalizar la calificación antes de migrar a SHD.');
        }

        $request->validate([
            'planilla' => 'required|string|max:50',
        ]);

        $expediente = ProjectHasExpediente::where('project_id', $project->id)->first();

        if (!$expediente) {
            return redirect('admin/projects/' . $project->id . '/showDGSO')
                ->with('error', 'No se encontró un expediente asociado al proyecto.');
        }

        $tipoterreno = Land::find($project->land_id);
        if (!$tipoterreno) {
            return redirect('admin/projects/' . $project->id . '/showDGSO')
                ->with('error', 'No se encontró el tipo de terreno asociado al proyecto.');
        }

        $email = Auth::user()->email;
        $username = strstr($email, '@', true);
        $perUser = strtoupper(substr($username, 0, 8));

        $result = $migrationService->migrate($project, $request->input('planilla'), $expediente->exp, $tipoterreno, $perUser);

        $details = $result['details'] ?? [];
        $msgBamper = isset($details['bamper']) ? "BAMPER: {$details['bamper']['processed']}/{$details['bamper']['total']}" : '';
        $msgSol = isset($details['solicitantes']) ? "SOLICITANTES: {$details['solicitantes']['processed']}/{$details['solicitantes']['total']}" : '';
        $msgShd = isset($details['shd']) ? "SHD: {$details['shd']['processed']}/{$details['shd']['total']}" : '';

        $detailMsg = "{$msgBamper} | {$msgSol} | {$msgShd}";

        if ($result['success']) {
            $project->shd_migrated = true;
            $project->save();

            return redirect('admin/projects/' . $project->id . '/showDGSO')
                ->with('success', "Migración completada exitosamente. {$detailMsg}");
        }

        return redirect('admin/projects/' . $project->id . '/showDGSO')
            ->with('warning', "Migración completada con errores. {$detailMsg}");
    }

    public function finalizadosDGSO(Request $request)
    {
        abort_unless(config('app.dgso_planilla_calificacion_enabled'), 403, 'La planilla de calificación está deshabilitada.');
        $user = Auth::user();
        $dependencyId = optional($user->rol_app)->dependency_id;

        if ($dependencyId != 3) {
            return redirect('admin/projects')->with('error', 'Acceso denegado. Esta vista es exclusiva para la dependencia DGSO.');
        }

        $query = Project::where('calificacion_finalizada', true)
            ->with(['getCity', 'getState', 'getSat', 'getLand']);

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('id', 'LIKE', "%{$search}%");
            });
        }

        $projects = $query->orderBy('updated_at', 'desc')->paginate(15);

        return view('admin.project.DGSO.finalizados', compact('projects'));
    }

    public function rehabilitarDGSO(Project $project)
    {
        abort_unless(config('app.dgso_planilla_calificacion_enabled'), 403, 'La planilla de calificación está deshabilitada.');
        $user = Auth::user();
        $dependencyId = optional($user->rol_app)->dependency_id;

        if ($dependencyId != 3) {
            return redirect('admin/projects')->with('error', 'Acceso denegado.');
        }

        $project->calificacion_finalizada = false;
        $project->shd_migrated = false;
        $project->save();

        return redirect()->back()->with('success', "El proyecto \"{$project->name}\" (ID: {$project->id}) ha sido habilitado nuevamente para edición y calificación en DGSO.");
    }

    public function rehabilitarMasivoDGSO(Request $request)
    {
        abort_unless(config('app.dgso_planilla_calificacion_enabled'), 403, 'La planilla de calificación está deshabilitada.');
        $user = Auth::user();
        $dependencyId = optional($user->rol_app)->dependency_id;

        if ($dependencyId != 3) {
            return redirect('admin/projects')->with('error', 'Acceso denegado.');
        }

        $projectIds = $request->input('project_ids', []);

        if (empty($projectIds)) {
            return redirect()->back()->with('warning', 'No seleccionó ningún proyecto para re-habilitar.');
        }

        Project::whereIn('id', $projectIds)->update([
            'calificacion_finalizada' => false,
            'shd_migrated' => false,
        ]);

        $count = count($projectIds);

        return redirect()->back()->with('success', "Se han re-habilitado {$count} proyecto(s) exitosamente para calificación en DGSO.");
    }

    public function showFONAVISTECNICO(Project $project)
    {
        //$this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->whereIn('category_id', [2])
            ->get();
        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            //return $uploadedFile;
            $documentExists = /*$uploadedFile &&*/ $uploadedFile  ? $uploadedFile->file_path : false;
            //return $documentExists;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        //return $history;

        return view('admin.project.FONAVIS.showFonavisTecnico', compact('project', 'docproyecto', 'history', 'postulantes', 'uploadedFiles'));
    }

    public function showFONAVISTECNICODOS(Project $project)
    {
        //$this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->whereIn('category_id', [3])
            ->get();
        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            //return $uploadedFile;
            $documentExists = /*$uploadedFile &&*/ $uploadedFile  ? $uploadedFile->file_path : false;
            //return $documentExists;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        //return $history;

        return view('admin.project.FONAVIS.showFonavisTecnicoDos', compact('project', 'docproyecto', 'history', 'postulantes', 'uploadedFiles'));
    }

    public function showDIGH(Project $project)
    {
        //$this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 2)
            ->get();
        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            //return $uploadedFile;
            $documentExists = /*$uploadedFile &&*/ $uploadedFile  ? $uploadedFile->file_path : false;
            //return $documentExists;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        $observations = DighObservation::where('project_id', $project->id)
            ->pluck('observation', 'document_id'); // [document_id => 'observación']

        //return $history;

        return view('admin.project.DIGH.showDIGH', compact('project', 'docproyecto', 'history', 'postulantes', 'uploadedFiles', 'observations'));
    }

    public function saveDIGHObservation(Request $request, Project $project)
    {
        $documentId = $request->input('document_id');
        $observationText = $request->input("observation.$documentId");

        $request->validate([
            "observation.$documentId" => 'required|string',
        ], [
            "observation.$documentId.required" => 'La observación no puede estar vacía.',
        ]);

        if (!$observationText) {
            return redirect()->back()
                ->withErrors(["observation.$documentId" => 'La observación no puede estar vacía.'])
                ->withInput();
        }

        DighObservation::updateOrCreate(
            ['project_id' => $project->id, 'document_id' => $documentId],
            ['observation' => $observationText, 'origen' => 1]
        );

        // Verificar si ya existe un estado 14 para este proyecto
        $hasStage14 = ProjectStatus::where('project_id', $project->id)
            ->where('stage_id', 14)
            ->exists();

        if (!$hasStage14) {
            app(ProjectStatusRecorder::class)->createUnlessConsecutive([
                'project_id' => $project->id,
                'stage_id' => 14,
                'user_id' => auth()->id(),
                'record' => 'OBSERVACION DIGH'
            ]);
        }

        return redirect()->back()->with("success_{$documentId}", 'Observación guardada.');
    }


    public function saveDSGOObservation(Request $request, Project $project)
    {
        $documentId = $request->input('document_id');
        $observationText = $request->input("observation.$documentId");

        $request->validate([
            "observation.$documentId" => 'required|string',
        ], [
            "observation.$documentId.required" => 'La observación no puede estar vacía.',
        ]);

        if (!$observationText) {
            return redirect()->back()
                ->withErrors(["observation.$documentId" => 'La observación no puede estar vacía.'])
                ->withInput();
        }

        DighObservation::updateOrCreate(
            ['project_id' => $project->id, 'document_id' => $documentId],
            ['observation' => $observationText, 'origen' => 3]
        );

        $hasStage17 = ProjectStatus::where('project_id', $project->id)
            ->where('stage_id', 17)
            ->exists();

        if (!$hasStage17) {
            app(ProjectStatusRecorder::class)->createUnlessConsecutive([
                'project_id' => $project->id,
                'stage_id' => 17,
                'user_id' => auth()->id(),
                'record' => 'OBSERVACION DSGO'
            ]);
        }

        return redirect()->back()->with("success_{$documentId}", 'Observación guardada.');
    }



    // public function showDSGO(Project $project)
    // {
    //    //$this->authorize('admin.project.show', $project);
    //    $id=$project->id;
    //    $project_type= Land_project::where('land_id',$project->land_id)->first();
    //    $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
    //    $docproyecto = Assignment::where('project_type_id',$project_type->project_type_id)
    //    ->where('category_id',3)
    //    ->get();
    //    $history = ProjectStatus::where('project_id',$project['id'])
    //                ->orderBy('created_at')
    //                ->get();

    //                // Verificar si se ha cargado un archivo para cada elemento
    //    $uploadedFiles = [];
    //    foreach ($docproyecto as $item) {
    //        $uploadedFile = Documents::where('project_id', $project->id)
    //            ->where('document_id', $item->document_id)
    //            ->first();
    //        //return $uploadedFile;
    //        $documentExists = /*$uploadedFile &&*/ $uploadedFile  ? $uploadedFile->file_path : false;
    //        //return $documentExists;
    //        $uploadedFiles[$item->document_id] = $documentExists;
    //    }

    //    //return $history;

    //    return view('admin.project.DSGO.show', compact('project', 'docproyecto','history', 'postulantes','uploadedFiles'));
    // }


    public function showDSGO(Project $project)
    {
        //$this->authorize('admin.project.show', $project);
        $id = $project->id;

        // Obtener tipo de proyecto
        $project_type = Land_project::where('land_id', $project->land_id)->first();

        // Postulantes del proyecto
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();

        // Documentos del proyecto
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 2)
            ->get();

        // Historial del proyecto
        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Verificar si se ha cargado un archivo para cada documento
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();

            $uploadedFiles[$item->document_id] = $uploadedFile ? $uploadedFile->file_path : false;
        }

        // 🔹 SOLO observaciones con origen = 2
        $observations = DighObservation::where('project_id', $project->id)
            ->where('origen', 4)
            ->pluck('observation', 'document_id'); // [document_id => 'observación']

        return view('admin.project.DSGO.show', compact(
            'project',
            'docproyecto',
            'history',
            'postulantes',
            'uploadedFiles',
            'observations'
        ));
    }





    public function showFONAVISADJ(Project $project)
    {
        //$this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();
        $docproyecto = Assignment::where('project_type_id', $project_type->project_type_id)
            ->where('category_id', 3)
            ->get();
        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Verificar si se ha cargado un archivo para cada elemento
        $uploadedFiles = [];
        foreach ($docproyecto as $item) {
            $uploadedFile = Documents::where('project_id', $project->id)
                ->where('document_id', $item->document_id)
                ->first();
            //return $uploadedFile;
            $documentExists = /*$uploadedFile &&*/ $uploadedFile  ? $uploadedFile->file_path : false;
            //return $documentExists;
            $uploadedFiles[$item->document_id] = $documentExists;
        }

        //return $history;

        return view('admin.project.FONAVIS.showFonavisAdj', compact('project', 'docproyecto', 'history', 'postulantes', 'uploadedFiles'));
    }


    public function transition(Project $project)
    {
        $estado = $project->getEstado ? $project->getEstado->getStage->id : null;
        $user = Auth::user()->id;
        $dependencia = optional(Auth::user()->rol_app)->dependency_id;
        $email = Auth::user()->email;

        // DGFO no puede actuar sobre el estado OBSERVADO DGJN
        if ($dependencia == 1 && $estado == 4) {
            abort(403, 'DGFO no tiene autorización para actuar sobre proyectos en estado OBSERVADO DGJN.');
        }

        // DGSO solo puede cambiar de estado en proyectos en estado GRUPO FAMILIAR ENVIADO (8)
        if ($dependencia == 3 && $estado != 8) {
            abort(403, 'DGSO solo tiene autorización para cambiar el estado de proyectos en estado GRUPO FAMILIAR ENVIADO.');
        }

        if (config('app.dgso_planilla_calificacion_enabled') && $estado == 8 && (!$project->calificacion_finalizada || !$project->shd_migrated)) {
            return redirect('admin/projects/' . $project->id . '/showDGSO')
                ->with('error', 'Debe finalizar la calificación y migrar a SHD antes de cambiar de estado.');
        }

        // DGTI (dependencia 7) tiene todas las etapas a su disposición en cualquier momento
        if ($dependencia == 7) {
            $stages = Stage::orderBy('id')->get();
        } else {
            $countEstado1 = ProjectStatusF::where('project_id', $project->id)
                ->where('stage_id', 1)
                ->count();

            $masDeUnEstado1 = $countEstado1 > 1;
            $stages = collect();

            switch ($estado) {
                case 1:
                    if ($masDeUnEstado1) {
                        $stages = Stage::whereNotIn('id', [1, 3, 4, 5, 6, 8, 9, 10, 11, 13, 14, 15, 17, 18, 19, 21])->get();
                    } else {
                        $stages = Stage::whereIn('id', [2])->get();
                    }
                    break;
                case 2:
                    // Lógica específica para el estado 2
                    $stages = Stage::whereIn('id', [3, 4, 6, 21])->get();
                    break;
                case 3:
                    // Lógica específica para el estado 3
                    $stages = Stage::whereIn('id', [2, 7])->get();
                    break;
                case 4:
                    // Lógica específica para el estado 3
                    $stages = Stage::whereIn('id', [3, 21])->get();
                    break;
                case 5:
                    // Lógica específica para el estado 5
                    $stages = Stage::whereIn('id', [3, 4, 6])->get();
                    break;

                case 6:
                    // Lógica específica para el estado 6
                    $stages = Stage::whereIn('id', [3, 4])->get();
                    break;

                case 8:
                    // Lógica específica para el estado 8
                    $stages = Stage::whereIn('id', [2, 9])->get();
                    break;
                case 9:
                    // Lógica específica para el estado 9
                    $stages = Stage::whereIn('id', [10])->get();
                    break;
                case 11:
                    // Lógica específica para el estado 11
                    if ($dependencia == 1) {
                        $stages = Stage::whereIn('id', [12])->get();
                        break;
                    }

                    if ($dependencia == 5) {
                        $stages = Stage::whereIn('id', [19])->get();
                        break;
                    }

                    $stages = Stage::whereIn('id', [13])->get();
                    break;
                case 12:
                    // Lógica específica para el estado 12
                    $stages = Stage::whereIn('id', [13, 14, 15])->get();
                    break;
                case 13:
                    // Lógica específica para el estado 13
                    $stages = Stage::whereIn('id', [16])->get();
                    break;
                case 16:
                    // Lógica específica para el estado 16
                    $stages = Stage::whereIn('id', [18, 19, 21])->get();
                    break;
                case 17:
                    // Lógica específica para el estado 17
                    $stages = Stage::whereIn('id', [18])->get();
                    break;
                case 21:
                    // Lógica específica para el estado 17
                    $stages = Stage::whereIn('id', [22])->get();
                    break;
            }
        }

        $mensaje = 'Este cambio de estado quedara registrado en el historial del Proyecto';

        return view('admin.project.transition', compact('project', 'user', 'mensaje', 'stages', 'email', 'estado', 'dependencia'));
    }

    public function transitionEliminar(Project $project)
    {
        if ($project->getEstados()->count() > 1) {
            return redirect()->to(url('admin/projects/' . $project->id . '/show'))
                ->with('error', 'El proyecto ya tiene más de un registro de estados. No se puede volver a Pendiente; debe utilizar la opción DEVOLUCIÓN SAT.');
        }

        $user = Auth::user()->id;
        $email = Auth::user()->email;
        $stages = $project->getEstado ? Stage::where('id', '!=', $project->getEstado->getStage->id)->get() : collect();

        $mensaje = 'Este cambio de estado quedara registrado en el historial del Proyecto';

        return view('admin.project.transitionEliminar', compact('project', 'user', 'mensaje', 'stages', 'email'));
    }

    public function notificar(Project $project)
    {
        $project->getEstado->getStage->id;
        $estado = $project->getEstado->getStage->id;
        $user = Auth::user()->id;
        $email = Auth::user()->email;
        // $stages = Stage::where('id','!=',$project->getEstado->getStage->id)->get();

        $mensaje = 'Esta notificacion quedara registrada en el historial del Proyecto';

        return view('admin.project.notificar', compact('project', 'user', 'mensaje', 'email', 'estado'));
    }

    public function historial($id)
    {
        $project = Project::findOrFail($id);

        $rawHistory = ProjectStatusF::where('project_id', $project->id)
            ->orderBy('created_at')
            ->with('imagen')
            ->get();

        // Filtrar duplicados consecutivos causados por doble clic / internet lento
        $history = collect();
        $previous = null;
        foreach ($rawHistory as $item) {
            if ($previous && $item->imagen->isEmpty() && $previous->stage_id == $item->stage_id && $previous->record == $item->record) {
                if ($item->created_at && $previous->created_at && $item->created_at->diffInMinutes($previous->created_at) <= 5) {
                    continue;
                }
            }
            $history->push($item);
            $previous = $item;
        }

        // Preload de usuarios y auditorías para resolución rápida y precisa
        $userIds = $history->pluck('user_id')->filter()->unique();
        $adminUsers = \App\Models\AdminUser::withTrashed()->whereIn('id', $userIds)->get()->keyBy('id');
        $satUsers = \App\Models\User::withTrashed()->whereIn('id', $userIds)->get()->keyBy('id');

        $statusIds = $history->pluck('id');
        $audits = \OwenIt\Auditing\Models\Audit::whereIn('auditable_type', ['App\Models\ProjectStatus', 'App\Models\ProjectStatusF'])
            ->whereIn('auditable_id', $statusIds)
            ->get()
            ->keyBy('auditable_id');

        $history = $history->map(function ($item) use ($project, $adminUsers, $satUsers, $audits) {
            $resolved = ProjectStatusF::resolveStatusUser($item, $project, $adminUsers, $satUsers, $audits);
            $item->display_name = $resolved['name'];
            $item->tipo_usuario = $resolved['role'];
            $item->nombre_usuario = $resolved['display'];
            return $item;
        });

        // Agregar estado inicial PENDIENTE arriba utilizando la fecha de creación en la tabla projects
        $creatorName = null;
        $creatorRole = null;

        $creationAudit = \OwenIt\Auditing\Models\Audit::where('auditable_type', Project::class)
            ->where('auditable_id', $project->id)
            ->where('event', 'created')
            ->orderBy('id', 'asc')
            ->first();

        if ($creationAudit && $creationAudit->user_id) {
            if ($creationAudit->user_type === \App\Models\AdminUser::class) {
                $creator = \App\Models\AdminUser::withTrashed()->find($creationAudit->user_id);
                if ($creator) {
                    $creatorName = trim($creator->first_name . ' ' . $creator->last_name) ?: $creator->email;
                    $creatorRole = 'MUVH';
                }
            } elseif ($creationAudit->user_type === \App\Models\User::class) {
                $creator = \App\Models\User::withTrashed()->find($creationAudit->user_id);
                if ($creator) {
                    $creatorName = $creator->name ?: $creator->email;
                    $creatorRole = 'SAT';
                }
            }
        }

        if (!$creatorName) {
            $satName = $project->getSat ? trim($this->fixUtf8($project->getSat->NucNomSat)) : '';
            if (!empty($satName)) {
                $creatorName = $satName;
                $creatorRole = 'SAT';
            } else {
                $satUser = $project->sat_id
                    ? \App\Models\User::withTrashed()->where('sat_ruc', $project->sat_id)->first()
                    : null;
                if ($satUser) {
                    $creatorName = $satUser->name ?: $satUser->email;
                    $creatorRole = 'SAT';
                } else {
                    $creatorName = 'Sistema';
                    $creatorRole = 'Sistema';
                }
            }
        }

        $pendienteEntry = (object) [
            'getStage' => (object) ['name' => 'PENDIENTE'],
            'created_at' => $project->created_at,
            'display_name' => $creatorName,
            'tipo_usuario' => $creatorRole,
            'nombre_usuario' => $creatorRole && $creatorRole !== 'Sistema'
                ? $creatorName . ' (' . $creatorRole . ')'
                : $creatorName,
            'record' => 'Proyecto creado',
            'imagen' => collect(),
        ];

        $history->prepend($pendienteEntry);

        $title = "HISTORIAL";

        return view('admin.project.historial', compact('title', 'history', 'project'));
    }


    /**
     * Show the form for editing the specified resource.
     *
     * @param Project $project
     * @throws AuthorizationException
     * @return Factory|View
     */
    public function edit(Project $project)
    {
        $this->authorize('admin.project.edit', $project);

        $sat = Sat::whereNotNull('NucRuc')
            ->where('NucEst', '=', 'H')
            ->select('NucNomSat', DB::raw('LTRIM(RTRIM(NucCod)) as NucCod'), 'NucCont')
            ->get();



        $modalidad = Modality::all();
        $tierra = Land::all();
        $tipologias = Typology::all();

        $dep = [18, 19, 20, 21, 999];

        // Solo departamentos, sin localidades
        $departamentos = Departamento::whereNotIn('DptoId', $dep)
            ->orderBy('DptoNom', 'asc')
            ->get();

        return view('admin.project.edit', [
            'project' => $project,
            'sat' => $sat,
            'modalidad' => $modalidad,
            'tierra' => $tierra,
            'tipologias' => $tipologias,
            'departamentos' => $departamentos,
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param UpdateProject $request
     * @param Project $project
     * @return array|RedirectResponse|Redirector
     */
    public function update(UpdateProject $request, Project $project)
    {
        // Sanitize input
        $sanitized = $request->getSanitized();

        // Reemplazar sat_id con el código real
        $sanitized['sat_id'] = $request->getSatId();
        $sanitized['modalidad_id'] = $request->getModalidadId();
        $sanitized['land_id'] = $request->getLandId();
        $sanitized['typology_id'] = $request->getTypologyId();

        // Agregar state_id y city_id igual que los anteriores
        $sanitized['state_id'] = $request->getStateId();
        $sanitized['city_id'] = $request->getCityId();

        // Update changed values Project
        $project->update($sanitized);

        if ($request->ajax()) {
            return [
                'redirect' => url('admin/projects'),
                'message' => trans('brackets/admin-ui::admin.operation.succeeded'),
            ];
        }

        return redirect('admin/projects');
    }

    function descargarDocumento($project, $document_id, $file_name)
    {
        //dd($project, $document_id, $file_name);
        //Esto es para descargar del disco remoto
        // return Storage::disk('remote')->download('uploads/' . $project . "/faltantes/" . $document_id . "/" . $file_name);
        return response()->download(storage_path('app/uploads/' . $project . "/faltantes/" . $document_id . "/" . $file_name));

        //Esto es para descargar del disco local
        // return Storage::disk('local')->download('uploads/' . $project . "/" . $document_id . "/" . $file_name);

        //return Storage::disk('remote')->download('uploads/1945/1/17082872871374512236.pdf');
        //Storage::disk('remote')->download('uploads/1945/1/17082872871374512236.pdf');
        /*$file = Storage::disk('remote')->get($file_name);
        //return Storage::disk('remote')->download($file_name);
        return (new Response($file, 200))
            ->header('Content-Type', '*');*/
    }

    function downloadFile($project, $document_id, $file_name)
    {
        // return "Bajar archivos";
        //Esto es para descargar del disco remoto
        // return Storage::disk('remote')->download('uploads/' . $project . "/" . $document_id . "/" . $file_name);
        return response()->download(storage_path('app/uploads/' . $project . "/" . $document_id . "/" . $file_name));

        //Esto es para descargar del disco local
        // return Storage::disk('local')->download('uploads/' . $project . "/" . $document_id . "/" . $file_name);

        //return Storage::disk('remote')->download('uploads/1945/1/17082872871374512236.pdf');
        //Storage::disk('remote')->download('uploads/1945/1/17082872871374512236.pdf');
        /*$file = Storage::disk('remote')->get($file_name);
        //return Storage::disk('remote')->download($file_name);
        return (new Response($file, 200))
            ->header('Content-Type', '*');*/
    }

    function viewFileDoc($project, $document_id, $file_name)
    {
        // Usa 'response' para intentar abrir en el navegador en lugar de forzar descarga
        return response()->file(storage_path('app/uploads/' . $project . "/" . $document_id . "/" . $file_name));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param DestroyProject $request
     * @param Project $project
     * @throws Exception
     * @return ResponseFactory|RedirectResponse|Response
     */
    public function destroy(DestroyProject $request, Project $project)
    {
        $project->delete();

        if ($request->ajax()) {
            return response(['message' => trans('brackets/admin-ui::admin.operation.succeeded')]);
        }

        return redirect()->back();
    }

    /**
     * Remove the specified resources from storage.
     *
     * @param BulkDestroyProject $request
     * @throws Exception
     * @return Response|bool
     */
    public function bulkDestroy(BulkDestroyProject $request): Response
    {
        DB::transaction(static function () use ($request) {
            collect($request->data['ids'])
                ->chunk(1000)
                ->each(static function ($bulkChunk) {
                    Project::whereIn('id', $bulkChunk)->delete();

                    // TODO your code goes here
                });
        });

        return response(['message' => trans('brackets/admin-ui::admin.operation.succeeded')]);
    }

    public function project($id)
    {
        $project = Project::with([
            'getState',
            'getModality',
            'getCity',
            'getLand',
            'getTypology',
            'getEstado.getStage',
            'getSat',
        ])->findOrFail($id);

        if (!$project) {
            return view('admin.project.project', [
                'project' => null,
                'projectNotFound' => true,
                'title' => 'Proyecto no encontrado',
                'tipoproy' => null,
                'postulantes' => collect(),
                'postulantesData' => collect(),
            ]);
        }

        // Query optimizada con eager loading
        $postulantes = ProjectHasPostulantes::where('project_id', $id)
            ->with([
                'getPostulante:id,first_name,last_name,cedula,birthdate,ingreso',
            ])
            ->get();

        // Preparar datos precalculados para la vista
        $postulantesData = $postulantes->map(function ($post) {
            $postulante = $post->getPostulante;

            if (!$postulante) {
                return null;
            }

            $ingreso = $postulante->ingreso ?? 0;
            $edad = $postulante->birthdate
                ? \Carbon\Carbon::parse($postulante->birthdate)->age
                : 0;

            return [
                'id' => $postulante->id,
                'first_name' => $postulante->first_name ?? '',
                'last_name' => $postulante->last_name ?? '',
                'cedula' => $postulante->cedula ?? '',
                'edad' => $edad,
                'ingreso' => $ingreso,
                'nivel' => ProjectHasPostulantes::calcularNivel($ingreso),
            ];
        })->filter(); // Eliminar nulls

        $title = "Resumen Proyecto " . ($project->name ?? 'SIN NOMBRE');
        $tipoproy = Land_project::where('land_id', $project->land_id)->first();

        return view('admin.project.project', compact(
            'project',
            'title',
            'tipoproy',
            'postulantes',
            'postulantesData'
        ))->with('projectNotFound', false);
    }

    public function crearmiembro(Request $request, $project, $postulante)
    {
        abort_unless(config('app.dgso_planilla_calificacion_enabled'), 403, 'La planilla de calificación está deshabilitada.');

        // return $request;
        // Obtener el estado del proyecto
        $proyectoEstado = ProjectStatus::where('project_id', $project)->latest()->first();
        // $ultimoEstado = $proyectoEstado->stage_id ?? null;

        // Validar la cédula
        if (!$request->filled('cedula')) {
            return redirect()->back()->with('error', 'Ingrese Cédula');
        }

        $cedula = $request->input('cedula');

        // Verifica restricciones generales
        if ($msg = $this->verificarRestriccionesGenerales($cedula)) {
            return redirect()->back()->with('status', $msg);
        }

        // Consulta datos desde el SII
        $datosPersona = $this->obtenerDatosPersona($cedula);
        if (isset($datosPersona['error'])) {
            return redirect()->back()->with('status', $datosPersona['error']);
        }

        // Extraer variables individuales
        $nombre = $datosPersona['nombre'] ?? '';
        $apellido = $datosPersona['apellido'] ?? '';
        $fecha = $datosPersona['fecha'] ?? '';
        $sexo = $datosPersona['sexo'] ?? '';
        $nac = $datosPersona['nac'] ?? '';
        $est = $datosPersona['est'] ?? '';

        $title = "Agregar Miembro Familiar";
        $project_id = Project::find($project);
        $nroexp = $cedula;

        $par = [1, 8];
        $parentesco = Parentesco::whereIn('id', $par)->orderBy('name', 'asc')->get();
        // if ($ultimoEstado === null) {
        //     $parentesco = Parentesco::whereIn('id', $par)->orderBy('name', 'asc')->get();
        // } else {
        //     $parentesco = Parentesco::all();
        // }

        $discapacdad = Discapacidad::all();
        $idpostulante = $postulante;

        return view('admin.postulante.ficha.createmiembro', compact(
            'nroexp',
            'cedula',
            'nombre',
            'apellido',
            'fecha',
            'sexo',
            'nac',
            'est',
            'title',
            'project_id',
            'discapacdad',
            'parentesco',
            'idpostulante'
        ));
    }

    public function crearmiembroNoCge(Request $request, $project, $postulante)
    {
        abort_unless(config('app.dgso_planilla_calificacion_enabled'), 403, 'La planilla de calificación está deshabilitada.');

        // return $request;
        // Obtener el estado del proyecto
        $proyectoEstado = ProjectStatus::where('project_id', $project)->latest()->first();
        // $ultimoEstado = $proyectoEstado->stage_id ?? null;

        // Validar la cédula
        if (!$request->filled('cedula')) {
            return redirect()->back()->with('error', 'Ingrese Cédula');
        }

        $cedula = $request->input('cedula');

        // Verifica restricciones generales
        if ($msg = $this->verificarRestriccionesGenerales($cedula)) {
            return redirect()->back()->with('status', $msg);
        }

        // Consulta datos desde el SII
        $datosPersona = $this->obtenerDatosPersona($cedula);
        if (isset($datosPersona['error'])) {
            return redirect()->back()->with('status', $datosPersona['error']);
        }

        // Extraer variables individuales
        $nombre = $datosPersona['nombre'] ?? '';
        $apellido = $datosPersona['apellido'] ?? '';
        $fecha = $datosPersona['fecha'] ?? '';
        $sexo = $datosPersona['sexo'] ?? '';
        $nac = $datosPersona['nac'] ?? '';
        $est = $datosPersona['est'] ?? '';

        $title = "Agregar Miembro Familiar";
        $project_id = Project::find($project);
        $nroexp = $cedula;

        $par = [1, 8];
        $parentesco = Parentesco::whereNotIn('id', $par)->orderBy('name', 'asc')->get();
        // if ($ultimoEstado === null) {
        //     $parentesco = Parentesco::whereIn('id', $par)->orderBy('name', 'asc')->get();
        // } else {
        //     $parentesco = Parentesco::all();
        // }

        $discapacdad = Discapacidad::all();
        $idpostulante = $postulante;

        return view('admin.postulante.ficha.createmiembro', compact(
            'nroexp',
            'cedula',
            'nombre',
            'apellido',
            'fecha',
            'sexo',
            'nac',
            'est',
            'title',
            'project_id',
            'discapacdad',
            'parentesco',
            'idpostulante'
        ));
    }

    private function verificarRestriccionesGenerales($cedula)
    {
        // Verificar si existe un expediente
        $expediente = SIG005::where('NroExpPer', $cedula)
            ->where('TexCod', 118)
            ->orderBy('NroExp', 'desc')
            ->first();
        if ($expediente) {
            // Verificar que el archivo esté en estado C o H
            $archivo = SIG006::where('NroExp', $expediente->NroExp)
                ->whereIn('DEExpEst', ['C', 'H'])
                ->first();


            if (!$archivo) {
                return 'Ya existe expendiente de FICHA DE PRE-INSCRIPCION FONAVIS-SVS!!!.';
            }
        }

        // Evaluar todas las restricciones, se haya pasado o no la condición de expediente
        if (Postulante::where('cedula', $cedula)->exists()) {
            return 'Ya existe el postulante!';
        }
        // $shmcer=SHMCER::where('CerPosCod', $cedula)->whereNotIn('CerEst', [2, 7, 8, 12])->exists();
        // dd($shmcer);
        if (SHMCER::where('CerPosCod', $cedula)->whereNotIn('CerEst', [2, 7, 8, 12])->exists()) {
            return 'Ya cuenta con certificado de Subsidio como Titular!';
        }
        // $shmcerCge=SHMCER::where('CerCoCI', $cedula)->whereNotIn('CerEst', [2, 7, 8, 12])->exists();
        // dd($shmcerCge);
        if (SHMCER::where('CerCoCI', $cedula)->whereNotIn('CerEst', [2, 7, 8, 12])->exists()) {
            return 'Ya cuenta con certificado de Subsidio como Conyuge!';
        }
        // $prmcli=PRMCLI::where('PerCod', $cedula)->where('PylCod', '!=', 'P.F.')->exists();
        // dd($prmcli);
        if (PRMCLI::where('PerCod', $cedula)->where('PylCod', '!=', 'P.F.')->exists()) {
            return 'Ya cuenta con Beneficios en la Institución!';
        }

        // $ivmsol=IVMSOL::where('SolPerCod', $cedula)->where('SolEtapa', 'B')->exists();
        // dd($ivmsol);
        if (IVMSOL::where('SolPerCod', $cedula)->where('SolEtapa', 'B')->exists()) {
            return 'Ya es Beneficiario Final!';
        }

        // $solicitante = IVMSOL::where('SolPerCge', $cedula)->first();
        // if ($solicitante) {
        //     $carterasol = PRMCLI::where('PerCod', trim($solicitante->SolPerCod))
        //         ->where('PylCod', '!=', 'P.F.')
        //         ->exists();

        //     if ($carterasol) {
        //         return 'Ya cuenta con Beneficios en la Institución como Conyuge!';
        //     }
        // }

        // $ivmsolcge = IVMSOL::where('SolPerCge', $cedula)->first();
        // // dd($ivmsolcge);
        // if ($ivmsolcge) {
        //         return 'Ya cuenta con Beneficios en la Institución como Conyuge!';
        // }

        if (IVMSOL::where('SolPerCge', $cedula)->where('SolEtapa', 'B')->exists()) {
            return 'Ya cuenta con Beneficios en la Institución como Conyuge!';
        }


        return null; // Alta permitida
    }

    private function obtenerDatosPersona($cedula)
    {
        return app(\App\Services\SiiPersonaService::class)->obtenerDatosPersona((string) $cedula);
    }

    public function showpostulantes($id, $idpostulante)
    {
        // return "Postulantes lado ADM Show";
        $postulante = Postulante::find($idpostulante);
        $project = Project::find($id);
        $title = "Resumen Postulante ";
        //dd($project);
        $tipoproy = Land_project::where('land_id', $project->land_id)->first();
        // $documentos = PostulantesDocuments::where('postulante_id',$idpostulante)->get();
        // $docproyecto = Assignment::where('project_type_id',$tipoproy->project_type_id)
        // ->whereNotIn('document_id', $documentos->pluck('document_id'))
        // ->where('category_id',2)
        // ->get();
        $miembros = PostulanteHasBeneficiary::where('postulante_id', $postulante->id)->get();
        //$docproyecto = $docproyecto->whereNotIn('document_id', $documentos->pluck('document_id'));
        return view('admin.postulante.show', compact('title', 'project', 'miembros', 'postulante'));
    }

    public function legajo(Project $project)
    {
        $this->authorize('admin.project.show', $project);
        $id = $project->id;
        $project_type = Land_project::where('land_id', $project->land_id)->first();
        $postulantes = ProjectHasPostulantes::where('project_id', $id)->get();

        // Obtener todos los documentos asignados al tipo de proyecto
        $assignments = Assignment::with(['document', 'category'])
            ->where('project_type_id', $project_type->project_type_id)
            ->get();

        // Agrupar por nombre de categoría
        // Ordenamos las categorías si es necesario, por defecto por orden de aparición o nombre
        $groupedAssignments = $assignments->groupBy(function ($item) {
            return $item->category ? $item->category->name : 'Otros';
        })->sortKeys();

        // Obtener archivos subidos (Documents)
        // Mapeamos por document_id para acceso rápido
        $uploadedDocs = Documents::where('project_id', $id)
            ->get()
            ->keyBy('document_id');

        // Helper simplificado en array (ya no funcion closure) o simplemente usaremos $uploadedDocs en la vista
        // Enviamos $uploadedDocs directamente.

        $history = ProjectStatus::where('project_id', $project['id'])
            ->orderBy('created_at')
            ->get();

        // Datos de 'showFonavis' (Dictámenes y Resoluciones)
        // Se muestran todos los estados que tengan imagenes/documentos
        $proyectoEstado = ProjectStatus::with('imagen')->where('project_id', $id)
            ->get();

        return view('admin.project.legajo', compact(
            'project',
            'groupedAssignments',
            'uploadedDocs',
            'history',
            'postulantes',
            'proyectoEstado'
        ));
    }

    public function descargarLegajo(Project $project)
    {
        $zipFileName = 'legajo_proyecto_' . $project->id . '.zip';
        $directory = storage_path('app/uploads');

        if (!file_exists($directory)) {
            mkdir($directory, 0755, true);
        }

        $zipFilePath = $directory . '/' . $zipFileName;

        $zip = new ZipArchive;
        $res = $zip->open($zipFilePath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($res !== TRUE) {
            return redirect()->back()->with('error', 'No se pudo crear el archivo ZIP.');
        }

        /*
        |--------------------------------------------------------------------------
        | 1) DOCUMENTOS (storage/app/uploads/{project_id}/{document_id}/...)
        |--------------------------------------------------------------------------
        */

        $documents = Documents::where('project_id', $project->id)->get();
        $baseProjectFolder = storage_path("app/uploads/{$project->id}");

        if (!is_dir($baseProjectFolder)) {
            Log::warning("descargarLegajo: carpeta del proyecto no existe: {$baseProjectFolder}");
        } else {

            foreach ($documents as $doc) {

                // Crear slug del título (nombre de la carpeta)
                $safeTitle = preg_replace('/[^A-Za-z0-9_\-]/', '_', strtoupper($doc->title));
                $folderName = "{$doc->document_id}-{$safeTitle}";

                // Primera opción: document_id
                $docFolder = $baseProjectFolder . '/' . $doc->document_id;

                // Alternativa: id del documento
                if (!is_dir($docFolder)) {
                    $altDocFolder = $baseProjectFolder . '/' . $doc->id;

                    if (is_dir($altDocFolder)) {
                        $docFolder = $altDocFolder;
                    } else {
                        Log::warning("descargarLegajo: no existe carpeta para doc={$doc->document_id} ni id={$doc->id}");
                        continue;
                    }
                }

                // Recorrer recursivamente la carpeta y agregar al ZIP
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($docFolder, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::LEAVES_ONLY
                );

                foreach ($iterator as $file) {
                    if ($file->isFile()) {

                        $filePath = $file->getRealPath();
                        $relative = substr($filePath, strlen($docFolder) + 1);

                        // Documentos/{documento-nombre}/archivo.pdf
                        $zip->addFile(
                            $filePath,
                            'Documentos/' . $folderName . '/' . $relative
                        );
                    }
                }
            }
        }


        /*
        |--------------------------------------------------------------------------
        | 2) DICTÁMENES / RESOLUCIONES (Spatie Media Library)
        |--------------------------------------------------------------------------
        */

        $statuses = ProjectStatus::with('media')
            ->where('project_id', $project->id)
            ->get();

        foreach ($statuses as $status) {

            $stageName = $status->getStage ? $status->getStage->name : 'Estado_' . $status->stage_id;
            $stageName = preg_replace('/[^A-Za-z0-9_\-]/', '_', $stageName);

            foreach ($status->getMedia('gallery') as $media) {

                $path = $media->getPath();

                if (file_exists($path)) {
                    $zip->addFile(
                        $path,
                        'Dictamenes_Resoluciones/' . $stageName . '/' . $media->file_name
                    );
                } else {
                    Log::warning("descargarLegajo: archivo de media no encontrado: {$path}");
                }
            }
        }

        // Cerrar ZIP
        $zip->close();

        if (!file_exists($zipFilePath)) {
            return redirect()->back()->with('error', 'No se pudo generar el archivo ZIP.');
        }

        return response()->download($zipFilePath)->deleteFileAfterSend(true);
    }
}
