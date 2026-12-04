<?php

namespace App\Exceptions;

use RuntimeException;

/** Aucune boîte active ne correspond à l'audience demandée : le test n'est pas créé (T-036). */
class NoAccountsAvailableException extends RuntimeException {}
