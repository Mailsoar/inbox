<?php

namespace App\Rules;

use App\Helpers\EmailHelper;
use App\Services\MxDetectionService;
use Illuminate\Contracts\Validation\Rule;

class ValidEmailProvider implements Rule
{
    private $reason;

    private $mxService;

    /**
     * Create a new rule instance.
     */
    public function __construct()
    {
        $this->mxService = new MxDetectionService;
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  string  $attribute
     * @param  mixed  $value
     * @return bool
     */
    public function passes($attribute, $value)
    {
        if (! filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $this->reason = 'Format d\'email invalide';

            return false;
        }

        // Littéral d'adresse IP (x@[1.2.3.4]) : accepté par filter_var, mais sans domaine, donc hors du
        // quota par domaine (revue de dfec56b) ; aucun vrai testeur n'en saisit
        if (str_starts_with(EmailHelper::domainOf($value), '[')) {
            $this->reason = 'Format d\'email invalide';

            return false;
        }

        $analysis = $this->mxService->analyzeEmail($value);

        if (isset($analysis['blocked']) && $analysis['blocked']) {
            $this->reason = $analysis['reason'] ?? 'Email non autorisé';

            return false;
        }

        return true;
    }

    /**
     * Get the validation error message.
     *
     * @return string
     */
    public function message()
    {
        return $this->reason;
    }
}
