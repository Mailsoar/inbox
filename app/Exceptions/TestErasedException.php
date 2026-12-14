<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Le test d'une alerte a été effacé (gdpr:erase) entre sa réservation et le message Slack : levée sous
 * le verrou HubSpot avant toute écriture, puis juste avant Slack. Rien ne doit recréer la fiche de
 * l'adresse effacée ni partir dans Slack ; un effacement validé après le dernier contrôle laisse
 * partir le message, jusqu'à 10 s après la fin de gdpr:erase, et son étape Slack, qui donne les
 * identifiants des tests, le couvre (T-067, revues de b46015f, 7bfe2b5 et b569fbe).
 */
class TestErasedException extends RuntimeException {}
