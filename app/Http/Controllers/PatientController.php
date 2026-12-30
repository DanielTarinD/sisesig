<?php

namespace App\Http\Controllers;


use App\Models\Comorbidity;
use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use App\Models\Colonia;

class PatientController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->get('q'));
        $colonia = trim((string) $request->get('colonia'));
        $dateOfBirth = trim((string) $request->get('date_of_birth'));

        $patients = Patient::query()
            ->with([
                'comorbidities',
                'followUps:id,patient_id,date',
            ])

            /*
        |--------------------------------------------------------------------------
        | Buscar por nombre
        |--------------------------------------------------------------------------
        */

            ->when($q !== '', function ($query) use ($q) {

                $terms = preg_split(
                    '/\s+/',
                    trim($q),
                    -1,
                    PREG_SPLIT_NO_EMPTY
                );

                foreach ($terms as $term) {

                    $term = \Illuminate\Support\Str::ascii($term);

                    $query->whereRaw(
                        "name COLLATE utf8mb4_unicode_ci LIKE ?",
                        ['%' . $term . '%']
                    );
                }
            })

            /*
        |--------------------------------------------------------------------------
        | Filtrar por colonia
        |--------------------------------------------------------------------------
        */

            ->when($colonia !== '', function ($query) use ($colonia) {

                $query->where(
                    'colonia',
                    $colonia
                );
            })

            /*
        |--------------------------------------------------------------------------
        | Filtrar por fecha de nacimiento
        |--------------------------------------------------------------------------
        */

            ->when($dateOfBirth !== '', function ($query) use ($dateOfBirth) {

                $query->whereDate(
                    'date_of_birth',
                    $dateOfBirth
                );
            })

            ->orderBy('name')

            ->paginate(15)

            ->withQueryString();


        /*
    |--------------------------------------------------------------------------
    | Colonias para el filtro
    |--------------------------------------------------------------------------
    */

        $colonias = \App\Models\Colonia::query()
            ->orderBy('name')
            ->get();


        return view(
            'patients.index',
            compact(
                'patients',
                'q',
                'colonia',
                'dateOfBirth',
                'colonias'
            )
        );
    }

    public function create()
    {
        $comorbidities = Comorbidity::where('active', true)
            ->orderBy('name')
            ->get();

        $colonias = \App\Models\Colonia::where('active', true)
            ->orderBy('municipio')
            ->orderBy('name')
            ->get();

        $municipios = \App\Models\Colonia::where('active', true)
            ->whereNotNull('municipio')
            ->where('municipio', '!=', '')
            ->select('municipio')
            ->distinct()
            ->orderBy('municipio')
            ->pluck('municipio');

        return view(
            'patients.create',
            compact('comorbidities', 'colonias', 'municipios')
        );
    }

    public function store(Request $request)
    {

        $data = $this->validatePatient($request);

        $duplicates = $this->findPotentialDuplicates(
            $data['name'],
            $data['date_of_birth']
        );

        if ($duplicates->isNotEmpty() && ! $request->boolean('confirm_duplicate')) {
            return back()
                ->withInput()
                ->withErrors([
                    'duplicate' => 'Existe un paciente con datos que pueden corresponder a este registro. Revise el expediente antes de continuar.',
                ]);
        }

        $data['first_visit_date'] = $request->boolean('first_visit')
            ? ($data['first_visit_date'] ?? now()->toDateString())
            : null;

        unset($data['first_visit']);

        $patient = Patient::create($data);
        $patient->comorbidities()->sync($request->input('comorbidities', []));

        return redirect()->route('patients.show', $patient)
            ->with('success', 'Paciente registrado correctamente.');
    }

    /**
     * Recibe registros capturados localmente cuando el dispositivo vuelve a estar en línea.
     * client_uuid evita crear dos pacientes si la respuesta de una sincronización se pierde.
     */
    public function syncOffline(Request $request)
    {
        $request->validate([
            'items' => ['required', 'array', 'max:100'],
            'items.*.client_uuid' => ['required', 'uuid'],
            'items.*.data' => ['required', 'array'],
        ]);

        $results = [];

        foreach ($request->input('items', []) as $item) {
            $uuid = $item['client_uuid'];
            $payload = $item['data'];

            $alreadySynced = \App\Models\OfflinePatientSync::where('client_uuid', $uuid)->first();
            if ($alreadySynced) {
                $results[] = [
                    'client_uuid' => $uuid,
                    'status' => 'synced',
                    'patient_id' => $alreadySynced->patient_id,
                    'message' => 'Este registro ya había sido sincronizado.',
                ];
                continue;
            }

            try {
                $offlineRequest = Request::create(
                    '/patients/offline-sync',
                    'POST',
                    $payload
                );

                $data = $this->validatePatient($offlineRequest);

                $duplicates = $this->findPotentialDuplicates(
                    $data['name'],
                    $data['date_of_birth']
                );

                if ($duplicates->isNotEmpty()) {
                    $results[] = [
                        'client_uuid' => $uuid,
                        'status' => 'duplicate-review',
                        'message' => 'Se encontraron posibles duplicados. Revise el expediente en línea antes de registrar.',
                    ];
                    continue;
                }

                \Illuminate\Support\Facades\DB::transaction(function () use ($data, $payload, $uuid, $request, &$patient) {
                    // Comprobación adicional dentro de la transacción para evitar dobles envíos.
                    $existing = \App\Models\OfflinePatientSync::where('client_uuid', $uuid)->first();
                    if ($existing) {
                        $patient = Patient::findOrFail($existing->patient_id);
                        return;
                    }

                    $data['first_visit_date'] = !empty($payload['first_visit'])
                        ? ($data['first_visit_date'] ?? now()->toDateString())
                        : null;

                    unset($data['first_visit']);

                    $patient = Patient::create($data);
                    $patient->comorbidities()->sync($payload['comorbidities'] ?? []);

                    \App\Models\OfflinePatientSync::create([
                        'client_uuid' => $uuid,
                        'patient_id' => $patient->id,
                        'user_id' => $request->user()->id,
                    ]);
                });

                $results[] = [
                    'client_uuid' => $uuid,
                    'status' => 'synced',
                    'patient_id' => $patient->id,
                    'message' => 'Paciente sincronizado correctamente.',
                ];
            } catch (\Illuminate\Validation\ValidationException $e) {
                $results[] = [
                    'client_uuid' => $uuid,
                    'status' => 'validation-error',
                    'message' => collect($e->errors())->flatten()->implode(' '),
                ];
            } catch (\Throwable $e) {
                report($e);
                $results[] = [
                    'client_uuid' => $uuid,
                    'status' => 'server-error',
                    'message' => 'No fue posible sincronizar este registro. Se conservará en el dispositivo.',
                ];
            }
        }

        return response()->json(['results' => $results]);
    }


    public function show(Patient $patient)
    {
        $patient->load(['comorbidities', 'followUps']);
        return view('patients.show', compact('patient'));
    }

    public function edit(Patient $patient)
    {
        $patient->load('comorbidities');

        /*
    |--------------------------------------------------------------------------
    | Comorbilidades disponibles
    |--------------------------------------------------------------------------
    | Se muestran:
    | - Todas las activas.
    | - Las inactivas que actualmente pertenecen al paciente.
    |--------------------------------------------------------------------------
    */

        $comorbidities = Comorbidity::where('active', true)
            ->orWhereIn(
                'id',
                $patient->comorbidities
                    ->where('active', false)
                    ->pluck('id')
            )
            ->orderBy('name')
            ->get();

        /*
    |--------------------------------------------------------------------------
    | Colonias disponibles
    |--------------------------------------------------------------------------
    */

        $colonias = \App\Models\Colonia::where('active', true)
            ->when(
                $patient->colonia,
                function ($query) use ($patient) {
                    $query->orWhere(function ($query) use ($patient) {
                        $query
                            ->where('active', false)
                            ->where('name', $patient->colonia);
                    });
                }
            )
            ->orderBy('municipio')
            ->orderBy('name')
            ->get();

        $municipios = \App\Models\Colonia::where('active', true)
            ->whereNotNull('municipio')
            ->where('municipio', '!=', '')
            ->select('municipio')
            ->distinct()
            ->orderBy('municipio')
            ->pluck('municipio');

        return view(
            'patients.edit',
            compact('patient', 'comorbidities', 'colonias', 'municipios')
        );
    }

    public function update(Request $request, Patient $patient)
    {
        $data = $this->validatePatient($request, $patient);

        $data['first_visit_date'] = $request->boolean('first_visit')
            ? (
                $data['first_visit_date']
                ?? $patient->first_visit_date?->toDateString()
                ?? now()->toDateString()
            )
            : null;

        unset($data['first_visit']);

        $patient->update($data);

        $patient->comorbidities()->sync(
            $request->input('comorbidities', [])
        );

        return redirect()
            ->route('patients.show', $patient)
            ->with(
                'success',
                'Expediente actualizado correctamente.'
            );
    }

    public function search(Request $request)
    {
        $q = trim((string) $request->get('q'));

        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $terms = preg_split(
            '/\s+/',
            $q,
            -1,
            PREG_SPLIT_NO_EMPTY
        );

        $patients = Patient::query();

        foreach ($terms as $term) {

            $term = \Illuminate\Support\Str::ascii($term);

            $patients->whereRaw(
                "name COLLATE utf8mb4_unicode_ci LIKE ?",
                ['%' . $term . '%']
            );
        }

        return $patients
            ->orderBy('name')
            ->limit(10)
            ->get([
                'id',
                'name',
                'date_of_birth',
            ])
            ->map(fn($patient) => [
                'id' => $patient->id,
                'name' => $patient->name,
                'date_of_birth' => $patient->date_of_birth
                    ?->format('d/m/Y'),
            ]);
    }

    public function checkDuplicate(Request $request)
    {
        $data = $request->validate([
            'name' => [
                'required',
                'string',
                'min:3',
                'max:255',
            ],

            'date_of_birth' => [
                'required',
                'date',
                'before_or_equal:today',
            ],

            'sample_collection_date' => [
                'required',
                'date',
                'before_or_equal:today',
                'after_or_equal:date_of_birth',
            ],

            'patient_id' => [
                'nullable',
                'integer',
                'exists:patients,id',
            ],
        ]);

        $normalizedName =
            $this->normalizePatientName(
                $data['name']
            );


        /*
    |--------------------------------------------------------------------------
    | Buscar candidatos por fecha de nacimiento
    |--------------------------------------------------------------------------
    */

        $query = Patient::query()
            ->whereDate(
                'date_of_birth',
                $data['date_of_birth']
            )
            ->orderBy('name');


        /*
    |--------------------------------------------------------------------------
    | En edición excluir al paciente actual
    |--------------------------------------------------------------------------
    */

        if (!empty($data['patient_id'])) {

            $query->where(
                'id',
                '!=',
                $data['patient_id']
            );
        }


        $patients = $query->get([
            'id',
            'name',
            'date_of_birth',
            'colonia',
        ]);


        /*
    |--------------------------------------------------------------------------
    | Comparar nombres normalizados
    |--------------------------------------------------------------------------
    */

        $duplicates = $patients->filter(function ($patient) use ($normalizedName) {

            return $this->normalizePatientName(
                $patient->name
            ) === $normalizedName;
        })->values();


        /*
    |--------------------------------------------------------------------------
    | Información para la interfaz
    |--------------------------------------------------------------------------
    */

        return response()->json(

            $duplicates->map(function ($patient) {

                $lastAttention = $patient->followUps()
                    ->latest('date')
                    ->value('date');

                return [

                    'id' =>
                    $patient->id,

                    'name' =>
                    $patient->name,

                    'date_of_birth' =>
                    $patient->date_of_birth?->format('d/m/Y'),

                    'age' =>
                    $patient->date_of_birth?->age,

                    'colonia' =>
                    $patient->colonia ?: '—',

                    'last_attention' =>
                    $lastAttention
                        ? \Carbon\Carbon::parse(
                            $lastAttention
                        )->format('d/m/Y H:i')
                        : 'Sin atenciones',

                ];
            })

        );
    }

    private function findPotentialDuplicates(
        string $name,
        string $dateOfBirth,
        ?int $excludePatientId = null
    ) {
        $normalizedName = $this->normalizePatientName($name);

        $query = Patient::query()
            ->whereDate('date_of_birth', $dateOfBirth);

        if ($excludePatientId !== null) {
            $query->where('id', '!=', $excludePatientId);
        }

        return $query
            ->orderBy('id')
            ->get()
            ->filter(function ($patient) use ($normalizedName) {

                return $this->normalizePatientName(
                    $patient->name
                ) === $normalizedName;
            })
            ->values();
    }

    private function normalizePatientName(string $name): string
    {
        /*
    Convertir caracteres especiales y acentos.
    Ejemplo:
    José Pérez -> Jose Perez
    */

        $name = Str::ascii($name);

        /*
    Convertir a minúsculas.
    */

        $name = mb_strtolower($name, 'UTF-8');

        /*
    Sustituir cualquier grupo de caracteres
    que no sean letras o números por un espacio.
    */

        $name = preg_replace('/[^a-z0-9]+/i', ' ', $name);

        /*
    Eliminar espacios duplicados y extremos.
    */

        $name = preg_replace('/\s+/', ' ', $name);

        return trim($name);
    }

    private function validatePatient(
        Request $request,
        ?Patient $patient = null
    ): array {

        $comorbidityRule = \Illuminate\Validation\Rule::exists(
            'comorbidities',
            'id'
        )->where(function ($query) use ($patient) {

            // Permitir comorbilidades activas
            $query->where('active', true);

            // En edición, permitir también las inactivas
            // que actualmente pertenecen al paciente.
            if ($patient) {
                $query->orWhere(function ($query) use ($patient) {
                    $query
                        ->where('active', false)
                        ->whereIn(
                            'id',
                            $patient->comorbidities()
                                ->pluck('comorbidities.id')
                        );
                });
            }
        });

        $data = $request->validate(
            [
                'name' => [
                    'required',
                    'string',
                    'max:255',
                ],

                'date_of_birth' => [
                    'required',
                    'date',
                    'before_or_equal:today',
                ],

                'gender' => [
                    'required',
                    'string',
                    Rule::in(['Masculino', 'Femenino', 'Otro']),
                ],

                'diabetes_treatment' => [
                    'present',
                    'nullable',
                    'boolean',
                ],

                'diabetes_treatment_start_date' => [
                    'nullable',
                    'required_if:diabetes_treatment,1',
                    'date',
                    'before_or_equal:today',
                    'after_or_equal:date_of_birth',
                ],

                'hypertension_treatment' => [
                    'present',
                    'nullable',
                    'boolean',
                ],

                'hypertension_treatment_start_date' => [
                    'nullable',
                    'required_if:hypertension_treatment,1',
                    'date',
                    'before_or_equal:today',
                    'after_or_equal:date_of_birth',
                ],

                'first_visit' => [
                    'nullable',
                    'boolean',
                ],

                'first_visit_date' => [
                    'nullable',
                    'date',
                    'before_or_equal:today',
                    'after_or_equal:date_of_birth',
                ],

                'colonia' => [
                    'nullable',
                    'string',
                    'max:255',
                ],

                'comorbidities' => [
                    'nullable',
                    'array',
                ],

                'comorbidities.*' => [
                    'integer',
                    $comorbidityRule,
                ],
            ],
            [
                'name.required' =>
                'El nombre del paciente es obligatorio.',

                'date_of_birth.required' =>
                'La fecha de nacimiento es obligatoria.',

                'date_of_birth.before_or_equal' =>
                'La fecha de nacimiento no puede ser posterior a hoy.',

                'gender.required' =>
                'El sexo del paciente es obligatorio.',

                'gender.in' =>
                'Seleccione una opción válida para el sexo.',

                'diabetes_treatment.required' =>
                'Indique si el paciente recibe tratamiento para Diabetes Mellitus.',

                'diabetes_treatment.boolean' =>
                'La respuesta sobre tratamiento para Diabetes Mellitus no es válida.',

                'diabetes_treatment_start_date.required_if' =>
                'Indique la fecha de inicio del tratamiento para Diabetes Mellitus.',

                'diabetes_treatment_start_date.before_or_equal' =>
                'La fecha de inicio del tratamiento para Diabetes Mellitus no puede ser posterior a hoy.',

                'diabetes_treatment_start_date.after_or_equal' =>
                'La fecha de inicio del tratamiento para Diabetes Mellitus no puede ser anterior a la fecha de nacimiento.',

                'hypertension_treatment.required' =>
                'Indique si el paciente recibe tratamiento para Hipertensión Arterial.',

                'hypertension_treatment.boolean' =>
                'La respuesta sobre tratamiento para Hipertensión Arterial no es válida.',

                'hypertension_treatment_start_date.required_if' =>
                'Indique la fecha de inicio del tratamiento para Hipertensión Arterial.',

                'hypertension_treatment_start_date.before_or_equal' =>
                'La fecha de inicio del tratamiento para Hipertensión Arterial no puede ser posterior a hoy.',

                'hypertension_treatment_start_date.after_or_equal' =>
                'La fecha de inicio del tratamiento para Hipertensión Arterial no puede ser anterior a la fecha de nacimiento.',

                'first_visit_date.before_or_equal' =>
                'La fecha de primera visita no puede ser posterior a hoy.',

                'first_visit_date.after_or_equal' =>
                'La fecha de primera visita no puede ser anterior a la fecha de nacimiento.',



            ]
        );

        // Si no recibe tratamiento o no sabe, la fecha queda vacía.

        if (
            $data['diabetes_treatment'] != 1
        ) {
            $data['diabetes_treatment_start_date'] = null;
        }

        if (
            $data['hypertension_treatment'] != 1
        ) {
            $data['hypertension_treatment_start_date'] = null;
        }

        return $data;
    }

    public function deletionInfo(Patient $patient)
    {
        return response()->json([
            'id' => $patient->id,
            'name' => $patient->name,
            'follow_ups_count' => $patient->followUps()
                ->reorder()
                ->count(),
        ])->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, Patient $patient)
    {
        $data = $request->validate([
            'confirmed_count' => [
                'required',
                'integer',
                'min:0',
            ],
        ]);

        try {

            $result = DB::transaction(function () use ($patient, $data) {

                $patient = Patient::query()
                    ->lockForUpdate()
                    ->findOrFail($patient->id);

                $followUpsCount = $patient->followUps()
                    ->reorder()
                    ->count();

                // Verificar que el número de atenciones
                // no haya cambiado desde la confirmación.

                if ($followUpsCount !== (int) $data['confirmed_count']) {
                    return false;
                }

                // MySQL eliminará automáticamente los registros
                // relacionados mediante ON DELETE CASCADE.

                if (! $patient->delete()) {
                    throw new \RuntimeException(
                        'No fue posible eliminar el paciente.'
                    );
                }

                return true;
            });
        } catch (\Throwable $e) {

            report($e);

            return redirect()
                ->route('patients.index')
                ->withErrors([
                    'delete' => 'No fue posible eliminar el paciente.',
                ]);
        }

        if (! $result) {

            return redirect()
                ->route('patients.index')
                ->withErrors([
                    'delete' => 'El número de atenciones cambió. '
                        . 'Confirme nuevamente la eliminación.',
                ]);
        }

        Log::notice('Paciente eliminado', [
            'patient_id' => $patient->id,
            'user_id' => $request->user()->id,
            'follow_ups_deleted' => (int) $data['confirmed_count'],
        ]);

        return redirect()
            ->route('patients.index')
            ->with(
                'success',
                'El paciente y todo su historial de atenciones '
                    . 'fueron eliminados correctamente.'
            );
    }
}
