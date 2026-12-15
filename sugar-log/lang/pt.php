<?php

/**
 * Portuguese translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'registo fatal: {message}',
    'logger.invalid_stream' => 'O fluxo deve ser um recurso válido',
    'logger.unwritable_stream' => 'O fluxo não é gravável',
    'logger.unwritable_path' => "O caminho do registo '{path}' não é um ficheiro regular",
    'psrbridge.not_string' => 'O nível de log deve ser uma das constantes PSR-3 LogLevel; obtido {got}',
    'psrbridge.unknown_level' => 'Nível de log desconhecido \'{level}\'; esperada uma das constantes PSR-3 LogLevel',
    'parts.unknown' => 'parte(s) da linha de log desconhecida(s): {parts}',
    'parts.duplicate' => 'parte(s) da linha de log duplicada(s): {parts}',
    'log.fatal_error' => 'Erro fatal',
    'log.fatal_parse' => 'Erro de análise',
    'log.fatal_core' => 'Erro de núcleo',
    'log.fatal_compile' => 'Erro de compilação',
    'log.fatal_user' => 'Erro de usuário',
    'log.fatal_shutdown' => 'Erro de encerramento',
    'logger.unopenable_stream' => 'não é possível abrir o ficheiro de registo \'{path}\'',
    'reader.negative_count' => 'o número de linhas deve ser zero ou mais; recebido {count}',
    'reader.unreadable' => 'não é possível ler o ficheiro de registo \'{path}\'',
    'rotator.non_positive_bytes' => 'o limite de bytes de rotação deve ser superior a zero; recebido {value}',
    'rotator.negative_keep' => 'as gerações a manter após a rotação devem ser zero ou mais; recebido {value}',
    'rotator.rotate_failed' => 'não é possível rotacionar o ficheiro de registo \'{path}\'',
    'viewer.not_positive' => '{name} deve ser maior que zero; recebido {value}',
    'window.growth_too_small' => '{name} deve ser 2 ou mais; recebido {value}',
];
