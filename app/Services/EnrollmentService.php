<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Setting;
use App\Models\Student;
use App\Models\Training;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EnrollmentService
{
    /**
     * Créer une inscription unique avec plusieurs formations.
     */
    public static function store(array $data): Enrollment
    {
        return DB::transaction(function () use ($data) {

            $student = Student::query()
                ->lockForUpdate()
                ->findOrFail($data['student_id']);

            $existingEnrollment = Enrollment::withTrashed()
                ->where('student_id', $student->id)
                ->first();

            if ($existingEnrollment) {
                abort(
                    422,
                    sprintf(
                        'Cet étudiant possède déjà une inscription (%s). Ajoutez les nouvelles formations à cette inscription.',
                        $existingEnrollment->enrollment_number
                    )
                );
            }

            $academicYear = $data['academic_year']
                ?? Setting::getValue(
                    'academic_year',
                    date('Y') . '-' . (date('Y') + 1)
                );

            $trainingIds = collect(
                $data['training_ids']
                    ?? (isset($data['training_id'])
                        ? [$data['training_id']]
                        : [])
            )
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();

            if ($trainingIds->isEmpty()) {
                abort(422, 'Veuillez sélectionner au moins une formation.');
            }

            $trainings = Training::query()
                ->whereIn('id', $trainingIds)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            if ($trainings->count() !== $trainingIds->count()) {
                abort(
                    422,
                    'Une ou plusieurs formations sont introuvables ou inactives.'
                );
            }

            $registrationFee = max(
                0,
                (float) Setting::getValue('registration_fee', 16500)
            );

            $trainingTotal = (float) $trainings->sum(
                fn ($training) => (float) $training->price
            );

            $discount = max(
                0,
                (float) ($data['discount'] ?? 0)
            );

            if ($discount > $trainingTotal) {
                abort(
                    422,
                    'La remise ne peut pas dépasser le montant total des formations.'
                );
            }

            $totalAmount = $registrationFee
                + max(0, $trainingTotal - $discount);

            $prefix = Setting::getValue('enrollment_prefix', 'INS');

            $nextNumber = Enrollment::withTrashed()
                ->lockForUpdate()
                ->max('id') ?? 0;

            do {
                $nextNumber++;

                $enrollmentNumber = sprintf(
                    '%s%s%06d',
                    $prefix,
                    str_replace('-', '', $academicYear),
                    $nextNumber
                );

            } while (
                Enrollment::withTrashed()
                    ->where('enrollment_number', $enrollmentNumber)
                    ->exists()
            );

            $enrollment = Enrollment::create([
                'student_id' => $student->id,
                'enrollment_number' => $enrollmentNumber,
                'registration_fee' => $registrationFee,
                'discount' => $discount,
                'total_amount' => $totalAmount,
                'amount_paid' => 0,
                'balance' => $totalAmount,
                'status' => Enrollment::STATUS_PENDING,
                'enrolled_at' => $data['enrolled_at'] ?? now(),
                'academic_year' => $academicYear,
                'created_by' => Auth::id(),
                'notes' => $data['notes'] ?? null,
            ]);

            $pivotData = [];

            foreach ($trainings as $training) {
                $pivotData[$training->id] = [
                    'training_fee' => (float) $training->price,
                    'duration_months' => (int) (
                        $training->duration_months ?? 0
                    ),
                ];
            }

            $enrollment->trainings()->attach($pivotData);

            ActivityLogService::log(
                module: 'enrollments',
                event: 'created',
                subject: $enrollment,
                properties: [
                    'etudiant' => $student->full_name,
                    'annee_academique' => $academicYear,
                    'formations' => $trainings->pluck('title')->implode(' + '),
                    'formation_ids' => $trainingIds->all(),
                    'frais_inscription' => $registrationFee,
                    'frais_formation' => $trainingTotal,
                    'remise' => $discount,
                    'montant_total' => $totalAmount,
                    'utilisateur' => Auth::user()?->name,
                ]
            );

            return $enrollment->fresh()->load([
                'student',
                'trainings',
                'payments',
            ]);
        });
    }

    /**
     * Modifier les observations et/ou ajouter des formations.
     *
     * Les formations existantes ne sont jamais remplacées.
     * Les paiements existants ne sont jamais supprimés.
     */
    public static function update(
        Enrollment $enrollment,
        array $data
    ): Enrollment {
        return DB::transaction(function () use ($enrollment, $data) {

            if (
                !array_key_exists('notes', $data)
                && !array_key_exists('training_ids', $data)
            ) {
                abort(
                    422,
                    'Aucune information à modifier.'
                );
            }

            $enrollment = Enrollment::query()
                ->lockForUpdate()
                ->findOrFail($enrollment->id);

            $addedTrainings = collect();

            /*
             * Ajouter de nouvelles formations.
             */
            if (array_key_exists('training_ids', $data)) {

                $trainingIds = collect($data['training_ids'])
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();

                if ($trainingIds->isEmpty()) {
                    abort(
                        422,
                        'Veuillez sélectionner au moins une formation.'
                    );
                }

                /*
                 * Identifier les formations déjà présentes.
                 */
                $existingIds = $enrollment->trainings()
                    ->whereIn('trainings.id', $trainingIds)
                    ->pluck('trainings.id')
                    ->map(fn ($id) => (int) $id);

                if ($existingIds->isNotEmpty()) {
                    abort(
                        422,
                        'Une ou plusieurs formations sélectionnées sont déjà associées à cette inscription.'
                    );
                }

                /*
                 * Récupérer uniquement les formations actives.
                 */
                $addedTrainings = Training::query()
                    ->whereIn('id', $trainingIds)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->get();

                if ($addedTrainings->count() !== $trainingIds->count()) {
                    abort(
                        422,
                        'Une ou plusieurs formations sont introuvables ou inactives.'
                    );
                }

                /*
                 * Associer les nouvelles formations sans toucher
                 * aux anciennes.
                 */
                $pivotData = [];

                foreach ($addedTrainings as $training) {
                    $pivotData[$training->id] = [
                        'training_fee' => (float) $training->price,
                        'duration_months' => (int) (
                            $training->duration_months ?? 0
                        ),
                    ];
                }

                $enrollment->trainings()->attach($pivotData);

                /*
                 * Recalculer le total à partir des prix historiques
                 * enregistrés dans la table pivot.
                 */
                $trainingTotal = (float) $enrollment->trainings()
                    ->sum('enrollment_trainings.training_fee');

                $discount = max(
                    0,
                    (float) $enrollment->discount
                );

                $trainingNetTotal = max(
                    0,
                    $trainingTotal - min($discount, $trainingTotal)
                );

                $enrollment->total_amount =
                    (float) $enrollment->registration_fee
                    + $trainingNetTotal;
            }

            /*
             * Modifier les observations si elles sont fournies.
             */
            if (array_key_exists('notes', $data)) {
                $enrollment->notes = $data['notes'];
            }

            $enrollment->save();

            /*
             * Vider les anciennes relations chargées en mémoire
             * pour recalculer les soldes avec les nouvelles données.
             */
            $enrollment->unsetRelation('trainings');
            $enrollment->unsetRelation('payments');

            $enrollment->refreshBalance();

            /*
             * Journalisation.
             */
            ActivityLogService::log(
                module: 'enrollments',
                event: 'updated',
                subject: $enrollment,
                properties: [
                    'formations_ajoutees' => $addedTrainings
                        ->pluck('title')
                        ->values()
                        ->all(),

                    'formation_ids_ajoutes' => $addedTrainings
                        ->pluck('id')
                        ->values()
                        ->all(),

                    'observations_modifiees' =>
                        array_key_exists('notes', $data),

                    'nouveau_total' => $enrollment->total_amount,
                    'montant_paye' => $enrollment->amount_paid,
                    'nouveau_solde' => $enrollment->balance,
                    'utilisateur' => Auth::user()?->name,
                ]
            );

            return $enrollment->fresh()->load([
                'student',
                'trainings.modules',
                'payments',
                'creator',
            ]);
        });
    }

    /**
     * Supprimer une inscription.
     */
    public static function delete(Enrollment $enrollment): void
    {
        DB::transaction(function () use ($enrollment) {

            $enrollment = Enrollment::query()
                ->lockForUpdate()
                ->findOrFail($enrollment->id);

            if ($enrollment->payments()->exists()) {
                abort(
                    422,
                    'Cette inscription ne peut pas être supprimée car elle possède déjà des paiements.'
                );
            }

            $enrollment->load([
                'student',
                'trainings',
            ]);

            ActivityLogService::log(
                module: 'enrollments',
                event: 'deleted',
                subject: $enrollment,
                properties: [
                    'etudiant' => $enrollment->student?->full_name,
                    'annee_academique' => $enrollment->academic_year,
                    'formations' => $enrollment->trainings
                        ->pluck('title')
                        ->implode(' + '),
                    'montant_total' => $enrollment->total_amount,
                    'utilisateur' => Auth::user()?->name,
                ]
            );

            $enrollment->delete();
        });
    }
}
