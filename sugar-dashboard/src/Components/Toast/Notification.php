<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Toast;

/**
 * A single notification DTO held by NotificationQueue.
 *
 * Mirrors the notification DTO pattern from Homedash.
 *
 * The level door takes the library-wide {@see Level} VO or its string
 * spelling (finding sugar-dashboard-041), so a host queueing severities it
 * carried as plain strings lands on the same cases as one holding the enum.
 */
final class Notification
{
    public readonly string $message;
    public readonly Level $level;
    public readonly ?string $title;

    public function __construct(
        string $message,
        string|Level $level = Level::Info,
        ?string $title = null,
    ) {
        $this->message = $message;
        $this->level = Level::coerce($level);
        $this->title = $title;
    }

    public static function info(string $message, ?string $title = null): self
    {
        return new self(message: $message, level: Level::Info, title: $title);
    }

    public static function warning(string $message, ?string $title = null): self
    {
        return new self(message: $message, level: Level::Warning, title: $title);
    }

    public static function error(string $message, ?string $title = null): self
    {
        return new self(message: $message, level: Level::Error, title: $title);
    }

    public static function success(string $message, ?string $title = null): self
    {
        return new self(message: $message, level: Level::Success, title: $title);
    }
}
