<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization\Sql;

/**
 * A database that could not be asked. The message says which step failed and at
 * most the SQLSTATE: what a driver writes names the host, the user and the values.
 */
final class SqlDirectoryException extends \RuntimeException
{
    public static function at(string $step, \PDOException $e): self
    {
        // A failed connection has the driver's own error number here instead.
        $code = (string) $e->getCode();

        return new self($step . (\preg_match('/^[0-9A-Z]{1,5}$/D', $code) === 1 ? " (error {$code})" : ''));
    }
}
