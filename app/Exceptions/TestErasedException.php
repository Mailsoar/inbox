<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Le test d'une alerte a été effacé (gdpr:erase) entre sa réservation et la synchro HubSpot : rien ne
 * doit recréer la fiche de l'adresse effacée ni partir dans Slack (T-067, revue de 4b25564).
 */
class TestErasedException extends RuntimeException {}
