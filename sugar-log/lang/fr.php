<?php

/**
 * French translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'journal fatal : {message}',
    'logger.invalid_stream' => 'Le flux doit être une ressource valide',
    'logger.unwritable_stream' => 'Le flux doit être inscriptible',
    'logger.unwritable_path' => "Le chemin de journal '{path}' n'est pas un fichier régulier",
    'psrbridge.not_string' => 'Le niveau de journalisation doit être l\'une des constantes PSR-3 LogLevel ; obtenu {got}',
    'psrbridge.unknown_level' => 'Niveau de journalisation inconnu \'{level}\' ; attendu : une des constantes PSR-3 LogLevel',
    'parts.unknown' => 'partie(s) de ligne de journal inconnue(s) : {parts}',
    'parts.duplicate' => 'partie(s) de ligne de journal dupliquée(s) : {parts}',
    'log.fatal_error' => 'Erreur fatale',
    'log.fatal_parse' => 'Erreur d\'analyse',
    'log.fatal_core' => 'Erreur de cœur',
    'log.fatal_compile' => 'Erreur de compilation',
    'log.fatal_user' => 'Erreur utilisateur',
    'log.fatal_shutdown' => 'Erreur d\'arrêt',
    'logger.unopenable_stream' => 'impossible d\'ouvrir le fichier de journal \'{path}\'',
    'reader.negative_count' => 'le nombre de lignes doit être nul ou positif ; reçu {count}',
    'reader.unreadable' => 'impossible de lire le fichier de journal \'{path}\'',
    'rotator.non_positive_bytes' => 'la limite d\'octets de rotation doit être supérieure à zéro ; reçu {value}',
    'rotator.negative_keep' => 'les générations à conserver lors de la rotation doivent être au nombre de zéro ou plus ; reçu {value}',
    'rotator.rotate_failed' => 'impossible de faire pivoter le fichier de journal \'{path}\'',
    'viewer.not_positive' => '{name} doit être supérieur à zéro ; reçu {value}',
    'window.growth_too_small' => '{name} doit valoir 2 ou plus ; reçu {value}',
];
