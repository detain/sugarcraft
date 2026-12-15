<?php

/**
 * Spanish translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'log fatal: {message}',
    'logger.invalid_stream' => 'El flujo debe ser un recurso válido',
    'logger.unwritable_stream' => 'El flujo no es escribible',
    'logger.unwritable_path' => "La ruta del registro '{path}' no es un archivo regular",
    'psrbridge.not_string' => 'El nivel de registro debe ser una de las constantes PSR-3 LogLevel; se obtuvo {got}',
    'psrbridge.unknown_level' => 'Nivel de registro desconocido \'{level}\'; se esperaba una de las constantes PSR-3 LogLevel',
    'parts.unknown' => 'parte(s) de línea de registro desconocida(s): {parts}',
    'parts.duplicate' => 'parte(s) de línea de registro duplicada(s): {parts}',
    'log.fatal_error' => 'Error fatal',
    'log.fatal_parse' => 'Error de análisis',
    'log.fatal_core' => 'Error de núcleo',
    'log.fatal_compile' => 'Error de compilación',
    'log.fatal_user' => 'Error de usuario',
    'log.fatal_shutdown' => 'Error de apagado',
    'logger.unopenable_stream' => 'no se puede abrir el archivo de registro \'{path}\'',
    'reader.negative_count' => 'el número de líneas debe ser cero o más; se recibió {count}',
    'reader.unreadable' => 'no se puede leer el archivo de registro \'{path}\'',
    'rotator.non_positive_bytes' => 'el límite de bytes de rotación debe ser mayor que cero; se recibió {value}',
    'rotator.negative_keep' => 'las generaciones conservadas tras la rotación deben ser cero o más; se recibió {value}',
    'rotator.rotate_failed' => 'no se puede rotar el archivo de registro \'{path}\'',
    'viewer.not_positive' => '{name} debe ser mayor que cero; se recibió {value}',
    'window.growth_too_small' => '{name} debe ser 2 o más; se recibió {value}',
];
