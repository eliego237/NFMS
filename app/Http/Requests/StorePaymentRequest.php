<?php

namespace App\Http\Requests;

use App\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            /*
            |--------------------------------------------------------------------------
            | Inscription classique
            |--------------------------------------------------------------------------
            */

            'enrollment_id' => [
                'nullable',
                'integer',
                'exists:enrollments,id',
                'required_without:allocations',
            ],

            /*
            |--------------------------------------------------------------------------
            | Type de paiement
            |--------------------------------------------------------------------------
            |
            | Obligatoire pour un paiement classique.
            | Ne jamais supposer automatiquement "training".
            |
            */

            'payment_type' => [
                'required_with:enrollment_id',
                'nullable',
                Rule::in([
                    Payment::TYPE_REGISTRATION,
                    Payment::TYPE_TRAINING,
                ]),
            ],

            /*
            |--------------------------------------------------------------------------
            | Montant
            |--------------------------------------------------------------------------
            */

            'amount' => [
                'required',
                'numeric',
                'min:1',
            ],

            /*
            |--------------------------------------------------------------------------
            | Paiement groupé
            |--------------------------------------------------------------------------
            */

            'allocations' => [
                'nullable',
                'array',
                'min:1',
                'required_without:enrollment_id',
            ],

            'allocations.*.enrollment_id' => [
                'required_with:allocations',
                'integer',
                'exists:enrollments,id',
                'distinct',
            ],

            'allocations.*.amount' => [
                'required_with:allocations',
                'numeric',
                'min:1',
            ],

            /*
            |--------------------------------------------------------------------------
            | Moyen de paiement
            |--------------------------------------------------------------------------
            */

            'payment_method_id' => [
                'required',
                'integer',
                'exists:payment_methods,id',
            ],

            /*
            |--------------------------------------------------------------------------
            | Date
            |--------------------------------------------------------------------------
            */

            'payment_date' => [
                'required',
                'date',
                'before_or_equal:today',
            ],

            /*
            |--------------------------------------------------------------------------
            | Informations complémentaires
            |--------------------------------------------------------------------------
            */

            'reference' => [
                'nullable',
                'string',
                'max:255',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'enrollment_id.required_without' =>
                'Veuillez sélectionner une inscription ou plusieurs inscriptions.',

            'enrollment_id.exists' =>
                'Cette inscription est introuvable.',

            'payment_type.required_with' =>
                'Veuillez préciser le type de paiement.',

            'payment_type.in' =>
                'Le type de paiement doit être inscription ou formation.',

            'amount.required' =>
                'Le montant est obligatoire.',

            'amount.numeric' =>
                'Le montant doit être numérique.',

            'amount.min' =>
                'Le montant doit être supérieur à zéro.',

            'allocations.required_without' =>
                'Veuillez sélectionner au moins une inscription.',

            'allocations.array' =>
                'Les allocations de paiement sont invalides.',

            'allocations.min' =>
                'Veuillez sélectionner au moins une inscription.',

            'allocations.*.enrollment_id.required_with' =>
                'L’inscription de chaque allocation est obligatoire.',

            'allocations.*.enrollment_id.exists' =>
                'Une des inscriptions sélectionnées est introuvable.',

            'allocations.*.enrollment_id.distinct' =>
                'Une inscription ne peut apparaître qu’une seule fois.',

            'allocations.*.amount.required_with' =>
                'Le montant de chaque allocation est obligatoire.',

            'allocations.*.amount.numeric' =>
                'Le montant d’une allocation doit être numérique.',

            'allocations.*.amount.min' =>
                'Le montant d’une allocation doit être supérieur à zéro.',

            'payment_method_id.required' =>
                'Veuillez choisir un moyen de paiement.',

            'payment_method_id.exists' =>
                'Le moyen de paiement sélectionné est invalide.',

            'payment_date.required' =>
                'La date de paiement est obligatoire.',

            'payment_date.date' =>
                'La date de paiement est invalide.',

            'payment_date.before_or_equal' =>
                'La date de paiement ne peut pas être dans le futur.',
        ];
    }
}
