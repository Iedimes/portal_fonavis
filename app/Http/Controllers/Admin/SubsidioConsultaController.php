<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectHasPostulantes;
use App\Models\Sat;
use App\Models\SHMCER;
use App\Models\Stage;
use App\Traits\CleansUtf8Encoding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubsidioConsultaController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            if ((int) optional(optional(Auth::user())->rol_app)->dependency_id !== 7) {
                abort(403, 'Acceso denegado. Esta sección es exclusiva para la dependencia DGTI.');
            }

            return $next($request);
        });
    }
    /**
     * Descripciones oficiales de los estados de subsidio (CerEst) en SHMCER.
     */
    public const CER_EST_LABELS = [
        1  => 'Emitido Vigente',
        2  => 'Vencido',
        3  => 'Efectivizado',
        4  => 'Entregado',
        5  => 'Pendiente de Entrega',
        6  => 'Rectificado',
        7  => 'Anulado',
        8  => 'Renuncia',
        9  => 'Prorrogado',
        10 => 'Sustituído',
    ];

    /**
     * Estados no vigentes / no bloqueantes en el sistema (Vencido, Anulado, Renuncia, 12).
     */
    public const CER_EST_INACTIVOS = [2, 7, 8, 12];

    /**
     * Retorna la etiqueta y clase visual para un código CerEst.
     */
    public static function getCerEstInfo(?int $cerEst): array
    {
        if ($cerEst === null) {
            return [
                'label' => 'Sin Estado',
                'badge_class' => 'badge-light border',
                'text_white' => false,
                'inactivo' => false,
            ];
        }

        $label = self::CER_EST_LABELS[$cerEst] ?? "Estado {$cerEst}";
        $inactivo = in_array($cerEst, self::CER_EST_INACTIVOS, true);

        switch ($cerEst) {
            case 1: // Emitido Vigente
            case 3: // Efectivizado
            case 4: // Entregado
                $badgeClass = 'badge-success';
                $textWhite = true;
                break;
            case 5: // Pendiente de Entrega
            case 6: // Rectificado
                $badgeClass = 'badge-info';
                $textWhite = true;
                break;
            case 9: // Prorrogado
                $badgeClass = 'badge-primary';
                $textWhite = true;
                break;
            case 2: // Vencido
                $badgeClass = 'badge-warning text-dark';
                $textWhite = false;
                break;
            case 7: // Anulado
            case 8: // Renuncia
                $badgeClass = 'badge-danger';
                $textWhite = true;
                break;
            case 10: // Sustituído
                $badgeClass = 'badge-secondary';
                $textWhite = true;
                break;
            default:
                $badgeClass = 'badge-light border';
                $textWhite = false;
                break;
        }

        return [
            'label' => $label,
            'badge_class' => $badgeClass,
            'text_white' => $textWhite,
            'inactivo' => $inactivo,
        ];
    }

    /**
     * Limpia una cédula eliminando puntos, comas, guiones y espacios en blanco.
     * Ejemplos: "5.000.845" -> "5000845", "4.145,173" -> "4145173"
     */
    public static function normalizeCedula(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return strtoupper(preg_replace('/[\s.,-]+/', '', trim((string) $value)));
    }

    /**
     * Estilos de colores por etapa de proyecto (consistentes con /admin/projects).
     */
    public static function getProjectStageStyle(?int $stageId): string
    {
        if ($stageId === null) {
            return 'background-color: #5c6670; color: #ffffff; border: 2px dashed #2f363d; font-weight: 700;';
        }

        $styles = [
            1  => 'background-color: green; color: white;',
            2  => 'background-color: orange; color: white;',
            3  => 'background-color: rgb(3, 78, 20); color: white;',
            4  => 'background-color: rgb(169, 197, 7); color: white;',
            5  => 'background-color: rgb(68, 128, 123); color: white;',
            6  => 'background-color: red; color: white;',
            7  => 'background-color: blue; color: white;',
            8  => 'background-color: purple; color: white;',
            9  => 'background-color: rgb(9, 170, 170); color: white;',
            10 => 'background-color: rgb(214, 101, 8); color: white;',
            11 => 'background-color: rgb(83, 5, 5); color: white;',
            12 => 'background-color: rgb(5, 65, 83); color: white;',
            13 => 'background-color: rgb(1, 5, 2); color: white;',
            14 => 'background-color: rgb(240, 216, 5); color: white;',
            15 => 'background-color: rgb(250, 15, 15); color: white;',
            16 => 'background-color: rgb(160, 51, 8); color: white;',
            17 => 'background-color: rgb(50, 110, 160); color: white;',
            18 => 'background-color: rgb(241, 25, 25); color: white;',
            19 => 'background-color: rgb(8, 160, 21); color: white;',
            20 => 'background-color: rgb(3, 63, 6); color: white;',
            21 => 'background-color: rgb(199, 132, 9); color: white;',
            22 => 'background-color: rgb(13, 128, 173); color: white;',
        ];

        return $styles[$stageId] ?? 'background-color: #6c757d; color: white;';
    }

    /**
     * Listado y buscador de proyectos para consultar subsidios de sus postulantes.
     */
    public function index(Request $request)
    {
        $search = trim((string) $request->input('search', ''));
        $stageId = trim((string) $request->input('stage_id', ''));
        $perPage = (int) $request->input('per_page', 15);
        if (!in_array($perPage, [15, 25, 50, 100], true)) {
            $perPage = 15;
        }

        $query = Project::without(['documents', 'statuses'])
            ->with(['getState', 'getCity', 'getModality', 'getEstado.getStage', 'getSat'])
            ->select('projects.*')
            ->selectSub(function ($sub) {
                $sub->from('project_has_postulantes')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('project_has_postulantes.project_id', 'projects.id')
                    ->whereNull('project_has_postulantes.deleted_at');
            }, 'postulantes_count');

        if ($stageId === 'pendiente') {
            $query->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('project_status as ps')
                    ->whereColumn('ps.project_id', 'projects.id')
                    ->whereNotNull('ps.stage_id');
            });
        } elseif ($stageId !== '' && ctype_digit($stageId)) {
            $stageIdInt = (int) $stageId;
            $query->whereIn('projects.id', function ($q) use ($stageIdInt) {
                $q->select('ps1.project_id')
                    ->from('project_status as ps1')
                    ->whereRaw('ps1.id = (select max(ps2.id) from project_status as ps2 where ps2.project_id = ps1.project_id)')
                    ->where('ps1.stage_id', $stageIdInt);
            });
        }

        if ($search !== '') {
            $matchingSatIds = [];
            try {
                $matchingSatIds = Sat::where('NucNomSat', 'LIKE', "%{$search}%")
                    ->limit(50)
                    ->pluck('NucCod')
                    ->map(function ($code) {
                        return trim((string) $code);
                    })
                    ->filter()
                    ->unique()
                    ->values()
                    ->toArray();
            } catch (\Throwable $e) {
                Log::warning('No se pudo consultar SAT en SQL Server durante búsqueda de proyectos: ' . $e->getMessage());
            }

            $query->where(function ($q) use ($search, $matchingSatIds) {
                if (ctype_digit($search)) {
                    $q->orWhere('projects.id', (int) $search);
                }

                $q->orWhereRaw('CAST(projects.id AS TEXT) ILIKE ?', ["%{$search}%"])
                    ->orWhere('projects.name', 'ILIKE', "%{$search}%")
                    ->orWhere('projects.sat_id', 'ILIKE', "%{$search}%")
                    ->orWhere('projects.leader_name', 'ILIKE', "%{$search}%")
                    ->orWhere('projects.localidad', 'ILIKE', "%{$search}%");

                if (!empty($matchingSatIds)) {
                    $q->orWhereIn('projects.sat_id', $matchingSatIds);
                }
            });
        }

        $projects = $query->orderBy('projects.id', 'desc')->paginate($perPage);

        $stagesFilter = Stage::orderBy('id')->get();
        $stagesFilter->transform(function ($stage) {
            $stage->name = CleansUtf8Encoding::fixUtf8($stage->name);
            return $stage;
        });

        return view('admin.subsidios.index', compact('projects', 'search', 'perPage', 'stageId', 'stagesFilter'));
    }

    /**
     * Detalle de postulantes de un proyecto cruzados con SHMCER (SQL Server).
     */
    public function show(Project $project)
    {
        $project->load(['getSat', 'getState', 'getCity', 'getModality', 'getEstado.getStage']);

        $projectPostulantes = ProjectHasPostulantes::without(['project'])
            ->where('project_id', $project->id)
            ->with([
                'getPostulante' => function ($q) {
                    $q->without(['getProjectHasPostulante', 'getBeneficiaryRelation']);
                },
            ])
            ->orderBy('id', 'asc')
            ->get();

        // Extraer cédulas limpias únicas para consultar SHMCER en lote
        $cedulasLimpias = [];
        foreach ($projectPostulantes as $php) {
            $postulante = $php->getPostulante;
            if (!$postulante) {
                continue;
            }
            $limpia = self::normalizeCedula($postulante->cedula);
            if ($limpia !== '') {
                $cedulasLimpias[$limpia] = true;
            }
        }
        $cedulasList = array_map('strval', array_keys($cedulasLimpias));

        $subsidiosPorCedula = [];
        $sqlError = null;

        if (!empty($cedulasList)) {
            $normalizedSqlExpr = "UPPER(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(LTRIM(RTRIM(CAST(CerPosCod AS VARCHAR(50)))), '.', ''), ',', ''), ' ', ''), '-', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), ''))";

            try {
                // Consultar en lotes de 200 para respetar el límite de parámetros de SQL Server
                foreach (array_chunk($cedulasList, 200) as $chunk) {
                    $placeholders = implode(',', array_fill(0, count($chunk), 'CAST(? AS VARCHAR(50))'));

                    $rows = SHMCER::query()
                        ->select([
                            'CerNro',
                            'CerPosCod',
                            'CerEst',
                            DB::raw("{$normalizedSqlExpr} as cer_pos_cod_limpio"),
                        ])
                        ->whereRaw("{$normalizedSqlExpr} IN ({$placeholders})", $chunk)
                        ->get();

                    foreach ($rows as $row) {
                        $key = self::normalizeCedula($row->cer_pos_cod_limpio ?? $row->CerPosCod);
                        if ($key === '') {
                            continue;
                        }

                        if (!isset($subsidiosPorCedula[$key])) {
                            $subsidiosPorCedula[$key] = [];
                        }

                        $cerNro = trim((string) ($row->CerNro ?? ''));
                        $cerEst = $row->CerEst !== null ? (int) $row->CerEst : null;
                        $cerPosCodRaw = trim((string) ($row->CerPosCod ?? ''));
                        $dedupeKey = $cerNro . '|' . ($cerEst ?? 'null');

                        if (!isset($subsidiosPorCedula[$key][$dedupeKey])) {
                            $estInfo = self::getCerEstInfo($cerEst);
                            $subsidiosPorCedula[$key][$dedupeKey] = [
                                'cer_nro' => $cerNro,
                                'cer_est' => $cerEst,
                                'cer_est_label' => $estInfo['label'],
                                'badge_class' => $estInfo['badge_class'],
                                'text_white' => $estInfo['text_white'],
                                'inactivo' => $estInfo['inactivo'],
                                'cer_pos_cod' => $cerPosCodRaw,
                            ];
                        }
                    }
                }
            } catch (\Throwable $e) {
                $sqlError = 'No se pudo conectar o consultar la tabla SHMCER en SQL Server: ' . $e->getMessage();
                Log::error('Error consultando SHMCER para proyecto ' . $project->id . ': ' . $e->getMessage());
            }
        }

        $rows = [];
        $conSubsidio = 0;
        $conSubsidioInactivo = 0;
        $sinSubsidio = 0;

        foreach ($projectPostulantes as $php) {
            $postulante = $php->getPostulante;
            if (!$postulante) {
                continue;
            }

            $cedulaLimpia = self::normalizeCedula($postulante->cedula);
            $subsidios = ($cedulaLimpia !== '' && isset($subsidiosPorCedula[$cedulaLimpia]))
                ? array_values($subsidiosPorCedula[$cedulaLimpia])
                : [];

            // Ordenar para mostrar primero los vigentes/activos y luego los anulados/inactivos
            usort($subsidios, function ($a, $b) {
                return ($a['inactivo'] <=> $b['inactivo']);
            });

            $tieneSubsidio = !empty($subsidios);
            $tieneActivo = false;
            $cantidadInactivos = 0;
            $inactivoLabels = [];

            foreach ($subsidios as $sub) {
                if ($sub['inactivo']) {
                    $cantidadInactivos++;
                    $inactivoLabels[$sub['cer_est_label']] = true;
                } else {
                    $tieneActivo = true;
                }
            }

            $inactivoResumen = count($inactivoLabels) === 1
                ? strtoupper(array_key_first($inactivoLabels))
                : 'NO VIGENTE';

            if (!$tieneSubsidio) {
                $estadoSubsidio = 'sin';
                $sinSubsidio++;
            } elseif ($tieneActivo) {
                $estadoSubsidio = 'activo';
                $conSubsidio++;
            } else {
                $estadoSubsidio = 'inactivo';
                $conSubsidioInactivo++;
            }

            $rows[] = (object) [
                'id' => $postulante->id,
                'first_name' => $postulante->first_name,
                'last_name' => $postulante->last_name,
                'cedula_original' => $postulante->cedula,
                'cedula_limpia' => $cedulaLimpia,
                'tiene_subsidio' => $tieneSubsidio,
                'estado_subsidio' => $estadoSubsidio, // 'activo' | 'inactivo' | 'sin'
                'inactivo_resumen' => $inactivoResumen,
                'cantidad_inactivos' => $cantidadInactivos,
                'subsidios' => $subsidios,
            ];
        }

        $totalPostulantes = count($rows);

        return view('admin.subsidios.show', compact(
            'project',
            'rows',
            'totalPostulantes',
            'conSubsidio',
            'conSubsidioInactivo',
            'sinSubsidio',
            'sqlError'
        ));
    }
}
